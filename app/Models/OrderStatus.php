<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Catálogo de estados de una cotización/orden. Los IDs son fijos
 * (los siembra OrderStatusSeeder) y las reglas de negocio dependen de ellos.
 */
class OrderStatus extends Model
{
    use HasFactory;

    public const PENDING_PAYMENT = 1; // Pendiente de pago

    public const CONFIRMING_DESIGN = 2; // Por confirmar diseño

    public const IN_PROGRESS = 3; // En proceso

    public const READY_FOR_DELIVERY = 4; // Lista para entrega

    public const FINISHED = 5; // Finalizada

    public const CANCELLED = 6; // Cancelada

    /** Nombre de cada estado, por ID. */
    public const NAMES = [
        self::PENDING_PAYMENT => 'Pendiente de pago',
        self::CONFIRMING_DESIGN => 'Por confirmar diseño',
        self::IN_PROGRESS => 'En proceso',
        self::READY_FOR_DELIVERY => 'Lista para entrega',
        self::FINISHED => 'Finalizada',
        self::CANCELLED => 'Cancelada',
    ];

    /** Estados permitidos al crear una orden con anticipo. */
    public const WITH_DEPOSIT = [
        self::CONFIRMING_DESIGN,
        self::IN_PROGRESS,
        self::READY_FOR_DELIVERY,
        self::FINISHED,
    ];

    protected $fillable = [
        'name',
        'description',
    ];

    /**
     * Estados que se pueden elegir al crear una orden: sin anticipo solo
     * "Pendiente de pago"; con anticipo, de "Por confirmar diseño" a "Finalizada".
     *
     * @return list<int>
     */
    public static function allowedOnCreate(bool $withDeposit): array
    {
        return $withDeposit ? self::WITH_DEPOSIT : [self::PENDING_PAYMENT];
    }
}
