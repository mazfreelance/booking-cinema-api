<?php

namespace App\Models;

use App\Enums\SeatStatusEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeatStatus extends Model
{
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    /** seat_status has only updated_at, no created_at */
    public $timestamps = false;

    protected $table = 'seat_status';

    protected $fillable = [
        'showtime_id',
        'seat_id',
        'status',
        'price',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status'     => SeatStatusEnum::class,
            'price'      => 'decimal:2',
            'updated_at' => 'datetime',
        ];
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(Showtime::class);
    }

    public function seat(): BelongsTo
    {
        return $this->belongsTo(Seat::class);
    }
}
