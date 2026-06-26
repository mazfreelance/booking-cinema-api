<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Movie model into the search result representation.
 *
 * Fields returned:
 *   - id         — unique movie identifier (UUID)
 *   - title      — movie title (used for substring matching)
 *   - poster_ref — poster reference URL
 */
class SearchMovieResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'title'      => $this->title,
            'poster_ref' => $this->poster_ref,
        ];
    }
}
