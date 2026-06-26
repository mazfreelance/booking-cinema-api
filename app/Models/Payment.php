<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    /** payments table has only created_at, no updated_at */
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'method',
        'status',
        'failure_reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'method'     => PaymentMethod::class,
            'status'     => PaymentStatus::class,
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
