<?php

/**
 * Task 13.4 – Property test: the order total equals the pricing formula and is never negative.
 *
 * Property 23: The order total equals the pricing formula and is never negative
 * Feature: cinema-booking-api, Property 23: The order total equals the pricing formula and is never negative
 * **Validates: Requirements 11.3, 11.4, 11.5**
 *
 * For any order, total = ticketsSubtotal + fnbSubtotal + serviceCharge
 *   − min(promoDiscount, preDiscount), clamped so total >= 0; a valid promo
 * applies its discount. All money is to 2 decimals, computed in integer minor
 * units (kobo).
 *
 * Order assembly requires every ticket seat to be live-locked by the requesting
 * customer, so this test writes real Redis locks owned by the customer
 * before assembling. It is skipped automatically when Redis is unavailable
 * (same approach as the Lock_Service property tests).
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Models\FnbItem;
use App\Models\PromoCode;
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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 23: The order total equals the pricing formula and is never negative
 * Validates: Requirements 11.3, 11.4, 11.5
 *
 * @group cinema-booking-api
 */
class Property23OrderTotalFormulaTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 23: For any assembled order over varied seat prices, FNB
     * quantities/prices, and promo discount amounts (including discounts larger
     * than the subtotal), the returned total equals
     *   preDiscount − min(promoDiscount, preDiscount)
     * where preDiscount = ticketsSubtotal + fnbSubtotal + serviceCharge, the
     * returned discount equals min(promoDiscount, preDiscount), the total is
     * always >= 0.00, and every money value carries exactly 2 decimals.
     *
     * Feature: cinema-booking-api, Property 23: The order total equals the pricing formula and is never negative
     * **Validates: Requirements 11.3, 11.4, 11.5**
     */
    public function test_order_total_equals_pricing_formula_and_is_non_negative(): void
    {
        $orderService      = app(OrderService::class);
        $lockService       = app(LockService::class);
        $serviceChargeKobo = (int) config('cinema-booking.service_charge_kobo', 0);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 2_000_000_000),
            )
            ->then(function (int $seed) use ($orderService, $lockService, $serviceChargeKobo) {
                // Deterministically derive a varied scenario from the seed.
                mt_srand($seed);

                $showtime   = Showtime::factory()->create();
                $hall       = $showtime->hall;
                $customerId = 'customer-' . $seed;

                // --- Ticket seats (varied prices, 1..4 seats) ---
                $seatCount          = mt_rand(1, 4);
                $seatIds            = [];
                $ticketsSubtotalKobo = 0;

                for ($i = 0; $i < $seatCount; $i++) {
                    $seat        = Seat::factory()->forHall($hall)->create();
                    $unitKobo    = mt_rand(0, 800_000); // ₦0.00 .. ₦8,000.00
                    $ticketsSubtotalKobo += $unitKobo;

                    SeatStatus::factory()
                        ->forShowtime($showtime)
                        ->forSeat($seat)
                        ->locked()
                        ->create(['price' => $this->kobotoNgn($unitKobo)]);

                    // Write a real Redis lock owned by this customer (gate).
                    $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                    Redis::set($lockKey, json_encode([
                        'customer_id' => $customerId,
                        'lock_token'  => (string) Str::uuid(),
                        'showtime_id' => $showtime->id,
                        'seat_id'     => $seat->id,
                    ]), 'PX', 120_000);

                    $seatIds[] = $seat->id;
                }

                // --- FNB items (varied prices/quantities, 0..3 lines) ---
                $fnbCount        = mt_rand(0, 3);
                $fnbInput        = [];
                $fnbSubtotalKobo = 0;

                for ($i = 0; $i < $fnbCount; $i++) {
                    $unitKobo = mt_rand(5_000, 500_000); // ₦50.00 .. ₦5,000.00
                    $quantity = mt_rand(1, 99);

                    $item = FnbItem::factory()->create(['price' => $this->kobotoNgn($unitKobo)]);

                    $fnbSubtotalKobo += $unitKobo * $quantity;
                    $fnbInput[] = ['fnb_item_id' => $item->id, 'quantity' => $quantity];
                }

                $preDiscountKobo = $ticketsSubtotalKobo + $fnbSubtotalKobo + $serviceChargeKobo;

                // --- Promo discount: none / normal / larger-than-subtotal ---
                $promoMode      = mt_rand(0, 2);
                $promoCode      = null;
                $promoDiscountKobo = 0;

                if ($promoMode === 1) {
                    // Normal discount within the pre-discount total.
                    $promoDiscountKobo = mt_rand(0, max(1, $preDiscountKobo));
                    $promoCode = $this->makePromo($promoDiscountKobo);
                } elseif ($promoMode === 2) {
                    // Discount larger than the subtotal — exercises the clamp to 0.
                    $promoDiscountKobo = $preDiscountKobo + mt_rand(1, 1_000_000);
                    $promoCode = $this->makePromo($promoDiscountKobo);
                }

                // Expected pricing, computed independently in integer kobo.
                $expectedDiscountKobo = min($promoDiscountKobo, $preDiscountKobo);
                $expectedTotalKobo    = $preDiscountKobo - $expectedDiscountKobo;

                // --- Act ---
                $summary = $orderService->assemble(
                    $showtime->id,
                    $seatIds,
                    $fnbInput,
                    $promoCode,
                    $customerId,
                );

                $pricing = $summary['pricing'];

                // total equals the pricing formula (sum of subtotals +
                // service charge − applied discount), to exactly 2 decimals.
                $this->assertSame(
                    $this->kobotoNgn($expectedTotalKobo),
                    $pricing['total'],
                    "Total must equal preDiscount − min(promoDiscount, preDiscount). seed={$seed}"
                );

                // applied discount is capped at the pre-discount total so
                // the total is never negative.
                $this->assertSame(
                    $this->kobotoNgn($expectedDiscountKobo),
                    $pricing['discount'],
                    "Applied discount must be clamped to min(promoDiscount, preDiscount). seed={$seed}"
                );

                $this->assertGreaterThanOrEqual(
                    0,
                    $this->ngnToKobo($pricing['total']),
                    "Total must always be >= 0.00 NGN. seed={$seed}"
                );

                // The intermediate subtotals must also match the kobo computation.
                $this->assertSame($this->kobotoNgn($ticketsSubtotalKobo), $pricing['tickets_subtotal']);
                $this->assertSame($this->kobotoNgn($fnbSubtotalKobo), $pricing['fnb_subtotal']);
                $this->assertSame($this->kobotoNgn($serviceChargeKobo), $pricing['service_charge']);

                // when a valid promo was supplied it applies its discount;
                // the promo code is echoed back on the summary.
                if ($promoMode !== 0) {
                    $this->assertSame($promoCode, $summary['promo_code'], "A valid promo must be applied. seed={$seed}");
                    $this->assertSame(
                        $this->kobotoNgn($expectedDiscountKobo),
                        $pricing['discount'],
                        "A valid promo applies its discount, capped at the pre-discount total. seed={$seed}"
                    );
                }

                // All money values must carry exactly 2 decimal places.
                foreach (['tickets_subtotal', 'fnb_subtotal', 'service_charge', 'discount', 'total'] as $field) {
                    $this->assertMatchesRegularExpression(
                        '/^\d+\.\d{2}$/',
                        $pricing[$field],
                        "Money field '{$field}' must be formatted to exactly 2 decimals. seed={$seed}"
                    );
                }
            });
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Create an active, unexpired promo code carrying the given discount (kobo).
     */
    private function makePromo(int $discountKobo): string
    {
        $promo = PromoCode::factory()->active()->create([
            'discount_amount' => $this->kobotoNgn($discountKobo),
        ]);

        return $promo->code;
    }

    /**
     * Format integer kobo to an NGN string with exactly 2 decimal places.
     */
    private function kobotoNgn(int $kobo): string
    {
        return number_format($kobo / 100, 2, '.', '');
    }

    /**
     * Convert an NGN 2-decimal string back to integer kobo.
     */
    private function ngnToKobo(string $ngn): int
    {
        return (int) round(((float) $ngn) * 100);
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 23 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
