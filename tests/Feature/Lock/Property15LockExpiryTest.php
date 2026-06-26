<?php

/**
 * Task 11.2 – Property test: lock expiry releases a LOCKED seat and invalidates
 * the token within the bounded window (controllable clock).
 *
 * Property 15: Lock expiry releases a LOCKED seat and invalidates the token within the bounded window
 * Feature: cinema-booking-api, Property 15: Lock expiry releases a LOCKED seat and invalidates the token within the bounded window
 * **Validates: Requirements 6.6, 6.7, 7.1, 7.5**
 *
 * Strategy: a controllable clock. LockService::sweepExpiredLocks() accepts an
 * injectable "now" in epoch milliseconds, so expiry is driven deterministically
 * without any real waiting or wall-clock travel. A real Redis instance is used
 * (same approach as Properties 13 and 16) so the sorted-set expiry index and the
 * SET NX/PX lock keys behave exactly as in production; the suite is skipped when
 * Redis is unavailable.
 *
 * Token invalidation is asserted through the canonical mechanism the
 * sweeper uses to invalidate a token — deletion of the `lock:{showtime}:{seat}`
 * Redis key — observed via LockService::isLocked(). Once the key is gone the token
 * can no longer resolve to an active lock, i.e. any later use is treated as
 * non-existent.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Lock;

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
 * Feature: cinema-booking-api, Property 15: Lock expiry releases a LOCKED seat and invalidates the token within the bounded window
 * Validates: Requirements 6.6, 6.7, 7.1, 7.5
 *
 * @group cinema-booking-api
 */
class Property15LockExpiryTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** The fixed Lock_TTL in milliseconds (120 seconds). */
    private int $ttlMs;

    /** Upper bound (ms) on expiry processing after the TTL elapses (≤5s). */
    private const EXPIRY_BOUND_MS = 5_000;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->checkRedisAvailability();

        $this->ttlMs = (int) config('cinema-booking.lock_ttl_seconds', 120) * 1000;

        $this->flushExpiryIndex();
    }

    protected function tearDown(): void
    {
        $this->flushExpiryIndex();
        parent::tearDown();
    }

    /**
     * Property 15 (part A): For any granted lock on a seat that is currently LOCKED,
     * once the 120-second TTL has elapsed, expiry processing performed at any instant
     * within the ≤5s bound sets the seat status to AVAILABLE, removes the lock key
     * (invalidating the token), and publishes an AVAILABLE seat-status change.
     *
     * The controllable clock advances time to `acquire_time + TTL + overshoot`, where
     * `overshoot` ranges across the entire (0, 5000] ms bound so the property holds for
     * every processing instant inside the window.
     *
     * Feature: cinema-booking-api, Property 15: Lock expiry releases a LOCKED seat and invalidates the token within the bounded window
     * **Validates: Requirements 6.6, 6.7, 7.1, 7.5**
     */
    public function test_expired_locked_seat_becomes_available_and_token_is_invalidated(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // How far past the TTL expiry processing runs — anywhere within the ≤5s bound.
                Generators::choose(1, self::EXPIRY_BOUND_MS),
                // Vary customer IDs.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $overshootMs, int $seed) use ($lockService, $showtime, $hall) {
                Event::fake();
                $this->resetSeatState($showtime, $hall);

                $seat       = Seat::factory()->forHall($hall)->create();
                $customerId = "customer-{$seed}";

                // The seat is currently LOCKED ("only if currently LOCKED").
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                // Grant the lock for real: writes the lock key and the expiry-index entry.
                $acquire = $lockService->acquire($showtime->id, $seat->id, $customerId);
                $this->assertIsArray($acquire, 'A fresh seat must be lockable');

                // Sanity: the token is live before expiry (key present).
                $this->assertTrue(
                    $lockService->isLocked($showtime->id, $seat->id),
                    'The lock key must exist immediately after acquisition',
                );

                // --- Act: advance the controllable clock past the TTL, within the ≤5s bound ---
                $sweepNow  = $this->nowMs() + $this->ttlMs + $overshootMs;
                $processed = $lockService->sweepExpiredLocks($sweepNow);

                // Exactly this lock should be processed.
                $this->assertSame(
                    1,
                    $processed,
                    "Expected exactly one expired lock to be processed (overshoot {$overshootMs}ms)",
                );

                // token invalidated: the lock key is removed, so any later use
                // of the token resolves to nothing (treated as non-existent).
                $this->assertFalse(
                    $lockService->isLocked($showtime->id, $seat->id),
                    'Expiry processing must delete the lock key, invalidating the token',
                );

                // / a LOCKED seat is transitioned to AVAILABLE durably.
                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $this->seatStatusValue($showtime, $seat),
                    'A LOCKED seat must become AVAILABLE after its TTL elapses',
                );

                // (supporting) — the AVAILABLE transition is published.
                Event::assertDispatched(
                    SeatStatusChanged::class,
                    fn (SeatStatusChanged $e) => $e->showtimeId === $showtime->id
                        && $e->seatId === $seat->id
                        && $e->status === SeatStatusEnum::Available,
                );

                $this->cleanupLock($lockService, $showtime, $seat);
            });
    }

    /**
     * Property 15 (part B): For any granted lock whose seat is NOT currently LOCKED
     * (durably BOOKED or UNAVAILABLE), expiry processing leaves the seat status
     * unchanged and publishes no AVAILABLE change — even though the expired lock
     * entry is still consumed from the index.
     *
     * Feature: cinema-booking-api, Property 15: Lock expiry releases a LOCKED seat and invalidates the token within the bounded window
     * **Validates: Requirements 6.7**
     */
    public function test_expiry_leaves_non_locked_seat_unchanged(): void
    {
        $nonLockedStatuses = [
            SeatStatusEnum::Booked,
            SeatStatusEnum::Unavailable,
        ];

        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Pick a non-LOCKED durable status.
                Generators::choose(0, count($nonLockedStatuses) - 1),
                // How far past the TTL processing runs (within the ≤5s bound).
                Generators::choose(1, self::EXPIRY_BOUND_MS),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $statusIndex, int $overshootMs, int $seed) use (
                $lockService,
                $showtime,
                $hall,
                $nonLockedStatuses
            ) {
                Event::fake();
                $this->resetSeatState($showtime, $hall);

                $status     = $nonLockedStatuses[$statusIndex];
                $seat       = Seat::factory()->forHall($hall)->create();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => $status]);

                // A stale lock entry exists in the index/key for this non-LOCKED seat.
                $lockService->acquire($showtime->id, $seat->id, $customerId);

                $statusBefore = $this->seatStatusValue($showtime, $seat);

                // --- Act: drive the clock past the TTL ---
                $processed = $lockService->sweepExpiredLocks(
                    $this->nowMs() + $this->ttlMs + $overshootMs,
                );

                // The stale index entry is still consumed.
                $this->assertSame(
                    1,
                    $processed,
                    'The expired index entry is processed even for a non-LOCKED seat',
                );

                // the durable status is left unchanged.
                $this->assertSame(
                    $statusBefore,
                    $this->seatStatusValue($showtime, $seat),
                    "A {$status->value} seat must be left unchanged by expiry processing",
                );
                $this->assertSame(
                    $status->value,
                    $this->seatStatusValue($showtime, $seat),
                    "Expected status to remain {$status->value}",
                );

                // no AVAILABLE change is published for a non-LOCKED seat.
                Event::assertNotDispatched(SeatStatusChanged::class);

                $this->cleanupLock($lockService, $showtime, $seat);
            });
    }

    /**
     * Property 15 (part C): The token is accepted throughout the bounded transition
     * window and treated as non-existent only after expiry processing completes.
     *
     * For any sampling instant strictly before the 120-second TTL elapses, a sweep
     * performs no expiry: the lock key remains present (the token MAY still be
     * accepted) and the seat stays LOCKED. Once the clock passes the TTL (within the
     * ≤5s bound) a sweep completes expiry processing, after which the lock key is gone
     * and the token resolves to nothing.
     *
     * Feature: cinema-booking-api, Property 15: Lock expiry releases a LOCKED seat and invalidates the token within the bounded window
     * **Validates: Requirements 6.6, 7.1, 7.5**
     */
    public function test_token_live_within_window_and_nonexistent_after_expiry(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // A sampling instant strictly inside the window: 0 .. TTL-2000 ms elapsed.
                // The 2000ms margin keeps the sample clear of the boundary so the
                // property is not sensitive to sub-millisecond acquisition drift.
                Generators::choose(0, $this->ttlMs - 2_000),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $withinWindowElapsedMs, int $seed) use ($lockService, $showtime, $hall) {
                Event::fake();
                $this->resetSeatState($showtime, $hall);

                $seat       = Seat::factory()->forHall($hall)->create();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $acquire = $lockService->acquire($showtime->id, $seat->id, $customerId);
                $this->assertIsArray($acquire, 'A fresh seat must be lockable');

                $base = $this->nowMs();

                // --- Within the bounded window: no expiry, token still live ---
                $processedWithin = $lockService->sweepExpiredLocks($base + $withinWindowElapsedMs);

                $this->assertSame(
                    0,
                    $processedWithin,
                    "No lock may expire before its 120s TTL (sampled at +{$withinWindowElapsedMs}ms)",
                );
                $this->assertTrue(
                    $lockService->isLocked($showtime->id, $seat->id),
                    'The token MAY remain accepted during the window: the lock key must still exist',
                );
                $this->assertSame(
                    SeatStatusEnum::Locked->value,
                    $this->seatStatusValue($showtime, $seat),
                    'The seat must stay LOCKED until the TTL elapses',
                );
                Event::assertNotDispatched(SeatStatusChanged::class);

                // --- After the TTL elapses (within the ≤5s bound): expiry completes ---
                $processedAfter = $lockService->sweepExpiredLocks(
                    $base + $this->ttlMs + self::EXPIRY_BOUND_MS,
                );

                $this->assertSame(
                    1,
                    $processedAfter,
                    'The lock must be expired once the clock passes its TTL',
                );
                $this->assertFalse(
                    $lockService->isLocked($showtime->id, $seat->id),
                    'After expiry processing completes the token is non-existent (key removed)',
                );
                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $this->seatStatusValue($showtime, $seat),
                    'The seat must be AVAILABLE after expiry',
                );

                $this->cleanupLock($lockService, $showtime, $seat);
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function resetSeatState(Showtime $showtime, $hall): void
    {
        SeatStatus::where('showtime_id', $showtime->id)->delete();
        Seat::where('hall_id', $hall->id)->delete();
    }

    private function seatStatusValue(Showtime $showtime, Seat $seat): string
    {
        $status = SeatStatus::where('showtime_id', $showtime->id)
            ->where('seat_id', $seat->id)
            ->value('status');

        return $status instanceof SeatStatusEnum ? $status->value : (string) $status;
    }

    private function cleanupLock(LockService $lockService, Showtime $showtime, Seat $seat): void
    {
        $lockService->deleteLock($showtime->id, $seat->id);

        try {
            Redis::zrem(
                (string) config('cinema-booking.lock_expiry_index_key', 'cinema:lock-expiry-index'),
                "{$showtime->id}:{$seat->id}",
            );
        } catch (\Throwable) {
            // best-effort
        }
    }

    private function nowMs(): int
    {
        return (int) now()->format('Uv');
    }

    private function flushExpiryIndex(): void
    {
        try {
            Redis::del((string) config('cinema-booking.lock_expiry_index_key', 'cinema:lock-expiry-index'));
        } catch (\Throwable) {
            // ignore
        }
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 15 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
