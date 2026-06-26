<?php

/**
 * Task 9.3 – Property test: locking a non-available seat is rejected and leaves status unchanged.
 *
 * Property 14: Locking a non-available seat is rejected and leaves status unchanged
 * Feature: cinema-booking-api, Property 14: Locking a non-available seat is rejected and leaves status unchanged
 * **Validates: Requirements 6.3, 6.4, 6.5**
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
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 14: Locking a non-available seat is rejected and leaves status unchanged
 * Validates: Requirements 6.3, 6.4, 6.5
 *
 * @group cinema-booking-api
 */
class Property14LockNonAvailableSeatTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Property 14 (part A): For any seat whose status is LOCKED by another customer,
     * acquire() returns the string 'SEAT_ALREADY_LOCKED' — not an array.
     *
     * Redis setup: SET NX fails (returns null) and EXISTS returns 1, meaning another
     * customer holds the Redis key. The service must detect this and return the correct
     * conflict reason without touching the DB seat_status row.
     *
     * Feature: cinema-booking-api, Property 14: Locking a non-available seat is rejected and leaves status unchanged
     * **Validates: Requirements 6.3**
     */
    public function test_locking_a_redis_locked_seat_returns_already_locked_conflict(): void
    {
        // Create once; reused across all iterations.
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::string(),
            )
            ->then(function (string $rawCustomerId) use ($lockService, $showtime, $hall) {
                $customerId = substr(str_replace("\x00", '', $rawCustomerId), 0, 50);
                if ($customerId === '') {
                    $customerId = 'customer-default';
                }

                // Reset seat/status for this iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => SeatStatusEnum::Locked]);

                // Isolate the Redis facade for THIS generated case: build a fresh mock
                // and swap it in, so a prior iteration's stubs (e.g. a LOCKED case's
                // exists => 1) cannot leak into this case. The previous iteration's mock
                // is torn down and verified by \Mockery::close() at the end of the closure.
                $redis = \Mockery::mock(RedisManager::class);
                // SET NX fails — another customer already holds the Redis lock.
                $redis->shouldReceive('set')->once()->andReturn(null);
                // EXISTS returns 1 → path: another customer holds the key.
                $redis->shouldReceive('exists')->andReturn(1);
                $redis->shouldReceive('get')->andReturn(null);
                $redis->shouldReceive('del')->andReturn(1);
                Redis::swap($redis);

                $result = $lockService->acquire($showtime->id, $seat->id, $customerId);

                // must return the LOCKED conflict string.
                $this->assertIsString(
                    $result,
                    "Expected a conflict string for a LOCKED seat, got: " . print_r($result, true)
                );
                $this->assertSame(
                    'SEAT_ALREADY_LOCKED',
                    $result,
                    "Expected 'SEAT_ALREADY_LOCKED' for a Redis-locked seat, got: '{$result}'"
                );

                // the DB seat_status row must remain LOCKED after the failed attempt.
                $freshStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');
                $this->assertSame(
                    SeatStatusEnum::Locked->value,
                    $freshStatus instanceof SeatStatusEnum ? $freshStatus->value : (string) $freshStatus,
                    "DB seat_status must remain LOCKED after a failed lock attempt on a LOCKED seat"
                );

                \Mockery::close();
            });
    }

    /**
     * Property 14 (part B): For any seat whose status is BOOKED, acquire() returns the
     * string 'SEAT_ALREADY_BOOKED' — not an array — and the DB row stays BOOKED.
     *
     * Redis setup: SET NX fails and EXISTS returns 0 (no active Redis lock), so the
     * service falls through to the durable DB status which is BOOKED →.
     *
     * Feature: cinema-booking-api, Property 14: Locking a non-available seat is rejected and leaves status unchanged
     * **Validates: Requirements 6.4**
     */
    public function test_locking_a_booked_seat_returns_already_booked_conflict_and_status_unchanged(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::string(),
            )
            ->then(function (string $rawCustomerId) use ($lockService, $showtime, $hall) {
                $customerId = substr(str_replace("\x00", '', $rawCustomerId), 0, 50);
                if ($customerId === '') {
                    $customerId = 'customer-default';
                }

                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => SeatStatusEnum::Booked]);

                // Isolate the Redis facade for THIS generated case: build a fresh mock
                // and swap it in, so a prior iteration's stubs (e.g. a LOCKED case's
                // exists => 1) cannot leak into this case. The previous iteration's mock
                // is torn down and verified by \Mockery::close() at the end of the closure.
                $redis = \Mockery::mock(RedisManager::class);
                // SET NX fails — some concurrent winner beat this customer.
                $redis->shouldReceive('set')->once()->andReturn(null);
                // EXISTS returns 0 → no Redis lock; service reads DB status (BOOKED).
                $redis->shouldReceive('exists')->andReturn(0);
                $redis->shouldReceive('get')->andReturn(null);
                $redis->shouldReceive('del')->andReturn(1);
                Redis::swap($redis);

                $result = $lockService->acquire($showtime->id, $seat->id, $customerId);

                // must return the BOOKED conflict string.
                $this->assertIsString(
                    $result,
                    "Expected a conflict string for a BOOKED seat, got: " . print_r($result, true)
                );
                $this->assertSame(
                    'SEAT_ALREADY_BOOKED',
                    $result,
                    "Expected 'SEAT_ALREADY_BOOKED' for a BOOKED seat, got: '{$result}'"
                );

                // the DB seat_status row must remain BOOKED after the failed attempt.
                $freshStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');
                $this->assertSame(
                    SeatStatusEnum::Booked->value,
                    $freshStatus instanceof SeatStatusEnum ? $freshStatus->value : (string) $freshStatus,
                    "DB seat_status must remain BOOKED after a failed lock attempt on a BOOKED seat"
                );

                \Mockery::close();
            });
    }

    /**
     * Property 14 (part C): For any seat whose status is UNAVAILABLE, acquire() returns
     * the string 'SEAT_UNAVAILABLE' — not an array — and the DB row stays UNAVAILABLE.
     *
     * Redis setup: SET NX fails and EXISTS returns 0, so the service falls through to
     * the durable DB status which is UNAVAILABLE →.
     *
     * Feature: cinema-booking-api, Property 14: Locking a non-available seat is rejected and leaves status unchanged
     * **Validates: Requirements 6.5**
     */
    public function test_locking_an_unavailable_seat_returns_seat_unavailable_conflict_and_status_unchanged(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::string(),
            )
            ->then(function (string $rawCustomerId) use ($lockService, $showtime, $hall) {
                $customerId = substr(str_replace("\x00", '', $rawCustomerId), 0, 50);
                if ($customerId === '') {
                    $customerId = 'customer-default';
                }

                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => SeatStatusEnum::Unavailable]);

                // Isolate the Redis facade for THIS generated case: build a fresh mock
                // and swap it in, so a prior iteration's stubs (e.g. a LOCKED case's
                // exists => 1) cannot leak into this case. The previous iteration's mock
                // is torn down and verified by \Mockery::close() at the end of the closure.
                $redis = \Mockery::mock(RedisManager::class);
                // SET NX fails.
                $redis->shouldReceive('set')->once()->andReturn(null);
                // EXISTS returns 0 → no Redis lock; service reads DB status (UNAVAILABLE).
                $redis->shouldReceive('exists')->andReturn(0);
                $redis->shouldReceive('get')->andReturn(null);
                $redis->shouldReceive('del')->andReturn(1);
                Redis::swap($redis);

                $result = $lockService->acquire($showtime->id, $seat->id, $customerId);

                // must return the UNAVAILABLE conflict string.
                $this->assertIsString(
                    $result,
                    "Expected a conflict string for an UNAVAILABLE seat, got: " . print_r($result, true)
                );
                $this->assertSame(
                    'SEAT_UNAVAILABLE',
                    $result,
                    "Expected 'SEAT_UNAVAILABLE' for an UNAVAILABLE seat, got: '{$result}'"
                );

                // the DB seat_status row must remain UNAVAILABLE after the failed attempt.
                $freshStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');
                $this->assertSame(
                    SeatStatusEnum::Unavailable->value,
                    $freshStatus instanceof SeatStatusEnum ? $freshStatus->value : (string) $freshStatus,
                    "DB seat_status must remain UNAVAILABLE after a failed lock attempt on an UNAVAILABLE seat"
                );

                \Mockery::close();
            });
    }

    /**
     * Property 14 (part D): For any seat with any non-available status (LOCKED, BOOKED,
     * UNAVAILABLE) and any customer ID, acquire() always returns a string from the
     * allowed conflict set — never an array.
     *
     * This is the combined property test across all three conflict statuses, driving
     * the full 100+ generated cases distributed over the three non-available statuses.
     *
     * Feature: cinema-booking-api, Property 14: Locking a non-available seat is rejected and leaves status unchanged
     * **Validates: Requirements 6.3, 6.4, 6.5**
     */
    public function test_any_non_available_status_always_yields_a_conflict_string(): void
    {
        $conflictMatrix = [
            // [SeatStatusEnum, redisExistsReturn, expectedConflict]
            [SeatStatusEnum::Locked,      1, 'SEAT_ALREADY_LOCKED'],
            [SeatStatusEnum::Booked,      0, 'SEAT_ALREADY_BOOKED'],
            [SeatStatusEnum::Unavailable, 0, 'SEAT_UNAVAILABLE'],
        ];

        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Pick a row from the matrix by index.
                Generators::choose(0, count($conflictMatrix) - 1),
                // Generate varied customer IDs.
                Generators::string(),
            )
            ->then(function (int $matrixIndex, string $rawCustomerId) use (
                $lockService,
                $conflictMatrix,
                $showtime,
                $hall
            ) {
                [$status, $existsReturn, $expectedConflict] = $conflictMatrix[$matrixIndex];

                $customerId = substr(str_replace("\x00", '', $rawCustomerId), 0, 50);
                if ($customerId === '') {
                    $customerId = 'customer-default';
                }

                // Reset for this iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => $status]);

                // Isolate the Redis facade for THIS generated case: build a fresh mock
                // and swap it in, so a prior iteration's stubs (e.g. a LOCKED case's
                // exists => 1) cannot leak into this case. The previous iteration's mock
                // is torn down and verified by \Mockery::close() at the end of the closure.
                $redis = \Mockery::mock(RedisManager::class);
                // SET NX always fails for non-available seats.
                $redis->shouldReceive('set')->once()->andReturn(null);
                $redis->shouldReceive('exists')->andReturn($existsReturn);
                $redis->shouldReceive('get')->andReturn(null);
                $redis->shouldReceive('del')->andReturn(1);
                Redis::swap($redis);

                $statusBefore = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $result = $lockService->acquire($showtime->id, $seat->id, $customerId);

                // Property 14 core invariant: result is always a conflict string — never an array.
                $this->assertIsString(
                    $result,
                    "acquire() must return a conflict string for a {$status->value} seat, got: "
                    . print_r($result, true)
                );

                // The specific conflict code must match the seat's non-available status.
                $this->assertSame(
                    $expectedConflict,
                    $result,
                    "Expected conflict '{$expectedConflict}' for status {$status->value}, got: '{$result}'"
                );

                // Status unchanged invariant: the DB row is identical before and after.
                $statusAfter = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $beforeValue = $statusBefore instanceof SeatStatusEnum
                    ? $statusBefore->value
                    : (string) $statusBefore;
                $afterValue = $statusAfter instanceof SeatStatusEnum
                    ? $statusAfter->value
                    : (string) $statusAfter;

                $this->assertSame(
                    $beforeValue,
                    $afterValue,
                    "DB seat_status must be unchanged after a rejected lock attempt on a {$status->value} seat "
                    . "(was '{$beforeValue}', now '{$afterValue}')"
                );

                \Mockery::close();
            });
    }
}
