<?php

use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deja los teléfonos existentes como se guardan ahora: solo dígitos y los
 * últimos 10 (Customer::normalizePhone). No se puede revertir: el formato
 * original se pierde.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')->select('id', 'phone')->orderBy('id')->each(function ($customer) {
            $phone = Customer::normalizePhone($customer->phone);
            if ($phone !== $customer->phone) {
                DB::table('customers')->where('id', $customer->id)->update(['phone' => $phone]);
            }
        });
    }

    public function down(): void
    {
        //
    }
};
