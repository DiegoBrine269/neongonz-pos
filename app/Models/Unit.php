<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    use HasFactory;

    // La tabla no tiene created_at / updated_at
    public $timestamps = false;

    /**
     * Símbolo de la unidad que se cotiza por medidas: los productos con esta
     * unidad piden ancho y alto (cm) en la orden y se cobran por m². Se
     * identifica por símbolo, no por id (los ids pueden variar entre bases).
     */
    public const SQUARE_METER_SYMBOL = 'm²';

    /** true si los productos con esta unidad se cotizan por medidas. */
    public function chargedByArea(): bool
    {
        return $this->symbol === self::SQUARE_METER_SYMBOL;
    }

    protected $fillable = [
        'name',
        'symbol',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
