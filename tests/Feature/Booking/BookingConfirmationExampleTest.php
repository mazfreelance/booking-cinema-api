<?php

/**
 * Task 15.2 – Booking confirmation example tests.
 *
 * Validates:
 * when a Booking is created, the confirmation contains the movie
 *           title, the seat identifiers, the showtime, and the total amount
 *           paid; GET /bookings/{ref} returns the same confirmation.
 * when a Booking is created, the API records that a confirmation is
 *           to be sent to the Customer's email (booking.email_recorded = true).
 * if the payment for an order failed (the order is still PENDING with
 *           no successful payment), confirming it creates no Booking, leaves the
 *           Seat_Status of every seat unchanged, and returns an error.
 *
 * Orders are assembled through OrderService::assemble. Seat-lock ownership is
 * enforced by LockService against live Redis locks; these example tests bind a
 * LockService double so the ownership gate is deterministic and the success
 * path can release locks without a real Redis (consistent with
 * OrderAssemblyExampleTest / PaymentExampleTest). The confirm success path
 * broadcasts a BOOKED seat.updated event per seat, so Event::fake() is used
 * there to keep the broadcaster out of the test.
 */

use App\Enums\OrderStatus;
use App\Enums\SeatStatusEnum;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\Movie;
use App\Models\Order;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use App\Services\OrderService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/**
 * Bind a LockService double whose getLockPayload() reports every requested seat
 * as locked by the given customer (so the ownership gates in assembly and
 * confirmation pass) and whose deleteLock() is a no-op (so confirmation can
 * release the Redis locks without a real Redis).
 */
function bookingSeatsOwnedBy(string $customerId): void
{
    test()->mock(LockService::class, function ($mock) use ($customerId) {
        $mock->shouldReceive('getLockPayload')
            ->andReturnUsing(fn (string $showtimeId, string $seatId) => [
                'customer_id' => $customerId,
                'lock_token'  => (string) Str::uuid(),
                'showtime_id' => $showtimeId,
                'seat_id'     => $seatId,
            ]);

        $mock->shouldReceive('deleteLock')->andReturnNull();
    });
}

/**
 * Assemble a persisted PENDING order for the given customer against a showtime
 * for a movie with the supplied title, holding two available ticket seats.
 *
 * Relies on the LockService double bound by bookingSeatsOwnedBy() so the
 * ownership gate passes.
 *
 * @return array{order_id:string, movie_title:string, seat_ids:array<int,string>, showtime:Showtime}
 */
function assembleConfirmableOrder(string $customerId, string $movieTitle): array
{
    $movie    = Movie::factory()->create(['title' => $movieTitle]);
    $hall     = Hall::factory()->create();
    $showtime = Showtime::factory()->forMovie($movie)->forHall($hall)->create();

    $seatA = Seat::factory()->forHall($hall)->atPosition('D', 3)->create();
    $seatB = Seat::factory()->forHall($hall)->atPosition('D', 4)->create();
    SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create(['price' => '3500.00']);
    SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->available()->create(['price' => '3500.00']);

    $summary = app(OrderService::class)->assemble(
        $showtime->id,
        [$seatA->id, $seatB->id],
        [],
        null,
        $customerId,
    );

    return [
        'order_id'    => $summary['order_id'],
        'movie_title' => $movieTitle,
        'seat_ids'    => [$seatA->id, $seatB->id],
        'showtime'    => $showtime,
    ];
}

// ──────────────────────────────────────────────────────────────────────────────
// / successful confirmation contents and email recording
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders/{orderId}/confirm – confirmation contents', function () {
    beforeEach(function () {
        // Confirmation broadcasts a BOOKED seat.updated event per seat; fake
        // events so no broadcaster is hit.
        Event::fake();
    });

    it('returns the movie title, seat ids, showtime, and total paid', function () {
        $customerId = 'customer-confirm-ok';
        bookingSeatsOwnedBy($customerId);

        $context = assembleConfirmableOrder($customerId, 'The Lock Heist');
        $orderId = $context['order_id'];

        // Payment success is what sets the order to CONFIRMED; confirmation
        // requires that state.
        $order = Order::find($orderId);
        $order->status = OrderStatus::Confirmed;
        $order->save();

        $response = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/confirm")
            ->assertStatus(200);

        // movie title.
        expect($response->json('data.movie_title'))->toBe('The Lock Heist');

        // seat identifiers (order-independent).
        expect($response->json('data.seat_ids'))->toEqualCanonicalizing($context['seat_ids']);

        // showtime block.
        $showtime = $response->json('data.showtime');
        expect($showtime)->toHaveKeys(['showtime_id', 'screen_format', 'cinema', 'location', 'date', 'start_time', 'end_time']);
        expect($showtime['showtime_id'])->toBe($context['showtime']->id);

        // total amount paid matches the order total.
        expect($response->json('data.total_paid'))->toBe((string) $order->total);

        // A unique booking reference is issued.
        expect($response->json('data.booking_reference'))->toBeString()->not->toBeEmpty();
    });

    it('records that a confirmation email is to be sent (email_recorded = true)', function () {
        $customerId = 'customer-confirm-email';
        bookingSeatsOwnedBy($customerId);

        $context = assembleConfirmableOrder($customerId, 'Inbox Zero');
        $orderId = $context['order_id'];

        $order = Order::find($orderId);
        $order->status = OrderStatus::Confirmed;
        $order->save();

        $response = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/confirm")
            ->assertStatus(200);

        // the confirmation reports the email recording.
        expect($response->json('data.email_recorded'))->toBeTrue();

        // the persisted booking records the email flag.
        $booking = Booking::where('order_id', $orderId)->first();
        expect($booking)->not->toBeNull();
        expect($booking->email_recorded)->toBeTrue();
    });

    it('returns the same confirmation from GET /bookings/{bookingReference}', function () {
        $customerId = 'customer-confirm-retrieve';
        bookingSeatsOwnedBy($customerId);

        $context = assembleConfirmableOrder($customerId, 'The Retrieval');
        $orderId = $context['order_id'];

        $order = Order::find($orderId);
        $order->status = OrderStatus::Confirmed;
        $order->save();

        $confirm = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/confirm")
            ->assertStatus(200);

        $reference = $confirm->json('data.booking_reference');

        $retrieved = $this->withToken($customerId)
            ->getJson("/api/v1/bookings/{$reference}")
            ->assertStatus(200);

        // GET returns the same movie title, seat ids, showtime, total paid.
        expect($retrieved->json('data.booking_reference'))->toBe($reference);
        expect($retrieved->json('data.movie_title'))->toBe('The Retrieval');
        expect($retrieved->json('data.seat_ids'))->toEqualCanonicalizing($context['seat_ids']);
        expect($retrieved->json('data.showtime.showtime_id'))->toBe($context['showtime']->id);
        expect($retrieved->json('data.total_paid'))->toBe($confirm->json('data.total_paid'));
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// failed payment: no booking, seats unchanged, error
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders/{orderId}/confirm – failed payment', function () {
    it('creates no booking and leaves the seats unchanged when the payment was not successful', function () {
        $customerId = 'customer-confirm-failed-pay';
        bookingSeatsOwnedBy($customerId);

        // The order is left PENDING — payment failed, so the order never reached
        // CONFIRMED and no successful payment exists.
        $context = assembleConfirmableOrder($customerId, 'No Pay No Play');
        $orderId = $context['order_id'];

        expect(Order::find($orderId)->status)->toBe(OrderStatus::Pending);

        $response = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/confirm")
            ->assertStatus(409);

        // an error is returned indicating the payment was not successful.
        expect($response->json('error'))->toHaveKeys(['code', 'category', 'message', 'details']);
        expect($response->json('error.category'))->toBe('conflict');
        expect($response->json('error.code'))->toBe('CONFLICT');

        // no booking is created.
        expect(Booking::where('order_id', $orderId)->exists())->toBeFalse();

        // the seat status of every seat is unchanged (still AVAILABLE).
        foreach ($context['seat_ids'] as $seatId) {
            $status = SeatStatus::where('showtime_id', $context['showtime']->id)
                ->where('seat_id', $seatId)
                ->first();

            expect($status)->not->toBeNull();
            expect($status->status)->toBe(SeatStatusEnum::Available);
        }
    });
});
