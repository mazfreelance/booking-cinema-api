<?php

/**
 * Task 4.3 – Property test: review aggregates are consistent with the underlying reviews.
 *
 * Property 4: Review aggregates are consistent with the underlying reviews
 * Feature: cinema-booking-api, Property 4: Review aggregates are consistent with the underlying reviews
 * **Validates: Requirements 2.1, 2.3**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Property;

use App\Models\Movie;
use App\Models\Review;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 4: Review aggregates are consistent with the underlying reviews
 * Validates: Requirements 2.1, 2.3
 *
 * @group cinema-booking-api
 */
class ReviewAggregateConsistencyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Property 4: Review aggregates are consistent with the underlying reviews.
     *
     * For any set of reviews seeded for a movie:
     *   - aggregate_rating is within 0.0–5.0 rounded to 1 decimal place
     *   - total_count equals the number of reviews seeded
     *   - breakdown[1..5] counts are non-negative and sum to total_count
     *   - empty set of reviews → aggregate=0.0, count=0, all-zero breakdown
     *
     * Feature: cinema-booking-api, Property 4: Review aggregates are consistent with the underlying reviews
     * **Validates: Requirements 2.1, 2.3**
     */
    public function test_review_aggregates_are_consistent_with_underlying_reviews(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Number of reviews to seed: 0–15.
                Generators::choose(0, 15),
                // Star distribution weights for each star level 1–5.
                Generators::choose(0, 5),
                Generators::choose(0, 5),
                Generators::choose(0, 5),
                Generators::choose(0, 5),
                Generators::choose(0, 5),
            )
            ->then(function (
                int $reviewCount,
                int $w1,
                int $w2,
                int $w3,
                int $w4,
                int $w5,
            ) {
                // Reset between iterations.
                Review::query()->delete();
                Movie::query()->delete();

                $movie = Movie::factory()->create();

                $expectedBreakdown = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0];

                if ($reviewCount > 0) {
                    // Distribute reviewCount reviews across stars proportionally to weights.
                    $weights = [$w1, $w2, $w3, $w4, $w5];
                    $totalWeight = array_sum($weights);

                    if ($totalWeight === 0) {
                        // All weights are zero: assign all reviews to star 3.
                        Review::factory()->count($reviewCount)->create([
                            'movie_id' => $movie->id,
                            'stars'    => 3,
                        ]);
                        $expectedBreakdown['3'] = $reviewCount;
                    } else {
                        $remaining = $reviewCount;
                        for ($star = 1; $star <= 5; $star++) {
                            $isLast = ($star === 5);
                            $count = $isLast
                                ? $remaining
                                : (int) floor($reviewCount * $weights[$star - 1] / $totalWeight);
                            if ($count > 0) {
                                Review::factory()->count($count)->create([
                                    'movie_id' => $movie->id,
                                    'stars'    => $star,
                                ]);
                            }
                            $expectedBreakdown[(string) $star] = $count;
                            $remaining -= $count;
                        }
                    }
                }

                $response = $this->getJson("/api/v1/movies/{$movie->id}/reviews");
                $this->assertEquals(200, $response->getStatusCode());

                $data = $response->json('data');

                // Invariant: total_count equals the number of seeded reviews.
                $this->assertSame(
                    $reviewCount,
                    $data['total_count'],
                    "total_count mismatch: expected {$reviewCount}, got {$data['total_count']}"
                );

                $aggregateRating = (float) $data['aggregate_rating'];

                if ($reviewCount === 0) {
                    // Empty-review case: aggregate must be 0.0.
                    $this->assertSame(
                        0.0,
                        $aggregateRating,
                        'aggregate_rating must be 0.0 when there are no reviews'
                    );
                } else {
                    // aggregate_rating must be within 0.0–5.0 rounded to 1 decimal.
                    $this->assertGreaterThanOrEqual(
                        0.0,
                        $aggregateRating,
                        'aggregate_rating must be >= 0.0'
                    );
                    $this->assertLessThanOrEqual(
                        5.0,
                        $aggregateRating,
                        'aggregate_rating must be <= 5.0'
                    );
                    $this->assertSame(
                        round($aggregateRating, 1),
                        $aggregateRating,
                        'aggregate_rating must be rounded to 1 decimal place'
                    );
                }

                // Invariant: breakdown keys 1–5 present, non-negative, sum to total_count.
                $breakdown = $data['breakdown'];
                $breakdownSum = 0;
                for ($star = 1; $star <= 5; $star++) {
                    $key = (string) $star;
                    $this->assertArrayHasKey($key, $breakdown, "breakdown must contain key '{$key}'");
                    $this->assertGreaterThanOrEqual(
                        0,
                        $breakdown[$key],
                        "breakdown[{$key}] must be non-negative"
                    );
                    $breakdownSum += $breakdown[$key];
                }

                $this->assertSame(
                    $reviewCount,
                    $breakdownSum,
                    "breakdown counts must sum to total_count ({$reviewCount}), got {$breakdownSum}"
                );

                // Empty-review case: all breakdown values must be 0.
                if ($reviewCount === 0) {
                    for ($star = 1; $star <= 5; $star++) {
                        $this->assertSame(
                            0,
                            $breakdown[(string) $star],
                            "breakdown[{$star}] must be 0 when there are no reviews"
                        );
                    }
                }
            });
    }
}
