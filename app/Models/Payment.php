<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    /**
     * Métodos de pago aceptados (valor guardado => etiqueta).
     * Se exponen en GET /payment-methods para los selects del frontend.
     */
    public const METHODS = [
        'efectivo' => 'Efectivo',
        'transferencia' => 'Transferencia',
        'tarjeta_debito' => 'Tarjeta de débito',
        'tarjeta_credito' => 'Tarjeta de crédito',
        'deposito' => 'Depósito',
        'otro' => 'Otro',
    ];

    protected $fillable = [
        'order_id',
        'amount',
        'payment_date',
        'method',
        'reference',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date:Y-m-d',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
