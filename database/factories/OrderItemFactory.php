<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    public function definition(): array
    {
        $quantity = fake()->numberBetween(1, 5);
        $price = fake()->randomFloat(2, 100, 2000);

        return [
            'order_id' => Order::factory(),
            'product_id' => Product::factory(),
            'quantity' => $quantity,
            'width' => fake()->randomFloat(2, 10, 200),
            'height' => fake()->randomFloat(2, 10, 200),
            'unit_price' => $price,
            'unit_cost' => round($price * 0.6, 2),
            'subtotal' => round($quantity * $price, 2),
            'notes' => null,
            'artwork_file_path' => null,
        ];
    }
}
