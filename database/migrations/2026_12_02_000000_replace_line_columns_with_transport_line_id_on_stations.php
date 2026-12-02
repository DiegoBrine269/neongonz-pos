<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una estación pertenece a una línea, y la línea a un sistema de transporte
 * (con su color). Se reemplazan transport_system_id, line y color por
 * transport_line_id.
 *
 * Las estaciones son un catálogo que se regenera con `php artisan
 * app:sync-stations`, así que las que ninguna entrega usa se borran; corre
 * el sync después de migrar. Las que sí se usan conservan su línea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->foreignId('transport_line_id')->nullable()->after('id')
                ->constrained()->restrictOnDelete();
        });

        DB::table('stations')
            ->whereNotIn('id', DB::table('deliveries')->select('station_id'))
            ->delete();

        // Estaciones con entregas: su `line` debe ser una línea de su mismo sistema
        DB::table('stations')->orderBy('id')->each(function ($station) {
            $lineId = DB::table('transport_lines')
                ->where('id', $station->line)
                ->where('transport_system_id', $station->transport_system_id)
                ->value('id');

            if (! $lineId) {
                throw new RuntimeException(
                    "La estación #{$station->id} ({$station->name}) tiene entregas y no se pudo asignar a una línea. Corrige su columna `line` y vuelve a migrar."
                );
            }

            DB::table('stations')->where('id', $station->id)->update(['transport_line_id' => $lineId]);
        });

        Schema::table('stations', function (Blueprint $table) {
            $table->dropForeign(['transport_system_id']);
            $table->dropForeign(['line']);
            $table->dropColumn(['transport_system_id', 'line', 'color']);
        });

        Schema::table('stations', function (Blueprint $table) {
            $table->foreignId('transport_line_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->foreignId('transport_system_id')->nullable()->after('id')
                ->constrained()->restrictOnDelete();
            $table->foreignId('line')->nullable()->after('transport_system_id')
                ->constrained('transport_lines')->restrictOnDelete();
            $table->string('color')->nullable()->after('line');
        });

        DB::table('stations')->orderBy('id')->each(function ($station) {
            $line = DB::table('transport_lines')->find($station->transport_line_id);
            DB::table('stations')->where('id', $station->id)->update([
                'transport_system_id' => $line->transport_system_id,
                'line' => $line->id,
                'color' => $line->color,
            ]);
        });

        Schema::table('stations', function (Blueprint $table) {
            $table->dropForeign(['transport_line_id']);
            $table->dropColumn('transport_line_id');
        });
    }
};
