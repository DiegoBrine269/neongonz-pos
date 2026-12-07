<?php

use App\Models\Unit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Se cotiza por medidas" ya no se captura por producto: sale de su unidad.
 * Los productos con unidad m² (Unit::SQUARE_METER_SYMBOL) piden ancho y alto
 * y se cobran por m²; ver Product::requiresDimensions().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('requires_dimensions');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('requires_dimensions')->default(false)->after('unit_id');
        });

        DB::table('products')
            ->whereIn('unit_id', DB::table('units')->where('symbol', Unit::SQUARE_METER_SYMBOL)->select('id'))
            ->update(['requires_dimensions' => true]);
    }
};
