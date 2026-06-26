<?php

namespace Database\Factories;

use App\Models\Booking;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Booking>
 */
class BookingFactory extends Factory
{
    protected $model = Booking::class;

    public function definition(): array
    {
        return [
            'order_id'          => Order::factory(),
            'booking_reference' => 'BK-' . strtoupper(Str::random(8)),
            'total_paid'        => $this->faker->randomFloat(2, 1500.00, 30000.00),
            'email_recorded'    => true,
            'created_at'        => now(),
        ];
    }

    public function emailNotRecorded(): static
    {
        return $this->state(['email_recorded' => false]);
    }

    public function forOrder(Order $order): static
    {
        return $this->state(['order_id' => $order->id]);
    }
}
