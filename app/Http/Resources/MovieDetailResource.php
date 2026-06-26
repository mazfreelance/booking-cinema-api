<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transforms a Movie model into the full detail representation.
 *
 * Fields returned:
 *   - id               — UUID
 *   - title            — 1–200 characters
 *   - genres           — array of genre strings
 *   - release_date     — ISO 8601 date (YYYY-MM-DD)
 *   - age_rating       — e.g. "PG-13"
 *   - duration_minutes — integer
 *   - aggregate_rating — float 0.0–5.0
 *   - review_count     — integer
 *   - trailer_ref      — non-empty string reference
 *   - synopsis         — text
 *   - cast             — array of actor name strings
 *   - director         — string
 *   - writers          — array of writer name strings
 */
class MovieDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'title'            => $this->title,
            'genres'           => $this->genres,
            'release_date'     => $this->release_date?->format('Y-m-d'),
            'age_rating'       => $this->age_rating,
            'duration_minutes' => $this->duration_minutes,
            'aggregate_rating' => (float) $this->aggregate_rating,
            'review_count'     => $this->review_count,
            'trailer_ref'      => $this->trailer_ref,
            'synopsis'         => $this->synopsis,
            'cast'             => $this->cast,
            'director'         => $this->director,
            'writers'          => $this->writers,
        ];
    }
}
