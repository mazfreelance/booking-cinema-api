<?php

/**
 * Task 17.2 – Property test: request results are independent of the serving instance.
 *
 * Property 32: Request results are independent of the serving instance
 * Feature: cinema-booking-api, Property 32: Request results are independent of the serving instance
 * **Validates: Requirements 14.4**
 *
 * See design.md (Correctness Properties → Property 32) and requirements.md.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Property;

use App\Enums\FnbCategory;
use App\Enums\MovieCategory;
use App\Enums\SeatStatusEnum;
use App\Models\FnbItem;
use App\Models\Movie;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 32: Request results are independent of the serving instance
 * Validates: Requirements 14.4
 *
 * The API plane is stateless (Task 17.1): customer identity is resolved per
 * request from the bearer token via the `customer.context` middleware, and all
 * other context comes from path/query/body. Nothing is retained in-process
 * between requests; the only shared state is the persistent store (DB + Redis).
 *
 * Because spinning up two real PHP processes inside a unit test is impractical,
 * a "different serving instance" is emulated by forgetting all resolved
 * application-code instances (controllers, services, the context middleware)
 * from the container between the two calls, while leaving the shared persistent
 * storage (database connection + Redis) untouched. A genuinely stateless request
 * must therefore yield an equivalent result on the second, freshly-resolved call.
 *
 * @group cinema-booking-api
 */
class InstanceIndependencePropertyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /**
     * Application-code container abstracts that are re-resolved between the two
     * calls to emulate a fresh serving instance. Shared infrastructure (db,
     * redis, cache, config) is deliberately excluded — it represents the shared
     * persistent storage every instance reads from.
     *
     * @var list<string>
     */
    private const APP_CODE_ABSTRACTS = [
        \App\Http\Middleware\ResolveCustomerContext::class,
        \App\Http\Controllers\MovieController::class,
        \App\Http\Controllers\ReviewController::class,
        \App\Http\Controllers\SearchController::class,
        \App\Http\Controllers\CinemaController::class,
        \App\Http\Controllers\SeatingPlanController::class,
        \App\Http\Controllers\FnbController::class,
        \App\Http\Controllers\BookingController::class,
        \App\Http\Controllers\LockController::class,
        \App\Http\Controllers\OrderController::class,
        \App\Services\BookingService::class,
        \App\Services\LockService::class,
        \App\Services\OrderService::class,
        \App\Services\PaymentService::class,
        \App\Services\SeatSnapshotService::class,
    ];

    /** @var list<string> Movie ids seeded once, reused across iterations. */
    private array $movieIds = [];

    private string $showtimeId = '';

    /** @var list<string> Seat ids on the seeded showtime. */
    private array $seatIds = [];

    /**
     * Forget every resolved application-code instance so the next request is
     * served by a freshly-resolved controller/service graph — the in-process
     * equivalent of a different serving instance. The DB connection and Redis
     * (the shared persistent storage) are left intact.
     */
    private function emulateFreshInstance(): void
    {
        foreach (self::APP_CODE_ABSTRACTS as $abstract) {
            $this->app->forgetInstance($abstract);
        }
    }

    /**
     * Issue a single request. Identity-bearing requests carry their token in the
     * Authorization header (the only source of customer identity); everything
     * else is path/query. No persistent default headers are set, so no token
     * leaks between requests.
     *
     * @return array{status:int, body:mixed}
     */
    private function issue(string $method, string $uri, ?string $token = null): array
    {
        $headers = $token !== null ? ['Authorization' => 'Bearer ' . $token] : [];

        $response = $this->json($method, $uri, [], $headers);

        return [
            'status' => $response->getStatusCode(),
            'body'   => $response->json(),
        ];
    }

    /**
     * Seed a small, fixed, deterministic catalog once. RefreshDatabase wraps the
     * whole test method in a transaction, so this data is the shared persistent
     * store visible to every iteration and to both "instances".
     */
    private function seedFixtures(): void
    {
        $titles = ['Alpha Cinema Movie', 'Beta Cinema Movie', 'Gamma Cinema Movie'];
        $cats   = [
            MovieCategory::NewReleases,
            MovieCategory::PopularInCinemas,
            MovieCategory::RecommendedForYou,
        ];

        foreach ($titles as $i => $title) {
            $this->movieIds[] = Movie::factory()->create([
                'title'    => $title,
                'category' => $cats[$i],
            ])->id;
        }

        $showtime         = Showtime::factory()->create();
        $this->showtimeId = $showtime->id;
        $hall             = $showtime->hall;

        for ($i = 0; $i < 5; $i++) {
            $seat = Seat::factory()->forHall($hall)->create([
                'row_letter'    => 'A',
                'column_number' => $i + 1,
            ]);

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->create([
                    'status' => SeatStatusEnum::Available,
                    'price'  => 3500.00,
                ]);

            $this->seatIds[] = $seat->id;
        }

        // A handful of FNB items across categories for the /fnb catalog read.
        FnbItem::factory()->create(['category' => FnbCategory::Combo, 'available' => true]);
        FnbItem::factory()->create(['category' => FnbCategory::FoodSnacks, 'available' => true]);
        FnbItem::factory()->create(['category' => FnbCategory::Beverages, 'available' => true]);
    }

    /**
     * Build a request spec for the given request-type index. Each spec is fully
     * determined by request content (method + path/query + optional token) and
     * the shared store — never by which instance serves it.
     *
     * Read paths (catalog/identity-scoped reads) are naturally idempotent.
     * Error paths on customer-scoped routes are included to exercise
     * token-bearing requests while staying equivalent across calls,
     * because error paths perform no state mutation.
     *
     * @return array{method:string, uri:string, token:?string}
     */
    private function buildRequest(int $typeIndex, int $pick): array
    {
        $movieId  = $this->movieIds[$pick % count($this->movieIds)];
        $seatId   = $this->seatIds[$pick % count($this->seatIds)];

        return match ($typeIndex) {
            // Grouped movie catalog.
            0 => ['method' => 'GET', 'uri' => '/api/v1/movies', 'token' => null],

            // Movie detail for an existing id → 200.
            1 => ['method' => 'GET', 'uri' => "/api/v1/movies/{$movieId}", 'token' => null],

            // Movie detail for a well-formed but missing id → 404.
            2 => ['method' => 'GET', 'uri' => '/api/v1/movies/' . Str::uuid()->toString(), 'token' => null],

            // Movie detail for a malformed id → 422.
            3 => ['method' => 'GET', 'uri' => '/api/v1/movies/not-a-uuid', 'token' => null],

            // Case-insensitive substring search → deterministic ordered result set.
            4 => ['method' => 'GET', 'uri' => '/api/v1/search?type=movies&q=cinema', 'token' => null],

            // Grouped FNB catalog.
            5 => ['method' => 'GET', 'uri' => '/api/v1/fnb', 'token' => null],

            // Seating plan: durable DB status overlaid with live Redis lock state.
            6 => ['method' => 'GET', 'uri' => "/api/v1/showtimes/{$this->showtimeId}/seating-plan", 'token' => null],

            // Booking retrieval for a non-existent reference → 404.
            7 => ['method' => 'GET', 'uri' => '/api/v1/bookings/BK-DOESNOTEXIST', 'token' => null],

            // Customer-scoped route WITH a token but a malformed showtime id → 422
            // (token accepted by the context middleware, then validation fails).
            8 => [
                'method' => 'POST',
                'uri'    => '/api/v1/showtimes/not-a-uuid/seats/' . Str::uuid()->toString() . '/lock',
                'token'  => 'customer-' . ($pick % 3),
            ],

            // Customer-scoped route WITHOUT a token → 403 (missing customer context).
            default => [
                'method' => 'POST',
                'uri'    => "/api/v1/showtimes/{$this->showtimeId}/seats/{$seatId}/lock",
                'token'  => null,
            ],
        };
    }

    /**
     * Property 32: Request results are independent of the serving instance.
     *
     * For any request drawn from the supported surface, issuing the same request
     * twice — with all application-code container instances forgotten between the
     * calls to emulate a different serving instance against the same shared
     * DB + Redis — produces equivalent results: the same HTTP status and the same
     * normalized response body. No request depends on retained in-process state,
     * and there is no client-to-instance affinity.
     *
     * Feature: cinema-booking-api, Property 32: Request results are independent of the serving instance
     * **Validates: Requirements 14.4**
     */
    public function test_request_results_are_independent_of_the_serving_instance(): void
    {
        $this->seedFixtures();

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Request type: 0–9 (see buildRequest).
                Generators::choose(0, 9),
                // Which seeded entity to address (movie/seat/customer index).
                Generators::choose(0, 2),
            )
            ->then(function (int $typeIndex, int $pick): void {
                $spec = $this->buildRequest($typeIndex, $pick);

                // First call — served by "instance 1".
                $first = $this->issue($spec['method'], $spec['uri'], $spec['token']);

                // Emulate handing the next request to a different instance: drop
                // all resolved application-code state, keep the shared store.
                $this->emulateFreshInstance();

                // Second call — identical request content, served by "instance 2".
                $second = $this->issue($spec['method'], $spec['uri'], $spec['token']);

                // No request should ever fault into a server error.
                $this->assertLessThan(
                    500,
                    $first['status'],
                    "Request {$spec['method']} {$spec['uri']} produced a server error on instance 1"
                );

                // Instance independence: identical status across instances.
                $this->assertSame(
                    $first['status'],
                    $second['status'],
                    "Status differed between instances for {$spec['method']} {$spec['uri']}: "
                    . "{$first['status']} vs {$second['status']}"
                );

                // Instance independence: identical normalized body across instances.
                $this->assertEquals(
                    $first['body'],
                    $second['body'],
                    "Response body differed between instances for {$spec['method']} {$spec['uri']}"
                );
            });
    }
}
