<?php

/**
 * Task 14.3 – Property test: payment requires every seat lock to be valid.
 *
 * Property 26: Payment requires every seat lock to be valid
 * Feature: cinema-booking-api, Property 26: Payment requires every seat lock to be valid
 * **Validates: Requirements 12.4**
 *
 * For any payment on an order where at least one seat's lock has expired / is no
 * longer held by the customer, the payment is rejected with a 409 conflict, no
 * charge is recorded (no Payment row), and the order status is unchanged
 * (remains PENDING).
 *
 * Lock validity is enforced by PaymentService against live Redis locks owned by
 * the requesting customer (PaymentService::process -> LockService::getLockPayload).
 * These tests therefore run against a **real Redis** instance (same approach as
 * Property 22/23/25) and are skipped automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\ConflictException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 26: Payment requires every seat lock to be valid
 * Validates: Requirements 12.4
 *
 * @group cinema-booking-api
 */
class Property26PaymentRequiresValidLocksTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** Per-seat lock fate used to compose a generated scenario. */
    private const KEEP = 0;    // lock remains live and owned by the customer
    private const EXPIRE = 1;  // lock is deleted before payment (expired / lost)

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 26 (HTTP layer): POST /api/v1/orders/{orderId}/payment returns HTTP 409
     * whenever at least one ticket seat's lock has expired (been deleted) since the order
     * was assembled. The conflict envelope identifies exactly the expired seats, no Payment
     * row is recorded, and the order remains PENDING.
     *
     * Feature: cinema-booking-api, Property 26: Payment requires every seat lock to be valid
     * **Validates: Requirements 12.4**
     */
    public function test_payment_endpoint_rejects_when_a_seat_lock_has_expired(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of ticket seats on the order (1–5).
                Generators::choose(1, 5),
                // Seed used to deterministically derive which seats expire.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $seed) use ($lockService, $showtime, $hall) {
                $customerId = "customer-{$seed}";

                [$order, $seatIds, $expiredSeats] = $this->seedPendingOrderThenExpire(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $seed,
                );

                $paymentsBefore = Payment::where('order_id', $order->id)->count();

                $response = $this->withToken($customerId)
                    ->postJson("/api/v1/orders/{$order->id}/payment", [
                        'method' => 'debit_card',
                    ]);

                // payment is rejected with a 409 conflict.
                $response->assertStatus(409);

                // The standard conflict envelope is returned.
                $this->assertSame('conflict', $response->json('error.category'));
                $this->assertSame('CONFLICT', $response->json('error.code'));

                // The expired seats are identified, and they are exactly the seats
                // whose locks were deleted before payment.
                $expired = $response->json('error.details.expired_seats');
                $this->assertIsArray($expired, 'The conflict must identify the expired seats.');

                sort($expired);
                sort($expiredSeats);
                $this->assertSame(
                    $expiredSeats,
                    array_values($expired),
                    'expired_seats must list exactly the seats whose locks have expired.',
                );

                // No charge is recorded.
                $this->assertSame(
                    $paymentsBefore,
                    Payment::where('order_id', $order->id)->count(),
                    'A rejected payment must record no Payment row.',
                );

                // The order status is unchanged (still PENDING).
                $this->assertSame(
                    OrderStatus::Pending,
                    $order->fresh()->status,
                    'A rejected payment must leave the order status unchanged (PENDING).',
                );

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    /**
     * Property 26 (service layer): PaymentService::process() throws a ConflictException whose
     * details list exactly the expired seats, records no Payment row, and leaves the order
     * PENDING, whenever at least one ticket seat's lock has expired since assembly.
     *
     * Feature: cinema-booking-api, Property 26: Payment requires every seat lock to be valid
     * **Validates: Requirements 12.4**
     */
    public function test_process_throws_conflict_when_a_seat_lock_has_expired(): void
    {
        $showtime       = Showtime::factory()->create();
        $hall           = $showtime->hall;
        $lockService    = app(LockService::class);
        $paymentService = app(PaymentService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 5),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $seed) use ($lockService, $paymentService, $showtime, $hall) {
                $customerId = "customer-svc-{$seed}";

                [$order, $seatIds, $expiredSeats] = $this->seedPendingOrderThenExpire(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $seed,
                );

                $paymentsBefore = Payment::where('order_id', $order->id)->count();

                try {
                    $paymentService->process($order->id, PaymentMethod::DebitCard->value, $customerId);
                    $this->fail('Expected a ConflictException when a seat lock has expired.');
                } catch (ConflictException $e) {
                    $expired = $e->getApiDetails()['expired_seats'] ?? null;

                    $this->assertIsArray($expired, 'ConflictException must carry the expired seats.');

                    sort($expired);
                    sort($expiredSeats);
                    $this->assertSame(
                        $expiredSeats,
                        array_values($expired),
                        'expired_seats must list exactly the seats whose locks have expired.',
                    );
                }

                // No charge is recorded and the order is unchanged.
                $this->assertSame(
                    $paymentsBefore,
                    Payment::where('order_id', $order->id)->count(),
                    'A rejected payment must record no Payment row.',
                );
                $this->assertSame(
                    OrderStatus::Pending,
                    $order->fresh()->status,
                    'A rejected payment must leave the order status unchanged (PENDING).',
                );

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Assemble a PENDING order whose seats are all live-locked by the customer, then
     * expire (delete) the locks of a seed-derived, non-empty subset of those seats.
     *
     * @return array{0: Order, 1: array<int, string>, 2: array<int, string>}
     *               [order, seatIds, expiredSeatIds]
     */
    private function seedPendingOrderThenExpire(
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

        $seatIds = [];

        for ($i = 0; $i < $seatCount; $i++) {
            $seat = Seat::factory()->forHall($hall)->atPosition(
                chr(ord('A') + intdiv($i, 10)),
                ($i % 10) + 1,
            )->create();

            SeatStatus::factory()
                ->forShowtime($showtime)
                ->forSeat($seat)
                ->available()
                ->create(['price' => '3500.00']);

            // Every seat starts live-locked by the requesting customer so the
            // order can be assembled (ownership gate passes).
            Redis::del($lockService->lockKey($showtime->id, $seat->id));
            $acquired = $lockService->acquire($showtime->id, $seat->id, $customerId);
            $this->assertIsArray(
                $acquired,
                "Failed to acquire a live lock for seat {$seat->id}: " . print_r($acquired, true),
            );

            $seatIds[] = $seat->id;
        }

        // Assemble the PENDING order across all locked seats.
        $orderService = app(OrderService::class);
        $summary      = $orderService->assemble($showtime->id, $seatIds, [], null, $customerId);
        $order        = Order::findOrFail($summary['order_id']);

        $this->assertSame(
            OrderStatus::Pending,
            $order->status,
            'The assembled order must start in the PENDING state.',
        );

        // Decide which seats expire; guarantee the property's precondition that
        // at least one seat's lock has expired.
        $expiredSeats = [];
        foreach ($seatIds as $i => $seatId) {
            $fate = intdiv($seed, ($i + 1) * 3 + 1) % 2; // 0 = KEEP, 1 = EXPIRE

            if ($fate === self::EXPIRE) {
                $expiredSeats[] = $seatId;
            }
        }

        if ($expiredSeats === []) {
            // Force at least one expired seat.
            $expiredSeats[] = $seatIds[$seed % $seatCount];
        }

        // Expire the chosen locks by deleting their Redis keys (simulates TTL
        // elapse / lock loss after the order was assembled).
        foreach ($expiredSeats as $seatId) {
            Redis::del($lockService->lockKey($showtime->id, $seatId));
        }

        return [$order, $seatIds, $expiredSeats];
    }

    /**
     * Remove any remaining Redis lock keys created during a generated case.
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
                'Real Redis required for Property 26 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
