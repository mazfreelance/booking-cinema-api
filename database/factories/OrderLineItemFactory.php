<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderLineItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OrderLineItem>
 */
class OrderLineItemFactory extends Factory
{
    protected $model = OrderLineItem::class;

    public function definition(): array
    {
        $quantity  = $this->faker->numberBetween(1, 5);
        $unitPrice = $this->faker->randomFloat(2, 500.00, 8000.00);

        return [
            'order_id'   => Order::factory(),
            'kind'       => $this->faker->randomElement(['TICKET', 'FNB']),
            'ref_id'     => (string) Str::uuid(),
            'quantity'   => $quantity,
            'unit_price' => $unitPrice,
            'amount'     => round($quantity * $unitPrice, 2),
        ];
    }

    public function ticket(): static
    {
        return $this->state(['kind' => 'TICKET']);
    }

    public function fnb(): static
    {
        return $this->state(['kind' => 'FNB']);
    }

    public function forOrder(Order $order): static
    {
        return $this->state(['order_id' => $order->id]);
    }
}
