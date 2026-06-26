<?php

/**
 * Task 7.3 – Property test: seating plan covers every seat exactly once with valid status and price.
 *
 * Property 11: A seating plan covers every seat exactly once with valid status and price
 * Feature: cinema-booking-api, Property 11: A seating plan covers every seat exactly once with valid status and price
 * **Validates: Requirements 5.1, 5.2, 5.3**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Property;

use App\Enums\SeatStatusEnum;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 11: A seating plan covers every seat exactly once with valid status and price
 * Validates: Requirements 5.1, 5.2, 5.3
 *
 * @group cinema-booking-api
 */
class SeatingPlanPropertyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** @var list<string> */
    private const VALID_STATUSES = ['AVAILABLE', 'LOCKED', 'BOOKED', 'UNAVAILABLE'];

    /**
     * Fake the Redis facade before each test to avoid real connection attempts
     * (Redis is not required to be running in the test environment).
     * The seating-plan controller uses Redis only to overlay LOCKED status on
     * AVAILABLE seats; faking it to return 0 (key does not exist) means the
     * DB-persisted status is used as-is — which is exactly what the property
     * test needs to verify.
     */
    protected function setUp(): void
    {
        parent::setUp();
        // Prevent real Redis TCP connections during property iterations.
        Redis::shouldReceive('exists')->andReturn(0);
    }

    /**
     * Property 11: A seating plan covers every seat exactly once with valid status and price.
     *
     * For any showtime with 1–20 seats (randomised status and price):
     * - Response contains exactly as many seats as configured (no omissions)
     * - Each seat_id appears exactly once in the response (no duplicates)
     * - Each seat's status is one of {AVAILABLE, LOCKED, BOOKED, UNAVAILABLE}
     * - Each seat's price is >= 0.00 and <= 999,999.99
     * - Each seat's price is formatted to exactly 2 decimal places
     *
     * One showtime (and its hall) is created once before the Eris loop so the
     * expensive Location→Cinema→Hall→Movie→Showtime factory chain runs only once.
     * Each iteration creates and removes only the lightweight Seat and SeatStatus
     * rows, keeping the per-iteration cost minimal.
     *
     * Feature: cinema-booking-api, Property 11: A seating plan covers every seat exactly once with valid status and price
     * **Validates: Requirements 5.1, 5.2, 5.3**
     */
    public function test_seating_plan_covers_every_seat_exactly_once_with_valid_status_and_price(): void
    {
        // Create once; reused across all 100 generated iterations.
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $allStatuses = [
            SeatStatusEnum::Available,
            SeatStatusEnum::Locked,
            SeatStatusEnum::Booked,
            SeatStatusEnum::Unavailable,
        ];

        $this
            ->limitTo(100)
            ->forAll(
                // Number of seats: 1–20.
                Generators::choose(1, 20),
                // Price in minor units (0 – 99,999,999 kobo → 0.00 – 999,999.99 NGN).
                Generators::choose(0, 99999999),
                // Status index: picks one of the four valid statuses.
                Generators::choose(0, 3),
            )
            ->then(function (int $seatCount, int $priceMinorUnits, int $statusIndex) use ($showtime, $hall, $allStatuses) {
                // Purge seats and statuses from any previous iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                // Map minor units to a 2-decimal NGN price within the valid range.
                $price = min(round($priceMinorUnits / 100, 2), 999_999.99);

                $seededSeatIds = [];

                for ($i = 0; $i < $seatCount; $i++) {
                    $rowLetter    = chr(ord('A') + intdiv($i, 10)); // A–B for up to 20 seats
                    $columnNumber = ($i % 10) + 1;                   // 1–10

                    $seat = Seat::factory()->forHall($hall)->create([
                        'row_letter'    => $rowLetter,
                        'column_number' => $columnNumber,
                    ]);

                    SeatStatus::factory()
                        ->forShowtime($showtime)
                        ->forSeat($seat)
                        ->create([
                            'status' => $allStatuses[$statusIndex],
                            'price'  => $price,
                        ]);

                    $seededSeatIds[] = $seat->id;
                }

                $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan");

                $this->assertEquals(
                    200,
                    $response->getStatusCode(),
                    "Expected HTTP 200, got {$response->getStatusCode()}"
                );

                $data = $response->json('data');

                // no omissions: response seat count equals configured seat count.
                $this->assertCount(
                    $seatCount,
                    $data,
                    "Expected {$seatCount} seat(s) in the response, got " . count($data)
                );

                $responseSeatIds = array_column($data, 'seat_id');

                // no duplicates: unique IDs must equal total count.
                $this->assertCount(
                    $seatCount,
                    array_unique($responseSeatIds),
                    'Duplicate seat_id(s) found in the seating plan response'
                );

                // no omissions: every seeded seat_id must be present.
                foreach ($seededSeatIds as $seededId) {
                    $this->assertContains(
                        $seededId,
                        $responseSeatIds,
                        "Seeded seat {$seededId} is missing from the seating plan response"
                    );
                }

                foreach ($data as $seat) {
                    // status is exactly one of {AVAILABLE, LOCKED, BOOKED, UNAVAILABLE}.
                    $this->assertContains(
                        $seat['status'],
                        self::VALID_STATUSES,
                        "seat_id {$seat['seat_id']} has invalid status '{$seat['status']}'"
                    );

                    // price is serialised as a string.
                    $this->assertIsString(
                        $seat['price'],
                        "seat_id {$seat['seat_id']} price must be a string"
                    );

                    $floatPrice = (float) $seat['price'];

                    // price >= 0.00.
                    $this->assertGreaterThanOrEqual(
                        0.0,
                        $floatPrice,
                        "seat_id {$seat['seat_id']} price must be >= 0.00, got {$seat['price']}"
                    );

                    // price <= 999,999.99.
                    $this->assertLessThanOrEqual(
                        999_999.99,
                        $floatPrice,
                        "seat_id {$seat['seat_id']} price must be <= 999999.99, got {$seat['price']}"
                    );

                    // exactly 2 decimal places.
                    $this->assertMatchesRegularExpression(
                        '/^\d+\.\d{2}$/',
                        $seat['price'],
                        "seat_id {$seat['seat_id']} price '{$seat['price']}' is not formatted to 2 decimal places"
                    );
                }
            });
    }

    /**
     * Property 11 (mixed statuses): seating plan with all four statuses present at once.
     *
     * For any showtime whose seats cover all four valid statuses:
     * - Seat count equals configured count
     * - No duplicate seat_ids
     * - Every returned status is in {AVAILABLE, LOCKED, BOOKED, UNAVAILABLE}
     * - Every returned price passes the format and range invariants
     *
     * Feature: cinema-booking-api, Property 11: A seating plan covers every seat exactly once with valid status and price
     * **Validates: Requirements 5.1, 5.2, 5.3**
     */
    public function test_seating_plan_with_mixed_statuses_satisfies_all_invariants(): void
    {
        // Create once; reused across all 100 generated iterations.
        $showtime = Showtime::factory()->create();
        $hall     = $showtime->hall;

        $allStatuses = [
            SeatStatusEnum::Available,
            SeatStatusEnum::Locked,
            SeatStatusEnum::Booked,
            SeatStatusEnum::Unavailable,
        ];

        $this
            ->limitTo(100)
            ->forAll(
                // Seats per status: 1–5 each → 4–20 total.
                Generators::choose(1, 5),
                // Price in minor units (0 – 99,999,999 kobo → 0.00 – 999,999.99 NGN).
                Generators::choose(0, 99999999),
            )
            ->then(function (int $seatsPerStatus, int $priceMinorUnits) use ($showtime, $hall, $allStatuses) {
                // Purge seats and statuses from any previous iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $price = min(round($priceMinorUnits / 100, 2), 999_999.99);

                $seededSeatIds = [];
                $seatIndex     = 0;

                foreach ($allStatuses as $status) {
                    for ($j = 0; $j < $seatsPerStatus; $j++) {
                        $rowLetter    = chr(ord('A') + intdiv($seatIndex, 10));
                        $columnNumber = ($seatIndex % 10) + 1;

                        $seat = Seat::factory()->forHall($hall)->create([
                            'row_letter'    => $rowLetter,
                            'column_number' => $columnNumber,
                        ]);

                        SeatStatus::factory()
                            ->forShowtime($showtime)
                            ->forSeat($seat)
                            ->create([
                                'status' => $status,
                                'price'  => $price,
                            ]);

                        $seededSeatIds[] = $seat->id;
                        $seatIndex++;
                    }
                }

                $totalSeats = count($seededSeatIds);

                $response = $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan");

                $this->assertEquals(
                    200,
                    $response->getStatusCode(),
                    "Expected HTTP 200, got {$response->getStatusCode()}"
                );

                $data = $response->json('data');

                // no omissions.
                $this->assertCount(
                    $totalSeats,
                    $data,
                    "Expected {$totalSeats} seat(s), got " . count($data)
                );

                $responseSeatIds = array_column($data, 'seat_id');

                // no duplicates.
                $this->assertCount(
                    $totalSeats,
                    array_unique($responseSeatIds),
                    'Duplicate seat_id(s) found in mixed-status seating plan'
                );

                // every seeded seat is present.
                foreach ($seededSeatIds as $seededId) {
                    $this->assertContains(
                        $seededId,
                        $responseSeatIds,
                        "Seeded seat {$seededId} is missing from the mixed-status seating plan"
                    );
                }

                foreach ($data as $seat) {
                    // valid status.
                    $this->assertContains(
                        $seat['status'],
                        self::VALID_STATUSES,
                        "Invalid status '{$seat['status']}' for seat_id {$seat['seat_id']}"
                    );

                    // price is a string.
                    $this->assertIsString($seat['price']);

                    $floatPrice = (float) $seat['price'];

                    // price range.
                    $this->assertGreaterThanOrEqual(0.0, $floatPrice);
                    $this->assertLessThanOrEqual(999_999.99, $floatPrice);

                    // 2 decimal places.
                    $this->assertMatchesRegularExpression(
                        '/^\d+\.\d{2}$/',
                        $seat['price'],
                        "Price '{$seat['price']}' is not formatted to 2 decimal places"
                    );
                }
            });
    }
}
