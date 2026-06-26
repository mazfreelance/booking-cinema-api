<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\FnbItem;
use App\Models\Order;
use App\Models\OrderLineItem;
use App\Models\PromoCode;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Order assembly and pricing (R11).
 *
 * Assembles a priced order summary from a set of seats the requesting customer
 * has live-locked plus optional FNB items, applying the service charge and a
 * validated promo code. All arithmetic is performed in integer minor units
 * (kobo) to avoid floating-point drift, then formatted to 2 decimal places on
 * output.
 *
 * Pricing formula (design.md – Order Assembly and Pricing):
 *   preDiscount = ticketsSubtotal + fnbSubtotal + serviceCharge
 *   discount    = min(promoDiscount, preDiscount)   // clamp so total >= 0
 *   total       = preDiscount - discount
 *
 */
class OrderService
{
    public function __construct(private readonly LockService $lockService) {}

    /**
     * Assemble and persist a priced order for the requesting customer.
     *
     * @param  string                                          $showtimeId  UUID of the showtime
     * @param  array<int, string>                              $seatIds     Seat UUIDs to ticket
     * @param  array<int, array{fnb_item_id: string, quantity: int}> $fnbInput    Selected FNB items
     * @param  string|null                                     $promoCode   Optional promo code
     * @param  string                                          $customerId  Lock-owning customer identity
     * @return array<string, mixed>                            The assembled order summary
     *
     * @throws ValidationException empty seat set, malformed FNB qty, or invalid promo
     * @throws ConflictException one or more seats are not locked by the requester
     */
    public function assemble(
        string $showtimeId,
        array $seatIds,
        array $fnbInput,
        ?string $promoCode,
        string $customerId,
    ): array {
        // at least one ticket seat is required.
        if ($seatIds === []) {
            throw new ValidationException(
                'At least one ticket seat is required to assemble an order.',
                ['seat_ids' => 'At least one seat must be selected.'],
            );
        }

        $showtime = Showtime::with('hall.cinema.location')->find($showtimeId);

        if ($showtime === null) {
            throw new NotFoundException('Showtime not found.');
        }

        // ownership gate: every seat must be live-locked by this customer.
        $this->assertSeatsOwnedByCustomer($showtimeId, $seatIds, $customerId);

        // build ticket and FNB line items.
        [$ticketLines, $ticketsSubtotalKobo] = $this->buildTicketLines($showtimeId, $seatIds);
        [$fnbLines, $fnbSubtotalKobo]         = $this->buildFnbLines($fnbInput);

        // resolve and validate any supplied promo code.
        [$promo, $promoDiscountKobo] = $this->resolvePromo($promoCode);

        // compute the total in kobo, clamping discount so total >= 0.
        $serviceChargeKobo = $this->serviceChargeKobo();
        $preDiscountKobo   = $ticketsSubtotalKobo + $fnbSubtotalKobo + $serviceChargeKobo;
        $discountKobo      = min($promoDiscountKobo, $preDiscountKobo);
        $totalKobo         = $preDiscountKobo - $discountKobo;

        // Persist the order and its line items atomically.
        $order = DB::transaction(function () use (
            $showtimeId,
            $customerId,
            $promo,
            $serviceChargeKobo,
            $discountKobo,
            $totalKobo,
            $ticketLines,
            $fnbLines,
        ): Order {
            $order = Order::create([
                'showtime_id'     => $showtimeId,
                'customer_id'     => $customerId,
                'promo_code_id'   => $promo?->id,
                'service_charge'  => $this->fromKobo($serviceChargeKobo),
                'discount_amount' => $this->fromKobo($discountKobo),
                'total'           => $this->fromKobo($totalKobo),
                'status'          => OrderStatus::Pending,
            ]);

            foreach ([...$ticketLines, ...$fnbLines] as $line) {
                OrderLineItem::create([
                    'order_id'   => $order->id,
                    'kind'       => $line['kind'],
                    'ref_id'     => $line['ref_id'],
                    'quantity'   => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'amount'     => $line['amount'],
                ]);
            }

            return $order;
        });

        return [
            'order_id'   => $order->id,
            'status'     => $order->status->value,
            'showtime'   => $this->showtimeDetails($showtime, $seatIds),
            'line_items' => [...$ticketLines, ...$fnbLines],
            'pricing'    => [
                'tickets_subtotal' => $this->fromKobo($ticketsSubtotalKobo),
                'fnb_subtotal'     => $this->fromKobo($fnbSubtotalKobo),
                'service_charge'   => $this->fromKobo($serviceChargeKobo),
                'discount'         => $this->fromKobo($discountKobo),
                'total'            => $this->fromKobo($totalKobo),
            ],
            'promo_code' => $promo?->code,
        ];
    }

    // -------------------------------------------------------------------------
    // Ownership gate
    // -------------------------------------------------------------------------

    /**
     * Verify that every seat is currently locked by the requesting customer.
     * Throws a 409 conflict listing the conflicting seats when any seat is not
     * owned by the requester, without returning an order total.
     *
     * @param  array<int, string> $seatIds
     *
     * @throws ConflictException
     */
    private function assertSeatsOwnedByCustomer(string $showtimeId, array $seatIds, string $customerId): void
    {
        $conflicting = [];

        foreach ($seatIds as $seatId) {
            $payload = $this->lockService->getLockPayload($showtimeId, $seatId);

            if ($payload === null || ($payload['customer_id'] ?? null) !== $customerId) {
                $conflicting[] = $seatId;
            }
        }

        if ($conflicting !== []) {
            throw new ConflictException(
                'One or more seats are not locked by the requesting customer.',
                ['conflicting_seats' => array_values($conflicting)],
            );
        }
    }

    // -------------------------------------------------------------------------
    // Line items
    // -------------------------------------------------------------------------

    /**
     * Build one TICKET line per seat, priced from the showtime seat status.
     *
     * @param  array<int, string> $seatIds
     * @return array{0: array<int, array<string, mixed>>, 1: int}  [lines, subtotalKobo]
     */
    private function buildTicketLines(string $showtimeId, array $seatIds): array
    {
        $statuses = SeatStatus::with('seat')
            ->where('showtime_id', $showtimeId)
            ->whereIn('seat_id', $seatIds)
            ->get()
            ->keyBy('seat_id');

        $lines        = [];
        $subtotalKobo = 0;

        foreach ($seatIds as $seatId) {
            $status   = $statuses->get($seatId);
            $unitKobo = $this->toKobo($status?->price ?? $status?->seat?->base_price ?? '0');
            $seat     = $status?->seat;

            $subtotalKobo += $unitKobo;

            $lines[] = [
                'kind'        => 'TICKET',
                'ref_id'      => $seatId,
                'description' => $seat
                    ? "Seat {$seat->row_letter}{$seat->column_number}"
                    : 'Seat',
                'quantity'    => 1,
                'unit_price'  => $this->fromKobo($unitKobo),
                'amount'      => $this->fromKobo($unitKobo),
            ];
        }

        return [$lines, $subtotalKobo];
    }

    /**
     * Build one FNB line per selected item, validating quantity 1–99.
     *
     * @param  array<int, array{fnb_item_id: string, quantity: int}> $fnbInput
     * @return array{0: array<int, array<string, mixed>>, 1: int}  [lines, subtotalKobo]
     *
     * @throws ValidationException  unknown item or out-of-range quantity
     */
    private function buildFnbLines(array $fnbInput): array
    {
        if ($fnbInput === []) {
            return [[], 0];
        }

        $itemIds = array_values(array_unique(array_map(
            static fn (array $row) => $row['fnb_item_id'],
            $fnbInput,
        )));

        $items = FnbItem::whereIn('id', $itemIds)->get()->keyBy('id');

        $lines        = [];
        $subtotalKobo = 0;

        foreach ($fnbInput as $row) {
            $itemId   = $row['fnb_item_id'];
            $quantity = (int) $row['quantity'];

            // quantity is an integer from 1 to 99.
            if ($quantity < 1 || $quantity > 99) {
                throw new ValidationException(
                    'FNB item quantity must be an integer between 1 and 99.',
                    ['fnb' => "Quantity for item {$itemId} must be between 1 and 99."],
                );
            }

            $item = $items->get($itemId);

            if ($item === null) {
                throw new ValidationException(
                    'One or more selected FNB items could not be found.',
                    ['fnb' => "FNB item {$itemId} does not exist."],
                );
            }

            $unitKobo   = $this->toKobo($item->price);
            $amountKobo = $unitKobo * $quantity;

            $subtotalKobo += $amountKobo;

            $lines[] = [
                'kind'        => 'FNB',
                'ref_id'      => $itemId,
                'description' => $item->name,
                'quantity'    => $quantity,
                'unit_price'  => $this->fromKobo($unitKobo),
                'amount'      => $this->fromKobo($amountKobo),
            ];
        }

        return [$lines, $subtotalKobo];
    }

    // -------------------------------------------------------------------------
    // Promo
    // -------------------------------------------------------------------------

    /**
     * Resolve a supplied promo code, validating it is active, unexpired, and
     * applicable. Returns [PromoCode|null, discountKobo].
     *
     * @return array{0: PromoCode|null, 1: int}
     *
     * @throws ValidationException  the promo code is inactive, expired, or unrecognized
     */
    private function resolvePromo(?string $promoCode): array
    {
        if ($promoCode === null || trim($promoCode) === '') {
            return [null, 0];
        }

        $promo = PromoCode::where('code', $promoCode)->first();

        $isValid = $promo !== null
            && $promo->active
            && ($promo->expires_at === null || $promo->expires_at->greaterThan(Carbon::now()));

        if (! $isValid) {
            // invalid promo: reject, retain line items, apply no discount.
            throw new ValidationException(
                'The supplied promo code is invalid.',
                ['promo_code' => 'The promo code is inactive, expired, or unrecognized.'],
            );
        }

        return [$promo, $this->toKobo($promo->discount_amount)];
    }

    // -------------------------------------------------------------------------
    // Showtime details
    // -------------------------------------------------------------------------

    /**
     * Build the showtime details block: screen format, cinema, location, date,
     * selected seats, start and end time.
     *
     * @param  array<int, string> $seatIds
     * @return array<string, mixed>
     */
    private function showtimeDetails(Showtime $showtime, array $seatIds): array
    {
        $hall     = $showtime->hall;
        $cinema   = $hall?->cinema;
        $location = $cinema?->location;

        $seats = Seat::whereIn('id', $seatIds)->get()->keyBy('id');

        $selectedSeats = array_map(static function (string $seatId) use ($seats) {
            $seat = $seats->get($seatId);

            return [
                'seat_id'       => $seatId,
                'row_letter'    => $seat?->row_letter,
                'column_number' => $seat?->column_number,
                'label'         => $seat ? "{$seat->row_letter}{$seat->column_number}" : null,
            ];
        }, array_values($seatIds));

        return [
            'showtime_id'   => $showtime->id,
            'screen_format' => $hall?->screen_format,
            'cinema'        => $cinema?->name,
            'location'      => $location?->name,
            'date'          => $showtime->start_time?->toDateString(),
            'start_time'    => $showtime->start_time?->toIso8601String(),
            'end_time'      => $showtime->end_time?->toIso8601String(),
            'seats'         => $selectedSeats,
        ];
    }

    // -------------------------------------------------------------------------
    // Money helpers (integer minor-unit / kobo math)
    // -------------------------------------------------------------------------

    /**
     * Convert an NGN amount (string or numeric, 2 decimals) to integer kobo.
     */
    private function toKobo(string|float|int $ngn): int
    {
        return (int) round(((float) $ngn) * 100);
    }

    /**
     * Format integer kobo back to an NGN string with exactly 2 decimal places.
     */
    private function fromKobo(int $kobo): string
    {
        return number_format($kobo / 100, 2, '.', '');
    }

    /**
     * The configured per-order service charge, in kobo.
     */
    private function serviceChargeKobo(): int
    {
        return (int) config('cinema-booking.service_charge_kobo', 0);
    }
}
