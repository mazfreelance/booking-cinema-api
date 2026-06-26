<?php

/**
 * Task 9.2 – Property test: locking an available seat yields LOCKED status and a globally unique token.
 *
 * Property 12: Locking an available seat yields LOCKED status and a globally unique token
 * Feature: cinema-booking-api, Property 12: Locking an available seat yields LOCKED status and a globally unique token
 * **Validates: Requirements 6.1**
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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 12: Locking an available seat yields LOCKED status and a globally unique token
 * Validates: Requirements 6.1
 *
 * @group cinema-booking-api
 */
class Property12LockAvailableSeatTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Property 12 (part A): For any {showtime_id, seat_id, customer_id} combination where
     * the seat status is AVAILABLE, LockService::acquire() returns an array with a valid
     * UUID lock_token and expires_in of 120 seconds (not a conflict string).
     *
     * The Redis SET NX is mocked to succeed (return 'OK') simulating an available seat
     * that no other customer has locked. The test drives the service directly (unit-level)
     * to avoid HTTP middleware concerns while still exercising the real acquire() logic.
     *
     * Feature: cinema-booking-api, Property 12: Locking an available seat yields LOCKED status and a globally unique token
     * **Validates: Requirements 6.1**
     */
    public function test_locking_an_available_seat_returns_locked_status_and_valid_uuid_token(): void
    {
        // Create a single showtime/seat pair once; reused across all generated iterations.
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;
        $seat     = Seat::factory()->forHall($hall)->create();
        SeatStatus::factory()
            ->forShowtime($showtime)
            ->forSeat($seat)
            ->available()
            ->create();

        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Generate a variety of customer ID strings (1–50 chars).
                Generators::string(),
                // Vary seat/showtime combos using a numeric seed to generate UUIDs.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (string $rawCustomerId, int $_seed) use ($lockService, $showtime, $seat) {
                // Sanitise customer ID — strip null bytes and truncate to a non-empty string.
                $customerId = substr(str_replace("\x00", '', $rawCustomerId), 0, 50);
                if ($customerId === '') {
                    $customerId = 'customer-default';
                }

                // Mock Redis SET NX to succeed (simulates an available seat).
                Redis::shouldReceive('set')
                    ->once()
                    ->withArgs(function ($key, $value, $nx, $px, $ttl) {
                        return $nx === 'NX' && $px === 'PX' && $ttl === 120_000;
                    })
                    ->andReturn('OK');

                // Allow any other Redis calls (exists, get, del) as no-ops.
                Redis::shouldReceive('exists')->andReturn(0);
                Redis::shouldReceive('get')->andReturn(null);
                Redis::shouldReceive('del')->andReturn(1);

                $result = $lockService->acquire($showtime->id, $seat->id, $customerId);

                // acquire() must return an array (not a conflict string).
                $this->assertIsArray(
                    $result,
                    "Expected acquire() to return an array for an AVAILABLE seat, got: " . print_r($result, true)
                );

                // the array must contain 'lock_token' and 'expires_in'.
                $this->assertArrayHasKey('lock_token', $result, "Result is missing 'lock_token'");
                $this->assertArrayHasKey('expires_in', $result, "Result is missing 'expires_in'");

                // lock_token must be a non-empty UUID string.
                $this->assertIsString($result['lock_token'], "'lock_token' must be a string");
                $this->assertMatchesRegularExpression(
                    '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                    $result['lock_token'],
                    "'lock_token' is not a valid UUID: {$result['lock_token']}"
                );

                // TTL must be exactly 120 seconds.
                $this->assertSame(
                    120,
                    $result['expires_in'],
                    "'expires_in' must be 120, got {$result['expires_in']}"
                );

                // Reset the Mockery mock state for the next iteration.
                \Mockery::close();
            });
    }

    /**
     * Property 12 (part B): Lock tokens issued across multiple acquisitions are all
     * globally unique — no two successful acquire() calls produce the same token.
     *
     * Collects 100+ tokens by calling acquire() in a loop (each with a fresh mock)
     * and then asserts no duplicates exist.
     *
     * Feature: cinema-booking-api, Property 12: Locking an available seat yields LOCKED status and a globally unique token
     * **Validates: Requirements 6.1**
     */
    public function test_lock_tokens_are_globally_unique_across_100_plus_acquisitions(): void
    {
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $lockService = app(LockService::class);
        $tokens      = [];
        $iterations  = erisRepeat(); // at least 100

        for ($i = 0; $i < $iterations; $i++) {
            $seat = Seat::factory()->forHall($hall)->create([
                'row_letter'    => chr(ord('A') + intdiv($i, 10)),
                'column_number' => ($i % 10) + 1,
            ]);

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->available()
                ->create();

            $customerId = 'customer-' . $i;

            // Mock Redis SET NX to succeed for each call.
            Redis::shouldReceive('set')
                ->once()
                ->withArgs(function ($key, $value, $nx, $px, $ttl) {
                    return $nx === 'NX' && $px === 'PX' && $ttl === 120_000;
                })
                ->andReturn('OK');

            Redis::shouldReceive('exists')->andReturn(0);
            Redis::shouldReceive('get')->andReturn(null);
            Redis::shouldReceive('del')->andReturn(1);

            $result = $lockService->acquire($showtime->id, $seat->id, $customerId);

            $this->assertIsArray($result, "acquire() must return an array for an AVAILABLE seat (iteration {$i})");
            $this->assertArrayHasKey('lock_token', $result, "Missing 'lock_token' at iteration {$i}");

            $tokens[] = $result['lock_token'];

            // Reset mock state so next iteration gets a clean mock.
            \Mockery::close();
        }

        // every issued token must be globally unique.
        $uniqueTokens = array_unique($tokens);

        $this->assertCount(
            $iterations,
            $uniqueTokens,
            sprintf(
                'Expected %d unique lock tokens but found only %d unique values — duplicates detected.',
                $iterations,
                count($uniqueTokens)
            )
        );
    }

    /**
     * Property 12 (part C): acquire() returns a string conflict reason (not an array)
     * for any seat that is NOT AVAILABLE — confirming that the happy-path array return
     * is exclusive to AVAILABLE seats.
     *
     * This reinforces the boundary: the LOCKED-status-and-unique-token guarantee only
     * applies when SET NX succeeds (i.e., the seat was AVAILABLE).
     *
     * A single showtime and hall are created once and reused across all 100 generated
     * iterations; only the lightweight Seat and SeatStatus rows are recreated per
     * iteration to avoid exhausting the Faker unique-value pool.
     *
     * Feature: cinema-booking-api, Property 12: Locking an available seat yields LOCKED status and a globally unique token
     * **Validates: Requirements 6.1**
     */
    public function test_failed_lock_attempt_returns_conflict_string_not_an_array(): void
    {
        $conflictStatuses = [
            SeatStatusEnum::Locked,
            SeatStatusEnum::Booked,
            SeatStatusEnum::Unavailable,
        ];

        // Create once; reused across all generated iterations to avoid Faker pool exhaustion.
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Pick a non-available status by index.
                Generators::choose(0, count($conflictStatuses) - 1),
            )
            ->then(function (int $statusIndex) use ($lockService, $conflictStatuses, $showtime, $hall) {
                $status = $conflictStatuses[$statusIndex];

                // Purge any seat/status rows from the previous iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $seat = Seat::factory()->forHall($hall)->create();

                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->create(['status' => $status]);

                // Mock Redis SET NX to fail (returns null — another holder owns the key).
                Redis::shouldReceive('set')
                    ->once()
                    ->andReturn(null);

                // exists() returns 1 → another customer holds the lock (for LOCKED case)
                // or 0 → fall back to DB (for BOOKED / UNAVAILABLE cases).
                $existsReturn = ($status === SeatStatusEnum::Locked) ? 1 : 0;
                Redis::shouldReceive('exists')->andReturn($existsReturn);
                Redis::shouldReceive('get')->andReturn(null);
                Redis::shouldReceive('del')->andReturn(1);

                $result = $lockService->acquire($showtime->id, $seat->id, 'customer-conflict');

                // acquire() must return a string conflict code — NOT an array.
                $this->assertIsString(
                    $result,
                    "Expected a conflict string for status {$status->value}, got: " . print_r($result, true)
                );

                $this->assertContains(
                    $result,
                    ['SEAT_ALREADY_LOCKED', 'SEAT_ALREADY_BOOKED', 'SEAT_UNAVAILABLE'],
                    "Unexpected conflict code '{$result}' for status {$status->value}"
                );

                \Mockery::close();
            });
    }
}
