<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'order_status_id' => OrderStatus::factory(),
            'order_date' => fake()->dateTimeBetween('-1 month')->format('Y-m-d'),
            'total' => 0,
        ];
    }
}
