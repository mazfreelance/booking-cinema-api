<?php

/**
 * Task 9.4 – Property test: concurrent lock attempts produce exactly one winner.
 *
 * Property 13: Concurrent lock attempts produce exactly one winner
 * Feature: cinema-booking-api, Property 13: Concurrent lock attempts produce exactly one winner
 * **Validates: Requirements 6.2**
 *
 * NOTE: This test runs against a **real Redis** instance (not mocked).
 * It is skipped automatically when Redis is unavailable.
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
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 13: Concurrent lock attempts produce exactly one winner
 * Validates: Requirements 6.2
 *
 * @group cinema-booking-api
 */
class Property13ConcurrentLockTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Skip this entire test class when the real Redis server is unreachable.
     * This is called once before the first test method runs.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->checkRedisAvailability();
    }

    /**
     * Property 13: For any seat and any number (2–10) of concurrent lock requests on that
     * seat for the same showtime, exactly one request succeeds (returns an array with a
     * lock_token), every other request receives a conflict error (returns a string), and
     * the seat status reflects the single winner (LOCKED in Redis).
     *
     * Concurrency model: Since PHP is single-threaded, we simulate the race condition by
     * issuing N sequential LockService::acquire() calls on the same seat/showtime pair
     * WITHOUT releasing the lock between calls. Because the underlying Redis SET NX is
     * atomic, only the first call can win; all subsequent calls find the key already set
     * and return a conflict string. This faithfully exercises the guarantee.
     *
     * Feature: cinema-booking-api, Property 13: Concurrent lock attempts produce exactly one winner
     * **Validates: Requirements 6.2**
     */
    public function test_concurrent_lock_attempts_produce_exactly_one_winner(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Generate a fan-out size between 2 and 10 "concurrent" customers.
                Generators::choose(2, 10),
                // Vary the base customer-id seed.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $fanOut, int $seed) use ($lockService, $showtime, $hall) {
                // --- Setup: fresh seat + AVAILABLE status for every generated case ---
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                // Ensure no stale lock key from a previous iteration.
                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                Redis::del($lockKey);

                // --- Exercise: N customers all attempt to acquire the same lock ---
                $results = [];
                for ($i = 0; $i < $fanOut; $i++) {
                    $customerId = "customer-{$seed}-{$i}";
                    $results[]  = $lockService->acquire($showtime->id, $seat->id, $customerId);
                }

                // --- Assert: exactly one winner (array), rest are conflict strings ---
                $winners   = array_filter($results, fn ($r) => is_array($r));
                $conflicts = array_filter($results, fn ($r) => is_string($r));

                // exactly one request must win the lock.
                $this->assertCount(
                    1,
                    $winners,
                    sprintf(
                        'Expected exactly 1 winner out of %d concurrent attempts, got %d. Results: %s',
                        $fanOut,
                        count($winners),
                        implode(', ', array_map(
                            fn ($r) => is_array($r) ? 'WIN(token=' . ($r['lock_token'] ?? '?') . ')' : "REJECT({$r})",
                            $results,
                        )),
                    ),
                );

                // every non-winner must receive a conflict error string.
                $this->assertCount(
                    $fanOut - 1,
                    $conflicts,
                    sprintf(
                        'Expected %d conflict rejections, got %d.',
                        $fanOut - 1,
                        count($conflicts),
                    ),
                );

                // The single winner must carry a valid lock_token and 120s TTL.
                $winner = reset($winners);
                $this->assertArrayHasKey('lock_token', $winner, "Winner result is missing 'lock_token'");
                $this->assertArrayHasKey('expires_in', $winner, "Winner result is missing 'expires_in'");
                $this->assertMatchesRegularExpression(
                    '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                    $winner['lock_token'],
                    "Winner lock_token is not a valid UUID: {$winner['lock_token']}",
                );
                $this->assertSame(
                    120,
                    $winner['expires_in'],
                    "Winner expires_in must be 120, got {$winner['expires_in']}",
                );

                // Every conflict string must be one of the known conflict codes.
                foreach ($conflicts as $conflict) {
                    $this->assertContains(
                        $conflict,
                        ['SEAT_ALREADY_LOCKED', 'SEAT_ALREADY_BOOKED', 'SEAT_UNAVAILABLE'],
                        "Unexpected conflict code received: '{$conflict}'",
                    );
                }

                // the Redis lock key must exist after the race (the winner holds it).
                $this->assertTrue(
                    $lockService->isLocked($showtime->id, $seat->id),
                    'Expected the Redis lock key to be set after a successful concurrent acquisition.',
                );

                // --- Cleanup: remove the Redis key so the next iteration starts clean ---
                Redis::del($lockKey);
            });
    }

    /**
     * Property 13 (fan-out boundary): With exactly 2 concurrent customers — the smallest
     * possible race — one wins and one is rejected, confirming the property holds at the
     * boundary.
     *
     * Feature: cinema-booking-api, Property 13: Concurrent lock attempts produce exactly one winner
     * **Validates: Requirements 6.2**
     */
    public function test_two_concurrent_customers_always_produce_exactly_one_winner(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Vary customer-id seeds independently for both contestants.
                Generators::choose(1, 500_000),
                Generators::choose(500_001, 1_000_000),
            )
            ->then(function (int $seedA, int $seedB) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                Redis::del($lockKey);

                $resultA = $lockService->acquire($showtime->id, $seat->id, "customer-{$seedA}");
                $resultB = $lockService->acquire($showtime->id, $seat->id, "customer-{$seedB}");

                // One of the two outcomes must be an array (winner) and the other a string (loser).
                $aIsWinner = is_array($resultA);
                $bIsWinner = is_array($resultB);

                $this->assertTrue(
                    $aIsWinner xor $bIsWinner,
                    sprintf(
                        'Expected exactly one of the two customers to win the lock. '
                        . 'Customer A: %s, Customer B: %s',
                        $aIsWinner ? 'WIN' : "REJECT({$resultA})",
                        $bIsWinner ? 'WIN' : "REJECT({$resultB})",
                    ),
                );

                // The winner must carry a valid UUID token and 120s TTL.
                $winner = $aIsWinner ? $resultA : $resultB;
                $this->assertMatchesRegularExpression(
                    '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                    $winner['lock_token'],
                    "Winner lock_token is not a valid UUID: {$winner['lock_token']}",
                );
                $this->assertSame(120, $winner['expires_in']);

                // The loser must have returned one of the known conflict codes.
                $loser = $aIsWinner ? $resultB : $resultA;
                $this->assertContains(
                    $loser,
                    ['SEAT_ALREADY_LOCKED', 'SEAT_ALREADY_BOOKED', 'SEAT_UNAVAILABLE'],
                    "Loser must return a known conflict code, got: '{$loser}'",
                );

                Redis::del($lockKey);
            });
    }

    /**
     * Property 13 (seat-status invariant): After a fan-out race, the seat's DB status is
     * unchanged (still AVAILABLE in the DB row — the LOCKED state lives only in Redis until
     * the booking is confirmed). This verifies's "seat status unchanged for rejected
     * requests" clause: rejected customers must not flip the DB row.
     *
     * Feature: cinema-booking-api, Property 13: Concurrent lock attempts produce exactly one winner
     * **Validates: Requirements 6.2**
     */
    public function test_rejected_lock_attempts_leave_db_seat_status_unchanged(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(2, 8),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $fanOut, int $seed) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                Redis::del($lockKey);

                // Run the fan-out race.
                for ($i = 0; $i < $fanOut; $i++) {
                    $lockService->acquire($showtime->id, $seat->id, "customer-{$seed}-{$i}");
                }

                // The DB seat_status row must still be AVAILABLE — LockService::acquire()
                // does not write to the DB row on success (the lock lives in Redis).
                // Rejected callers must also not have mutated it.
                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB seat_status must remain AVAILABLE after a concurrent lock race "
                    . "(got '{$dbStatusValue}'). Only the Redis key reflects the LOCKED state "
                    . "until the booking is confirmed.",
                );

                Redis::del($lockKey);
            });
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Attempt a lightweight Redis PING to determine whether a real Redis server
     * is reachable. Skips the test if Redis is unavailable.
     */
    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 13 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
