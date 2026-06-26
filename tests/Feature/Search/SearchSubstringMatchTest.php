<?php

/**
 * Property 6: Search returns exactly the case-insensitive substring matches
 *
 * Feature: cinema-booking-api, Property 6: Search returns exactly the case-insensitive substring matches
 * **Validates: Requirements 3.1, 3.2, 3.3**
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Search;

use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Movie;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 6: Search returns exactly the case-insensitive substring matches
 * Validates: Requirements 3.1, 3.2, 3.3
 *
 * @group cinema-booking-api
 */
class SearchSubstringMatchTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** @var Cinema Shared cinema instance – created once, reused across Eris iterations. */
    private Cinema $cinema;

    protected function setUp(): void
    {
        parent::setUp();
        // Create a single cinema/location so the Location unique-name pool
        // is not exhausted by repeated Eris iterations.
        $this->cinema = Cinema::factory()->create();
    }

    /**
     * Property 6 – Movies: every returned title contains the query as a case-insensitive substring,
     * and every qualifying title in the DB is included (up to the 50-record page cap).
     *
     * Feature: cinema-booking-api, Property 6: Search returns exactly the case-insensitive substring matches
     * **Validates: Requirements 3.1, 3.2, 3.3**
     */
    public function test_movie_search_returns_exactly_case_insensitive_substring_matches(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Number of movies that DO match (contain the needle).
                Generators::choose(0, 8),
                // Number of movies that do NOT match.
                Generators::choose(0, 5),
                // Case variant for the query: 0=lower, 1=upper, 2=mixed.
                Generators::choose(0, 2),
            )
            ->then(function (int $matchCount, int $noMatchCount, int $caseVariant) {
                Movie::query()->delete();

                $needle = 'xyzProp6';

                for ($i = 0; $i < $matchCount; $i++) {
                    Movie::factory()->create(['title' => "Movie {$i} {$needle} Title"]);
                }

                for ($i = 0; $i < $noMatchCount; $i++) {
                    Movie::factory()->create(['title' => "OtherMovie {$i}"]);
                }

                $q = match ($caseVariant) {
                    0 => strtolower($needle),
                    1 => strtoupper($needle),
                    default => $needle,
                };

                $response = $this->getJson('/api/v1/search?type=movies&q=' . urlencode($q));
                $this->assertEquals(200, $response->getStatusCode());

                $data  = $response->json('data');
                $total = $response->json('meta.total');

                // Invariant: reported total equals the true number of matching movies.
                $this->assertSame(
                    $matchCount,
                    $total,
                    "meta.total should equal true match count ({$matchCount}), got {$total}"
                );

                // Invariant: every returned title contains the query substring (case-insensitive).
                foreach ($data as $item) {
                    $this->assertStringContainsStringIgnoringCase(
                        $needle,
                        $item['title'],
                        "Returned title '{$item['title']}' should contain needle '{$needle}'"
                    );
                }

                // Invariant: when matchCount ≤ 50, all matches are on the first page.
                if ($matchCount <= 50) {
                    $this->assertCount(
                        $matchCount,
                        $data,
                        "All {$matchCount} matching movies should be on the first page"
                    );
                }

                // Invariant: non-matching movies are NOT included.
                $returnedTitles = array_column($data, 'title');
                for ($i = 0; $i < $noMatchCount; $i++) {
                    $this->assertNotContains(
                        "OtherMovie {$i}",
                        $returnedTitles,
                        "Non-matching movie 'OtherMovie {$i}' must not appear in results"
                    );
                }
            });
    }

    /**
     * Property 6 – Halls: every returned hall name contains the query as a case-insensitive
     * substring, and every qualifying hall in the DB is included (up to the 50-record cap).
     *
     * Feature: cinema-booking-api, Property 6: Search returns exactly the case-insensitive substring matches
     * **Validates: Requirements 3.2, 3.3**
     */
    public function test_hall_search_returns_exactly_case_insensitive_substring_matches(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Number of halls that DO match.
                Generators::choose(0, 8),
                // Number of halls that do NOT match.
                Generators::choose(0, 5),
                // Case variant for the query: 0=lower, 1=upper, 2=mixed.
                Generators::choose(0, 2),
            )
            ->then(function (int $matchCount, int $noMatchCount, int $caseVariant) {
                // Only delete halls – reuse the shared cinema to avoid exhausting
                // the LocationFactory unique-name pool across Eris iterations.
                Hall::query()->delete();

                $needle = 'ScreenProp6';

                for ($i = 0; $i < $matchCount; $i++) {
                    Hall::factory()->create([
                        'cinema_id' => $this->cinema->id,
                        'name'      => "Hall {$i} {$needle}",
                    ]);
                }

                for ($i = 0; $i < $noMatchCount; $i++) {
                    Hall::factory()->create([
                        'cinema_id' => $this->cinema->id,
                        'name'      => "OtherHall {$i}",
                    ]);
                }

                $q = match ($caseVariant) {
                    0 => strtolower($needle),
                    1 => strtoupper($needle),
                    default => $needle,
                };

                $response = $this->getJson('/api/v1/search?type=halls&q=' . urlencode($q));
                $this->assertEquals(200, $response->getStatusCode());

                $data  = $response->json('data');
                $total = $response->json('meta.total');

                // Invariant: reported total equals the true number of matching halls.
                $this->assertSame(
                    $matchCount,
                    $total,
                    "meta.total should equal true match count ({$matchCount}), got {$total}"
                );

                // Invariant: every returned hall name contains the query substring (case-insensitive).
                foreach ($data as $item) {
                    $this->assertStringContainsStringIgnoringCase(
                        $needle,
                        $item['name'],
                        "Returned hall name '{$item['name']}' should contain needle '{$needle}'"
                    );
                }

                // Invariant: when matchCount ≤ 50, all matches are on the first page.
                if ($matchCount <= 50) {
                    $this->assertCount(
                        $matchCount,
                        $data,
                        "All {$matchCount} matching halls should be on the first page"
                    );
                }

                // Invariant: non-matching halls are NOT included.
                $returnedNames = array_column($data, 'name');
                for ($i = 0; $i < $noMatchCount; $i++) {
                    $this->assertNotContains(
                        "OtherHall {$i}",
                        $returnedNames,
                        "Non-matching hall 'OtherHall {$i}' must not appear in results"
                    );
                }
            });
    }

    /**
     * Property 6 – Empty match set returns success with empty data.
     *
     * Feature: cinema-booking-api, Property 6: Search returns exactly the case-insensitive substring matches
     * **Validates: Requirements 3.3**
     */
    public function test_search_returns_empty_result_on_no_match(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Number of records in DB that do NOT match.
                Generators::choose(0, 5),
                // type: 0=movies, 1=halls
                Generators::choose(0, 1),
            )
            ->then(function (int $seedCount, int $typeIdx) {
                Movie::query()->delete();
                Hall::query()->delete();

                $type = $typeIdx === 0 ? 'movies' : 'halls';

                if ($type === 'movies') {
                    for ($i = 0; $i < $seedCount; $i++) {
                        Movie::factory()->create(['title' => "UnrelatedTitle{$i}"]);
                    }
                } else {
                    for ($i = 0; $i < $seedCount; $i++) {
                        Hall::factory()->create([
                            'cinema_id' => $this->cinema->id,
                            'name'      => "UnrelatedHall{$i}",
                        ]);
                    }
                }

                $response = $this->getJson(
                    '/api/v1/search?type=' . $type . '&q=' . urlencode('ZZZNOMATCH_UNIQUE_99')
                );

                $this->assertEquals(200, $response->getStatusCode());
                $this->assertSame([], $response->json('data'));
                $this->assertSame(0, $response->json('meta.total'));
            });
    }
}
