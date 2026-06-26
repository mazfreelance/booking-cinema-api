<?php

namespace App\Http\Resources;

use App\Enums\SeatStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a SeatStatus model (with its related Seat) into the seating-plan
 * seat representation.
 *
 * The resource accepts an optional `$overlayStatus` constructor argument. When
 * provided, it replaces the DB-persisted status with the live Redis-derived
 * status (LOCKED) — implementing the merge rule from design.md (R5).
 *
 * Fields returned:
 *   - seat_id       — UUID of the seat
 *   - row_letter    — row label (e.g. "A")
 *   - column_number — column position (integer)
 *   - price         — seat price in NGN to 2 decimal places
 *   - status        — one of AVAILABLE | LOCKED | BOOKED | UNAVAILABLE
 */
class SeatingPlanResource extends JsonResource
{
    /**
     * @param  mixed                $resource      SeatStatus model instance.
     * @param  SeatStatusEnum|null  $overlayStatus When non-null, overrides the DB status.
     */
    public function __construct(mixed $resource, private readonly ?SeatStatusEnum $overlayStatus = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $effectiveStatus = $this->overlayStatus ?? $this->status;

        return [
            'seat_id'       => $this->seat_id,
            'row_letter'    => $this->seat->row_letter,
            'column_number' => $this->seat->column_number,
            'price'         => number_format((float) $this->price, 2, '.', ''),
            'status'        => $effectiveStatus->value,
        ];
    }
}
