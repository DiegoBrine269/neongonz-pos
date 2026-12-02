<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'amount' => fake()->randomFloat(2, 100, 1000),
            'payment_date' => fake()->dateTimeBetween('-1 month')->format('Y-m-d'),
            'method' => fake()->randomElement(array_keys(Payment::METHODS)),
            'reference' => null,
            'notes' => null,
        ];
    }
}
