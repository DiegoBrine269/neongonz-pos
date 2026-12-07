<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        $cost = fake()->randomFloat(2, 10, 500);

        return [
            'product_category_id' => ProductCategory::factory(),
            'unit_id' => Unit::factory(),
            'name' => fake()->words(3, true),
            'sku' => fake()->unique()->bothify('SKU-####-??'),
            'description' => fake()->optional()->sentence(),
            'price' => round($cost * 1.4, 2),
            'cost' => $cost,
            'is_active' => true,
        ];
    }

    /** Se cotiza por medidas: su unidad es el metro cuadrado. */
    public function withDimensions(): static
    {
        return $this->state(fn () => ['unit_id' => Unit::factory()->squareMeter()]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
