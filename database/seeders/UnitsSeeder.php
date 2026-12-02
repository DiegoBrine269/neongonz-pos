<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UnitsSeeder extends Seeder
{
    public function run(): void
    {
        $units = [
            ['name' => 'Metro lineal', 'symbol' => 'm'],
            ['name' => 'Metro cuadrado', 'symbol' => 'm²'],
            ['name' => 'Pieza', 'symbol' => 'pz'],
        ];

        foreach ($units as $unit) {
            DB::table('units')->updateOrInsert(['name' => $unit['name']], $unit);
        }
    }
}
