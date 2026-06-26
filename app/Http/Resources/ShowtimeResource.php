<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Showtime model into the navigation representation.
 *
 * Fields returned:
 *   - showtime_id  — unique showtime identifier (UUID)
 *   - start_time   — ISO 8601 date-time string (UTC)
 *   - ticket_price — price in NGN to 2 decimal places (string)
 */
class ShowtimeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'showtime_id'  => $this->id,
            'start_time'   => $this->start_time->toIso8601String(),
            'ticket_price' => number_format((float) $this->ticket_price, 2, '.', ''),
        ];
    }
}
