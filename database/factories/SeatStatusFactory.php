<?php

namespace Database\Factories;

use App\Enums\SeatStatusEnum;
use App\Models\Seat;
use App\Models\SeatStatus;
use App\Models\Showtime;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeatStatus>
 */
class SeatStatusFactory extends Factory
{
    protected $model = SeatStatus::class;

    public function definition(): array
    {
        return [
            'showtime_id' => Showtime::factory(),
            'seat_id'     => Seat::factory(),
            'status'      => SeatStatusEnum::Available,
            'price'       => $this->faker->randomFloat(2, 1500.00, 8000.00),
            'updated_at'  => now(),
        ];
    }

    public function forShowtime(Showtime $showtime): static
    {
        return $this->state(['showtime_id' => $showtime->id]);
    }

    public function forSeat(Seat $seat): static
    {
        return $this->state(['seat_id' => $seat->id]);
    }

    public function available(): static
    {
        return $this->state(['status' => SeatStatusEnum::Available]);
    }

    public function locked(): static
    {
        return $this->state(['status' => SeatStatusEnum::Locked]);
    }

    public function booked(): static
    {
        return $this->state(['status' => SeatStatusEnum::Booked]);
    }

    public function unavailable(): static
    {
        return $this->state(['status' => SeatStatusEnum::Unavailable]);
    }
}
