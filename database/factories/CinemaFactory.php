<?php

namespace Database\Factories;

use App\Models\Cinema;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Cinema>
 */
class CinemaFactory extends Factory
{
    protected $model = Cinema::class;

    public function definition(): array
    {
        $brands = ['FilmHouse', 'Genesis', 'Silverbird', 'Ozone', 'Viva', 'EbonyLife'];

        return [
            'location_id' => Location::factory(),
            'name'        => $this->faker->randomElement($brands) . ' Cinema ' . $this->faker->bothify('??#'),
        ];
    }

    public function forLocation(Location $location): static
    {
        return $this->state(['location_id' => $location->id]);
    }
}
