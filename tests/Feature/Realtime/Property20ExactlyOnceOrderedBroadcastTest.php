<?php

/**
 * Task 12.4 – Property test: each committed seat-status change is broadcast
 * exactly once, in order.
 *
 * Property 20: Each committed seat-status change is broadcast exactly once, in order
 * Feature: cinema-booking-api, Property 20: Each committed seat-status change is broadcast exactly once, in order
 * **Validates: Requirements 9.2, 9.3**
 *
 * Property text (design.md):
 *   For any sequence of committed seat-status changes for a showtime, the realtime
 *   layer publishes exactly one message per change carrying the seat identifier and
 *   new status, with no duplicate or out-of-order delivery for the same seat.
 *
 * Strategy: a real Redis instance backs the lock keys and the sorted-set expiry
 * index (same approach as Properties 13, 15, 18), so the SET NX/PX locks and the
 * expiry sweep behave exactly as in production. The suite is skipped when Redis is
 * unavailable.
 *
 * Each generated case drives a sequence of seat operations through the production
 * commit paths that emit {@see SeatStatusChanged} exactly once per committed change:
 *   - acquire  → HTTP POST   /api/v1/showtimes/{s}/seats/{seat}/lock  (LockController
 *                dispatches LOCKED after LockService::acquire commits the Redis lock)
 *   - release  → HTTP DELETE /api/v1/locks/{token}                    (LockController
 *                dispatches AVAILABLE after LockService::release commits)
 *   - expire   → LockService::sweepExpiredLocks() (processExpiredLock dispatches
 *                AVAILABLE after the TTL elapses)
 *
 * Expiry is driven deterministically by pushing only the targeted seat's expiry
 * score into the past and sweeping at "now"; every other live lock keeps its
 * future TTL score, so exactly the targeted lock expires.
 *
 * Event::fake() records dispatched events in dispatch order, so the recorded
 * sequence is compared against the expected committed sequence: the total count
 * must match exactly (no duplicates, no extra messages —) and the per-seat
 * ordered subsequence must equal the per-seat committed order (no out-of-order
 * delivery for the same seat —), with each message carrying the seat id and
 * new status.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Realtime;

use App\Enums\SeatStatusEnum;
use App\Events\SeatStatusChanged;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 20: Each committed seat-status change is broadcast exactly once, in order
 * Validates: Requirements 9.2, 9.3
 *
 * @group cinema-booking-api
 */
class Property20ExactlyOnceOrderedBroadcastTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checkRedisAvailability();
        $this->flushExpiryIndex();
    }

    protected function tearDown(): void
    {
        $this->flushExpiryIndex();
        parent::tearDown();
    }

    /**
     * Property 20: For any generated sequence of committed seat-status changes
     * (LOCKED via acquire, AVAILABLE via release or expiry) across one or more
     * seats of a showtime, exactly one seat.updated message is published per
     * committed change, and the per-seat ordered sequence of published statuses
     * equals the per-seat committed order — no duplicates, no extras, no
     * reordering.
     *
     * Feature: cinema-booking-api, Property 20: Each committed seat-status change is broadcast exactly once, in order
     * **Validates: Requirements 9.2, 9.3**
     */
    public function test_committed_seat_status_changes_are_broadcast_exactly_once_in_order(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 3),       // number of seats in play
                Generators::choose(1, 14),      // number of operations to drive
                Generators::choose(1, 1_000_000) // seed for the operation sequence + customer id
            )
            ->then(function (int $numSeats, int $numSteps, int $seed) use ($lockService, $showtime, $hall) {
                // Fresh recorder + clean seat/lock state for every generated case.
                Event::fake();
                $this->resetState($showtime, $hall);

                $customerId = "customer-{$seed}";

                // Create the AVAILABLE seats this case will operate on.
                $seats = [];
                for ($i = 0; $i < $numSeats; $i++) {
                    $seat = Seat::factory()->forHall($hall)->create();
                    SeatStatus::factory()
                        ->forShowtime($showtime)
                        ->forSeat($seat)
                        ->available()
                        ->create();
                    $lockService->deleteLock($showtime->id, $seat->id);
                    $seats[$i] = $seat;
                }

                // Per-seat lock state and the expected committed broadcast sequence.
                $locked        = array_fill(0, $numSeats, false);
                $tokens        = array_fill(0, $numSeats, null);
                $expectedPerSeat = [];
                $expectedTotal = 0;
                foreach ($seats as $seat) {
                    $expectedPerSeat[$seat->id] = [];
                }

                // Deterministic operation sequence derived from the seed.
                mt_srand($seed);

                for ($step = 0; $step < $numSteps; $step++) {
                    $index = mt_rand(0, $numSeats - 1);
                    $seat  = $seats[$index];

                    if (! $locked[$index]) {
                        // --- acquire: commits a LOCKED change ---
                        $response = $this->withToken($customerId)
                            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock");

                        $response->assertStatus(201);

                        $tokens[$index] = $response->json('data.lock_token');
                        $locked[$index] = true;

                        $expectedPerSeat[$seat->id][] = SeatStatusEnum::Locked->value;
                        $expectedTotal++;
                    } else {
                        // --- release or expire: commits an AVAILABLE change ---
                        $byRelease = mt_rand(0, 1) === 0;

                        if ($byRelease) {
                            $response = $this->withToken($customerId)
                                ->deleteJson("/api/v1/locks/{$tokens[$index]}");

                            $response->assertStatus(200);
                        } else {
                            // Push only this seat's expiry score into the past, then sweep
                            // at "now"; every other live lock keeps its future TTL score so
                            // exactly this lock expires.
                            Redis::zadd(
                                $this->expiryIndexKey(),
                                $this->nowMs() - 1_000,
                                "{$showtime->id}:{$seat->id}",
                            );

                            $processed = $lockService->sweepExpiredLocks($this->nowMs());

                            $this->assertSame(
                                1,
                                $processed,
                                "Expiry sweep must process exactly the one targeted lock (step {$step})",
                            );
                        }

                        $tokens[$index] = null;
                        $locked[$index] = false;

                        $expectedPerSeat[$seat->id][] = SeatStatusEnum::Available->value;
                        $expectedTotal++;
                    }
                }

                // --- exactly one message per committed change (no duplicates / extras) ---
                Event::assertDispatchedTimes(SeatStatusChanged::class, $expectedTotal);

                // Recorded dispatch order (Event::fake records events in order).
                $ordered = collect(Event::dispatched(SeatStatusChanged::class))
                    ->map(fn ($record) => is_array($record) ? $record[0] : $record)
                    ->all();

                $this->assertCount(
                    $expectedTotal,
                    $ordered,
                    'Recorded broadcast count must equal the number of committed changes',
                );

                // Rebuild the per-seat published sequence in dispatch order.
                $actualPerSeat = [];
                foreach ($seats as $seat) {
                    $actualPerSeat[$seat->id] = [];
                }

                foreach ($ordered as $event) {
                    // every message targets this showtime and carries seat id + status.
                    $this->assertSame($showtime->id, $event->showtimeId);
                    $this->assertArrayHasKey($event->seatId, $actualPerSeat, 'Broadcast for an unknown seat');

                    $payload = $event->broadcastWith();
                    $this->assertSame($event->seatId, $payload['seat_id'], 'Payload seat_id must match the event');
                    $this->assertSame($event->status->value, $payload['status'], 'Payload status must match the event');

                    $actualPerSeat[$event->seatId][] = $event->status->value;
                }

                // --- per-seat order matches the committed order exactly ---
                foreach ($seats as $seat) {
                    $this->assertSame(
                        $expectedPerSeat[$seat->id],
                        $actualPerSeat[$seat->id],
                        "Per-seat broadcast sequence for seat {$seat->id} must match the committed "
                        . 'order with no duplicate or out-of-order delivery (seed ' . $seed . ')',
                    );
                }

                // Clean up Redis for the next generated case.
                foreach ($seats as $seat) {
                    $lockService->deleteLock($showtime->id, $seat->id);
                    $this->removeFromExpiryIndex($showtime->id, $seat->id);
                }
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function resetState(Showtime $showtime, $hall): void
    {
        SeatStatus::where('showtime_id', $showtime->id)->delete();
        Seat::where('hall_id', $hall->id)->delete();
        $this->flushExpiryIndex();
    }

    private function expiryIndexKey(): string
    {
        return (string) config('cinema-booking.lock_expiry_index_key', 'cinema:lock-expiry-index');
    }

    private function removeFromExpiryIndex(string $showtimeId, string $seatId): void
    {
        try {
            Redis::zrem($this->expiryIndexKey(), "{$showtimeId}:{$seatId}");
        } catch (\Throwable) {
            // best-effort
        }
    }

    private function flushExpiryIndex(): void
    {
        try {
            Redis::del($this->expiryIndexKey());
        } catch (\Throwable) {
            // ignore
        }
    }

    private function nowMs(): int
    {
        return (int) now()->format('Uv');
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 20 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
