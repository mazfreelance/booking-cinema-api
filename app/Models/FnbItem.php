<?php

namespace App\Models;

use App\Enums\FnbCategory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FnbItem extends Model
{
    use HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'fnb_items';

    protected $fillable = [
        'name',
        'description',
        'price',
        'category',
        'available',
    ];

    protected function casts(): array
    {
        return [
            'category'  => FnbCategory::class,
            'price'     => 'decimal:2',
            'available' => 'boolean',
        ];
    }

    public function orderLineItems(): HasMany
    {
        return $this->hasMany(OrderLineItem::class, 'ref_id');
    }
}
