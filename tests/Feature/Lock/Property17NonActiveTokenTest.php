<?php

/**
 * Task 10.6 – Property test: operations with a non-active token return not-found without side effects.
 *
 * Property 17: Operations with a non-active token return not-found without side effects
 * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
 * **Validates: Requirements 7.3, 7.4, 8.3, 8.5**
 *
 * Covers both extend (POST /locks/{lockToken}/extend) and release (DELETE /locks/{lockToken})
 * with unknown and expired tokens.
 *
 * Uses a real Redis instance. Skipped automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Lock;

use App\Enums\SeatStatusEnum;
use App\Exceptions\NotFoundException;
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
 * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
 * Validates: Requirements 7.3, 7.4, 8.3, 8.5
 *
 * @group cinema-booking-api
 */
class Property17NonActiveTokenTest extends TestCase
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
     * Property 17 (extend – unknown token): For any token that was never issued as an
     * active lock, extend() throws NotFoundException and leaves the DB seat_status unchanged.
     *
     * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
     * **Validates: Requirements 7.3, 7.4**
     */
    public function test_extend_with_unknown_token_throws_not_found_and_has_no_side_effects(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seed) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat         = Seat::factory()->forHall($hall)->create();
                $unknownToken = (string) Str::uuid();
                $customerId   = "customer-{$seed}";

                // Seat has a stable AVAILABLE status — must not change.
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                // No lock key in Redis for this token.
                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                Redis::del($lockKey);

                $exceptionThrown = false;
                try {
                    $lockService->extend($unknownToken, $customerId);
                } catch (NotFoundException $e) {
                    $exceptionThrown = true;
                    $this->assertSame('not_found', $e->getCategory());
                }

                $this->assertTrue(
                    $exceptionThrown,
                    "extend() must throw NotFoundException for an unknown token"
                );

                // No side effects: DB status unchanged.
                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB status must be unchanged (AVAILABLE) after extend with unknown token"
                );
            });
    }

    /**
     * Property 17 (release – unknown token): For any token that does not match an active
     * lock, release() throws NotFoundException and leaves all seat statuses unchanged.
     *
     * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
     * **Validates: Requirements 8.3, 8.5**
     */
    public function test_release_with_unknown_token_throws_not_found_and_has_no_side_effects(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 1_000_000),
                Generators::elements(
                    SeatStatusEnum::Available,
                    SeatStatusEnum::Booked,
                    SeatStatusEnum::Unavailable,
                ),
            )
            ->then(function (int $seed, SeatStatusEnum $seatStatus) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat         = Seat::factory()->forHall($hall)->create();
                $unknownToken = (string) Str::uuid();
                $customerId   = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => $seatStatus]);

                // Ensure no lock key in Redis.
                Redis::del($lockService->lockKey($showtime->id, $seat->id));

                $exceptionThrown = false;
                try {
                    $lockService->release($unknownToken, $customerId);
                } catch (NotFoundException $e) {
                    $exceptionThrown = true;
                    $this->assertSame('not_found', $e->getCategory());
                }

                $this->assertTrue(
                    $exceptionThrown,
                    "release() must throw NotFoundException for unknown/expired token"
                );

                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    $seatStatus->value,
                    $dbStatusValue,
                    "DB status must remain '{$seatStatus->value}' after release with unknown token"
                );
            });
    }

    /**
     * Property 17 (extend endpoint – unknown token): POST /api/v1/locks/{token}/extend
     * returns HTTP 404 with not_found category for any unknown token.
     *
     * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
     * **Validates: Requirements 7.3, 7.4**
     */
    public function test_extend_endpoint_returns_404_for_unknown_token(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seed) use ($showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat         = Seat::factory()->forHall($hall)->create();
                $unknownToken = (string) Str::uuid();
                $customerId   = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                // No lock key in Redis.
                Redis::del("lock:{$showtime->id}:{$seat->id}");

                $response = $this->withToken($customerId)
                    ->postJson("/api/v1/locks/{$unknownToken}/extend");

                $response->assertStatus(404);
                $this->assertSame('not_found', $response->json('error.category'));
                $this->assertNull($response->json('data'));

                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB status must not change after extend with unknown token"
                );
            });
    }

    /**
     * Property 17 (release endpoint – unknown token): DELETE /api/v1/locks/{token}
     * returns HTTP 404 with not_found category for any unknown/expired token.
     *
     * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
     * **Validates: Requirements 8.3, 8.5**
     */
    public function test_release_endpoint_returns_404_for_unknown_token(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seed) use ($showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat         = Seat::factory()->forHall($hall)->create();
                $unknownToken = (string) Str::uuid();
                $customerId   = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                Redis::del("lock:{$showtime->id}:{$seat->id}");

                $response = $this->withToken($customerId)
                    ->deleteJson("/api/v1/locks/{$unknownToken}");

                $response->assertStatus(404);
                $this->assertSame('not_found', $response->json('error.category'));
                $this->assertNull($response->json('data'));

                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB status must not change after release with unknown token"
                );
            });
    }

    /**
     * Property 17 (combined – both operations with expired token): A lock that expired
     * (TTL elapsed) means the Redis key is gone. Both extend and release with that
     * token must return not-found with no DB mutations.
     *
     * Feature: cinema-booking-api, Property 17: Operations with a non-active token return not-found without side effects
     * **Validates: Requirements 7.3, 7.4, 8.3, 8.5**
     */
    public function test_both_operations_with_expired_token_return_not_found_no_side_effects(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // 0 = extend, 1 = release.
                Generators::choose(0, 1),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $operation, int $seed) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat          = Seat::factory()->forHall($hall)->create();
                // Create a token that was once valid but is now expired (key doesn't exist).
                $expiredToken  = (string) Str::uuid();
                $customerId    = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->available()
                    ->create();

                // Expired: the lock key is gone from Redis (simulate expiry).
                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                Redis::del($lockKey);

                $operationName   = $operation === 0 ? 'extend' : 'release';
                $exceptionThrown = false;
                try {
                    if ($operation === 0) {
                        $lockService->extend($expiredToken, $customerId);
                    } else {
                        $lockService->release($expiredToken, $customerId);
                    }
                } catch (NotFoundException $e) {
                    $exceptionThrown = true;
                }

                $this->assertTrue(
                    $exceptionThrown,
                    "Operation '{$operationName}' must throw NotFoundException for an expired/non-active token"
                );

                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB status must be unchanged after '{$operationName}' with expired token"
                );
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
                'Real Redis required for Property 17 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
