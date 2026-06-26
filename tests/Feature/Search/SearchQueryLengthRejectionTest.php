<?php

/**
 * Property 7: Search rejects out-of-range query lengths
 *
 * Feature: cinema-booking-api, Property 7: Search rejects out-of-range query lengths
 * **Validates: Requirements 3.4**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Search;

use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 7: Search rejects out-of-range query lengths
 * Validates: Requirements 3.4
 *
 * @group cinema-booking-api
 */
class SearchQueryLengthRejectionTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Property 7 – Empty query (length 0) is always rejected with 422.
     *
     * Feature: cinema-booking-api, Property 7: Search rejects out-of-range query lengths
     * **Validates: Requirements 3.4**
     */
    public function test_empty_query_is_rejected_with_422(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // type: 0=movies, 1=halls
                Generators::choose(0, 1),
            )
            ->then(function (int $typeIdx) {
                $type = $typeIdx === 0 ? 'movies' : 'halls';

                // Empty string query.
                $response = $this->getJson('/api/v1/search?type=' . $type . '&q=');

                $this->assertEquals(
                    422,
                    $response->getStatusCode(),
                    "Empty query must return 422"
                );

                // No data/result set in the response.
                $this->assertNull(
                    $response->json('data'),
                    "No data should be returned for an empty query"
                );

                // Error envelope must be present.
                $this->assertNotNull(
                    $response->json('error'),
                    "Error envelope must be present"
                );
                $this->assertSame(
                    'validation',
                    $response->json('error.category'),
                    "Error category must be 'validation'"
                );
            });
    }

    /**
     * Property 7 – Missing query parameter is treated as empty and rejected with 422.
     *
     * Feature: cinema-booking-api, Property 7: Search rejects out-of-range query lengths
     * **Validates: Requirements 3.4**
     */
    public function test_missing_query_is_rejected_with_422(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                Generators::choose(0, 1),
            )
            ->then(function (int $typeIdx) {
                $type = $typeIdx === 0 ? 'movies' : 'halls';

                $response = $this->getJson('/api/v1/search?type=' . $type);

                $this->assertEquals(
                    422,
                    $response->getStatusCode(),
                    "Missing query must return 422"
                );

                $this->assertNull($response->json('data'));
                $this->assertSame('validation', $response->json('error.category'));
            });
    }

    /**
     * Property 7 – Queries longer than 100 characters are always rejected with 422.
     *
     * Feature: cinema-booking-api, Property 7: Search rejects out-of-range query lengths
     * **Validates: Requirements 3.4**
     */
    public function test_query_exceeding_100_characters_is_rejected_with_422(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Extra characters beyond 100: 1–200.
                Generators::choose(1, 200),
                // type: 0=movies, 1=halls
                Generators::choose(0, 1),
            )
            ->then(function (int $extra, int $typeIdx) {
                $type = $typeIdx === 0 ? 'movies' : 'halls';

                // Build a query of exactly (100 + $extra) characters.
                $q = str_repeat('a', 100 + $extra);

                $response = $this->getJson('/api/v1/search?type=' . $type . '&q=' . urlencode($q));

                $this->assertEquals(
                    422,
                    $response->getStatusCode(),
                    "Query of length " . (100 + $extra) . " must return 422"
                );

                // No data/result set in the response.
                $this->assertNull(
                    $response->json('data'),
                    "No data should be returned for an over-length query"
                );

                // Error envelope must be present with validation category.
                $this->assertNotNull($response->json('error'));
                $this->assertSame(
                    'validation',
                    $response->json('error.category'),
                    "Error category must be 'validation'"
                );
            });
    }

    /**
     * Property 7 – Queries of exactly 100 characters are accepted (boundary check).
     *
     * Feature: cinema-booking-api, Property 7: Search rejects out-of-range query lengths
     * **Validates: Requirements 3.4**
     */
    public function test_query_of_exactly_100_characters_is_accepted(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                Generators::choose(0, 1),
            )
            ->then(function (int $typeIdx) {
                $type = $typeIdx === 0 ? 'movies' : 'halls';

                // Exactly 100 characters must be accepted.
                $q = str_repeat('z', 100);

                $response = $this->getJson('/api/v1/search?type=' . $type . '&q=' . urlencode($q));

                $this->assertEquals(
                    200,
                    $response->getStatusCode(),
                    "Query of exactly 100 characters must return 200"
                );

                $this->assertNotNull($response->json('data'));
                $this->assertNull($response->json('error'));
            });
    }
}
