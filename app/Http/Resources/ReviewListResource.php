<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Review model into the individual review representation.
 *
 * Fields returned:
 *   - id         — UUID
 *   - title      — review title (1–100 characters)
 *   - body       — review body (1–2000 characters)
 *   - stars      — integer 1–5
 *   - created_at — ISO 8601 datetime
 */
class ReviewListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'title'      => $this->title,
            'body'       => $this->body,
            'stars'      => (int) $this->stars,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
