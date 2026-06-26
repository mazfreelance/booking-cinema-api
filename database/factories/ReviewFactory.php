<?php

namespace Database\Factories;

use App\Models\Movie;
use App\Models\Review;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Review>
 */
class ReviewFactory extends Factory
{
    protected $model = Review::class;

    public function definition(): array
    {
        return [
            'movie_id'   => Movie::factory(),
            'stars'      => $this->faker->numberBetween(1, 5),
            'title'      => $this->faker->sentence(rand(3, 8), false),
            'body'       => $this->faker->paragraphs(rand(1, 3), true),
            'created_at' => $this->faker->dateTimeBetween('-2 years', 'now'),
        ];
    }

    public function forMovie(Movie $movie): static
    {
        return $this->state(['movie_id' => $movie->id]);
    }

    public function stars(int $stars): static
    {
        return $this->state(['stars' => $stars]);
    }

    public function fiveStar(): static
    {
        return $this->state(['stars' => 5]);
    }

    public function oneStar(): static
    {
        return $this->state(['stars' => 1]);
    }
}
