<?php

/**
 * Task 15.3 – Property test: successful confirmation transitions every order seat to BOOKED.
 *
 * Property 28: Successful confirmation transitions every order seat to BOOKED
 * Feature: cinema-booking-api, Property 28: Successful confirmation transitions every order seat to BOOKED
 * **Validates: Requirements 13.1**
 *
 * For any order whose seats are all LOCKED by the customer (a live Redis lock
 * owned by the order's customer while the durable seat_status is AVAILABLE),
 * a successful confirmation transitions every seat in the order from LOCKED to
 * BOOKED durably and deletes the Redis locks.
 *
 * A seat is "LOCKED" exactly as the seating plan overlays it: durable
 * seat_status AVAILABLE + a live Redis lock owned by the customer. Confirmation
 * flips those seats to BOOKED durably and removes the Redis lock keys. These
 * tests therefore run against a **real Redis** instance (same approach as
 * Property 22/23/25/26) and are skipped automatically when Redis is unavailable.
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
 * Feature: cinema-booking-api, Property 28: Successful confirmation transitions every order seat to BOOKED
 * Validates: Requirements 13.1
 *
 * @group cinema-booking-api
 */
class Property28ConfirmationTransitionsSeatsToBookedTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        // Avoid hitting a real broadcaster when confirmation dispatches
        // SeatStatusChanged events.
        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 28: For any CONFIRMED order whose ticket seats are all LOCKED by the
     * customer, BookingService::confirm() transitions every one of those seats from
     * LOCKED to BOOKED durably and deletes the Redis lock keys.
     *
     * Feature: cinema-booking-api, Property 28: Successful confirmation transitions every order seat to BOOKED
     * **Validates: Requirements 13.1**
     */
    public function test_confirmation_transitions_every_order_seat_to_booked(): void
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
                // Seed used to keep customer identities distinct across cases.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $seed) use ($lockService, $bookingService, $showtime, $hall) {
                $customerId = "customer-{$seed}";

                [$order, $seatIds] = $this->seedConfirmedOrderWithLockedSeats(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                );

                // Precondition: every seat is LOCKED (durable AVAILABLE + live
                // Redis lock owned by the customer).
                foreach ($seatIds as $seatId) {
                    $this->assertTrue(
                        $lockService->isLocked($showtime->id, $seatId),
                        "Seat {$seatId} must start with a live Redis lock.",
                    );
                    $status = SeatStatus::where('showtime_id', $showtime->id)
                        ->where('seat_id', $seatId)
                        ->first();
                    $this->assertSame(
                        SeatStatusEnum::Available,
                        $status->status,
                        "Seat {$seatId} must start AVAILABLE durably (overlaid as LOCKED).",
                    );
                }

                $confirmation = $bookingService->confirm($order->id);

                // every seat in the order is now BOOKED durably.
                foreach ($seatIds as $seatId) {
                    $status = SeatStatus::where('showtime_id', $showtime->id)
                        ->where('seat_id', $seatId)
                        ->first();

                    $this->assertNotNull($status, "Seat {$seatId} must still have a durable status row.");
                    $this->assertSame(
                        SeatStatusEnum::Booked,
                        $status->status,
                        "Seat {$seatId} must be BOOKED durably after confirmation.",
                    );

                    // the Redis lock is deleted on confirmation.
                    $this->assertFalse(
                        $lockService->isLocked($showtime->id, $seatId),
                        "Seat {$seatId} Redis lock must be deleted after confirmation.",
                    );
                }

                // The confirmation reports exactly the order's seats and produced a booking.
                sort($seatIds);
                $confirmedSeatIds = $confirmation['seat_ids'];
                sort($confirmedSeatIds);
                $this->assertSame(
                    $seatIds,
                    array_values($confirmedSeatIds),
                    'The confirmation must cover exactly the order\'s ticket seats.',
                );
                $this->assertNotEmpty(
                    $confirmation['booking_reference'],
                    'A successful confirmation must produce a booking reference.',
                );
                $this->assertSame(
                    1,
                    Booking::where('order_id', $order->id)->count(),
                    'A successful confirmation must create exactly one booking.',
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
                'Real Redis required for Property 28 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
