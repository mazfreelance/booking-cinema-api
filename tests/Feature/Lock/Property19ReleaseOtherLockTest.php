<?php

/**
 * Task 10.5 – Property test: releasing another customer's lock is rejected with authorization error.
 *
 * Property 19: Releasing another customer's lock is rejected with authorization error
 * Feature: cinema-booking-api, Property 19: Releasing another customer's lock is rejected with authorization error
 * **Validates: Requirements 8.4**
 *
 * Uses a real Redis instance. Skipped automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Lock;

use App\Enums\SeatStatusEnum;
use App\Exceptions\AuthorizationException;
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
 * Feature: cinema-booking-api, Property 19: Releasing another customer's lock is rejected with authorization error
 * Validates: Requirements 8.4
 *
 * @group cinema-booking-api
 */
class Property19ReleaseOtherLockTest extends TestCase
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
     * Property 19 (service layer): For any active lock owned by customer A, calling
     * release() with the same token but a different customer ID throws an
     * AuthorizationException (→ 403) and leaves the DB seat_status and Redis key unchanged.
     *
     * Feature: cinema-booking-api, Property 19: Releasing another customer's lock is rejected with authorization error
     * **Validates: Requirements 8.4**
     */
    public function test_releasing_another_customers_lock_throws_authorization_exception(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 500_000),
                Generators::choose(500_001, 1_000_000),
            )
            ->then(function (int $ownerSeed, int $attackerSeed) use ($lockService, $showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat             = Seat::factory()->forHall($hall)->create();
                $lockToken        = (string) Str::uuid();
                $ownerCustomer    = "owner-{$ownerSeed}";
                $attackerCustomer = "attacker-{$attackerSeed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                $payload = json_encode([
                    'customer_id' => $ownerCustomer,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', 120_000);

                // --- Act: attacker attempts to release owner's lock ---
                $exceptionThrown = false;
                try {
                    $lockService->release($lockToken, $attackerCustomer);
                } catch (AuthorizationException $e) {
                    $exceptionThrown = true;
                    $this->assertSame('authorization', $e->getCategory());
                }

                $this->assertTrue(
                    $exceptionThrown,
                    "Expected AuthorizationException when releasing another customer's lock"
                );

                // Redis key must still exist.
                $this->assertTrue(
                    (bool) Redis::exists($lockKey),
                    "Redis lock key must still exist after a wrong-owner release attempt"
                );

                // DB seat_status must remain LOCKED.
                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Locked->value,
                    $dbStatusValue,
                    "DB seat_status must remain LOCKED after wrong-owner release"
                );

                // Cleanup.
                Redis::del($lockKey);
            });
    }

    /**
     * Property 19 (HTTP layer): DELETE /api/v1/locks/{lockToken} returns HTTP 403
     * with authorization error category when the token belongs to a different customer.
     *
     * Feature: cinema-booking-api, Property 19: Releasing another customer's lock is rejected with authorization error
     * **Validates: Requirements 8.4**
     */
    public function test_release_endpoint_returns_403_for_wrong_owner(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 500_000),
                Generators::choose(500_001, 1_000_000),
            )
            ->then(function (int $ownerSeed, int $attackerSeed) use ($showtime, $hall) {
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat             = Seat::factory()->forHall($hall)->create();
                $lockToken        = (string) Str::uuid();
                $ownerCustomer    = "owner-{$ownerSeed}";
                $attackerCustomer = "attacker-{$attackerSeed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = "lock:{$showtime->id}:{$seat->id}";
                $payload = json_encode([
                    'customer_id' => $ownerCustomer,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', 120_000);

                $response = $this->withToken($attackerCustomer)
                    ->deleteJson("/api/v1/locks/{$lockToken}");

                $response->assertStatus(403);
                $this->assertSame('authorization', $response->json('error.category'));

                // DB status must remain LOCKED.
                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Locked->value,
                    $dbStatusValue,
                    "DB seat_status must remain LOCKED after wrong-owner HTTP release"
                );

                Redis::del($lockKey);
            });
    }

    /**
     * Property 19 (error envelope): The 403 response contains the full error envelope.
     *
     * Feature: cinema-booking-api, Property 19: Releasing another customer's lock is rejected with authorization error
     * **Validates: Requirements 8.4**
     */
    public function test_wrong_owner_release_returns_standard_error_envelope(): void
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

                $seat             = Seat::factory()->forHall($hall)->create();
                $lockToken        = (string) Str::uuid();
                $ownerCustomer    = "owner-{$seed}";
                $attackerCustomer = "attacker-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = "lock:{$showtime->id}:{$seat->id}";
                $payload = json_encode([
                    'customer_id' => $ownerCustomer,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', 120_000);

                $response = $this->withToken($attackerCustomer)
                    ->deleteJson("/api/v1/locks/{$lockToken}");

                $response->assertStatus(403);

                $error = $response->json('error');
                $this->assertIsArray($error);
                $this->assertArrayHasKey('code', $error);
                $this->assertArrayHasKey('category', $error);
                $this->assertArrayHasKey('message', $error);
                $this->assertArrayHasKey('details', $error);
                $this->assertSame('authorization', $error['category']);
                $this->assertNull($response->json('data'));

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
                'Real Redis required for Property 19 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
