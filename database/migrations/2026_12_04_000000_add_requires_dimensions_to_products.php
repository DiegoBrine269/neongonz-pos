<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marca los productos que se cotizan por medidas (ancho × alto, por m²).
 * Los que no, se cobran por cantidad × precio y la orden no pide medidas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('requires_dimensions')->default(false)->after('unit_id');
        });

        // Los productos que ya se cotizaron con ancho y alto se cotizan por medidas
        DB::table('products')
            ->whereIn('id', DB::table('order_items')->where('width', '>', 0)->where('height', '>', 0)->select('product_id'))
            ->update(['requires_dimensions' => true]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('requires_dimensions');
        });
    }
};
