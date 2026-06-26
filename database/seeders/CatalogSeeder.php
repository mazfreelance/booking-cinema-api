<?php

namespace Database\Seeders;

use App\Enums\SeatStatusEnum;
use App\Models\Cinema;
use App\Models\Hall;
use App\Models\Location;
use App\Models\Movie;
use App\Models\Review;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CatalogSeeder extends Seeder
{
    /** 5×5 seat grid: rows A–E, columns 1–5. */
    private const ROWS    = ['A', 'B', 'C', 'D', 'E'];
    private const COLUMNS = [1, 2, 3, 4, 5];

    public function run(): void
    {
        // ----------------------------------------------------------------
        // Movies — 3 per category (9 total)
        // ----------------------------------------------------------------
        $newReleases = Movie::factory(3)->newReleases()->create();
        $popular     = Movie::factory(3)->popularInCinemas()->create();
        $recommended = Movie::factory(3)->recommendedForYou()->create();

        $allMovies = $newReleases->concat($popular)->concat($recommended);

        // ----------------------------------------------------------------
        // Reviews — 3 per movie, then sync denormalised fields
        // ----------------------------------------------------------------
        $reviewRows = [];
        $now        = Carbon::now();

        foreach ($allMovies as $movie) {
            for ($i = 0; $i < 3; $i++) {
                $reviewRows[] = [
                    'id'         => (string) Str::uuid(),
                    'movie_id'   => $movie->id,
                    'stars'      => fake()->numberBetween(1, 5),
                    'title'      => fake()->sentence(rand(3, 8), false),
                    'body'       => fake()->paragraph(2),
                    'created_at' => $now->copy()->subDays(rand(1, 730)),
                ];
            }
        }
        DB::table('reviews')->insert($reviewRows);

        // Sync aggregate_rating and review_count
        foreach ($allMovies as $movie) {
            $rows  = array_filter($reviewRows, fn ($r) => $r['movie_id'] === $movie->id);
            $stars = array_column($rows, 'stars');
            $avg   = count($stars) ? round(array_sum($stars) / count($stars), 1) : 0.0;
            $movie->update([
                'aggregate_rating' => $avg,
                'review_count'     => count($stars),
            ]);
        }

        // ----------------------------------------------------------------
        // Locations → Cinemas → Halls → Seats → Showtimes → SeatStatus
        // 2 locations, each with 2 cinemas, each cinema with 2 halls.
        // ----------------------------------------------------------------
        $locationNames = ['Lagos', 'Abuja'];

        foreach ($locationNames as $locationName) {
            $location = Location::factory()->create(['name' => $locationName]);

            for ($c = 1; $c <= 2; $c++) {
                $cinema = Cinema::factory()->forLocation($location)->create([
                    'name' => "{$locationName} Cinema {$c}",
                ]);

                for ($h = 1; $h <= 2; $h++) {
                    $hall = Hall::factory()->forCinema($cinema)->create([
                        'name' => "Hall {$h}",
                    ]);

                    $this->seedHall($hall, $allMovies->all());
                }
            }
        }
    }

    /**
     * Create a 5×5 seat grid, 3 showtimes per movie, and seat_status rows
     * using bulk inserts for performance.
     */
    private function seedHall(Hall $hall, array $movies): void
    {
        $basePrice = fake()->randomFloat(2, 1500.00, 5000.00);
        $now       = Carbon::now();

        // ---- Seats (bulk insert) ----------------------------------------
        $seatRows = [];
        foreach (self::ROWS as $row) {
            foreach (self::COLUMNS as $col) {
                $seatRows[] = [
                    'id'            => (string) Str::uuid(),
                    'hall_id'       => $hall->id,
                    'row_letter'    => $row,
                    'column_number' => $col,
                    'base_price'    => $basePrice,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ];
            }
        }
        DB::table('seats')->insert($seatRows);
        $seatIds = array_column($seatRows, 'id');

        // ---- Showtimes + SeatStatus (bulk insert) ------------------------
        $showtimeRows   = [];
        $seatStatusRows = [];

        foreach ($movies as $movie) {
            for ($i = 0; $i < 3; $i++) {
                $startTime    = fake()->dateTimeBetween('now', '+30 days');
                $durationMins = fake()->numberBetween(90, 180);
                $endTime      = (clone $startTime)->modify("+{$durationMins} minutes");
                $showtimeId   = (string) Str::uuid();

                $showtimeRows[] = [
                    'id'           => $showtimeId,
                    'movie_id'     => $movie->id,
                    'hall_id'      => $hall->id,
                    'start_time'   => $startTime->format('Y-m-d H:i:s'),
                    'end_time'     => $endTime->format('Y-m-d H:i:s'),
                    'ticket_price' => $basePrice,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ];

                foreach ($seatIds as $seatId) {
                    $seatStatusRows[] = [
                        'id'          => (string) Str::uuid(),
                        'showtime_id' => $showtimeId,
                        'seat_id'     => $seatId,
                        'status'      => SeatStatusEnum::Available->value,
                        'price'       => $basePrice,
                        'updated_at'  => $now,
                    ];
                }
            }
        }

        // Insert in chunks to stay under SQLite/MySQL parameter limits
        foreach (array_chunk($showtimeRows, 100) as $chunk) {
            DB::table('showtimes')->insert($chunk);
        }
        foreach (array_chunk($seatStatusRows, 500) as $chunk) {
            DB::table('seat_status')->insert($chunk);
        }
    }
}
