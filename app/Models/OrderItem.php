<?php

namespace App\Models;

use App\Support\PrivateFiles;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory;

    /** Carpeta de los archivos de arte dentro del disco privado. */
    public const ARTWORK_DIR = 'artworks';

    protected $fillable = [
        'order_id',
        'product_id',
        'quantity',
        'width',
        'height',
        'unit_price',
        'unit_cost',
        'subtotal',
        'notes',
        'artwork_file_path',
    ];

    // El bucket es privado: no se expone la ruta, solo una URL firmada temporal.
    protected $hidden = ['artwork_file_path'];

    protected $appends = ['artwork_url'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'width' => 'decimal:2',
            'height' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    /** URL firmada temporal del archivo de arte (disco privado), o null. */
    protected function artworkUrl(): Attribute
    {
        return Attribute::get(fn () => PrivateFiles::url($this->artwork_file_path));
    }

    /**
     * Subtotal de una partida, redondeado a centavos (mitad hacia arriba).
     * Recibe un arreglo con quantity, unit_price, width y height:
     *
     * - Con dimensiones (ancho y alto mayores a 0, en cm):
     *     (ancho / 100) × (alto / 100) × cantidad × precio   → se cobra por m²
     * - Sin dimensiones:
     *     cantidad × precio
     *
     * Se usa BigDecimal porque en flotante 1.5 × 99.99 = 149.98499… y round()
     * daría 149.98 en lugar de 149.99. Debe coincidir con itemSubtotal() del frontend.
     */
    public static function calculateSubtotal(array $item): BigDecimal
    {
        $number = fn (string $key) => BigDecimal::of((string) ($item[$key] ?? 0));

        $amount = $number('quantity')->multipliedBy($number('unit_price'));

        $width = $number('width');
        $height = $number('height');
        if ($width->isPositive() && $height->isPositive()) {
            $squareMeters = $width->multipliedBy($height)->dividedByExact(10000); // cm² → m²
            $amount = $amount->multipliedBy($squareMeters);
        }

        return $amount->toScale(2, RoundingMode::HalfUp);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
