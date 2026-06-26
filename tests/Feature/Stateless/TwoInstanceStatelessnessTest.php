<?php

/**
 * Task 17.3 – Integration test: two-instance statelessness.
 *
 * Requirement 14.4: WHERE the Booking_API runs as multiple instances, WHEN the
 * same request is processed by any instance, THE Booking_API SHALL produce
 * equivalent results regardless of which instance processes the request and
 * without requiring client-to-instance affinity.
 *
 * See requirements.md and design.md (Stateless API Design / Property 32).
 *
 * ── Approach (and why) ──────────────────────────────────────────────────────
 * This is the *integration* variant of the in-process property test in
 * Task 17.2 (Property 32). Where 17.2 emulated a fresh instance by forgetting
 * resolved container singletons, this test models TWO genuinely separate
 * application instances and proves they share one backing store with no
 * client-to-instance affinity.
 *
 * The "preferred" shape — booting two real HTTP servers via `php artisan serve`
 * on two ports — is deliberately NOT used here because the test database is
 * SQLite `:memory:` (see phpunit.xml). An in-memory SQLite database is private
 * to the PDO connection that created it, so two separate OS processes could not
 * possibly share it; that approach would force a real external MySQL plus
 * non-transactional seeding/cleanup, making the test slow and flaky. It would
 * test the database server, not the API's statelessness.
 *
 * Instead we boot TWO independent Laravel application instances *inside the test
 * process* — two distinct service containers, kernels, router/middleware graphs
 * and controller/service object graphs — each built fresh from
 * `bootstrap/app.php`. Both instances are wired to the SAME shared backing
 * store: the SAME database connection (the migrated, transaction-wrapped test
 * connection) and the SAME real Redis server (Docker, 127.0.0.1:6379). Only the
 * shared store is shared; everything that would live "in process" on a node is
 * separate per instance. This is exactly the production topology: N stateless
 * app nodes behind a load balancer over one DB + one Redis.
 *
 * We then prove statelessness by interleaving requests across the two instances
 * and asserting cross-instance state sharing that goes beyond 17.2's read
 * equivalence:
 *   - a lock acquired through instance A is observable (seating-plan LOCKED) and
 *     actionable (extend / release with A's token) through instance B;
 *   - a seat locked through instance A cannot be re-locked through instance B
 *     (single winner across instances);
 *   - a broad battery of read/error requests yields byte-for-byte equivalent
 *     responses on either instance (no affinity).
 *
 * Customer-scoped routes resolve identity solely from the Authorization bearer
 * token (Task 17.1), so the same token is honored by whichever instance serves
 * the request — the essence of "no client-to-instance affinity".
 *
 * Real Redis is required; the test is skipped when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Stateless;

use App\Enums\FnbCategory;
use App\Enums\MovieCategory;
use App\Enums\SeatStatusEnum;
use App\Models\FnbItem;
use App\Models\Movie;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TwoInstanceStatelessnessTest extends TestCase
{
    use RefreshDatabase;

    /** The test's own application — the active instance during framework teardown. */
    private Application $testApp;

    /** "Instance A" — an independent application sharing the same backing store. */
    private Application $instanceA;

    /** "Instance B" — a second independent application sharing the same backing store. */
    private Application $instanceB;

    /** The single shared database connection resolver every instance reads/writes through. */
    private ConnectionResolverInterface $sharedDb;

    /** The single shared Redis manager every instance locks through. */
    private mixed $sharedRedis;

    private string $showtimeId = '';

    /** @var list<string> Seat ids configured on the seeded showtime. */
    private array $seatIds = [];

    /** @var list<string> Movie ids seeded for the equivalence battery. */
    private array $movieIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->checkRedisAvailability();

        // The test app is the instance RefreshDatabase migrated and wrapped in a
        // transaction; its db connection + the real Redis are the shared store.
        $this->testApp     = $this->app;
        $this->sharedDb    = $this->app->make('db');
        $this->sharedRedis = $this->app->make('redis');

        $this->seedFixtures();

        // Boot two genuinely separate application instances over the shared store.
        $this->instanceA = $this->bootInstance();
        $this->instanceB = $this->bootInstance();

        // Booting the child instances hijacked the global container / facade root;
        // restore the test app as the active instance so the rest of setUp and the
        // framework's transactional teardown operate on the right application.
        $this->activate($this->testApp);
    }

    protected function tearDown(): void
    {
        // Always restore the test app before the framework rolls back the DB.
        if (isset($this->testApp)) {
            $this->activate($this->testApp);
        }

        $this->cleanupRedis();

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // cross-instance lock visibility and actionability (no affinity)
    // -------------------------------------------------------------------------

    /**
     * A lock acquired through instance A is visible (seating-plan shows LOCKED)
     * and releasable (with A's token) through instance B — both instances act on
     * the one shared store, and the lock token has no affinity to its issuer.
     *
     * **Validates: Requirements 14.4**
     */
    public function test_lock_acquired_on_instance_a_is_visible_and_releasable_on_instance_b(): void
    {
        $token  = 'customer-cross-instance';
        $seatId = $this->seatIds[0];

        // Acquire the lock through instance A.
        $acquire = $this->issueOn(
            $this->instanceA,
            'POST',
            "/api/v1/showtimes/{$this->showtimeId}/seats/{$seatId}/lock",
            $token,
        );
        $acquire->assertStatus(201);
        $lockToken = $acquire->json('data.lock_token');

        $this->assertNotEmpty($lockToken, 'Instance A did not return a lock token.');

        // Instance B must observe the seat as LOCKED — it reads A's Redis write.
        $this->assertSeatStatusOn($this->instanceB, $seatId, 'LOCKED');

        // Instance B releases the lock using the token issued by instance A. The
        // token carries the identity; no client-to-instance affinity is needed.
        $release = $this->issueOn(
            $this->instanceB,
            'DELETE',
            "/api/v1/locks/{$lockToken}",
            $token,
        );
        $release->assertStatus(200);
        $this->assertSame('AVAILABLE', $release->json('data.status'));

        // Instance A now observes the seat as AVAILABLE — it reads B's release.
        $this->assertSeatStatusOn($this->instanceA, $seatId, 'AVAILABLE');
    }

    /**
     * A seat locked through instance A cannot be locked again through instance B:
     * the atomic Redis lock is shared, so there is exactly one winner across both
     * instances (no affinity lets a second instance double-book).
     *
     * **Validates: Requirements 14.4**
     */
    public function test_seat_locked_on_instance_a_cannot_be_relocked_on_instance_b(): void
    {
        $seatId = $this->seatIds[1];

        $first = $this->issueOn(
            $this->instanceA,
            'POST',
            "/api/v1/showtimes/{$this->showtimeId}/seats/{$seatId}/lock",
            'customer-first',
        );
        $first->assertStatus(201);

        // A different customer, served by a different instance, is rejected.
        $second = $this->issueOn(
            $this->instanceB,
            'POST',
            "/api/v1/showtimes/{$this->showtimeId}/seats/{$seatId}/lock",
            'customer-second',
        );
        $second->assertStatus(409);
        $this->assertSame('SEAT_ALREADY_LOCKED', $second->json('error.code'));

        // Release through A to leave the shared store clean for assertions/teardown.
        $lockToken = $first->json('data.lock_token');
        $this->issueOn($this->instanceA, 'DELETE', "/api/v1/locks/{$lockToken}", 'customer-first')
            ->assertStatus(200);
    }

    /**
     * A lock acquired through instance A can be extended through instance B with
     * the same token, and the extension is reflected back on instance A — the
     * lock lifecycle is fully portable across instances.
     *
     * **Validates: Requirements 14.4**
     */
    public function test_lock_acquired_on_instance_a_can_be_extended_on_instance_b(): void
    {
        $token  = 'customer-extender';
        $seatId = $this->seatIds[2];

        $acquire = $this->issueOn(
            $this->instanceA,
            'POST',
            "/api/v1/showtimes/{$this->showtimeId}/seats/{$seatId}/lock",
            $token,
        );
        $acquire->assertStatus(201);
        $lockToken = $acquire->json('data.lock_token');

        // Extend through instance B using the same token.
        $extend = $this->issueOn(
            $this->instanceB,
            'POST',
            "/api/v1/locks/{$lockToken}/extend",
            $token,
        );
        $extend->assertStatus(200);
        $this->assertSame(120, $extend->json('data.expires_in'));

        // The seat is still LOCKED as seen from instance A.
        $this->assertSeatStatusOn($this->instanceA, $seatId, 'LOCKED');

        // Cleanup.
        $this->issueOn($this->instanceB, 'DELETE', "/api/v1/locks/{$lockToken}", $token)
            ->assertStatus(200);
    }

    /**
     * For a broad battery of read and error requests — including token-bearing
     * customer-scoped routes — both instances return equivalent results (same
     * HTTP status and same response body). There is no client-to-instance
     * affinity: either instance can serve any request.
     *
     * **Validates: Requirements 14.4**
     */
    public function test_requests_yield_equivalent_results_on_either_instance(): void
    {
        $movieId = $this->movieIds[0];

        $requests = [
            // Public catalog reads.
            ['GET', '/api/v1/movies', null],
            ['GET', "/api/v1/movies/{$movieId}", null],
            ['GET', '/api/v1/movies/' . Str::uuid()->toString(), null],   // 404
            ['GET', '/api/v1/movies/not-a-uuid', null],                   // 422
            ['GET', '/api/v1/search?type=movies&q=cinema', null],
            ['GET', '/api/v1/fnb', null],
            ['GET', "/api/v1/showtimes/{$this->showtimeId}/seating-plan", null],
            ['GET', '/api/v1/bookings/BK-DOES-NOT-EXIST', null],          // 404

            // Customer-scoped routes (token-bearing) on error paths — exercises
            // identity resolution while staying side-effect free.
            ['DELETE', '/api/v1/locks/' . Str::uuid()->toString(), 'customer-x'],  // 404 unknown token
            ['POST', '/api/v1/showtimes/not-a-uuid/seats/' . Str::uuid()->toString() . '/lock', 'customer-x'], // 422
            ['POST', "/api/v1/showtimes/{$this->showtimeId}/seats/{$this->seatIds[0]}/lock", null], // 403 no token
        ];

        foreach ($requests as [$method, $uri, $token]) {
            $onA = $this->issueOn($this->instanceA, $method, $uri, $token);
            $onB = $this->issueOn($this->instanceB, $method, $uri, $token);

            $this->assertLessThan(
                500,
                $onA->getStatusCode(),
                "Request {$method} {$uri} faulted on instance A (status {$onA->getStatusCode()})",
            );

            $this->assertSame(
                $onA->getStatusCode(),
                $onB->getStatusCode(),
                "Status differed across instances for {$method} {$uri}",
            );

            $this->assertEquals(
                $onA->json(),
                $onB->json(),
                "Response body differed across instances for {$method} {$uri}",
            );
        }
    }

    // -------------------------------------------------------------------------
    // Two-instance harness
    // -------------------------------------------------------------------------

    /**
     * Build a fresh, fully-bootstrapped application instance and wire it to the
     * shared backing store.
     *
     * `bootstrap/app.php` returns a brand-new {@see Application} with its own
     * container, kernel, router, middleware and service graph. After the kernel
     * bootstraps (loading config + registering/booting providers), the per-app
     * `db` and `redis` bindings are replaced with the shared instances so every
     * query and every lock operation hits the one backing store — exactly as
     * separate nodes share one DB and one Redis in production.
     */
    private function bootInstance(): Application
    {
        /** @var Application $app */
        $app = require $this->testApp->basePath('bootstrap/app.php');

        // Bootstrap the kernel so config is loaded and providers are booted; this
        // also (re)registers per-app `db`/`redis` bindings, which we then override.
        $app->make(ConsoleKernel::class)->bootstrap();

        // Point this instance at the shared backing store.
        $app->instance('db', $this->sharedDb);
        $app->instance('redis', $this->sharedRedis);

        return $app;
    }

    /**
     * Issue a single HTTP request through a specific instance.
     *
     * The chosen instance is made the active container + facade root (and the
     * Eloquent connection resolver is pointed at the shared connection) for the
     * duration of the call, then the original active instance is always restored.
     * Customer identity, when present, is supplied only via the Authorization
     * bearer token — the sole source of identity on stateless routes.
     */
    private function issueOn(Application $instance, string $method, string $uri, ?string $token): TestResponse
    {
        $previousApp = $this->app;

        $headers = $token !== null ? ['Authorization' => 'Bearer ' . $token] : [];

        try {
            $this->activate($instance);

            // MakesHttpRequests routes through $this->app, so swap it too.
            $this->app = $instance;

            return $this->json($method, $uri, [], $headers);
        } finally {
            $this->app = $previousApp;
            $this->activate($previousApp);
        }
    }

    /**
     * Make the given application the active instance: global container, facade
     * root and Eloquent connection resolver. Facades are cleared so they re-bind
     * against the activated instance rather than serving cached singletons from a
     * different one.
     */
    private function activate(Application $app): void
    {
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        // Keep Eloquent reading/writing through the one shared connection no
        // matter which instance is active.
        Model::setConnectionResolver($this->sharedDb);
    }

    /**
     * Assert the merged seating-plan status of a seat as observed through a
     * specific instance.
     */
    private function assertSeatStatusOn(Application $instance, string $seatId, string $expectedStatus): void
    {
        $response = $this->issueOn(
            $instance,
            'GET',
            "/api/v1/showtimes/{$this->showtimeId}/seating-plan",
            null,
        );
        $response->assertStatus(200);

        $seats  = collect($response->json('data'));
        $seat   = $seats->firstWhere('seat_id', $seatId);

        $this->assertNotNull($seat, "Seat {$seatId} missing from seating plan.");
        $this->assertSame(
            $expectedStatus,
            $seat['status'],
            "Seat {$seatId} status seen through the instance did not match.",
        );
    }

    // -------------------------------------------------------------------------
    // Fixtures and infrastructure
    // -------------------------------------------------------------------------

    /**
     * Seed a small, deterministic catalog into the shared (transaction-wrapped)
     * database: three movies whose titles contain "cinema" for the search probe,
     * one showtime with three AVAILABLE seats, and an FNB item per category.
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

        for ($i = 0; $i < 3; $i++) {
            $seat = Seat::factory()->forHall($hall)->atPosition('A', $i + 1)->create();

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->available()
                ->create(['price' => 3500.00]);

            $this->seatIds[] = $seat->id;
        }

        FnbItem::factory()->create(['category' => FnbCategory::Combo, 'available' => true]);
        FnbItem::factory()->create(['category' => FnbCategory::FoodSnacks, 'available' => true]);
        FnbItem::factory()->create(['category' => FnbCategory::Beverages, 'available' => true]);
    }

    /**
     * Delete any seat-lock keys created during the test so the real Redis store
     * is left clean and runs stay deterministic. (Token-index keys self-expire
     * via their TTL; seat ids are unique per test, so there is no cross-run
     * collision, but explicit cleanup keeps the store tidy.)
     */
    private function cleanupRedis(): void
    {
        if ($this->showtimeId === '') {
            return;
        }

        try {
            foreach ($this->seatIds as $seatId) {
                Redis::del("lock:{$this->showtimeId}:{$seatId}");
            }
            Redis::zrem('cinema:lock-expiry-index', ...array_map(
                fn (string $seatId): string => "{$this->showtimeId}:{$seatId}",
                $this->seatIds,
            ));
        } catch (\Throwable) {
            // Best-effort cleanup; never fail a test on teardown hygiene.
        }
    }

    /**
     * Skip the whole class when the real Redis server is unreachable: the
     * shared-store premise (and the lock lifecycle) requires a live Redis.
     */
    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for two-instance statelessness but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
