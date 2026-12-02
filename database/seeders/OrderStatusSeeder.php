<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Estados de una cotización, en el orden en que avanza.
 */
class OrderStatusSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Pendiente de pago', 'Por confirmar diseño', 'En proceso', 'Finalizada'] as $name) {
            DB::table('order_statuses')->updateOrInsert(['name' => $name]);
        }
    }
}
