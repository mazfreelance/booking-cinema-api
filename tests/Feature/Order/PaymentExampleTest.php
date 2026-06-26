<?php

/**
 * Task 14.2 – POST /api/v1/orders/{orderId}/payment example tests.
 *
 * Validates:
 * submitting payment with a supported method returns a payment result
 *           carrying a status of SUCCEEDED or FAILED.
 * a successful simulated payment returns SUCCEEDED and sets the order
 *           status to CONFIRMED.
 * a failed simulated payment returns FAILED with a failure reason,
 *           leaves the order status unchanged in its pre-payment state, and
 *           creates no booking.
 * paying an order that is already CONFIRMED returns a 409 conflict and
 *           records no additional charge.
 *
 * The simulated outcome is deterministic via `cinema-booking.payment_outcome`
 * (succeed | fail | random), so the success and failure paths are forced per
 * test. Seat-lock ownership is enforced by LockService against live
 * Redis locks; these example tests bind a LockService double so the ownership
 * gate is deterministic (consistent with OrderAssemblyExampleTest) and the focus
 * stays on the payment outcome contract — no real Redis is required.
 */

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Payment;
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
 * as locked by the given customer (so the lock-validity gate passes) and
 * whose deleteLock() is a no-op (so the success path's booking confirmation can
 * release the Redis locks without a real Redis).
 */
function paymentSeatsOwnedBy(string $customerId): void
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
 * Assemble a persisted PENDING order for the given customer with two available
 * ticket seats, returning the order id. Relies on the LockService double bound
 * by paymentSeatsOwnedBy() so the ownership gate passes.
 */
function assemblePendingOrder(string $customerId): string
{
    $showtime = Showtime::factory()->create();
    $hall     = $showtime->hall;

    $seatA = Seat::factory()->forHall($hall)->atPosition('C', 7)->create();
    $seatB = Seat::factory()->forHall($hall)->atPosition('C', 8)->create();
    SeatStatus::factory()->forShowtime($showtime)->forSeat($seatA)->available()->create(['price' => '3500.00']);
    SeatStatus::factory()->forShowtime($showtime)->forSeat($seatB)->available()->create(['price' => '3500.00']);

    $summary = app(OrderService::class)->assemble(
        $showtime->id,
        [$seatA->id, $seatB->id],
        [],
        null,
        $customerId,
    );

    return $summary['order_id'];
}

// ──────────────────────────────────────────────────────────────────────────────
// / successful payment
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders/{orderId}/payment – success', function () {
    beforeEach(function () {
        // The success path triggers booking confirmation, which broadcasts a
        // BOOKED seat.updated event per seat. Fake events so no broadcaster is hit.
        Event::fake();
        config()->set('cinema-booking.payment_outcome', 'succeed');
    });

    it('returns SUCCEEDED and sets the order status to CONFIRMED', function () {
        $customerId = 'customer-pay-ok';
        paymentSeatsOwnedBy($customerId);

        $orderId = assemblePendingOrder($customerId);

        $response = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/payment", [
                'method' => 'debit_card',
            ])
            ->assertStatus(200);

        // / the payment result reports SUCCEEDED.
        expect($response->json('data.status'))->toBe(PaymentStatus::Succeeded->value);
        // the returned order status is CONFIRMED.
        expect($response->json('data.order_status'))->toBe(OrderStatus::Confirmed->value);
        expect($response->json('data.order_id'))->toBe($orderId);
        expect($response->json('data.booking_reference'))->not->toBeNull();

        // the order is persisted as CONFIRMED.
        expect(Order::find($orderId)->status)->toBe(OrderStatus::Confirmed);

        // A SUCCEEDED payment row is recorded for the order.
        $payment = Payment::where('order_id', $orderId)->first();
        expect($payment)->not->toBeNull();
        expect($payment->status)->toBe(PaymentStatus::Succeeded);
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// failed payment
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders/{orderId}/payment – failure', function () {
    beforeEach(function () {
        config()->set('cinema-booking.payment_outcome', 'fail');
    });

    it('returns FAILED with a failure reason and leaves the order unchanged', function () {
        $customerId = 'customer-pay-fail';
        paymentSeatsOwnedBy($customerId);

        $orderId = assemblePendingOrder($customerId);

        // A declined simulated payment is surfaced as HTTP 200 with a payment_failed body.
        $response = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/payment", [
                'method' => 'bank_transfer',
            ])
            ->assertStatus(200);

        // the result carries the payment_failed envelope with a failure reason.
        expect($response->json('error.code'))->toBe('PAYMENT_FAILED');
        expect($response->json('error.category'))->toBe('payment_failed');
        expect($response->json('error.details.failure_reason'))->toBeString()->not->toBeEmpty();

        // the order status is left unchanged in its pre-payment (PENDING) state.
        expect(Order::find($orderId)->status)->toBe(OrderStatus::Pending);

        // no booking is created on a failed payment.
        expect(Booking::where('order_id', $orderId)->exists())->toBeFalse();

        // A FAILED payment row is recorded carrying the failure reason.
        $payment = Payment::where('order_id', $orderId)->first();
        expect($payment)->not->toBeNull();
        expect($payment->status)->toBe(PaymentStatus::Failed);
        expect($payment->failure_reason)->not->toBeNull();
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// paying an already-CONFIRMED order
// ──────────────────────────────────────────────────────────────────────────────

describe('POST /api/v1/orders/{orderId}/payment – already confirmed', function () {
    beforeEach(function () {
        config()->set('cinema-booking.payment_outcome', 'succeed');
    });

    it('returns HTTP 409 and records no additional charge', function () {
        $customerId = 'customer-pay-dup';
        paymentSeatsOwnedBy($customerId);

        $orderId = assemblePendingOrder($customerId);

        // Mark the order as already CONFIRMED, with no payment recorded yet.
        $order = Order::find($orderId);
        $order->status = OrderStatus::Confirmed;
        $order->save();

        $response = $this->withToken($customerId)
            ->postJson("/api/v1/orders/{$orderId}/payment", [
                'method' => 'crypto_wallet',
            ])
            ->assertStatus(409);

        // the standard conflict envelope is returned.
        expect($response->json('error.category'))->toBe('conflict');
        expect($response->json('error.code'))->toBe('CONFLICT');

        // no additional charge is recorded for the already-confirmed order.
        expect(Payment::where('order_id', $orderId)->count())->toBe(0);

        // The order remains CONFIRMED and unchanged.
        expect(Order::find($orderId)->status)->toBe(OrderStatus::Confirmed);
    });
});
