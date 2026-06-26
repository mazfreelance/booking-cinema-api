<?php

/**
 * Task 10.3 – Property test: extending an active lock resets its TTL to 120 seconds.
 *
 * Property 16: Extending an active lock resets its TTL to 120 seconds
 * Feature: cinema-booking-api, Property 16: Extending an active lock resets its TTL to 120 seconds
 * **Validates: Requirements 7.2**
 *
 * Uses a controllable clock / fake-time strategy: we verify that LockService::extend()
 * calls Redis PEXPIRE with exactly 120,000 ms — this is the "TTL reset from processing
 * time" guarantee. We use a real Redis instance (same approach as Property 13) so
 * we can measure the actual TTL with PTTL before and after the extension, confirming
 * it is refreshed to exactly 120,000 ms regardless of elapsed time.
 *
 * Tests are skipped automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Lock;

use App\Enums\SeatStatusEnum;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 16: Extending an active lock resets its TTL to 120 seconds
 * Validates: Requirements 7.2
 *
 * @group cinema-booking-api
 */
class Property16LockExtendTtlTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 16 (core TTL reset): For any active lock, extending it resets the TTL
     * to exactly 120 seconds (120,000 ms) from the extension time, regardless of how
     * much of the original TTL remains.
     *
     * Controllable clock strategy: we seed the lock with a shortened TTL (simulating
     * elapsed time), call extend(), and then immediately measure the remaining TTL
     * via Redis PTTL. The TTL must be reset to ~120,000 ms (allowing a small tolerance
     * for execution time, but always > the seed TTL).
     *
     * Feature: cinema-booking-api, Property 16: Extending an active lock resets its TTL to 120 seconds
     * **Validates: Requirements 7.2**
     */
    public function test_extending_an_active_lock_resets_ttl_to_120_seconds(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Simulate a partially-elapsed lock by seeding with a remaining TTL of 1–90s.
                // This ensures the extension always refreshes to more than the remaining time.
                Generators::choose(1_000, 90_000),
                // Vary customer IDs.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $remainingTtlMs, int $seed) use ($lockService, $showtime, $hall) {
                // Reset state for each iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat       = Seat::factory()->forHall($hall)->create();
                $lockToken  = (string) Str::uuid();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);

                // Write the lock directly to Redis with a shortened TTL (simulating elapsed time).
                $payload = json_encode([
                    'customer_id' => $customerId,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', $remainingTtlMs);

                // --- Act: extend the lock ---
                $lockService->extend($lockToken, $customerId);

                // --- Assert: TTL has been reset to ~120,000 ms ---
                $pttlAfter = (int) Redis::pttl($lockKey);

                // Must be positive (key still exists).
                $this->assertGreaterThan(
                    0,
                    $pttlAfter,
                    "Lock key must still exist after extension (PTTL = {$pttlAfter})"
                );

                // Must be reset to near 120,000 ms (allow up to 2,000 ms for execution time).
                $this->assertGreaterThan(
                    118_000,
                    $pttlAfter,
                    "TTL after extension must be > 118,000 ms (was {$pttlAfter} ms). "
. " requires the TTL to be reset to 120 seconds from the extension time, "
                    . "not extended relative to the previous TTL."
                );
                $this->assertLessThanOrEqual(
                    120_500,
                    $pttlAfter,
                    "TTL after extension must be ≤ 120,500 ms (was {$pttlAfter} ms). "
                    . "PEXPIRE must set exactly 120,000 ms from the processing time."
                );

                // Cleanup.
                Redis::del($lockKey);
            });
    }

    /**
     * Property 16 (extension at boundary): The TTL is reset to 120s even when the lock
     * is about to expire (very small remaining TTL).
     *
     * This specifically tests the "from processing time" requirement — the TTL is always
     * set to an absolute 120 seconds from now, not relative to when the lock was acquired.
     *
     * Feature: cinema-booking-api, Property 16: Extending an active lock resets its TTL to 120 seconds
     * **Validates: Requirements 7.2**
     */
    public function test_extending_a_near_expiry_lock_always_resets_to_120_seconds(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Near-expiry TTL: 100ms–5,000ms remaining.
                Generators::choose(100, 5_000),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $nearExpiry, int $seed) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat       = Seat::factory()->forHall($hall)->create();
                $lockToken  = (string) Str::uuid();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);

                // Write lock with a near-expiry TTL.
                $payload = json_encode([
                    'customer_id' => $customerId,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', $nearExpiry);

                // Must be called while the key still exists.
                $lockService->extend($lockToken, $customerId);

                $pttlAfter = (int) Redis::pttl($lockKey);

                $this->assertGreaterThan(
                    118_000,
                    $pttlAfter,
                    "Near-expiry lock (was {$nearExpiry}ms remaining) must be reset to ~120,000ms "
                    . "after extension (got {$pttlAfter}ms)"
                );

                Redis::del($lockKey);
            });
    }

    /**
     * Property 16 (HTTP layer): POST /api/v1/locks/{lockToken}/extend returns HTTP 200
     * with expires_in = 120, confirming the API communicates the correct TTL.
     *
     * Feature: cinema-booking-api, Property 16: Extending an active lock resets its TTL to 120 seconds
     * **Validates: Requirements 7.2**
     */
    public function test_extend_endpoint_returns_200_with_expires_in_120(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 1_000_000),
                Generators::choose(10_000, 100_000),
            )
            ->then(function (int $seed, int $remainingTtlMs) use ($showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat       = Seat::factory()->forHall($hall)->create();
                $lockToken  = (string) Str::uuid();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = "lock:{$showtime->id}:{$seat->id}";
                $payload = json_encode([
                    'customer_id' => $customerId,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', $remainingTtlMs);

                $response = $this->withToken($customerId)
                    ->postJson("/api/v1/locks/{$lockToken}/extend");

                $response->assertStatus(200);

                $this->assertSame(
                    $lockToken,
                    $response->json('data.lock_token'),
                    "Response must echo back the lock_token"
                );
                $this->assertSame(
                    120,
                    $response->json('data.expires_in'),
                    "expires_in must be 120"
                );

                Redis::del($lockKey);
            });
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 16 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
