<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El teléfono pasa a ser el dato obligatorio del cliente y el correo, opcional.
 * El correo sigue siendo único entre los clientes que lo tienen (el índice
 * único admite varios NULL).
 */
return new class extends Migration
{
    public function up(): void
    {
        $withoutPhone = DB::table('customers')
            ->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''))
            ->pluck('id');

        if ($withoutPhone->isNotEmpty()) {
            throw new RuntimeException(
                'Hay clientes sin teléfono (ids: '.$withoutPhone->join(', ').'). Captúralo antes de migrar.'
            );
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('phone')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        $withoutEmail = DB::table('customers')->whereNull('email')->pluck('id');

        if ($withoutEmail->isNotEmpty()) {
            throw new RuntimeException(
                'Hay clientes sin correo (ids: '.$withoutEmail->join(', ').'). Captúralo antes de revertir.'
            );
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
            $table->string('phone')->nullable()->change();
        });
    }
};
