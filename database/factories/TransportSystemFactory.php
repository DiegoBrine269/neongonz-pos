<?php

namespace Database\Factories;

use App\Models\TransportSystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportSystem>
 */
class TransportSystemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['Metro', 'Metrobús', 'Trolebús', 'Tren Ligero', 'Cablebús', 'RTP']),
            'icon' => null,
        ];
    }
}
