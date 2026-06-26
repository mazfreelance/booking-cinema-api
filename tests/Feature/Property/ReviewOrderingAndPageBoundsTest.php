<?php

/**
 * Task 4.4 – Property test: reviews are returned most-recent-first within page bounds.
 *
 * Property 5: Reviews are returned most-recent-first within page bounds
 * Feature: cinema-booking-api, Property 5: Reviews are returned most-recent-first within page bounds
 * **Validates: Requirements 2.2**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Property;

use App\Models\Movie;
use App\Models\Review;
use Carbon\Carbon;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 5: Reviews are returned most-recent-first within page bounds
 * Validates: Requirements 2.2
 *
 * @group cinema-booking-api
 */
class ReviewOrderingAndPageBoundsTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Property 5: Reviews are returned most-recent-first within page bounds.
     *
     * For any set of reviews and any requested page_size:
     *   - Reviews on the first page are ordered by created_at descending (most recent first).
     *   - Page contains at most min(requestedSize, 100) reviews.
     *   - When no page_size specified, defaults to 20.
     *
     * Feature: cinema-booking-api, Property 5: Reviews are returned most-recent-first within page bounds
     * **Validates: Requirements 2.2**
     */
    public function test_reviews_are_returned_most_recent_first_within_page_bounds(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Number of reviews to seed: 1–30.
                Generators::choose(1, 30),
                // Requested page_size: 1–150 (above 100 should be clamped to 100).
                Generators::choose(1, 150),
            )
            ->then(function (int $reviewCount, int $requestedPageSize) {
                // Reset between iterations.
                Review::query()->delete();
                Movie::query()->delete();

                $movie = Movie::factory()->create();

                // Seed reviews with distinct, explicitly set created_at timestamps.
                $baseTime = Carbon::now()->subDays($reviewCount + 1);
                for ($i = 0; $i < $reviewCount; $i++) {
                    Review::factory()->create([
                        'movie_id'   => $movie->id,
                        'created_at' => $baseTime->copy()->addMinutes($i * 5),
                    ]);
                }

                $response = $this->getJson(
                    "/api/v1/movies/{$movie->id}/reviews?page_size={$requestedPageSize}"
                );
                $this->assertEquals(200, $response->getStatusCode());

                $data     = $response->json('data');
                $reviews  = $data['reviews'];
                $perPage  = $data['pagination']['per_page'];

                // Invariant: per_page is clamped to max 100.
                $expectedPerPage = min($requestedPageSize, 100);
                $this->assertSame(
                    $expectedPerPage,
                    $perPage,
                    "per_page should be min(requestedPageSize, 100): expected {$expectedPerPage}, got {$perPage}"
                );

                // Invariant: page contains at most min(requestedSize, 100) reviews.
                $this->assertLessThanOrEqual(
                    $expectedPerPage,
                    count($reviews),
                    'page must contain at most min(requestedSize, 100) reviews'
                );

                // Invariant: reviews are ordered most-recent-first (created_at descending).
                $timestamps = array_map(
                    fn (array $r) => strtotime($r['created_at']),
                    $reviews
                );
                for ($i = 1; $i < count($timestamps); $i++) {
                    $this->assertGreaterThanOrEqual(
                        $timestamps[$i],
                        $timestamps[$i - 1],
                        sprintf(
                            'Review at index %d (%s) must not be newer than review at index %d (%s)',
                            $i,
                            $reviews[$i]['created_at'],
                            $i - 1,
                            $reviews[$i - 1]['created_at']
                        )
                    );
                }
            });
    }

    /**
     * Property 5 (default page size): When no page_size is specified, defaults to 20.
     *
     * Feature: cinema-booking-api, Property 5: Reviews are returned most-recent-first within page bounds
     * **Validates: Requirements 2.2**
     */
    public function test_default_page_size_is_20(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Seed 1–50 reviews so page_size default of 20 is exercised meaningfully.
                Generators::choose(1, 50),
            )
            ->then(function (int $reviewCount) {
                Review::query()->delete();
                Movie::query()->delete();

                $movie = Movie::factory()->create();
                Review::factory()->count($reviewCount)->create(['movie_id' => $movie->id]);

                $response = $this->getJson("/api/v1/movies/{$movie->id}/reviews");
                $this->assertEquals(200, $response->getStatusCode());

                $perPage = $response->json('data.pagination.per_page');

                // Invariant: default per_page must be 20.
                $this->assertSame(
                    20,
                    $perPage,
                    "Default per_page must be 20, got {$perPage}"
                );

                // Invariant: reviews on page are at most 20.
                $reviewsOnPage = count($response->json('data.reviews'));
                $this->assertLessThanOrEqual(
                    20,
                    $reviewsOnPage,
                    "Reviews on default page must be at most 20, got {$reviewsOnPage}"
                );
            });
    }
}
