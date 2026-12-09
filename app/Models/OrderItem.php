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
     * Subtotal de una partida: se redondea a centavos (mitad hacia arriba) y
     * luego hacia arriba al múltiplo de $5 (PRICE_STEP): 149.99 → 150, 151 → 155.
     * Recibe un arreglo con quantity, unit_price, width y height, y si el
     * producto se cotiza por medidas (Product::requires_dimensions):
     *
     * - Por medidas, con ancho y alto mayores a 0 (en cm):
     *     (ancho / 100) × (alto / 100) × cantidad × precio   → se cobra por m²
     * - Si no (el ancho y el alto se ignoran):
     *     cantidad × precio
     *
     * Se usa BigDecimal porque en flotante 1.5 × 99.99 = 149.98499… y round()
     * daría 149.98 en lugar de 149.99. Debe coincidir con itemSubtotal() del frontend.
     */
    public static function calculateSubtotal(array $item, bool $byArea): BigDecimal
    {
        $number = fn (string $key) => BigDecimal::of((string) ($item[$key] ?? 0));

        $amount = $number('quantity')->multipliedBy($number('unit_price'));

        $width = $number('width');
        $height = $number('height');
        if ($byArea && $width->isPositive() && $height->isPositive()) {
            $squareMeters = $width->multipliedBy($height)->dividedByExact(10000); // cm² → m²
            $amount = $amount->multipliedBy($squareMeters);
        }

        return self::roundUpToStep($amount->toScale(2, RoundingMode::HalfUp));
    }

    /** Múltiplo al que se redondea hacia arriba el subtotal de cada partida (en pesos). */
    public const PRICE_STEP = 5;

    /** Redondea hacia arriba al múltiplo de PRICE_STEP: 0 → 0, 0.01 → 5, 10 → 10, 10.01 → 15. */
    public static function roundUpToStep(BigDecimal $amount): BigDecimal
    {
        return $amount->dividedBy(self::PRICE_STEP, 0, RoundingMode::Ceiling)
            ->multipliedBy(self::PRICE_STEP)
            ->toScale(2);
    }

    /**
     * true si la partida guardada se cobró por m² (tiene ancho y alto). Al
     * editar, una partida que conserva su producto mantiene esta forma de
     * cobro aunque el producto haya cambiado de "por medidas" o no.
     */
    public function chargedByArea(): bool
    {
        return (float) $this->width > 0 && (float) $this->height > 0;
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
