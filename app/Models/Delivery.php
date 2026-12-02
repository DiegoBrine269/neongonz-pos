<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Entrega de una cotización en una estación, en una fecha y hora.
 * La hora se guarda tal como la captura el usuario (hora local, sin zona).
 */
class Delivery extends Model
{
    use HasFactory;

    public const DATETIME_FORMAT = 'Y-m-d H:i';

    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'station_id',
        'delivery_datetime',
    ];

    protected function casts(): array
    {
        return [
            'delivery_datetime' => 'datetime:'.self::DATETIME_FORMAT,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }
}
