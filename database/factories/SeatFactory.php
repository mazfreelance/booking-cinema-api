<?php

namespace Database\Factories;

use App\Models\Hall;
use App\Models\Seat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Seat>
 */
class SeatFactory extends Factory
{
    protected $model = Seat::class;

    public function definition(): array
    {
        return [
            'hall_id'       => Hall::factory(),
            'row_letter'    => $this->faker->randomElement(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H']),
            'column_number' => $this->faker->numberBetween(1, 10),
            'base_price'    => $this->faker->randomFloat(2, 1500.00, 8000.00),
        ];
    }

    public function forHall(Hall $hall): static
    {
        return $this->state(['hall_id' => $hall->id]);
    }

    public function atPosition(string $row, int $column): static
    {
        return $this->state([
            'row_letter'    => $row,
            'column_number' => $column,
        ]);
    }
}
