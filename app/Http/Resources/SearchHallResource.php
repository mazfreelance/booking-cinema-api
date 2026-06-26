<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Hall model into the search result representation.
 *
 * Fields returned:
 *   - id            — unique hall identifier (UUID)
 *   - name          — hall name (used for substring matching)
 *   - screen_format — screen format string
 *   - cinema_id     — parent cinema identifier (UUID)
 */
class SearchHallResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'screen_format' => $this->screen_format,
            'cinema_id'     => $this->cinema_id,
        ];
    }
}
