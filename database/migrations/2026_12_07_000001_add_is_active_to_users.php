<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solo los usuarios con `is_active = true` pueden usar la aplicación
 * (middleware `active`, App\Http\Middleware\EnsureUserIsActive). Se activa a
 * mano en la BD; no hay formulario. Todos, incluidos los que ya existen,
 * empiezan sin acceso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')->default(false)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
