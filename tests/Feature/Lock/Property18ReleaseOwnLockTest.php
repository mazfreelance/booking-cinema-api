<?php

/**
 * Task 10.4 – Property test: releasing one's own active lock returns the seat to AVAILABLE.
 *
 * Property 18: Releasing one's own active lock returns the seat to AVAILABLE
 * Feature: cinema-booking-api, Property 18: Releasing one's own active lock returns the seat to AVAILABLE
 * **Validates: Requirements 8.1, 8.2**
 *
 * Uses a real Redis instance (same approach as Property 13).
 * Skipped automatically when Redis is unavailable.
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
 * Feature: cinema-booking-api, Property 18: Releasing one's own active lock returns the seat to AVAILABLE
 * Validates: Requirements 8.1, 8.2
 *
 * @group cinema-booking-api
 */
class Property18ReleaseOwnLockTest extends TestCase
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
     * Property 18 (service layer): For any active lock owned by a given customer,
     * calling release() with the correct token and customer ID:
     * - Returns an array with seat_id and status = 'AVAILABLE'
     * - Sets the durable DB seat_status to AVAILABLE
     * - Removes the Redis lock key
     *
     * Feature: cinema-booking-api, Property 18: Releasing one's own active lock returns the seat to AVAILABLE
     * **Validates: Requirements 8.1, 8.2**
     */
    public function test_releasing_own_lock_returns_available_and_sets_db_status(): void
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

                $seat       = Seat::factory()->forHall($hall)->create();
                $lockToken  = (string) Str::uuid();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                // Write the lock to real Redis.
                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                $payload = json_encode([
                    'customer_id' => $customerId,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', 120_000);

                // --- Act ---
                $result = $lockService->release($lockToken, $customerId);

                // must return array with seat_id and status = AVAILABLE.
                $this->assertIsArray($result, "release() must return an array");
                $this->assertArrayHasKey('seat_id', $result, "Return must include seat_id");
                $this->assertArrayHasKey('status', $result, "Return must include status");
                $this->assertSame(
                    $seat->id,
                    $result['seat_id'],
                    "Returned seat_id must match the released seat"
                );
                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $result['status'],
                    "Returned status must be AVAILABLE"
                );

                // Redis lock key must have been deleted.
                $this->assertFalse(
                    $lockService->isLocked($showtime->id, $seat->id),
                    "Redis lock key must be removed after release"
                );

                // DB seat_status must be AVAILABLE after release.
                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB seat_status must be AVAILABLE after release, got '{$dbStatusValue}'"
                );
            });
    }

    /**
     * Property 18 (HTTP layer): DELETE /api/v1/locks/{lockToken} returns HTTP 200
     * with seat_id and status = AVAILABLE for a valid owned lock token.
     *
     * Feature: cinema-booking-api, Property 18: Releasing one's own active lock returns the seat to AVAILABLE
     * **Validates: Requirements 8.1, 8.2**
     */
    public function test_release_endpoint_returns_200_with_available_status(): void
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
                Redis::set($lockKey, $payload, 'PX', 120_000);

                $response = $this->withToken($customerId)
                    ->deleteJson("/api/v1/locks/{$lockToken}");

                $response->assertStatus(200);

                $this->assertSame(
                    $seat->id,
                    $response->json('data.seat_id'),
                    "Response must include the released seat_id"
                );
                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $response->json('data.status'),
                    "Response status must be AVAILABLE"
                );

                // DB must be AVAILABLE after the endpoint call.
                $dbStatus = SeatStatus::where('showtime_id', $showtime->id)
                    ->where('seat_id', $seat->id)
                    ->value('status');

                $dbStatusValue = $dbStatus instanceof SeatStatusEnum
                    ? $dbStatus->value
                    : (string) $dbStatus;

                $this->assertSame(
                    SeatStatusEnum::Available->value,
                    $dbStatusValue,
                    "DB seat_status must be AVAILABLE after HTTP release, got '{$dbStatusValue}'"
                );

                // Redis key must be gone.
                $this->assertFalse(
                    (bool) Redis::exists($lockKey),
                    "Redis lock key must be deleted after release"
                );
            });
    }

    /**
     * Property 18 (response shape): The release response always contains exactly
     * seat_id and status keys, with status always being 'AVAILABLE'.
     *
     * Feature: cinema-booking-api, Property 18: Releasing one's own active lock returns the seat to AVAILABLE
     * **Validates: Requirements 8.2**
     */
    public function test_release_response_always_contains_seat_id_and_available_status(): void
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

                $seat       = Seat::factory()->forHall($hall)->create();
                $lockToken  = (string) Str::uuid();
                $customerId = "customer-{$seed}";

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                $payload = json_encode([
                    'customer_id' => $customerId,
                    'lock_token'  => $lockToken,
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]);
                Redis::set($lockKey, $payload, 'PX', 120_000);

                $result = $lockService->release($lockToken, $customerId);

                $this->assertArrayHasKey('seat_id', $result);
                $this->assertArrayHasKey('status', $result);
                $this->assertSame(SeatStatusEnum::Available->value, $result['status']);
                $this->assertIsString($result['seat_id']);
                $this->assertNotEmpty($result['seat_id']);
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
                'Real Redis required for Property 18 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
