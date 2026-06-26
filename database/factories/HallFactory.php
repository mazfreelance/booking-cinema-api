<?php

namespace Database\Factories;

use App\Models\Cinema;
use App\Models\Hall;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Hall>
 */
class HallFactory extends Factory
{
    protected $model = Hall::class;

    public function definition(): array
    {
        $formats = ['Standard', 'IMAX', '4DX', 'Dolby Atmos', 'VIP', 'ScreenX'];

        return [
            'cinema_id'     => Cinema::factory(),
            'name'          => 'Hall ' . $this->faker->numberBetween(1, 20),
            'screen_format' => $this->faker->randomElement($formats),
        ];
    }

    public function forCinema(Cinema $cinema): static
    {
        return $this->state(['cinema_id' => $cinema->id]);
    }

    public function imax(): static
    {
        return $this->state(['screen_format' => 'IMAX']);
    }

    public function standard(): static
    {
        return $this->state(['screen_format' => 'Standard']);
    }
}
