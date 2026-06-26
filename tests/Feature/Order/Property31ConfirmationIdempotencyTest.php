<?php

/**
 * Task 15.6 – Property test: confirmation is idempotent per order.
 *
 * Property 31: Confirmation is idempotent per order
 * Feature: cinema-booking-api, Property 31: Confirmation is idempotent per order
 * **Validates: Requirements 13.7**
 *
 * For any order, confirming it one or more times creates exactly one booking and
 * returns the same booking reference on every confirmation (design.md — Property
 * 31). Idempotency is backed by the unique bookings.order_id constraint: a repeat
 * confirm short-circuits and returns the existing confirmation without changing
 * any seat status or creating a new booking (BookingService::confirm,).
 *
 * The first confirmation requires every ticket seat to be LOCKED — a live Redis
 * lock owned by the order's customer over an AVAILABLE durable status — so these
 * tests run against a **real Redis** instance (same approach as Property
 * 28/29/30) and are skipped automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\SeatStatusEnum;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\BookingService;
use App\Services\LockService;
use App\Services\OrderService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 31: Confirmation is idempotent per order
 * Validates: Requirements 13.7
 *
 * @group cinema-booking-api
 */
class Property31ConfirmationIdempotencyTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        // Avoid hitting a real broadcaster when the first confirmation dispatches
        // SeatStatusChanged events.
        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 31: For any CONFIRMED order whose ticket seats are all LOCKED by the
     * customer, calling BookingService::confirm() once and then again 1..N more
     * times yields exactly one Booking row for the order, and every confirmation
     * returns the same booking_reference.
     *
     * Feature: cinema-booking-api, Property 31: Confirmation is idempotent per order
     * **Validates: Requirements 13.7**
     */
    public function test_confirmation_is_idempotent_per_order(): void
    {
        $showtime       = Showtime::factory()->create();
        $hall           = $showtime->hall;
        $lockService    = app(LockService::class);
        $bookingService = app(BookingService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of ticket seats on the order (1–5).
                Generators::choose(1, 5),
                // Number of *additional* confirmations after the first (1–4): the
                // order is confirmed a total of 2..5 times.
                Generators::choose(1, 4),
                // Seed used to keep customer identities distinct across cases.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $extraConfirms, int $seed) use ($lockService, $bookingService, $showtime, $hall) {
                $customerId = "customer-{$seed}";

                [$order, $seatIds] = $this->seedConfirmedOrderWithLockedSeats(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                );

                // First confirmation: mints the booking and flips seats to BOOKED.
                $first          = $bookingService->confirm($order->id);
                $firstReference = $first['booking_reference'];

                $this->assertNotEmpty(
                    $firstReference,
                    'The first confirmation must produce a booking reference.',
                );
                $this->assertSame(
                    1,
                    Booking::where('order_id', $order->id)->count(),
                    'The first confirmation must create exactly one booking.',
                );

                // Durable seat statuses immediately after the first confirmation —
                // a repeat confirm must not change any of them.
                $statusAfterFirst = SeatStatus::where('showtime_id', $showtime->id)
                    ->whereIn('seat_id', $seatIds)
                    ->get()
                    ->mapWithKeys(fn (SeatStatus $s) => [$s->seat_id => $s->status->value])
                    ->all();

                // Confirm the same order again, 1..N more times.
                for ($n = 1; $n <= $extraConfirms; $n++) {
                    $repeat = $bookingService->confirm($order->id);

                    // every repeat returns the same existing booking_reference.
                    $this->assertSame(
                        $firstReference,
                        $repeat['booking_reference'],
                        "Repeat confirmation #{$n} must return the same booking reference.",
                    );

                    // no additional booking is ever created for the order.
                    $this->assertSame(
                        1,
                        Booking::where('order_id', $order->id)->count(),
                        "Repeat confirmation #{$n} must not create an additional booking.",
                    );

                    // seat statuses are left exactly as the first confirm left them.
                    $statusNow = SeatStatus::where('showtime_id', $showtime->id)
                        ->whereIn('seat_id', $seatIds)
                        ->get()
                        ->mapWithKeys(fn (SeatStatus $s) => [$s->seat_id => $s->status->value])
                        ->all();

                    $this->assertSame(
                        $statusAfterFirst,
                        $statusNow,
                        "Repeat confirmation #{$n} must leave every seat status unchanged.",
                    );
                }

                // Across the whole order's lifetime, exactly one booking exists.
                $this->assertSame(
                    1,
                    Booking::where('order_id', $order->id)->count(),
                    'An order confirmed many times must back exactly one booking.',
                );

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Assemble an order whose ticket seats are all live-locked by the customer and
     * then mark it CONFIRMED (as a successful payment would), without creating a
     * booking yet — leaving the seats in the LOCKED state confirm() expects.
     *
     * @return array{0: Order, 1: array<int, string>}  [order, seatIds]
     */
    private function seedConfirmedOrderWithLockedSeats(
        LockService $lockService,
        Showtime $showtime,
        $hall,
        string $customerId,
        int $seatCount,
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

            // Live lock owned by the requesting customer so the seat is LOCKED
            // (durable AVAILABLE + Redis lock) — the state confirm() requires.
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

        // Mark the order CONFIRMED, as a successful payment would, so confirm()
        // proceeds. The seats remain LOCKED (no booking exists yet).
        $order->status = OrderStatus::Confirmed;
        $order->save();

        return [$order, $seatIds];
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
                'Real Redis required for Property 31 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
