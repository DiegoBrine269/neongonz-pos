<?php

namespace Database\Factories;

use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    public function definition(): array
    {
        return fake()->randomElement([
            ['name' => 'Pieza', 'symbol' => 'pz'],
            ['name' => 'Metro', 'symbol' => 'm'],
            ['name' => 'Kilogramo', 'symbol' => 'kg'],
        ]);
    }

    /** Metro cuadrado: sus productos se cotizan por medidas. */
    public function squareMeter(): static
    {
        return $this->state(fn () => ['name' => 'Metro cuadrado', 'symbol' => Unit::SQUARE_METER_SYMBOL]);
    }
}
