<?php

/**
 * Task 3.4 – Property test: listed movies satisfy field invariants.
 *
 * Property 2: Listed movies satisfy field invariants
 * For any catalog state, every movie returned in any category list has:
 *   - title of 1–200 characters
 *   - a non-empty poster_ref
 *   - an identifier that is unique within the response
 *
 * Feature: cinema-booking-api, Property 2: Listed movies satisfy field invariants
 * Validates: Requirements 1.3
 */

namespace Tests\Feature;

use App\Enums\MovieCategory;
use App\Models\Movie;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 2: Listed movies satisfy field invariants
 * Validates: Requirements 1.3
 *
 * @group cinema-booking-api
 */
class MovieFieldInvariantsTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Property 2: Listed movies satisfy field invariants.
     *
     * For any catalog state (0–10 movies per category), every movie in any
     * category list must satisfy:
     *   - title of 1–200 characters
     *   - a non-empty poster_ref
     *   - an identifier that is unique within the full response
     *
     * Feature: cinema-booking-api, Property 2: Listed movies satisfy field invariants
     * **Validates: Requirements 1.3**
     */
    public function test_listed_movies_satisfy_field_invariants(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Random count of movies per category: 0–10 each.
                Generators::choose(0, 10),
                Generators::choose(0, 10),
                Generators::choose(0, 10),
            )
            ->then(function (int $newCount, int $popularCount, int $recommendedCount) {
                // Reset catalog state between iterations.
                Movie::query()->delete();

                if ($newCount > 0) {
                    Movie::factory()->count($newCount)->create([
                        'category' => MovieCategory::NewReleases,
                    ]);
                }
                if ($popularCount > 0) {
                    Movie::factory()->count($popularCount)->create([
                        'category' => MovieCategory::PopularInCinemas,
                    ]);
                }
                if ($recommendedCount > 0) {
                    Movie::factory()->count($recommendedCount)->create([
                        'category' => MovieCategory::RecommendedForYou,
                    ]);
                }

                $response = $this->getJson('/api/v1/movies');
                $this->assertEquals(200, $response->getStatusCode());

                $categories = $response->json('data.categories');
                $this->assertIsArray($categories);

                $seenIds = [];

                foreach ($categories as $category) {
                    $this->assertIsArray($category['movies']);

                    foreach ($category['movies'] as $movie) {
                        // Invariant 1: title must be 1–200 characters.
                        $this->assertIsString($movie['title']);
                        $titleLen = mb_strlen($movie['title']);
                        $this->assertGreaterThanOrEqual(
                            1,
                            $titleLen,
                            "title must be at least 1 character, got an empty string"
                        );
                        $this->assertLessThanOrEqual(
                            200,
                            $titleLen,
                            "title must be at most 200 characters, got {$titleLen}"
                        );

                        // Invariant 2: poster_ref must be non-empty.
                        $this->assertIsString($movie['poster_ref']);
                        $this->assertNotEmpty(
                            $movie['poster_ref'],
                            "poster_ref must not be empty"
                        );

                        // Invariant 3: id must be unique within the full response.
                        $this->assertNotContains(
                            $movie['id'],
                            $seenIds,
                            "movie id {$movie['id']} appears more than once in the catalog response"
                        );
                        $seenIds[] = $movie['id'];
                    }
                }
            });
    }
}
