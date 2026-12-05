<?php

namespace App\Models;

use App\Support\PrivateFiles;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    /** Carpeta de las fotos dentro del disco. */
    public const PHOTO_DIR = 'products';

    // `photo` (ruta en el bucket) no es asignable en masa: la maneja el controller.
    protected $fillable = [
        'product_category_id',
        'unit_id',
        'requires_dimensions',
        'name',
        'sku',
        'description',
        'price',
        'cost',
        'is_active',
    ];

    // Igual que el default de la columna, para que la respuesta al crear lo incluya
    protected $attributes = [
        'requires_dimensions' => false,
    ];

    // El bucket es privado: no se expone la ruta, solo una URL firmada temporal.
    protected $hidden = ['photo'];

    protected $appends = ['photo_url'];

    /** URL firmada temporal de la foto (disco privado), o null. */
    protected function photoUrl(): Attribute
    {
        return Attribute::get(fn () => PrivateFiles::url($this->photo));
    }

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost' => 'decimal:2',
            'is_active' => 'boolean',
            'requires_dimensions' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
