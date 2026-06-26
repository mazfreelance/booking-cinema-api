<?php

namespace Database\Factories;

use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Location>
 */
class LocationFactory extends Factory
{
    protected $model = Location::class;

    public function definition(): array
    {
        $cities = [
            'Lagos', 'Abuja', 'Port Harcourt', 'Kano', 'Ibadan',
            'Benin City', 'Kaduna', 'Enugu', 'Owerri', 'Calabar',
        ];

        // Combine a base city with a unique numeric suffix so the factory can
        // produce effectively unlimited distinct location names. Using a hard
        // unique() pool against ~10 cities exhausts after 10 rows and throws
        // OverflowException under property tests that create many Locations.
        $city = $this->faker->randomElement($cities);

        return [
            'name' => $city.' '.$this->faker->unique()->numberBetween(1, PHP_INT_MAX),
        ];
    }
}
