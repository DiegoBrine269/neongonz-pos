<?php

namespace Database\Factories;

use App\Models\Station;
use App\Models\TransportLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Station>
 */
class StationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'transport_line_id' => TransportLine::factory(),
            'name' => fake()->unique()->streetName(),
        ];
    }
}
