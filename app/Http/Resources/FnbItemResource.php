<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms an FnbItem model into the catalog representation.
 *
 * Fields returned:
 *   - id          — unique FNB item identifier (UUID)
 *   - name        — item name (1–100 characters)
 *   - description — item description (0–500 characters)
 *   - price       — price in NGN formatted to exactly 2 decimal places
 */
class FnbItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'description' => $this->description,
            'price'       => number_format((float) $this->price, 2, '.', ''),
        ];
    }
}
