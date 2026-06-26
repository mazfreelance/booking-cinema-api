<?php

namespace Database\Factories;

use App\Models\PromoCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PromoCode>
 */
class PromoCodeFactory extends Factory
{
    protected $model = PromoCode::class;

    public function definition(): array
    {
        return [
            'code'            => strtoupper(Str::random(8)),
            'discount_amount' => $this->faker->randomFloat(2, 200.00, 2000.00),
            'active'          => true,
            'expires_at'      => $this->faker->dateTimeBetween('+1 day', '+1 year'),
        ];
    }

    public function active(): static
    {
        return $this->state([
            'active'     => true,
            'expires_at' => $this->faker->dateTimeBetween('+1 day', '+1 year'),
        ]);
    }

    public function expired(): static
    {
        return $this->state([
            'active'     => true,
            'expires_at' => $this->faker->dateTimeBetween('-1 year', '-1 day'),
        ]);
    }

    public function inactive(): static
    {
        return $this->state([
            'active'     => false,
            'expires_at' => $this->faker->dateTimeBetween('+1 day', '+1 year'),
        ]);
    }
}
