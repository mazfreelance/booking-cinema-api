<?php

/**
 * Task 13.3 – Property test: order line items mirror the requested seats and FNB items.
 *
 * Property 22: Order line items mirror the requested seats and FNB items
 * Feature: cinema-booking-api, Property 22: Order line items mirror the requested seats and FNB items
 * **Validates: Requirements 11.1**
 *
 * Seat ownership is enforced by live Redis locks owned by the requesting customer
 * (OrderService::assemble -> LockService::getLockPayload). These tests therefore run
 * against a **real Redis** instance (same approach as Property 13/18) and are skipped
 * automatically when Redis is unavailable.
 *
 * @group cinema-booking-api
 */

namespace Tests\Feature\Order;

use App\Models\FnbItem;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use App\Services\LockService;
use App\Services\OrderService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Feature: cinema-booking-api, Property 22: Order line items mirror the requested seats and FNB items
 * Validates: Requirements 11.1
 *
 * @group cinema-booking-api
 */
class Property22OrderLineItemsTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $this->checkRedisAvailability();
    }

    /**
     * Property 22 (service layer): For any requested set of locked seats and FNB selections,
     * OrderService::assemble() returns line_items containing:
     *   - exactly one TICKET line per requested seat (ref_id == seat_id, quantity == 1),
     *   - exactly one FNB line per FNB selection (ref_id == fnb_item_id),
     * and every line carries an integer quantity in [1, 99], a unit price formatted to
     * exactly 2 decimals, and amount == quantity × unit_price (to 2 decimals).
     *
     * Feature: cinema-booking-api, Property 22: Order line items mirror the requested seats and FNB items
     * **Validates: Requirements 11.1**
     */
    public function test_assembled_line_items_mirror_seats_and_fnb_at_service_layer(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);
        $orderService = app(OrderService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                // Number of ticket seats (1–6) — at least one is required.
                Generators::choose(1, 6),
                // Number of distinct FNB selections (0–4).
                Generators::choose(0, 4),
                // Seed used to derive per-selection quantities deterministically.
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $fnbCount, int $seed) use (
                $lockService,
                $orderService,
                $showtime,
                $hall,
            ) {
                $customerId = "customer-{$seed}";

                [$seatIds, $fnbInput] = $this->seedScenario(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $fnbCount,
                    $seed,
                );

                $summary = $orderService->assemble(
                    $showtime->id,
                    $seatIds,
                    $fnbInput,
                    null,
                    $customerId,
                );

                $this->assertLineItemsMirror($summary['line_items'], $seatIds, $fnbInput);

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    /**
     * Property 22 (HTTP layer): POST /api/v1/orders returns HTTP 201 and a line_items
     * collection that mirrors the requested seats and FNB selections, with the same
     * per-line guarantees (quantity 1–99, 2-decimal unit price, amount == qty × unit price).
     *
     * Feature: cinema-booking-api, Property 22: Order line items mirror the requested seats and FNB items
     * **Validates: Requirements 11.1**
     */
    public function test_order_endpoint_returns_line_items_mirroring_seats_and_fnb(): void
    {
        $showtime    = Showtime::factory()->create();
        $hall        = $showtime->hall;
        $lockService = app(LockService::class);

        $this
            ->limitTo(erisRepeat())
            ->forAll(
                Generators::choose(1, 6),
                Generators::choose(0, 4),
                Generators::choose(1, 1_000_000),
            )
            ->then(function (int $seatCount, int $fnbCount, int $seed) use (
                $lockService,
                $showtime,
                $hall,
            ) {
                $customerId = "customer-{$seed}";

                [$seatIds, $fnbInput] = $this->seedScenario(
                    $lockService,
                    $showtime,
                    $hall,
                    $customerId,
                    $seatCount,
                    $fnbCount,
                    $seed,
                );

                $response = $this->withToken($customerId)->postJson('/api/v1/orders', [
                    'showtime_id' => $showtime->id,
                    'seat_ids'    => $seatIds,
                    'fnb'         => $fnbInput,
                ]);

                $response->assertStatus(201);

                $this->assertLineItemsMirror($response->json('data.line_items'), $seatIds, $fnbInput);

                $this->clearLocks($lockService, $showtime->id, $seatIds);
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Build a clean per-iteration scenario: distinct AVAILABLE seats with live Redis
     * locks owned by $customerId, plus distinct FNB items with quantities in [1, 99].
     *
     * @return array{0: array<int, string>, 1: array<int, array{fnb_item_id: string, quantity: int}>}
     */
    private function seedScenario(
        LockService $lockService,
        Showtime $showtime,
        $hall,
        string $customerId,
        int $seatCount,
        int $fnbCount,
        int $seed,
    ): array {
        // Reset per-iteration state so generated cases stay independent.
        SeatStatus::where('showtime_id', $showtime->id)->delete();
        Seat::where('hall_id', $hall->id)->delete();
        FnbItem::query()->delete();

        // --- Seats: distinct positions, AVAILABLE status, live lock owned by customer ---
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
                ->create();

            // Clear any stale key then acquire a real lock owned by this customer.
            Redis::del($lockService->lockKey($showtime->id, $seat->id));
            $acquired = $lockService->acquire($showtime->id, $seat->id, $customerId);

            $this->assertIsArray(
                $acquired,
                "Failed to acquire a live lock for seat {$seat->id}: " . print_r($acquired, true),
            );

            $seatIds[] = $seat->id;
        }

        // --- FNB: distinct items, one selection each, quantity derived from the seed ---
        $fnbInput = [];
        for ($j = 0; $j < $fnbCount; $j++) {
            $item     = FnbItem::factory()->create();
            $quantity = (intdiv($seed, ($j + 1) * 7) % 99) + 1; // deterministic in [1, 99]

            $fnbInput[] = [
                'fnb_item_id' => $item->id,
                'quantity'    => $quantity,
            ];
        }

        return [$seatIds, $fnbInput];
    }

    /**
     * Assert the assembled line items mirror exactly the requested seats and FNB selections.
     *
     * @param  array<int, array<string, mixed>>                          $lineItems
     * @param  array<int, string>                                        $seatIds
     * @param  array<int, array{fnb_item_id: string, quantity: int}>     $fnbInput
     */
    private function assertLineItemsMirror(array $lineItems, array $seatIds, array $fnbInput): void
    {
        $ticketLines = array_values(array_filter($lineItems, fn ($l) => $l['kind'] === 'TICKET'));
        $fnbLines    = array_values(array_filter($lineItems, fn ($l) => $l['kind'] === 'FNB'));

        // exactly one TICKET line per requested seat, and one FNB line per selection.
        $this->assertCount(
            count($seatIds),
            $ticketLines,
            sprintf('Expected %d TICKET lines, got %d.', count($seatIds), count($ticketLines)),
        );
        $this->assertCount(
            count($fnbInput),
            $fnbLines,
            sprintf('Expected %d FNB lines, got %d.', count($fnbInput), count($fnbLines)),
        );

        // The total line count must equal seats + fnb selections (no extras).
        $this->assertCount(
            count($seatIds) + count($fnbInput),
            $lineItems,
            'Line item count must equal the number of seats plus FNB selections.',
        );

        // Every requested seat appears exactly once as a TICKET ref_id (quantity 1).
        $ticketRefs = array_map(fn ($l) => $l['ref_id'], $ticketLines);
        sort($ticketRefs);
        $expectedSeatRefs = $seatIds;
        sort($expectedSeatRefs);
        $this->assertSame(
            $expectedSeatRefs,
            $ticketRefs,
            'TICKET line ref_ids must mirror exactly the requested seat ids (one each).',
        );

        foreach ($ticketLines as $line) {
            $this->assertSame(1, $line['quantity'], 'Each TICKET line must have quantity 1.');
            $this->assertLineQuantityAndMoney($line);
        }

        // FNB lines must mirror the selections in order (ref_id + quantity), one each.
        foreach ($fnbInput as $index => $selection) {
            $line = $fnbLines[$index];

            $this->assertSame(
                $selection['fnb_item_id'],
                $line['ref_id'],
                'FNB line ref_id must mirror the requested fnb_item_id.',
            );
            $this->assertSame(
                $selection['quantity'],
                $line['quantity'],
                'FNB line quantity must mirror the requested quantity.',
            );
            $this->assertLineQuantityAndMoney($line);
        }
    }

    /**
     * Assert a single line item satisfies the per-line invariants:
     *   - integer quantity in [1, 99],
     *   - unit_price formatted to exactly 2 decimals,
     *   - amount == quantity × unit_price (to 2 decimals).
     *
     * @param  array<string, mixed> $line
     */
    private function assertLineQuantityAndMoney(array $line): void
    {
        $quantity = $line['quantity'];

        $this->assertIsInt($quantity, 'Line quantity must be an integer.');
        $this->assertGreaterThanOrEqual(1, $quantity, 'Line quantity must be >= 1.');
        $this->assertLessThanOrEqual(99, $quantity, 'Line quantity must be <= 99.');

        $this->assertMatchesRegularExpression(
            '/^\d+\.\d{2}$/',
            (string) $line['unit_price'],
            "unit_price must be formatted to exactly 2 decimals, got: {$line['unit_price']}",
        );
        $this->assertMatchesRegularExpression(
            '/^\d+\.\d{2}$/',
            (string) $line['amount'],
            "amount must be formatted to exactly 2 decimals, got: {$line['amount']}",
        );

        // amount == quantity × unit_price, computed in integer minor units to avoid drift.
        $unitKobo       = (int) round(((float) $line['unit_price']) * 100);
        $expectedAmount = number_format(($unitKobo * $quantity) / 100, 2, '.', '');

        $this->assertSame(
            $expectedAmount,
            (string) $line['amount'],
            sprintf(
                'amount (%s) must equal quantity (%d) × unit_price (%s) = %s.',
                $line['amount'],
                $quantity,
                $line['unit_price'],
                $expectedAmount,
            ),
        );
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
                'Real Redis required for Property 22 but is unavailable: ' . $e->getMessage(),
            );
        }
    }
}
