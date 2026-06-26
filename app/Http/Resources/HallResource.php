<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Hall model (with min/max seat base_price pre-loaded) into the
 * navigation representation.
 *
 * Fields returned:
 *   - id            — unique hall identifier (UUID)
 *   - name          — hall name
 *   - screen_format — screen format string
 *   - price_range   — { min, max } expressed in NGN to 2 decimal places
 *
 * The resource expects two extra attributes to be set on the model before
 * transformation:
 *   - $hall->price_min  (string|null)
 *   - $hall->price_max  (string|null)
 */
class HallResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $min = $this->price_min !== null ? number_format((float) $this->price_min, 2, '.', '') : '0.00';
        $max = $this->price_max !== null ? number_format((float) $this->price_max, 2, '.', '') : '0.00';

        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'screen_format' => $this->screen_format,
            'price_range'   => [
                'min' => $min,
                'max' => $max,
            ],
        ];
    }
}
