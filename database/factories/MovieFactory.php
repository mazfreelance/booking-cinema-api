<?php

namespace Database\Factories;

use App\Enums\MovieCategory;
use App\Models\Movie;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Movie>
 */
class MovieFactory extends Factory
{
    protected $model = Movie::class;

    public function definition(): array
    {
        $genres = ['Action', 'Comedy', 'Drama', 'Horror', 'Romance', 'Thriller', 'Sci-Fi', 'Animation', 'Documentary'];
        $ratings = ['G', 'PG', 'PG-13', 'R', 'NC-17'];

        return [
            'title'            => $this->faker->sentence(rand(2, 6), false),
            'genres'           => $this->faker->randomElements($genres, rand(1, 3)),
            'release_date'     => $this->faker->dateTimeBetween('-5 years', 'now')->format('Y-m-d'),
            'age_rating'       => $this->faker->randomElement($ratings),
            'duration_minutes' => rand(60, 200),
            'aggregate_rating' => round($this->faker->randomFloat(1, 0.0, 5.0), 1),
            'review_count'     => rand(0, 10000),
            'trailer_ref'      => 'trailers/' . $this->faker->uuid(),
            'synopsis'         => $this->faker->paragraph(3),
            'cast'             => $this->faker->randomElements([
                $this->faker->name(), $this->faker->name(), $this->faker->name(),
                $this->faker->name(), $this->faker->name(),
            ], rand(2, 5)),
            'director'  => $this->faker->name(),
            'writers'   => [$this->faker->name(), $this->faker->name()],
            'category'  => $this->faker->randomElement(MovieCategory::cases()),
            'poster_ref' => 'posters/' . $this->faker->uuid() . '.jpg',
        ];
    }

    public function newReleases(): static
    {
        return $this->state(['category' => MovieCategory::NewReleases]);
    }

    public function popularInCinemas(): static
    {
        return $this->state(['category' => MovieCategory::PopularInCinemas]);
    }

    public function recommendedForYou(): static
    {
        return $this->state(['category' => MovieCategory::RecommendedForYou]);
    }
}
