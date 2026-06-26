<?php

namespace Database\Factories;

use App\Enums\FnbCategory;
use App\Models\FnbItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FnbItem>
 */
class FnbItemFactory extends Factory
{
    protected $model = FnbItem::class;

    public function definition(): array
    {
        return [
            'name'        => $this->faker->words(rand(2, 4), true),
            'description' => $this->faker->sentence(rand(5, 15)),
            'price'       => $this->faker->randomFloat(2, 500.00, 5000.00),
            'category'    => $this->faker->randomElement(FnbCategory::cases()),
            'available'   => true,
        ];
    }

    public function combo(): static
    {
        return $this->state(['category' => FnbCategory::Combo]);
    }

    public function foodSnacks(): static
    {
        return $this->state(['category' => FnbCategory::FoodSnacks]);
    }

    public function beverages(): static
    {
        return $this->state(['category' => FnbCategory::Beverages]);
    }

    public function unavailable(): static
    {
        return $this->state(['available' => false]);
    }
}
