<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sistemas de transporte. Normalmente no hace falta: `php artisan app:sync-stations`
 * los crea junto con sus líneas y estaciones.
 */
class TransportSystemSeeder extends Seeder
{
    public function run(): void
    {
        $systems = [
            ['name' => 'Metro', 'icon' => 'metro.png'],
            ['name' => 'Metrobús', 'icon' => 'metrobus.png'],
            ['name' => 'RTP', 'icon' => 'rtp.png'],
            ['name' => 'Trolebús', 'icon' => 'trolebus.png'],
            ['name' => 'Tren Ligero', 'icon' => 'trolebus.png'],
            ['name' => 'Cablebús', 'icon' => 'cablebus.png'],
        ];

        foreach ($systems as $system) {
            DB::table('transport_systems')->updateOrInsert(['name' => $system['name']], $system);
        }
    }
}
