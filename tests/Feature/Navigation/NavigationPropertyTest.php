<?php

/**
 * Tasks 6.3 & 6.4 – Property-based tests for navigation field invariants and
 * non-ISO date rejection.
 *
 * Property 9: Navigation responses satisfy field and price-range invariants
 * Feature: cinema-booking-api, Property 9: Navigation responses satisfy field and price-range invariants
 * **Validates: Requirements 4.1, 4.2, 4.3**
 *
 * Property 10: Non-ISO date inputs are rejected with an explicitly empty result set
 * Feature: cinema-booking-api, Property 10: Non-ISO date inputs are rejected with an explicitly empty result set
 * **Validates: Requirements 4.6**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Navigation;

use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Movie;
use App\Models\Seat;
use App\Models\Showtime;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 9: Navigation responses satisfy field and price-range invariants
 * Feature: cinema-booking-api, Property 10: Non-ISO date inputs are rejected with an explicitly empty result set
 * Validates: Requirements 4.1, 4.2, 4.3, 4.6
 *
 * @group cinema-booking-api
 */
class NavigationPropertyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    // ──────────────────────────────────────────────────────────────────────────
    // Property 9: Navigation responses satisfy field and price-range invariants
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 9: Navigation responses satisfy field and price-range invariants.
     *
     * For any generated cinema/hall/showtime graph:
     *   - Each returned hall has price_range.min ≤ price_range.max
     *   - Both min and max are within 0.01–999,999,999.99 NGN
     *   - Each showtime has a valid ISO 8601 start_time string
     *   - Each showtime has a ticket_price within 0.01–999,999,999.99 NGN
     *
     * Feature: cinema-booking-api, Property 9: Navigation responses satisfy field and price-range invariants
     * **Validates: Requirements 4.1, 4.2, 4.3**
     */
    public function test_navigation_responses_satisfy_field_and_price_range_invariants(): void
    {
        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of seats per hall: 1–5 (at least 1 so price_range is meaningful).
                Generators::choose(1, 5),
                // min seat price in minor units (kobo): 1–50000 (= 0.01–500.00 NGN).
                Generators::choose(1, 5000000),
                // price spread above min in minor units: 0–50000.
                Generators::choose(0, 5000000),
                // Number of showtimes: 1–3.
                Generators::choose(1, 3),
                // ticket_price in minor units: 1–99999999999 (= 0.01–999,999,999.99 NGN).
                Generators::choose(1, 99999999999),
            )
            ->then(function (
                int $seatCount,
                int $minPriceKobo,
                int $spreadKobo,
                int $showtimeCount,
                int $ticketPriceKobo,
            ) {
                // Reset state between iterations.
                Showtime::query()->delete();
                Seat::query()->delete();
                Hall::query()->delete();
                Cinema::query()->delete();
                Location::query()->delete();
                Movie::query()->delete();

                // Reset the shared Faker unique generator to prevent pool exhaustion
                // across 100 Eris iterations (LocationFactory uses unique()->randomElement
                // on a 10-city pool, which would exhaust after 10 iterations without reset).
                app(\Faker\Generator::class)->unique(true);

                $minPrice    = number_format($minPriceKobo / 100, 2, '.', '');
                $maxPrice    = number_format(($minPriceKobo + $spreadKobo) / 100, 2, '.', '');
                $ticketPrice = number_format($ticketPriceKobo / 100, 2, '.', '');

                // Create location directly with a unique name to bypass the
                // unique()->randomElement() in LocationFactory that exhausts
                // its pool across 100 Eris iterations.
                $location = Location::factory()->create(['name' => 'City-' . uniqid('', true)]);
                $cinema   = Cinema::factory()->forLocation($location)->create();
                $hall     = Hall::factory()->forCinema($cinema)->create();
                $movie    = Movie::factory()->create();

                // Create seats with prices spread from min to max.
                for ($i = 0; $i < $seatCount; $i++) {
                    $fraction = $seatCount > 1 ? $i / ($seatCount - 1) : 0;
                    $price    = number_format(
                        ($minPriceKobo + $fraction * $spreadKobo) / 100,
                        2, '.', ''
                    );
                    Seat::factory()->forHall($hall)->create([
                        'base_price'    => $price,
                        'row_letter'    => chr(ord('A') + $i),
                        'column_number' => 1,
                    ]);
                }

                // Create showtimes on a known future date.
                $showtimes = [];
                for ($s = 0; $s < $showtimeCount; $s++) {
                    $showtimes[] = Showtime::factory()->forMovie($movie)->forHall($hall)->create([
                        'start_time'   => "2099-03-{$this->twoDigit($s + 1)} 10:00:00",
                        'end_time'     => "2099-03-{$this->twoDigit($s + 1)} 12:00:00",
                        'ticket_price' => $ticketPrice,
                    ]);
                }

                // ── Invariants for halls endpoint ──────────────────────────────

                $hallsResponse = $this->getJson("/api/v1/cinemas/{$cinema->id}/halls");
                $this->assertEquals(200, $hallsResponse->getStatusCode());

                $hallsData = $hallsResponse->json('data');
                $this->assertIsArray($hallsData);
                $this->assertNotEmpty($hallsData, 'Halls array must not be empty when halls exist');

                foreach ($hallsData as $hallItem) {
                    // Must contain required fields.
                    $this->assertArrayHasKey('id', $hallItem);
                    $this->assertArrayHasKey('name', $hallItem);
                    $this->assertArrayHasKey('screen_format', $hallItem);
                    $this->assertArrayHasKey('price_range', $hallItem);

                    $priceRange = $hallItem['price_range'];
                    $this->assertArrayHasKey('min', $priceRange);
                    $this->assertArrayHasKey('max', $priceRange);

                    $min = (float) $priceRange['min'];
                    $max = (float) $priceRange['max'];

                    // Invariant: min ≤ max.
                    $this->assertLessThanOrEqual(
                        $max,
                        $min,
                        "price_range.min ({$min}) must be ≤ price_range.max ({$max})"
                    );

                    // Invariant: both within 0.01–999,999,999.99 NGN.
                    $this->assertGreaterThanOrEqual(
                        0.01,
                        $min,
                        "price_range.min must be >= 0.01 NGN, got {$min}"
                    );
                    $this->assertLessThanOrEqual(
                        999_999_999.99,
                        $min,
                        "price_range.min must be <= 999,999,999.99 NGN, got {$min}"
                    );
                    $this->assertGreaterThanOrEqual(
                        0.01,
                        $max,
                        "price_range.max must be >= 0.01 NGN, got {$max}"
                    );
                    $this->assertLessThanOrEqual(
                        999_999_999.99,
                        $max,
                        "price_range.max must be <= 999,999,999.99 NGN, got {$max}"
                    );
                }

                // ── Invariants for showtimes endpoint ─────────────────────────

                $showtimesResponse = $this->getJson(
                    "/api/v1/showtimes?movieId={$movie->id}&hallId={$hall->id}&date=2099-03-01"
                );
                $this->assertEquals(200, $showtimesResponse->getStatusCode());

                $showtimesData = $showtimesResponse->json('data');
                $this->assertIsArray($showtimesData);

                foreach ($showtimesData as $st) {
                    $this->assertArrayHasKey('showtime_id', $st);
                    $this->assertArrayHasKey('start_time', $st);
                    $this->assertArrayHasKey('ticket_price', $st);

                    // Invariant: start_time is a valid ISO 8601 date-time string.
                    $this->assertMatchesRegularExpression(
                        '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/',
                        $st['start_time'],
                        "start_time must be a valid ISO 8601 date-time string, got {$st['start_time']}"
                    );

                    // Invariant: ticket_price within 0.01–999,999,999.99 NGN.
                    $price = (float) $st['ticket_price'];
                    $this->assertGreaterThanOrEqual(
                        0.01,
                        $price,
                        "ticket_price must be >= 0.01 NGN, got {$price}"
                    );
                    $this->assertLessThanOrEqual(
                        999_999_999.99,
                        $price,
                        "ticket_price must be <= 999,999,999.99 NGN, got {$price}"
                    );
                }
            });
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Property 10: Non-ISO date inputs are rejected with an explicitly empty result set
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 10: Non-ISO date inputs are rejected with an explicitly empty result set.
     *
     * For any date value that is absent or not in ISO 8601 date format:
     *   - HTTP status is 422
     *   - Response contains a `data` key with an empty array []
     *   - Response contains error information indicating the date is invalid
     *
     * Feature: cinema-booking-api, Property 10: Non-ISO date inputs are rejected with an explicitly empty result set
     * **Validates: Requirements 4.6**
     */
    public function test_non_iso_date_inputs_are_rejected_with_explicit_empty_result_set(): void
    {
        // Fixed valid movie and hall for the query.
        $movie = Movie::factory()->create();
        $hall  = Hall::factory()->create();

        // A curated pool of definitively invalid date strings.
        $invalidDatePool = [
            '',
            'not-a-date',
            '2025/01/01',
            '01-01-2025',
            '2025-13-01',
            '2025-00-01',
            '2025-01-00',
            '2025-01-32',
            '20250101',
            '2025.01.01',
            'January 1, 2025',
            '01/01/2025',
            'yesterday',
            '2025-1-1',
            'null',
            'undefined',
            '2025-02-30',
        ];

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Pick an index into the invalid date pool.
                Generators::choose(0, count($invalidDatePool) - 1),
                // Or use a random non-date string generated from printable ASCII (length 0–20).
                Generators::choose(0, 1),
                Generators::choose(0, 20),
            )
            ->then(function (int $poolIndex, int $useRandom, int $randLen) use ($movie, $hall, $invalidDatePool) {
                if ($useRandom === 1 && $randLen > 0) {
                    // Generate a random string that is NOT a valid YYYY-MM-DD date.
                    // We use a string that contains letters or wrong separators.
                    $chars    = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_/. ';
                    $dateStr  = '';
                    for ($i = 0; $i < $randLen; $i++) {
                        $dateStr .= $chars[random_int(0, strlen($chars) - 1)];
                    }
                } else {
                    $dateStr = $invalidDatePool[$poolIndex];
                }

                $url = "/api/v1/showtimes?movieId={$movie->id}&hallId={$hall->id}&date=" . urlencode($dateStr);

                $response = $this->getJson($url);

                // Invariant 1: HTTP status must be 422.
                $this->assertEquals(
                    422,
                    $response->getStatusCode(),
                    "Expected 422 for invalid date '{$dateStr}', got {$response->getStatusCode()}"
                );

                $body = $response->json();

                // Invariant 2: `data` key must be present and be an empty array.
                $this->assertArrayHasKey(
                    'data',
                    $body,
                    "Response must contain a 'data' key even on 422 (invalid date '{$dateStr}')"
                );
                $this->assertSame(
                    [],
                    $body['data'],
                    "Response 'data' must be an empty array for invalid date '{$dateStr}'"
                );

                // Invariant 3: `error` key must be present with date-related information.
                $this->assertArrayHasKey(
                    'error',
                    $body,
                    "Response must contain an 'error' key for invalid date '{$dateStr}'"
                );
                $this->assertSame(
                    'validation',
                    $body['error']['category'],
                    "Error category must be 'validation' for invalid date '{$dateStr}'"
                );
            });
    }

    /**
     * Also test the missing-date case (no date parameter at all) as a separate
     * explicit test to ensure the null path is always covered.
     *
     * Feature: cinema-booking-api, Property 10: Non-ISO date inputs are rejected with an explicitly empty result set
     * **Validates: Requirements 4.6**
     */
    public function test_missing_date_parameter_returns_422_with_empty_data(): void
    {
        $movie = Movie::factory()->create();
        $hall  = Hall::factory()->create();

        $response = $this->getJson("/api/v1/showtimes?movieId={$movie->id}&hallId={$hall->id}");

        $this->assertEquals(422, $response->getStatusCode());

        $body = $response->json();
        $this->assertArrayHasKey('data', $body);
        $this->assertSame([], $body['data']);
        $this->assertArrayHasKey('error', $body);
        $this->assertSame('validation', $body['error']['category']);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    private function twoDigit(int $n): string
    {
        return str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }
}
