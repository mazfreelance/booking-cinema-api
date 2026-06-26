<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Showtime;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $serviceCharge  = $this->faker->randomFloat(2, 100.00, 500.00);
        $discountAmount = 0.00;
        $subtotal       = $this->faker->randomFloat(2, 1500.00, 20000.00);
        $total          = max(0, $subtotal + $serviceCharge - $discountAmount);

        return [
            'showtime_id'     => Showtime::factory(),
            'customer_id'     => (string) Str::uuid(),
            'promo_code_id'   => null,
            'service_charge'  => $serviceCharge,
            'discount_amount' => $discountAmount,
            'total'           => $total,
            'status'          => OrderStatus::Pending,
        ];
    }

    public function pending(): static
    {
        return $this->state(['status' => OrderStatus::Pending]);
    }

    public function confirmed(): static
    {
        return $this->state(['status' => OrderStatus::Confirmed]);
    }

    public function forShowtime(Showtime $showtime): static
    {
        return $this->state(['showtime_id' => $showtime->id]);
    }

    public function forCustomer(string $customerId): static
    {
        return $this->state(['customer_id' => $customerId]);
    }
}
