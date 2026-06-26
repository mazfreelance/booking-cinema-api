<?php

namespace App\Models;

use App\Enums\MovieCategory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Movie extends Model
{
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'title',
        'genres',
        'release_date',
        'age_rating',
        'duration_minutes',
        'aggregate_rating',
        'review_count',
        'trailer_ref',
        'synopsis',
        'cast',
        'director',
        'writers',
        'category',
        'poster_ref',
    ];

    protected function casts(): array
    {
        return [
            'genres'           => 'array',
            'cast'             => 'array',
            'writers'          => 'array',
            'category'         => MovieCategory::class,
            'aggregate_rating' => 'decimal:1',
            'release_date'     => 'date',
        ];
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function showtimes(): HasMany
    {
        return $this->hasMany(Showtime::class);
    }
}
