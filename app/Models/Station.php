<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Estación de transporte donde se entrega un pedido. Pertenece a una línea,
 * y la línea a un sistema (Metro, Metrobús…): transportLine.transportSystem.
 * Una estación de transbordo tiene una fila por cada línea.
 */
class Station extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'transport_line_id',
        'name',
    ];

    public function transportLine(): BelongsTo
    {
        return $this->belongsTo(TransportLine::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }
}
