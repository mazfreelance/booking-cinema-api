<?php

/**
 * Task 8.3 – Property test: grouped catalog endpoints return a fixed category set.
 *
 * Property 1: Grouped catalog endpoints return a fixed category set
 * Feature: cinema-booking-api, Property 1: Grouped catalog endpoints return a fixed category set
 * **Validates: Requirements 1.1, 1.2, 10.1, 10.3**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature;

use App\Enums\FnbCategory;
use App\Enums\MovieCategory;
use App\Models\FnbItem;
use App\Models\Movie;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 1: Grouped catalog endpoints return a fixed category set
 * Validates: Requirements 1.1, 1.2, 10.1, 10.3
 *
 * @group cinema-booking-api
 */
class FnbCatalogPropertyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** The exact ordered labels the FNB endpoint must always return. */
    private const FNB_CATEGORY_LABELS = ['Combo', 'Food/Snacks', 'Beverages'];

    /** The exact ordered labels the movies endpoint must always return. */
    private const MOVIE_CATEGORY_LABELS = ['New Releases', 'Popular in cinemas', 'Recommended for you'];

    // ──────────────────────────────────────────────────────────────────────────
    // Property 1a – FNB: fixed category set {Combo, Food/Snacks, Beverages}
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 1a: For any catalog state, GET /fnb returns exactly the three
     * fixed FNB category labels with empty categories as empty collections.
     *
     * For any combination of item counts per category (0–10 each, 100+ cases):
     * - Response contains exactly 3 categories
     * - The labels are exactly {Combo, Food/Snacks, Beverages} in that order
     * - Each category has an 'items' key that is an array
     * - A category with 0 items is present as an empty array, not omitted
     *
     * Feature: cinema-booking-api, Property 1: Grouped catalog endpoints return a fixed category set
     * **Validates: Requirements 10.1, 10.3**
     */
    public function test_fnb_endpoint_always_returns_exactly_three_fixed_categories(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Item count per category: 0–10 each.
                Generators::choose(0, 10),
                Generators::choose(0, 10),
                Generators::choose(0, 10),
            )
            ->then(function (int $comboCount, int $foodCount, int $beverageCount) {
                // Reset catalog state between iterations.
                FnbItem::query()->delete();

                if ($comboCount > 0) {
                    FnbItem::factory()->count($comboCount)->create([
                        'category'  => FnbCategory::Combo,
                        'available' => true,
                    ]);
                }
                if ($foodCount > 0) {
                    FnbItem::factory()->count($foodCount)->create([
                        'category'  => FnbCategory::FoodSnacks,
                        'available' => true,
                    ]);
                }
                if ($beverageCount > 0) {
                    FnbItem::factory()->count($beverageCount)->create([
                        'category'  => FnbCategory::Beverages,
                        'available' => true,
                    ]);
                }

                $response = $this->getJson('/api/v1/fnb');

                $this->assertEquals(
                    200,
                    $response->getStatusCode(),
                    "Expected HTTP 200, got {$response->getStatusCode()}"
                );

                $categories = $response->json('data.categories');

                // exactly 3 categories.
                $this->assertCount(
                    3,
                    $categories,
                    'Expected exactly 3 FNB categories, got ' . count($categories)
                );

                $labels = array_column($categories, 'label');

                // exact fixed set in fixed order.
                $this->assertSame(
                    self::FNB_CATEGORY_LABELS,
                    $labels,
                    'FNB category labels do not match the required fixed set'
                );

                // each category has an 'items' array.
                foreach ($categories as $category) {
                    $this->assertArrayHasKey(
                        'items',
                        $category,
                        "Category '{$category['label']}' is missing the 'items' key"
                    );
                    $this->assertIsArray(
                        $category['items'],
                        "Category '{$category['label']}' items must be an array"
                    );
                }

                // empty categories must be present as empty arrays, not omitted.
                $categoriesByLabel = array_combine($labels, $categories);

                if ($comboCount === 0) {
                    $this->assertSame(
                        [],
                        $categoriesByLabel['Combo']['items'],
                        'Empty Combo category must be an empty array, not omitted'
                    );
                }
                if ($foodCount === 0) {
                    $this->assertSame(
                        [],
                        $categoriesByLabel['Food/Snacks']['items'],
                        'Empty Food/Snacks category must be an empty array, not omitted'
                    );
                }
                if ($beverageCount === 0) {
                    $this->assertSame(
                        [],
                        $categoriesByLabel['Beverages']['items'],
                        'Empty Beverages category must be an empty array, not omitted'
                    );
                }
            });
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Property 1b – Movies: fixed category set {New Releases, Popular in cinemas,
    //               Recommended for you}
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Property 1b: For any catalog state, GET /movies returns exactly the three
     * fixed movie category labels with empty categories as empty collections.
     *
     * For any combination of movie counts per category (0–10 each, 100+ cases):
     * - Response contains exactly 3 categories
     * - The labels are exactly {New Releases, Popular in cinemas, Recommended for you}
     * - Each category has a 'movies' key that is an array
     * - A category with 0 movies is present as an empty array, not omitted
     *
     * Feature: cinema-booking-api, Property 1: Grouped catalog endpoints return a fixed category set
     * **Validates: Requirements 1.1, 1.2**
     */
    public function test_movies_endpoint_always_returns_exactly_three_fixed_categories(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Movie count per category: 0–10 each.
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

                $this->assertEquals(
                    200,
                    $response->getStatusCode(),
                    "Expected HTTP 200, got {$response->getStatusCode()}"
                );

                $categories = $response->json('data.categories');

                // exactly 3 categories.
                $this->assertCount(
                    3,
                    $categories,
                    'Expected exactly 3 movie categories, got ' . count($categories)
                );

                $labels = array_column($categories, 'label');

                // exact fixed set in fixed order.
                $this->assertSame(
                    self::MOVIE_CATEGORY_LABELS,
                    $labels,
                    'Movie category labels do not match the required fixed set'
                );

                // each category has a 'movies' array.
                foreach ($categories as $category) {
                    $this->assertArrayHasKey(
                        'movies',
                        $category,
                        "Category '{$category['label']}' is missing the 'movies' key"
                    );
                    $this->assertIsArray(
                        $category['movies'],
                        "Category '{$category['label']}' movies must be an array"
                    );
                }

                // empty categories must be present as empty arrays, not omitted.
                $categoriesByLabel = array_combine($labels, $categories);

                if ($newCount === 0) {
                    $this->assertSame(
                        [],
                        $categoriesByLabel['New Releases']['movies'],
                        'Empty New Releases category must be an empty array, not omitted'
                    );
                }
                if ($popularCount === 0) {
                    $this->assertSame(
                        [],
                        $categoriesByLabel['Popular in cinemas']['movies'],
                        'Empty Popular in cinemas category must be an empty array, not omitted'
                    );
                }
                if ($recommendedCount === 0) {
                    $this->assertSame(
                        [],
                        $categoriesByLabel['Recommended for you']['movies'],
                        'Empty Recommended for you category must be an empty array, not omitted'
                    );
                }
            });
    }
}
