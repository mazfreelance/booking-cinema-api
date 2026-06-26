<?php

namespace Database\Seeders;

use App\Models\PromoCode;
use Illuminate\Database\Seeder;

class PromoCodeSeeder extends Seeder
{
    public function run(): void
    {
        // Active promo — valid now and in the future
        PromoCode::factory()->active()->create([
            'code'            => 'CINEMA2025',
            'discount_amount' => 500.00,
        ]);

        // Expired promo — was active, but expiry date is in the past
        PromoCode::factory()->expired()->create([
            'code'            => 'OLDPROMO',
            'discount_amount' => 300.00,
        ]);

        // Inactive promo — deactivated regardless of expiry
        PromoCode::factory()->inactive()->create([
            'code'            => 'DISABLED',
            'discount_amount' => 1000.00,
        ]);
    }
}
