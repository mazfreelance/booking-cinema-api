<?php

/**
 * Property 8: Search pagination caps page size and reports true total
 *
 * Feature: cinema-booking-api, Property 8: Search pagination caps page size and reports true total
 * **Validates: Requirements 3.5**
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
 * Feature: cinema-booking-api, Property 8: Search pagination caps page size and reports true total
 * Validates: Requirements 3.5
 *
 * @group cinema-booking-api
 */
class SearchPaginationCapTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** @var Cinema Shared cinema instance – created once, reused across Eris iterations. */
    private Cinema $cinema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cinema = Cinema::factory()->create();
    }

    /**
     * Property 8 – Movies: per-page count is always exactly 50 and meta.total equals the
     * true count of matching records.
     *
     * Feature: cinema-booking-api, Property 8: Search pagination caps page size and reports true total
     * **Validates: Requirements 3.5**
     */
    public function test_movie_search_caps_page_at_50_and_reports_true_total(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Total matching movies: 0–80 (sub-cap, at-cap, and over-cap cases).
                Generators::choose(0, 80),
                // Page to request.
                Generators::choose(1, 2),
            )
            ->then(function (int $matchCount, int $page) {
                Movie::query()->delete();

                $needle = 'PropEight';

                for ($i = 0; $i < $matchCount; $i++) {
                    Movie::factory()->create(['title' => "Movie {$i} {$needle}"]);
                }

                $response = $this->getJson(
                    '/api/v1/search?type=movies&q=' . urlencode($needle) . '&page=' . $page
                );

                $this->assertEquals(200, $response->getStatusCode());

                $data     = $response->json('data');
                $meta     = $response->json('meta');
                $perPage  = $meta['per_page'];
                $total    = $meta['total'];
                $lastPage = $meta['last_page'];

                // Invariant: per_page is exactly 50.
                $this->assertSame(
                    50,
                    $perPage,
                    "per_page must always be 50, got {$perPage}"
                );

                // Invariant: meta.total equals the true count of matching records.
                $this->assertSame(
                    $matchCount,
                    $total,
                    "meta.total ({$total}) must equal true match count ({$matchCount})"
                );

                // Invariant: page contains at most 50 records.
                $this->assertLessThanOrEqual(
                    50,
                    count($data),
                    "Page must contain at most 50 records, got " . count($data)
                );

                // Invariant: last_page is consistent with total and per_page.
                $expectedLastPage = max(1, (int) ceil($matchCount / 50));
                $this->assertSame(
                    $expectedLastPage,
                    $lastPage,
                    "last_page should be {$expectedLastPage}, got {$lastPage}"
                );
            });
    }

    /**
     * Property 8 – Halls: per-page count is always exactly 50 and meta.total equals the
     * true count of matching records.
     *
     * Feature: cinema-booking-api, Property 8: Search pagination caps page size and reports true total
     * **Validates: Requirements 3.5**
     */
    public function test_hall_search_caps_page_at_50_and_reports_true_total(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Total matching halls: 0–80.
                Generators::choose(0, 80),
                // Page to request.
                Generators::choose(1, 2),
            )
            ->then(function (int $matchCount, int $page) {
                // Only delete halls – reuse the shared cinema to avoid exhausting
                // the LocationFactory unique-name pool across Eris iterations.
                Hall::query()->delete();

                $needle = 'PropEightHall';

                for ($i = 0; $i < $matchCount; $i++) {
                    Hall::factory()->create([
                        'cinema_id' => $this->cinema->id,
                        'name'      => "Hall {$i} {$needle}",
                    ]);
                }

                $response = $this->getJson(
                    '/api/v1/search?type=halls&q=' . urlencode($needle) . '&page=' . $page
                );

                $this->assertEquals(200, $response->getStatusCode());

                $data     = $response->json('data');
                $meta     = $response->json('meta');
                $perPage  = $meta['per_page'];
                $total    = $meta['total'];
                $lastPage = $meta['last_page'];

                // Invariant: per_page is exactly 50.
                $this->assertSame(
                    50,
                    $perPage,
                    "per_page must always be 50, got {$perPage}"
                );

                // Invariant: meta.total equals the true count of matching records.
                $this->assertSame(
                    $matchCount,
                    $total,
                    "meta.total ({$total}) must equal true match count ({$matchCount})"
                );

                // Invariant: page contains at most 50 records.
                $this->assertLessThanOrEqual(
                    50,
                    count($data),
                    "Page must contain at most 50 records, got " . count($data)
                );

                // Invariant: last_page is consistent with total and per_page.
                $expectedLastPage = max(1, (int) ceil($matchCount / 50));
                $this->assertSame(
                    $expectedLastPage,
                    $lastPage,
                    "last_page should be {$expectedLastPage}, got {$lastPage}"
                );
            });
    }

    /**
     * Property 8 – Second page returns remaining records when total > 50.
     *
     * Feature: cinema-booking-api, Property 8: Search pagination caps page size and reports true total
     * **Validates: Requirements 3.5**
     */
    public function test_second_page_returns_remaining_records_when_total_exceeds_50(): void
    {
        $this
            ->limitTo(100)
            ->forAll(
                // Extra records above the 50-cap on page 1: 1–30.
                Generators::choose(1, 30),
            )
            ->then(function (int $extra) {
                Movie::query()->delete();

                $needle      = 'Prop8Page2';
                $totalMovies = 50 + $extra;

                for ($i = 0; $i < $totalMovies; $i++) {
                    Movie::factory()->create(['title' => "Film {$i} {$needle}"]);
                }

                // Page 1 assertions.
                $page1 = $this->getJson(
                    '/api/v1/search?type=movies&q=' . urlencode($needle) . '&page=1'
                );
                $this->assertEquals(200, $page1->getStatusCode());
                $this->assertCount(50, $page1->json('data'));
                $this->assertSame($totalMovies, $page1->json('meta.total'));

                // Page 2 assertions.
                $page2 = $this->getJson(
                    '/api/v1/search?type=movies&q=' . urlencode($needle) . '&page=2'
                );
                $this->assertEquals(200, $page2->getStatusCode());
                $this->assertCount($extra, $page2->json('data'));
                $this->assertSame($totalMovies, $page2->json('meta.total'));
                $this->assertSame(2, $page2->json('meta.current_page'));
            });
    }
}
