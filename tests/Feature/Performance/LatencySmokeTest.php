<?php

/**
 * Task 19.1 – Cross-cutting latency smoke checks for the documented budgets.
 *
 * These are lightweight wall-clock smoke checks (example/integration tests, NOT
 * property tests). Each check seeds the minimal data required to exercise one
 * endpoint, measures the request with hrtime(true), and asserts the elapsed
 * wall-clock time is within the budget documented in the requirements:
 *
 * GET /movies ≤ 3s
 * navigation (cinemas / halls / showtimes) ≤ 3s
 * GET /showtimes/{id}/seating-plan ≤ 2s
 * POST /showtimes/{id}/seats/{id}/lock ≤ 2s
 * DELETE /locks/{lockToken} ≤ 2s
 * GET /openapi.json ≤ 2000ms
 * GET /docs ≤ 2000ms
 *
 * The lock acquire/release checks require a real Redis backplane (the atomic
 * SET NX/PX lock path), so they are skipped gracefully when Redis is
 * unavailable — mirroring the Property 13/18 and delivery-latency suites.
 *
 * @group cinema-booking-api
 */

use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Movie;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;

// ──────────────────────────────────────────────────────────────────────────────
// Documented latency budgets (seconds)
// ──────────────────────────────────────────────────────────────────────────────

const BUDGET_MOVIE_LIST_S = 3.0; //
const BUDGET_NAVIGATION_S = 3.0; //
const BUDGET_SEATING_PLAN_S = 2.0; //
const BUDGET_LOCK_ACQUIRE_S = 2.0; //
const BUDGET_LOCK_RELEASE_S = 2.0; //
const BUDGET_OPENAPI_SPEC_S = 2.0; // (2000ms)
const BUDGET_DOCS_PAGE_S = 2.0; // (2000ms)

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/**
 * Measure the wall-clock seconds taken to run the given callback using a
 * high-resolution monotonic clock.
 */
function measureSeconds(callable $fn): float
{
    $startNs = hrtime(true);
    $fn();

    return (hrtime(true) - $startNs) / 1e9;
}

/**
 * Skip a check when a real Redis backplane is not reachable.
 */
function skipUnlessRedisAvailable(): void
{
    try {
        Redis::ping();
    } catch (\Throwable $e) {
        test()->markTestSkipped(
            'Real Redis required for the lock latency smoke check but is unavailable: '.$e->getMessage(),
        );
    }
}

/**
 * Absolute path to the generated OpenAPI specification, resolved the same way
 * the GET /openapi.json route resolves it.
 */
function latencyOpenApiSpecPath(): string
{
    $docsDir  = config('l5-swagger.defaults.paths.docs');
    $jsonFile = config('l5-swagger.documentations.default.paths.docs_json', 'openapi.json');

    return rtrim((string) $docsDir, '/\\').DIRECTORY_SEPARATOR.$jsonFile;
}

/**
 * Generate the OpenAPI specification once (if missing) so the documentation
 * latency checks measure the steady-state serve path, not first-run generation.
 */
beforeEach(function () {
    if (! is_file(latencyOpenApiSpecPath())) {
        Artisan::call('l5-swagger:generate');
    }
});

// ──────────────────────────────────────────────────────────────────────────────
// movie list within 3s
// ──────────────────────────────────────────────────────────────────────────────

it('serves GET /api/v1/movies within the 3s budget', function () {
    // Seed a handful of movies across the three categories.
    Movie::factory()->newReleases()->count(3)->create();
    Movie::factory()->popularInCinemas()->count(3)->create();
    Movie::factory()->recommendedForYou()->count(3)->create();

    $elapsed = measureSeconds(function () {
        $this->getJson('/api/v1/movies')->assertStatus(200);
    });

    expect($elapsed)->toBeLessThanOrEqual(
        BUDGET_MOVIE_LIST_S,
        "GET /api/v1/movies took {$elapsed}s, exceeding the 3s budget",
    );
});

// ──────────────────────────────────────────────────────────────────────────────
// navigation within 3s
// ──────────────────────────────────────────────────────────────────────────────

it('serves the navigation endpoints within the 3s budget', function () {
    $location = Location::factory()->create();
    $cinema   = Cinema::factory()->forLocation($location)->create();
    $hall     = Hall::factory()->forCinema($cinema)->create();
    Seat::factory()->forHall($hall)->create(['base_price' => '2000.00']);

    $movie    = Movie::factory()->create();
    $showtime = Showtime::factory()->forMovie($movie)->forHall($hall)->create([
        'start_time'   => '2099-06-15 14:00:00',
        'ticket_price' => '3500.00',
    ]);

    // cinemas-by-location
    $cinemasElapsed = measureSeconds(function () use ($location) {
        $this->getJson("/api/v1/locations/{$location->id}/cinemas")->assertStatus(200);
    });
    expect($cinemasElapsed)->toBeLessThanOrEqual(
        BUDGET_NAVIGATION_S,
        "GET /locations/{id}/cinemas took {$cinemasElapsed}s, exceeding the 3s budget",
    );

    // halls-by-cinema
    $hallsElapsed = measureSeconds(function () use ($cinema) {
        $this->getJson("/api/v1/cinemas/{$cinema->id}/halls")->assertStatus(200);
    });
    expect($hallsElapsed)->toBeLessThanOrEqual(
        BUDGET_NAVIGATION_S,
        "GET /cinemas/{id}/halls took {$hallsElapsed}s, exceeding the 3s budget",
    );

    // showtimes filtered by movie/hall/date
    $showtimesElapsed = measureSeconds(function () use ($movie, $hall) {
        $this->getJson("/api/v1/showtimes?movieId={$movie->id}&hallId={$hall->id}&date=2099-06-15")
            ->assertStatus(200);
    });
    expect($showtimesElapsed)->toBeLessThanOrEqual(
        BUDGET_NAVIGATION_S,
        "GET /showtimes took {$showtimesElapsed}s, exceeding the 3s budget",
    );

    // Touch the seeded showtime so static analysis sees it as used.
    expect($showtime->id)->toBeValidUuid();
});

// ──────────────────────────────────────────────────────────────────────────────
// seating plan within 2s
// ──────────────────────────────────────────────────────────────────────────────

it('serves GET /api/v1/showtimes/{id}/seating-plan within the 2s budget', function () {
    $showtime = Showtime::factory()->create();
    $hall     = $showtime->hall;

    foreach ([['A', 1], ['A', 2], ['B', 1]] as [$row, $col]) {
        $seat = Seat::factory()->forHall($hall)->atPosition($row, $col)->create();
        SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();
    }

    $elapsed = measureSeconds(function () use ($showtime) {
        $this->getJson("/api/v1/showtimes/{$showtime->id}/seating-plan")->assertStatus(200);
    });

    expect($elapsed)->toBeLessThanOrEqual(
        BUDGET_SEATING_PLAN_S,
        "GET seating-plan took {$elapsed}s, exceeding the 2s budget",
    );
});

// ──────────────────────────────────────────────────────────────────────────────
// lock acquire within 2s (real Redis)
// ──────────────────────────────────────────────────────────────────────────────

it('acquires a seat lock within the 2s budget', function () {
    skipUnlessRedisAvailable();

    $showtime = Showtime::factory()->create();
    $seat     = Seat::factory()->forHall($showtime->hall)->create();
    SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

    $lockService = app(LockService::class);
    $lockService->deleteLock($showtime->id, $seat->id);

    $elapsed = measureSeconds(function () use ($showtime, $seat) {
        $this->withToken('customer-latency-acquire')
            ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
            ->assertStatus(201);
    });

    expect($elapsed)->toBeLessThanOrEqual(
        BUDGET_LOCK_ACQUIRE_S,
        "POST lock took {$elapsed}s, exceeding the 2s budget",
    );

    // Clean up the Redis lock state.
    $lockService->deleteLock($showtime->id, $seat->id);
});

// ──────────────────────────────────────────────────────────────────────────────
// lock release within 2s (real Redis)
// ──────────────────────────────────────────────────────────────────────────────

it('releases a seat lock within the 2s budget', function () {
    skipUnlessRedisAvailable();

    $showtime = Showtime::factory()->create();
    $seat     = Seat::factory()->forHall($showtime->hall)->create();
    SeatStatus::factory()->forShowtime($showtime)->forSeat($seat)->available()->create();

    $lockService = app(LockService::class);
    $lockService->deleteLock($showtime->id, $seat->id);

    $customerId = 'customer-latency-release';

    // Acquire a lock first to obtain a token, then measure only the release.
    $token = $this->withToken($customerId)
        ->postJson("/api/v1/showtimes/{$showtime->id}/seats/{$seat->id}/lock")
        ->assertStatus(201)
        ->json('data.lock_token');

    $elapsed = measureSeconds(function () use ($customerId, $token) {
        $this->withToken($customerId)
            ->deleteJson("/api/v1/locks/{$token}")
            ->assertStatus(200);
    });

    expect($elapsed)->toBeLessThanOrEqual(
        BUDGET_LOCK_RELEASE_S,
        "DELETE lock took {$elapsed}s, exceeding the 2s budget",
    );

    // Ensure no residual Redis lock state leaks into other checks.
    $lockService->deleteLock($showtime->id, $seat->id);
});

// ──────────────────────────────────────────────────────────────────────────────
// OpenAPI spec within 2000ms
// ──────────────────────────────────────────────────────────────────────────────

it('serves GET /openapi.json within the 2000ms budget', function () {
    $elapsed = measureSeconds(function () {
        $this->get('/openapi.json')->assertStatus(200);
    });

    expect($elapsed)->toBeLessThanOrEqual(
        BUDGET_OPENAPI_SPEC_S,
        "GET /openapi.json took {$elapsed}s, exceeding the 2000ms budget",
    );
});

// ──────────────────────────────────────────────────────────────────────────────
// docs page within 2000ms
// ──────────────────────────────────────────────────────────────────────────────

it('serves GET /docs within the 2000ms budget', function () {
    $elapsed = measureSeconds(function () {
        $this->get('/docs')->assertStatus(200);
    });

    expect($elapsed)->toBeLessThanOrEqual(
        BUDGET_DOCS_PAGE_S,
        "GET /docs took {$elapsed}s, exceeding the 2000ms budget",
    );
});
