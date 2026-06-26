<?php

/**
 * Task 13.6 – Property test: orders including seats not locked by the requester are rejected.
 *
 * Property 25: Orders including seats not locked by the requester are rejected
 * Feature: cinema-booking-api, Property 25: Orders including seats not locked by the requester are rejected
 * **Validates: Requirements 11.7**
 *
 * For any order request containing one or more seats not currently locked by the
 * requesting customer (unlocked, or locked by a different customer), the system
 * returns a 409 conflict identifying the conflicting seats and returns no order
 * total / persists no order.
 *
 * Seat ownership is enforced by live Redis locks owned by the requesting customer
 * (OrderService::assemble -> LockService::getLockPayload). These tests therefore run
 * against a **real Redis** instance (same approach as Property 22/23) and are skipped
 * automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Exceptions\ConflictException;
use App\Models\Order;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use App\Services\OrderService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 25: Orders including seats not locked by the requester are rejected
 * Validates: Requirements 11.7
 *
 * @group cinema-booking-api
 */
class Property25UnlockedSeatRejectionTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** Per-seat ownership categories used to compose a generated scenario. */
    private const OWNED = 0;     // live lock held by the requesting customer
    private const UNLOCKED = 1;  // no lock at all
    private const OTHER = 2;     // live lock held by a different customer

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 25 (HTTP layer): POST /api/v1/orders returns HTTP 409 whenever at least one
     * requested seat is not live-locked by the requesting customer (it is either unlocked
     * or locked by a different customer). The conflict response identifies exactly the
     * not-owned seats and carries no order total / pricing, and no Order is persisted.
     *
     * Feature: cinema-booking-api, Property 25: Orders including seats not locked by the requester are rejected
     * **Validates: Requirements 11.7**
     */
    public function test_order_endpoint_rejects_seats_not_locked_by_requester(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of requested ticket seats (1–5).
                Generators::choose(1, 5),
                // Seed used to deterministically derive per-seat ownership categories.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $seed) use ($lockService, $showtime, $hall) {
                $customerId = "customer-{$seed}";

                [$seatIds, $expectedConflicts] = $this->seedScenario(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $seed,
                );

                $ordersBefore = Order::count();

                $response = $this->withToken($customerId)->postJson('/api/v1/orders', [
                    'showtime_id' => $showtime->id,
                    'seat_ids'    => $seatIds,
                ]);

                // the order is rejected with a 409 conflict.
                $response->assertStatus(409);

                // The standard conflict envelope is returned.
                $this->assertSame('conflict', $response->json('error.category'));
                $this->assertSame('CONFLICT', $response->json('error.code'));

                // The conflicting seats are identified, and they are exactly the
                // seats not owned by the requester (unlocked or owned by another).
                $conflicting = $response->json('error.details.conflicting_seats');
                $this->assertIsArray($conflicting, 'The conflict must identify the conflicting seats.');

                sort($conflicting);
                sort($expectedConflicts);
                $this->assertSame(
                    $expectedConflicts,
                    array_values($conflicting),
                    'conflicting_seats must list exactly the seats not locked by the requester.',
                );

                // No order total / pricing is returned on the conflict path.
                $this->assertNull($response->json('data'), 'A rejected order must return no data payload.');
                $this->assertNull($response->json('data.pricing.total'), 'A rejected order must return no total.');

                // No order is persisted.
                $this->assertSame($ordersBefore, Order::count(), 'A rejected order must not be persisted.');

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    /**
     * Property 25 (service layer): OrderService::assemble() throws a ConflictException whose
     * details list exactly the not-owned seats, and persists no Order, whenever at least one
     * requested seat is not live-locked by the requesting customer.
     *
     * Feature: cinema-booking-api, Property 25: Orders including seats not locked by the requester are rejected
     * **Validates: Requirements 11.7**
     */
    public function test_assemble_throws_conflict_for_seats_not_locked_by_requester(): void
    {
        $showtime     = Showtime::factory()->create();
        $hall         = $showtime->hall;
        $lockService  = app(LockService::class);
        $orderService = app(OrderService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 5),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $seed) use ($lockService, $orderService, $showtime, $hall) {
                $customerId = "customer-svc-{$seed}";

                [$seatIds, $expectedConflicts] = $this->seedScenario(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $seed,
                );

                $ordersBefore = Order::count();

                try {
                    $orderService->assemble($showtime->id, $seatIds, [], null, $customerId);
                    $this->fail('Expected a ConflictException for seats not locked by the requester.');
                } catch (ConflictException $e) {
                    $conflicting = $e->getApiDetails()['conflicting_seats'] ?? null;

                    $this->assertIsArray($conflicting, 'ConflictException must carry the conflicting seats.');

                    sort($conflicting);
                    sort($expectedConflicts);
                    $this->assertSame(
                        $expectedConflicts,
                        array_values($conflicting),
                        'conflicting_seats must list exactly the seats not locked by the requester.',
                    );
                }

                // No order is persisted on the conflict path.
                $this->assertSame($ordersBefore, Order::count(), 'A rejected order must not be persisted.');

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Build a per-iteration scenario of distinct AVAILABLE seats whose lock state is
     * derived deterministically from the seed, guaranteeing at least one seat is NOT
     * owned by the requester (unlocked, or locked by a different customer).
     *
     * @return array{0: array<int, string>, 1: array<int, string>}  [seatIds, expectedConflictingSeatIds]
     */
    private function seedScenario(
        LockService $lockService,
        Showtime $showtime,
        $hall,
        string $customerId,
        int $seatCount,
        int $seed,
    ): array {
        // Reset per-iteration state so generated cases stay independent.
        SeatStatus::where('showtime_id', $showtime->id)->delete();
        Seat::where('hall_id', $hall->id)->delete();

        // Derive a category per seat from the seed.
        $categories = [];
        for ($i = 0; $i < $seatCount; $i++) {
            $categories[] = intdiv($seed, ($i + 1) * 3 + 1) % 3; // 0,1,2
        }

        // Guarantee the property's precondition: at least one not-owned seat.
        if (! in_array(self::UNLOCKED, $categories, true) && ! in_array(self::OTHER, $categories, true)) {
            // Force the seat chosen by the seed to be a "different customer" lock.
            $categories[$seed % $seatCount] = ($seed % 2 === 0) ? self::UNLOCKED : self::OTHER;
        }

        $seatIds           = [];
        $expectedConflicts = [];

        foreach ($categories as $i => $category) {
            $seat = Seat::factory()->forHall($hall)->atPosition(
                chr(ord('A') + intdiv($i, 10)),
                ($i % 10) + 1,
            )->create();

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->available()
                ->create();

            // Always start from a clean Redis key for this seat.
            Redis::del($lockService->lockKey($showtime->id, $seat->id));

            if ($category === self::OWNED) {
                $acquired = $lockService->acquire($showtime->id, $seat->id, $customerId);
                $this->assertIsArray(
                    $acquired,
                    "Failed to acquire a live lock for seat {$seat->id}: " . print_r($acquired, true),
                );
            } elseif ($category === self::OTHER) {
                // Lock held by a different customer — not owned by the requester.
                $acquired = $lockService->acquire($showtime->id, $seat->id, "other-{$customerId}");
                $this->assertIsArray(
                    $acquired,
                    "Failed to acquire a live lock for seat {$seat->id}: " . print_r($acquired, true),
                );
                $expectedConflicts[] = $seat->id;
            } else {
                // UNLOCKED — no Redis lock at all; not owned by the requester.
                $expectedConflicts[] = $seat->id;
            }

            $seatIds[] = $seat->id;
        }

        return [$seatIds, $expectedConflicts];
    }

    /**
     * Remove the Redis lock keys created during a generated case.
     *
     * @param  array<int, string> $seatIds
     */
    private function clearLocks(LockService $lockService, string $showtimeId, array $seatIds): void
    {
        foreach ($seatIds as $seatId) {
            Redis::del($lockService->lockKey($showtimeId, $seatId));
        }
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 25 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
