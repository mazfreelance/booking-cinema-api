<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    /** Review has only created_at, no updated_at */
    public $timestamps = false;

    protected $fillable = [
        'movie_id',
        'stars',
        'title',
        'body',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'stars'      => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class);
    }
}
