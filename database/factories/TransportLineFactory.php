<?php

namespace Database\Factories;

use App\Models\TransportLine;
use App\Models\TransportSystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportLine>
 */
class TransportLineFactory extends Factory
{
    public function definition(): array
    {
        return [
            'transport_system_id' => TransportSystem::factory(),
            'line_number' => (string) fake()->numberBetween(1, 12),
            'color' => fake()->hexColor(),
        ];
    }
}
