<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Booking extends Model
{
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    /** bookings table has only created_at, no updated_at */
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'booking_reference',
        'total_paid',
        'email_recorded',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'total_paid'     => 'decimal:2',
            'email_recorded' => 'boolean',
            'created_at'     => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
