<?php

namespace Database\Factories;

use App\Models\OrderStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderStatus>
 */
class OrderStatusFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['En curso', 'Para entrega', 'Entregado', 'Cancelado']),
            'description' => null,
        ];
    }
}
