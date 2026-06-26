<?php

/**
 * Task 14.4 – Property test: unsupported payment methods are rejected.
 *
 * Property 27: Unsupported payment methods are rejected
 * Feature: cinema-booking-api, Property 27: Unsupported payment methods are rejected
 * **Validates: Requirements 12.5**
 *
 * For any payment method not in {debit_card, bank_transfer, crypto_wallet}, the
 * payment is rejected with a 422 validation error and no charge is recorded.
 *
 * PaymentService::process() validates the submitted method (PaymentService::resolveMethod
 * via PaymentMethod::tryFrom) *before* the order is looked up or any seat lock is
 * checked. An unsupported method therefore short-circuits with a ValidationException
 * (HTTP 422) and never reaches the Redis-backed lock validity check — so these tests
 * need no real Redis. A PENDING order is still set up so the "no charge recorded" and
 * "order unchanged" guarantees can be asserted against a concrete order.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Exceptions\ValidationException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 27: Unsupported payment methods are rejected
 * Validates: Requirements 12.5
 *
 * @group cinema-booking-api
 */
class Property27UnsupportedPaymentMethodTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    /** The only payment methods the system accepts. */
    private const VALID_METHODS = ['debit_card', 'bank_transfer', 'crypto_wallet'];

    protected function setUp(): void
    {
        parent::setUp();

        // Booking confirmation (which would only run on a *successful* payment) is
        // never reached on the rejection path, but faking events keeps the test
        // isolated from any incidental listeners.
        Event::fake();
    }

    /**
     * Property 27 (HTTP layer): POST /api/v1/orders/{orderId}/payment returns HTTP 422
     * with the standard validation envelope for any method outside the supported set,
     * records no Payment row, and leaves the order in its PENDING state.
     *
     * Feature: cinema-booking-api, Property 27: Unsupported payment methods are rejected
     * **Validates: Requirements 12.5**
     */
    public function test_payment_endpoint_rejects_unsupported_methods(): void
    {
        $customerId = 'customer-pay-27';

        // A single PENDING order is reused across generated cases: an unsupported
        // method records no charge and never mutates the order, so its state is
        // identical at the start of every iteration. (Creating a fresh order per
        // case would needlessly exhaust the unique-name faker pools downstream.)
        $order = Order::factory()
            ->pending()
            ->forCustomer($customerId)
            ->create();

        $this
            ->limitTo(erisRepeat())
            ->forAll($this->unsupportedMethodGenerator())
            ->then(function (string $method) use ($customerId, $order) {
                $paymentsBefore = Payment::count();

                $response = $this->withToken($customerId)
                    ->postJson("/api/v1/orders/{$order->id}/payment", [
                        'method' => $method,
                    ]);

                // the unsupported method is rejected with a 422 validation error.
                $response->assertStatus(422);

                // The standard validation envelope is returned.
                $this->assertSame('validation', $response->json('error.category'));
                $this->assertSame('VALIDATION_ERROR', $response->json('error.code'));

                // No success payload / charge details are surfaced on the rejection path.
                $this->assertNull($response->json('data'), 'A rejected payment must return no data payload.');
                $this->assertNull($response->json('data.payment_id'), 'A rejected payment must return no payment id.');

                // No charge is recorded — neither globally nor against this order.
                $this->assertSame(
                    $paymentsBefore,
                    Payment::count(),
                    "An unsupported method '{$method}' must record no charge."
                );
                $this->assertSame(
                    0,
                    Payment::where('order_id', $order->id)->count(),
                    "An unsupported method '{$method}' must record no charge for the order."
                );

                // The order is left untouched in its pre-payment PENDING state.
                $this->assertSame(
                    OrderStatus::Pending,
                    $order->fresh()->status,
                    "An unsupported method '{$method}' must leave the order unchanged."
                );
            });
    }

    /**
     * Property 27 (service layer): PaymentService::process() throws a ValidationException
     * (HTTP 422 / "validation") for any method outside the supported set, identifying the
     * method field, and records no Payment row while leaving the order PENDING.
     *
     * Feature: cinema-booking-api, Property 27: Unsupported payment methods are rejected
     * **Validates: Requirements 12.5**
     */
    public function test_payment_service_rejects_unsupported_methods(): void
    {
        $paymentService = app(PaymentService::class);
        $customerId     = 'customer-pay-svc-27';

        // Reused PENDING order — see the note on the HTTP-layer test above.
        $order = Order::factory()
            ->pending()
            ->forCustomer($customerId)
            ->create();

        $this
            ->limitTo(erisRepeat())
            ->forAll($this->unsupportedMethodGenerator())
            ->then(function (string $method) use ($paymentService, $customerId, $order) {
                $paymentsBefore = Payment::count();

                try {
                    $paymentService->process($order->id, $method, $customerId);
                    $this->fail("Expected a ValidationException for unsupported method '{$method}'.");
                } catch (ValidationException $e) {
                    // the rejection is a validation error referencing the method field.
                    $this->assertSame('validation', $e->getCategory());
                    $this->assertSame('VALIDATION_ERROR', $e->getErrorCode());
                    $this->assertArrayHasKey(
                        'method',
                        $e->getApiDetails(),
                        'The validation error must identify the offending method field.'
                    );
                }

                // No charge is recorded on the rejection path.
                $this->assertSame(
                    $paymentsBefore,
                    Payment::count(),
                    "An unsupported method '{$method}' must record no charge."
                );
                $this->assertSame(
                    0,
                    Payment::where('order_id', $order->id)->count(),
                    "An unsupported method '{$method}' must record no charge for the order."
                );

                // The order remains in its pre-payment PENDING state.
                $this->assertSame(
                    OrderStatus::Pending,
                    $order->fresh()->status,
                    "An unsupported method '{$method}' must leave the order unchanged."
                );
            });
    }

    // -------------------------------------------------------------------------
    // Generators
    // -------------------------------------------------------------------------

    /**
     * Generate payment method strings guaranteed to fall outside the supported set
     * {debit_card, bank_transfer, crypto_wallet}.
     *
     * Combines representative near-misses (plausible-but-unsupported methods, casing
     * variants, blanks) with arbitrary strings, then maps any value that happens to
     * collide with a supported method to a guaranteed-invalid variant.
     */
    private function unsupportedMethodGenerator(): \Eris\Generator
    {
        $candidates = [
            'credit_card', 'paypal', 'cash', 'gift_card', 'apple_pay', 'google_pay',
            'bitcoin', 'venmo', 'cheque', 'wire', 'debit-card', 'bank transfer',
            'DEBIT_CARD', 'Bank_Transfer', 'CRYPTO_WALLET', 'crypto', 'card',
            '', ' ', 'null', '0', 'true',
        ];

        return Generators::map(
            function ($value): string {
                $value = is_string($value) ? $value : (string) $value;

                // Defensive: never let a generated value coincide with a supported method.
                if (in_array($value, self::VALID_METHODS, true)) {
                    return $value . '_unsupported';
                }

                return $value;
            },
            Generators::oneOf(
                Generators::elements($candidates),
                Generators::string(),
            )
        );
    }
}
