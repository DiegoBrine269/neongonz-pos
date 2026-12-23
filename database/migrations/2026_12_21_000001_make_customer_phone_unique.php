<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un teléfono por cliente. Si ya hay teléfonos repetidos la migración se
 * detiene y los lista: hay que decidir a mano qué cliente conservar (y a cuál
 * pasar sus órdenes) antes de volver a correrla.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('customers')
            ->select('phone', DB::raw('count(*) as total'))
            ->whereNotNull('phone')
            ->groupBy('phone')
            ->havingRaw('count(*) > 1')
            ->pluck('total', 'phone');

        if ($duplicates->isNotEmpty()) {
            $list = $duplicates->map(fn ($total, $phone) => "{$phone} ({$total} clientes)")->join(', ');

            throw new RuntimeException("Hay teléfonos repetidos en customers: {$list}. Corrígelos antes de migrar.");
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->unique('phone');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['phone']);
        });
    }
};
