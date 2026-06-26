<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * Payment_Service — simulated payment processing for an assembled order (R12).
 *
 * No real gateway is involved. The SUCCEEDED / FAILED outcome is produced by a
 * deterministic, configurable strategy (`cinema-booking.payment_outcome`) so the
 * failure path is reproducible in tests and demos.
 *
 * Processing order (design.md — Simulated Payment):
 * 1. Method validation: method ∈ {debit_card, bank_transfer, crypto_wallet}, else 422,
 *      no charge recorded.
 * 2. Idempotency: an order already CONFIRMED → 409 "already paid", no additional charge.
 * 3. Lock validity: every ticket seat must still hold a live lock owned by the customer;
 *      any expired/lost lock → 409, no charge recorded, order unchanged.
 *   4. Simulated outcome:
 * - SUCCEEDED: record a PAYMENT row, set the order CONFIRMED, trigger confirmation.
 * - FAILED: record a PAYMENT row with a failure_reason, leave the order in its
 *          pre-payment state, create no booking.
 *
 */
class PaymentService
{
    public function __construct(
        private readonly LockService $lockService,
        private readonly BookingService $bookingService,
    ) {}

    /**
     * Process a simulated payment for an order.
     *
     * @param  string  $orderId     UUID of the order to pay for
     * @param  mixed   $method       Submitted payment method (validated against PaymentMethod)
     * @param  string  $customerId  Lock-owning customer identity (from the bearer token)
     * @return array<string, mixed> The structured payment result for the controller to render
     *
     * @throws ValidationException unsupported payment method
     * @throws NotFoundException    the order does not exist
     * @throws ConflictException order already confirmed or a seat lock has expired
     */
    public function process(string $orderId, mixed $method, string $customerId): array
    {
        // validate the payment method before any state is touched; an
        // unsupported method is rejected with a validation error and no charge.
        $paymentMethod = $this->resolveMethod($method);

        $order = Order::with('orderLineItems')->find($orderId);

        if ($order === null) {
            throw new NotFoundException('Order not found.');
        }

        // idempotency: a payment against an already-CONFIRMED order is a
        // conflict; no additional charge is recorded.
        if ($order->status === OrderStatus::Confirmed) {
            throw new ConflictException(
                'The order is already paid and confirmed.',
                ['order_id' => $order->id, 'status' => $order->status->value],
            );
        }

        // every ticket seat must still hold a live lock owned by the
        // requesting customer; any expired lock aborts with a conflict, records
        // no charge, and leaves the order unchanged.
        $this->assertSeatLocksValid($order, $customerId);

        // Deterministic, configurable simulated outcome.
        $outcome = $this->decideOutcome();

        return $outcome === PaymentStatus::Succeeded
            ? $this->recordSuccess($order, $paymentMethod)
            : $this->recordFailure($order, $paymentMethod);
    }

    // -------------------------------------------------------------------------
    // Method validation
    // -------------------------------------------------------------------------

    /**
     * Resolve the submitted method to a PaymentMethod enum, rejecting anything
     * that is not one of debit_card, bank_transfer, or crypto_wallet.
     *
     * @throws ValidationException
     */
    private function resolveMethod(mixed $method): PaymentMethod
    {
        $resolved = is_string($method) ? PaymentMethod::tryFrom($method) : null;

        if ($resolved === null) {
            throw new ValidationException(
                'The payment method is not supported.',
                ['method' => 'Must be one of: debit_card, bank_transfer, crypto_wallet.'],
            );
        }

        return $resolved;
    }

    // -------------------------------------------------------------------------
    // Lock validity
    // -------------------------------------------------------------------------

    /**
     * Verify that every ticket seat in the order still holds a live lock owned
     * by the requesting customer. Throws a 409 conflict listing the seats whose
     * locks have expired or are no longer owned by the customer, recording no
     * charge and leaving the order unchanged.
     *
     * @throws ConflictException
     */
    private function assertSeatLocksValid(Order $order, string $customerId): void
    {
        $expired = [];

        foreach ($order->orderLineItems as $line) {
            if ($line->kind !== 'TICKET') {
                continue;
            }

            $payload = $this->lockService->getLockPayload($order->showtime_id, $line->ref_id);

            if ($payload === null || ($payload['customer_id'] ?? null) !== $customerId) {
                $expired[] = $line->ref_id;
            }
        }

        if ($expired !== []) {
            throw new ConflictException(
                'One or more seat locks have expired; payment cannot be processed.',
                ['expired_seats' => array_values($expired)],
            );
        }
    }

    // -------------------------------------------------------------------------
    // Outcome strategy
    // -------------------------------------------------------------------------

    /**
     * Decide the simulated payment outcome from the configured strategy
     * (`cinema-booking.payment_outcome`):
     *   "succeed" — always SUCCEEDED (default)
     *   "fail"    — always FAILED (exercises the failure path deterministically)
     *   "random"  — 50/50 outcome
     */
    private function decideOutcome(): PaymentStatus
    {
        $strategy = (string) config('cinema-booking.payment_outcome', 'succeed');

        return match ($strategy) {
            'fail'   => PaymentStatus::Failed,
            'random' => random_int(0, 1) === 1 ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            default  => PaymentStatus::Succeeded,
        };
    }

    // -------------------------------------------------------------------------
    // Outcome recording
    // -------------------------------------------------------------------------

    /**
     * Record a SUCCEEDED payment and confirm the order.
     *
     * @return array<string, mixed>
     */
    private function recordSuccess(Order $order, PaymentMethod $method): array
    {
        $payment = DB::transaction(function () use ($order, $method): Payment {
            $payment = Payment::create([
                'order_id'       => $order->id,
                'method'         => $method,
                'status'         => PaymentStatus::Succeeded,
                'failure_reason' => null,
                'created_at'     => now(),
            ]);

            // a successful payment confirms the order.
            $order->status = OrderStatus::Confirmed;
            $order->save();

            return $payment;
        });

        // → R13 — a successful payment triggers booking confirmation: the
        // BookingService flips every seat LOCKED → BOOKED durably, deletes the
        // Redis locks, creates a unique booking reference, and records the
        // confirmation email. Confirmation is idempotent, so the same flow is
        // safely re-exposed via POST /orders/{orderId}/confirm without
        // double-confirming. It runs after the payment commit so the recorded
        // SUCCEEDED charge and CONFIRMED status are durable independently.
        $confirmation = $this->bookingService->confirm($order->id);

        return [
            'status'            => PaymentStatus::Succeeded->value,
            'payment_id'        => $payment->id,
            'order_id'          => $order->id,
            'order_status'      => OrderStatus::Confirmed->value,
            'method'            => $method->value,
            'booking_reference' => $confirmation['booking_reference'],
        ];
    }

    /**
     * Record a FAILED payment, leaving the order in its pre-payment state.
     *
     * @return array<string, mixed>
     */
    private function recordFailure(Order $order, PaymentMethod $method): array
    {
        $failureReason = 'The payment was declined by the simulated payment processor.';

        $payment = Payment::create([
            'order_id'       => $order->id,
            'method'         => $method,
            'status'         => PaymentStatus::Failed,
            'failure_reason' => $failureReason,
            'created_at'     => now(),
        ]);

        // the order status is left unchanged and no booking is created.

        return [
            'status'         => PaymentStatus::Failed->value,
            'payment_id'     => $payment->id,
            'order_id'       => $order->id,
            'order_status'   => $order->status->value,
            'method'         => $method->value,
            'failure_reason' => $failureReason,
        ];
    }
}
