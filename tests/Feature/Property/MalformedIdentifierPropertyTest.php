<?php

/**
 * Task 7.4 – Property test: malformed identifiers are rejected with validation errors.
 *
 * Property 3: Malformed identifiers are rejected with validation errors
 * Feature: cinema-booking-api, Property 3: Malformed identifiers are rejected with validation errors
 * **Validates: Requirements 1.6, 2.4, 5.5**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Property;

use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 3: Malformed identifiers are rejected with validation errors
 * Validates: Requirements 1.6, 2.4, 5.5
 *
 * @group cinema-booking-api
 */
class MalformedIdentifierPropertyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * A curated pool of definitively malformed identifiers.
     * These are not valid UUIDs and should all produce a 422 response.
     *
     * NOTE: identifiers containing '/' are excluded because the router
     * interprets them as path separators (producing a 404 from a mis-matched
     * route rather than a 422 from validation). Strings that look like full
     * 36-char lowercase hex UUIDs are also excluded — they pass the UUID
     * regex check and correctly receive 404 (not found) per//.
     */
    private array $malformedIdPool = [
        // Plain text strings
        'not-a-uuid',
        'abc123',
        'hello',
        'movie',
        'showtime',
        // Numbers as strings
        '12345',
        '0',
        '99999',
        // Special characters (no slash — would split the URL path)
        '!@#$%',
        'uuid!',
        '@@@',
        // Partial UUIDs (missing segments)
        '550e8400-e29b-41d4-a716',
        '550e8400',
        '550e8400-e29b',
        // UUID with wrong character set (x is not a hex digit)
        'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx',
        // UUID-like but wrong segment lengths (too short / too long in last segment)
        '550e8400-e29b-41d4-a716-44665544000',
        '550e8400-e29b-41d4-a716-4466554400000',
        '550e840-e29b-41d4-a716-446655440000',
        // Hyphen only / all hyphens
        '----',
        '-',
        // Whitespace-only
        ' ',
        '   ',
    ];

    // ──────────────────────────────────────────────────────────────────────────
    // movie detail endpoint rejects malformed movieId with 422
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 3: For any malformed movie identifier, GET /movies/{id}
     * returns HTTP 422 with a validation error envelope and no data field.
     *
     * Feature: cinema-booking-api, Property 3: Malformed identifiers are rejected with validation errors
     * **Validates: Requirements 1.6**
     */
    public function test_movie_detail_rejects_malformed_id_with_422(): void
    {
        $pool = $this->malformedIdPool;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Pick a curated malformed identifier by index.
                Generators::choose(0, count($pool) - 1),
                // Also generate random alphanumeric strings that are not valid UUIDs.
                Generators::choose(1, 50),
            )
            ->then(function (int $poolIndex, int $randLen) use ($pool) {
                // Either pick from the pool or build a short random non-UUID string.
                $chars    = 'abcdefghijklmnopqrstuvwxyz0123456789_';
                $randomId = '';
                for ($i = 0; $i < $randLen; $i++) {
                    $randomId .= $chars[random_int(0, strlen($chars) - 1)];
                }

                $ids = [$pool[$poolIndex], $randomId];

                foreach ($ids as $malformedId) {
                    $encoded  = rawurlencode($malformedId);
                    $response = $this->getJson("/api/v1/movies/{$encoded}");

                    // Invariant 1: HTTP status must be 422 (not 200, 404, or 500).
                    $this->assertEquals(
                        422,
                        $response->getStatusCode(),
                        "Expected 422 for malformed movie ID '{$malformedId}', got {$response->getStatusCode()}"
                    );

                    $body = $response->json();

                    // Invariant 2: error envelope is present with category=validation.
                    $this->assertArrayHasKey(
                        'error',
                        $body,
                        "Response must contain an 'error' key for malformed movie ID '{$malformedId}'"
                    );
                    $this->assertSame(
                        'validation',
                        $body['error']['category'],
                        "error.category must be 'validation' for malformed movie ID '{$malformedId}'"
                    );
                    $this->assertSame(
                        'VALIDATION_ERROR',
                        $body['error']['code'],
                        "error.code must be 'VALIDATION_ERROR' for malformed movie ID '{$malformedId}'"
                    );

                    // Invariant 3: no data field returned.
                    $this->assertNull(
                        $body['data'] ?? null,
                        "Response must not contain a 'data' field for malformed movie ID '{$malformedId}'"
                    );
                }
            });
    }

    // ──────────────────────────────────────────────────────────────────────────
    // reviews endpoint rejects malformed movieId with 422
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 3: For any malformed movie identifier, GET /movies/{id}/reviews
     * returns HTTP 422 with a validation error envelope and no review data.
     *
     * Feature: cinema-booking-api, Property 3: Malformed identifiers are rejected with validation errors
     * **Validates: Requirements 2.4**
     */
    public function test_reviews_endpoint_rejects_malformed_movie_id_with_422(): void
    {
        $pool = $this->malformedIdPool;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(0, count($pool) - 1),
                Generators::choose(1, 50),
            )
            ->then(function (int $poolIndex, int $randLen) use ($pool) {
                $chars    = 'abcdefghijklmnopqrstuvwxyz0123456789_';
                $randomId = '';
                for ($i = 0; $i < $randLen; $i++) {
                    $randomId .= $chars[random_int(0, strlen($chars) - 1)];
                }

                $ids = [$pool[$poolIndex], $randomId];

                foreach ($ids as $malformedId) {
                    $encoded  = rawurlencode($malformedId);
                    $response = $this->getJson("/api/v1/movies/{$encoded}/reviews");

                    // Invariant 1: HTTP status must be 422.
                    $this->assertEquals(
                        422,
                        $response->getStatusCode(),
                        "Expected 422 for malformed movie ID '{$malformedId}' on reviews endpoint, got {$response->getStatusCode()}"
                    );

                    $body = $response->json();

                    // Invariant 2: error envelope with category=validation.
                    $this->assertArrayHasKey(
                        'error',
                        $body,
                        "Response must contain an 'error' key for malformed movie ID '{$malformedId}' on reviews"
                    );
                    $this->assertSame(
                        'validation',
                        $body['error']['category'],
                        "error.category must be 'validation' for malformed movie ID '{$malformedId}' on reviews"
                    );
                    $this->assertSame(
                        'VALIDATION_ERROR',
                        $body['error']['code'],
                        "error.code must be 'VALIDATION_ERROR' for malformed movie ID '{$malformedId}' on reviews"
                    );

                    // Invariant 3: no review data returned.
                    $this->assertNull(
                        $body['data'] ?? null,
                        "Response must not return review data for malformed movie ID '{$malformedId}'"
                    );
                }
            });
    }

    // ──────────────────────────────────────────────────────────────────────────
    // seating-plan endpoint rejects malformed showtimeId with 422
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 3: For any malformed showtime identifier,
     * GET /showtimes/{id}/seating-plan returns HTTP 422 with a validation
     * error envelope and no seat data.
     *
     * Feature: cinema-booking-api, Property 3: Malformed identifiers are rejected with validation errors
     * **Validates: Requirements 5.5**
     */
    public function test_seating_plan_rejects_malformed_showtime_id_with_422(): void
    {
        $pool = $this->malformedIdPool;

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(0, count($pool) - 1),
                Generators::choose(1, 50),
            )
            ->then(function (int $poolIndex, int $randLen) use ($pool) {
                $chars    = 'abcdefghijklmnopqrstuvwxyz0123456789_';
                $randomId = '';
                for ($i = 0; $i < $randLen; $i++) {
                    $randomId .= $chars[random_int(0, strlen($chars) - 1)];
                }

                $ids = [$pool[$poolIndex], $randomId];

                foreach ($ids as $malformedId) {
                    $encoded  = rawurlencode($malformedId);
                    $response = $this->getJson("/api/v1/showtimes/{$encoded}/seating-plan");

                    // Invariant 1: HTTP status must be 422.
                    $this->assertEquals(
                        422,
                        $response->getStatusCode(),
                        "Expected 422 for malformed showtime ID '{$malformedId}' on seating-plan, got {$response->getStatusCode()}"
                    );

                    $body = $response->json();

                    // Invariant 2: error envelope with category=validation.
                    $this->assertArrayHasKey(
                        'error',
                        $body,
                        "Response must contain an 'error' key for malformed showtime ID '{$malformedId}'"
                    );
                    $this->assertSame(
                        'validation',
                        $body['error']['category'],
                        "error.category must be 'validation' for malformed showtime ID '{$malformedId}'"
                    );
                    $this->assertSame(
                        'VALIDATION_ERROR',
                        $body['error']['code'],
                        "error.code must be 'VALIDATION_ERROR' for malformed showtime ID '{$malformedId}'"
                    );

                    // Invariant 3: no seat data returned.
                    $this->assertNull(
                        $body['data'] ?? null,
                        "Response must not return seat data for malformed showtime ID '{$malformedId}'"
                    );
                }
            });
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Combined: all three endpoints, varied malformed input types
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 3 (combined): Using a wide variety of malformed input types —
     * plain text, numeric strings, special characters, partial UUIDs, wrong
     * UUID format, and too-long strings — all three endpoints consistently
     * return 422 with a validation error envelope and no data.
     *
     * Runs 100 generated cases across all three endpoint types simultaneously.
     *
     * Feature: cinema-booking-api, Property 3: Malformed identifiers are rejected with validation errors
     * **Validates: Requirements 1.6, 2.4, 5.5**
     */
    public function test_all_three_endpoints_reject_varied_malformed_identifiers(): void
    {
        // Extended input pool covering all required malformed input categories.
        // Excluded: strings containing '/' (path separators → route 404 not 422).
        // Excluded: full 36-char lowercase hex strings — they pass UUID regex and
        // correctly get 404 (not found) per//.
        $extendedPool = array_merge($this->malformedIdPool, [
            // Too-long strings (300 chars) — clearly not a UUID
            str_repeat('a', 300),
            str_repeat('x', 300),
            str_repeat('1', 300),
            // Numeric only (not UUID format)
            '1234567890',
            '9999999999',
            // Mixed alphanumeric non-UUID
            'abcdef1234',
            'MOVIE-12345',
            'show_time_1',
        ]);

        $endpoints = [
            'movie_detail'  => fn (string $id) => "/api/v1/movies/{$id}",
            'reviews'       => fn (string $id) => "/api/v1/movies/{$id}/reviews",
            'seating_plan'  => fn (string $id) => "/api/v1/showtimes/{$id}/seating-plan",
        ];

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Pick a malformed identifier from the extended pool.
                Generators::choose(0, count($extendedPool) - 1),
                // Pick which endpoint to test (0=movie_detail, 1=reviews, 2=seating_plan).
                Generators::choose(0, 2),
            )
            ->then(function (int $poolIndex, int $endpointIndex) use ($extendedPool, $endpoints) {
                $malformedId    = $extendedPool[$poolIndex];
                $endpointKeys   = array_keys($endpoints);
                $endpointKey    = $endpointKeys[$endpointIndex];
                $urlBuilder     = $endpoints[$endpointKey];
                $encoded        = rawurlencode($malformedId);
                $url            = $urlBuilder($encoded);

                $response = $this->getJson($url);

                // Invariant 1: status is 422 for all three endpoints.
                $this->assertEquals(
                    422,
                    $response->getStatusCode(),
                    "Endpoint '{$endpointKey}': expected 422 for malformed ID '{$malformedId}', got {$response->getStatusCode()}"
                );

                $body = $response->json();

                // Invariant 2: error envelope present with category=validation.
                $this->assertArrayHasKey(
                    'error',
                    $body,
                    "Endpoint '{$endpointKey}': response must have 'error' key for '{$malformedId}'"
                );
                $this->assertSame(
                    'validation',
                    $body['error']['category'],
                    "Endpoint '{$endpointKey}': error.category must be 'validation' for '{$malformedId}'"
                );

                // Invariant 3: no data returned for any of the three endpoints.
                $this->assertNull(
                    $body['data'] ?? null,
                    "Endpoint '{$endpointKey}': must not return data for malformed ID '{$malformedId}'"
                );
            });
    }
}
