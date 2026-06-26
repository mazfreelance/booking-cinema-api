<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Movie model into the slim catalog representation.
 *
 * Fields returned:
 *   - id         — unique movie identifier (UUID)
 *   - title      — non-empty movie title (1–200 characters)
 *   - poster_ref — poster reference URL
 */
class MovieListResource extends JsonResource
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
