<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El sync de estaciones leía Cablebús de la capa 1 de la API de CDMX, que en
 * realidad es "Metro Líneas". Eso creó, bajo Cablebús, las líneas del Metro
 * (1–9, 12, A y B, sin cero a la izquierda). Las de Cablebús reales vienen
 * de la capa 10 como "01", "02", "03" y no se tocan.
 *
 * Solo se borran las que ninguna estación usa, así que es seguro correrla
 * aunque el sync ya se haya corregido.
 */
return new class extends Migration
{
    private const FAKE_LINE_NUMBERS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '12', 'A', 'B'];

    public function up(): void
    {
        $cablebus = DB::table('transport_systems')->where('name', 'Cablebús')->value('id');

        if (! $cablebus) {
            return;
        }

        DB::table('transport_lines')
            ->where('transport_system_id', $cablebus)
            ->whereIn('line_number', self::FAKE_LINE_NUMBERS)
            ->whereNotIn('id', DB::table('stations')->select('transport_line_id'))
            ->delete();
    }

    /** Eran datos erróneos: no se vuelven a crear. */
    public function down(): void {}
};
