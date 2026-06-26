<?php

/**
 * Task 11.1 – Example/integration tests for the scheduled seat-lock expiry sweeper.
 *
 * These exercise LockService::sweepExpiredLocks() (driven by the `locks:expire`
 * command) against a real Redis instance. They are example/integration tests for
 * the implementation, not the Property 15 property-based test (task 11.2).
 *
 * Expiry is driven deterministically by passing an explicit "now" (epoch ms) to
 * sweepExpiredLocks(), so no real waiting or wall-clock travel is required.
 *
 * Tests are skipped automatically when Redis is unavailable.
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class ExpireSeatLocksSweeperTest extends TestCase
{
    use RefreshDatabase;

    private const TTL_MS = 120_000;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->checkRedisAvailability();
        $this->flushExpiryIndex();
    }

    protected function tearDown(): void
    {
        $this->flushExpiryIndex();
        parent::tearDown();
    }

    /**
     * / / once a lock's TTL elapses, the sweeper returns the seat to
     * AVAILABLE, invalidates the token, removes the lock key, and publishes AVAILABLE.
     */
    public function test_sweep_releases_expired_lock_and_invalidates_token(): void
    {
        $showtime    = Showtime::factory()->create();
        $seat        = Seat::factory()->forHall($showtime->hall)->create();
        $lockService = app(LockService::class);

        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $acquire = $lockService->acquire($showtime->id, $seat->id, 'customer-1');
        $this->assertIsArray($acquire, 'Lock should be acquired for an AVAILABLE seat');

        $this->assertTrue($lockService->isLocked($showtime->id, $seat->id));

        // Drive expiry: pretend the clock is just past the TTL.
        $processed = $lockService->sweepExpiredLocks($this->nowMs() + self::TTL_MS + 1);

        $this->assertSame(1, $processed, 'Exactly one expired lock should be processed');

        // the lock key is gone, so the token can no longer be resolved.
        // (Token invalidation is effected by deleting the Redis key.)
        $this->assertFalse(
            $lockService->isLocked($showtime->id, $seat->id),
            'The lock key must be removed so the token is invalidated',
        );

        // durable status is AVAILABLE.
        $status = SeatStatus::where('showtime_id', $showtime->id)
            ->where('seat_id', $seat->id)
            ->value('status');
        $statusValue = $status instanceof SeatStatusEnum ? $status->value : (string) $status;
        $this->assertSame(SeatStatusEnum::Available->value, $statusValue);

        // an AVAILABLE change was published for the seat.
        Event::assertDispatched(
            SeatStatusChanged::class,
            fn (SeatStatusChanged $e) => $e->showtimeId === $showtime->id
                && $e->seatId === $seat->id
                && $e->status === SeatStatusEnum::Available,
        );
    }

    /**
     * a lock that has not yet reached its TTL is left untouched by a sweep.
     */
    public function test_sweep_leaves_unexpired_lock_untouched(): void
    {
        $showtime    = Showtime::factory()->create();
        $seat        = Seat::factory()->forHall($showtime->hall)->create();
        $lockService = app(LockService::class);

        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

        $acquire = $lockService->acquire($showtime->id, $seat->id, 'customer-1');
        $this->assertIsArray($acquire, 'Lock should be acquired for an AVAILABLE seat');

        // Sweep "now" — well before the 120s TTL elapses.
        $processed = $lockService->sweepExpiredLocks($this->nowMs());

        $this->assertSame(0, $processed, 'No lock should expire before its TTL');
        $this->assertTrue(
            $lockService->isLocked($showtime->id, $seat->id),
            'An unexpired lock must remain held after a sweep',
        );
        Event::assertNotDispatched(SeatStatusChanged::class);
    }

    /**
     * a durable BOOKED seat is never reverted to AVAILABLE by expiry processing,
     * and no AVAILABLE change is published for it.
     */
    public function test_sweep_leaves_booked_seat_unchanged(): void
    {
        $showtime    = Showtime::factory()->create();
        $seat        = Seat::factory()->forHall($showtime->hall)->create();
        $lockService = app(LockService::class);

        // Seat is durably BOOKED but a stale lock entry exists in the index/key.
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->booked()->create();
        $lockService->acquire($showtime->id, $seat->id, 'customer-1');

        $processed = $lockService->sweepExpiredLocks($this->nowMs() + self::TTL_MS + 1);

        $this->assertSame(1, $processed, 'The stale index entry is still consumed');

        $status = SeatStatus::where('showtime_id', $showtime->id)
            ->where('seat_id', $seat->id)
            ->value('status');
        $statusValue = $status instanceof SeatStatusEnum ? $status->value : (string) $status;
        $this->assertSame(
            SeatStatusEnum::Booked->value,
            $statusValue,
            'A BOOKED seat must remain BOOKED after expiry processing',
        );

        Event::assertNotDispatched(SeatStatusChanged::class);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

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
            $this->markTestSkipped('Real Redis required but unavailable: ' . $e->getMessage());
        }
    }
}
