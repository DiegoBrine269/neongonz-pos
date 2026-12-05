<?php

namespace Database\Seeders;

use App\Models\OrderStatus;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Estados de una cotización, en el orden en que avanza. Los IDs son fijos
 * (OrderStatus::NAMES); correrlo de nuevo corrige los nombres.
 */
class OrderStatusSeeder extends Seeder
{
    public function run(): void
    {
        foreach (OrderStatus::NAMES as $id => $name) {
            DB::table('order_statuses')->updateOrInsert(['id' => $id], ['name' => $name]);
        }
    }
}
