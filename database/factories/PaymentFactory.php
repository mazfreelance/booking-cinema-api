<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'order_id'       => Order::factory(),
            'method'         => $this->faker->randomElement(PaymentMethod::cases()),
            'status'         => PaymentStatus::Succeeded,
            'failure_reason' => null,
            'created_at'     => now(),
        ];
    }

    public function succeeded(): static
    {
        return $this->state([
            'status'         => PaymentStatus::Succeeded,
            'failure_reason' => null,
        ]);
    }

    public function failed(): static
    {
        return $this->state([
            'status'         => PaymentStatus::Failed,
            'failure_reason' => $this->faker->randomElement([
                'Insufficient funds',
                'Card declined',
                'Network error',
                'Transaction limit exceeded',
            ]),
        ]);
    }

    public function debitCard(): static
    {
        return $this->state(['method' => PaymentMethod::DebitCard]);
    }

    public function bankTransfer(): static
    {
        return $this->state(['method' => PaymentMethod::BankTransfer]);
    }

    public function cryptoWallet(): static
    {
        return $this->state(['method' => PaymentMethod::CryptoWallet]);
    }

    public function forOrder(Order $order): static
    {
        return $this->state(['order_id' => $order->id]);
    }
}
