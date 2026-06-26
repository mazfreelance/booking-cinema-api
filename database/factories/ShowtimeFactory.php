<?php

namespace Database\Factories;

use App\Models\Hall;
use App\Models\Movie;
use App\Models\Showtime;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Showtime>
 */
class ShowtimeFactory extends Factory
{
    protected $model = Showtime::class;

    public function definition(): array
    {
        $startTime = $this->faker->dateTimeBetween('now', '+30 days');
        $duration  = $this->faker->numberBetween(90, 180);
        $endTime   = (clone $startTime)->modify("+{$duration} minutes");

        return [
            'movie_id'     => Movie::factory(),
            'hall_id'      => Hall::factory(),
            'start_time'   => $startTime,
            'end_time'     => $endTime,
            'ticket_price' => $this->faker->randomFloat(2, 1500.00, 8000.00),
        ];
    }

    public function forMovie(Movie $movie): static
    {
        return $this->state(['movie_id' => $movie->id]);
    }

    public function forHall(Hall $hall): static
    {
        return $this->state(['hall_id' => $hall->id]);
    }

    public function past(): static
    {
        return $this->state(function () {
            $startTime = $this->faker->dateTimeBetween('-30 days', '-1 day');
            $duration  = $this->faker->numberBetween(90, 180);
            $endTime   = (clone $startTime)->modify("+{$duration} minutes");

            return [
                'start_time' => $startTime,
                'end_time'   => $endTime,
            ];
        });
    }
}
