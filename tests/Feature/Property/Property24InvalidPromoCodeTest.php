<?php

/**
 * Task 13.5 – Property test: invalid promo codes are rejected without altering the order.
 *
 * Property 24: Invalid promo codes are rejected without altering the order
 * Feature: cinema-booking-api, Property 24: Invalid promo codes are rejected without altering the order
 * **Validates: Requirements 11.6**
 *
 * For any promo code that is inactive, expired, or unrecognized, POST /v1/orders
 * is rejected with a 422 validation error, all line items are retained unchanged,
 * and no discount / order is persisted.
 *
 * Seat ownership requires a live Redis lock owned by the requester, so this test
 * runs against a real Redis instance and is skipped automatically when Redis is
 * unavailable (same approach as the Property 13/18 lock tests).
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Property;

use App\Enums\SeatStatusEnum;
use App\Models\Order;
use App\Models\OrderLineItem;
use App\Models\PromoCode;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 24: Invalid promo codes are rejected without altering the order
 * Validates: Requirements 11.6
 *
 * @group cinema-booking-api
 */
class Property24InvalidPromoCodeTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    private const CATEGORY_INACTIVE     = 0;
    private const CATEGORY_EXPIRED       = 1;
    private const CATEGORY_UNRECOGNIZED = 2;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->checkRedisAvailability();
    }

    /**
     * Property 24: For any invalid promo code (inactive, expired, or unrecognized)
     * supplied against a fully owned set of locked seats, POST /v1/orders:
     * - returns HTTP 422 with the validation error envelope;
     *   - persists no Order and no OrderLineItem (line items retained unchanged);
     *   - applies no discount.
     *
     * Feature: cinema-booking-api, Property 24: Invalid promo codes are rejected without altering the order
     * **Validates: Requirements 11.6**
     */
    public function test_invalid_promo_code_is_rejected_without_altering_the_order(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 1_000_000),
                Generators::choose(0, 2), // promo category: inactive | expired | unrecognized
            )
            ->then(function (int $seed, int $category) use ($lockService, $showtime, $hall) {
                // Fresh seat state per iteration.
                SeatStatus::where('showtime_id', $showtime->id)->delete();
                Seat::where('hall_id', $hall->id)->delete();

                $customerId = "customer-{$seed}";
                $seat       = Seat::factory()->forHall($hall)->create();

                // The seat is LOCKED in the durable store and live-locked in Redis
                // by the requesting customer, so the ownership gate passes and the
                // flow reaches promo resolution.
                SeatStatus::factory()
                    ->forShowtime($showtime)
                    ->forSeat($seat)
                    ->locked()
                    ->create();

                $lockKey = $lockService->lockKey($showtime->id, $seat->id);
                Redis::set($lockKey, json_encode([
                    'customer_id' => $customerId,
                    'lock_token'  => (string) Str::uuid(),
                    'showtime_id' => $showtime->id,
                    'seat_id'     => $seat->id,
                ]), 'PX', 120_000);

                // Build an invalid promo code in the chosen category.
                $promoCode = $this->makeInvalidPromoCode($category, $seed);

                // Baseline: no orders / line items exist before the request.
                $ordersBefore    = Order::count();
                $lineItemsBefore = OrderLineItem::count();

                // --- Act ---
                $response = $this->withToken($customerId)
                    ->postJson('/api/v1/orders', [
                        'showtime_id' => $showtime->id,
                        'seat_ids'    => [$seat->id],
                        'promo_code'  => $promoCode,
                    ]);

                // invalid promo => 422 validation error.
                $response->assertStatus(422);
                $this->assertSame(
                    'validation',
                    $response->json('error.category'),
                    "Invalid promo code must yield a validation-category error (category={$category})"
                );
                $this->assertSame(
                    'VALIDATION_ERROR',
                    $response->json('error.code'),
                    "Invalid promo code must yield VALIDATION_ERROR (category={$category})"
                );

                // No order summary / total is returned on the error path.
                $this->assertNull(
                    $response->json('data'),
                    'No order data must be returned when the promo code is invalid'
                );

                // line items retained unchanged: nothing was persisted.
                $this->assertSame(
                    $ordersBefore,
                    Order::count(),
                    "No Order must be persisted for an invalid promo code (category={$category})"
                );
                $this->assertSame(
                    $lineItemsBefore,
                    OrderLineItem::count(),
                    "No OrderLineItem must be persisted for an invalid promo code (category={$category})"
                );

                // no discount applied: no order references any promo code.
                $this->assertSame(
                    0,
                    Order::whereNotNull('promo_code_id')->count(),
                    "No discount/promo association must be persisted (category={$category})"
                );
            });
    }

    /**
     * Create an invalid promo code for the given category and return its code
     * string. For the "unrecognized" category no row is created and a random
     * code guaranteed not to exist is returned.
     */
    private function makeInvalidPromoCode(int $category, int $seed): string
    {
        return match ($category) {
            self::CATEGORY_INACTIVE => PromoCode::factory()->inactive()->create([
                'code' => "INACTIVE-{$seed}",
            ])->code,

            self::CATEGORY_EXPIRED => PromoCode::factory()->create([
                'code'       => "EXPIRED-{$seed}",
                'active'     => true,
                'expires_at' => Carbon::now()->subDays(1),
            ])->code,

            default => $this->unrecognizedCode($seed),
        };
    }

    /**
     * Produce a code that is guaranteed not to exist in the promo_codes table.
     */
    private function unrecognizedCode(int $seed): string
    {
        $code = "UNKNOWN-{$seed}-" . strtoupper(Str::random(8));

        // Defensive: ensure no collision with any persisted promo code.
        while (PromoCode::where('code', $code)->exists()) {
            $code = "UNKNOWN-{$seed}-" . strtoupper(Str::random(8));
        }

        return $code;
    }

    private function checkRedisAvailability(): void
    {
        try {
            Redis::ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                'Real Redis required for Property 24 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
