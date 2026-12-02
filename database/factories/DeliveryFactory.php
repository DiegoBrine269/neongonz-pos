<?php

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Delivery>
 */
class DeliveryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'station_id' => Station::factory(),
            'delivery_datetime' => fake()->dateTimeBetween('now', '+1 month')->format('Y-m-d H:i'),
        ];
    }
}
