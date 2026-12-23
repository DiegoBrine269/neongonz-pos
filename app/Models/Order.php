<?php

namespace App\Models;

use App\Support\Search;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    /** Cuota que se cobra a las cotizaciones con entrega… */
    public const DELIVERY_FEE = '25.00';

    /** …cuando la suma de sus productos es menor a este monto. */
    public const DELIVERY_FEE_BELOW = '500.00';

    protected $fillable = [
        'customer_id',
        'order_date',
        'order_status_id',
        'total',
        'delivery_fee',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'total' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            // Suma de pagos cuando se carga con withSum/loadSum('payments as paid', 'amount')
            'paid' => 'decimal:2',
        ];
    }

    /**
     * Cuota de entrega según la suma de los productos: solo si la cotización
     * tiene entrega y la suma es menor a DELIVERY_FEE_BELOW ($500 exactos no pagan).
     */
    public static function deliveryFeeFor(BigDecimal $itemsTotal, bool $hasDelivery): BigDecimal
    {
        return $hasDelivery && $itemsTotal->isLessThan(self::DELIVERY_FEE_BELOW)
            ? BigDecimal::of(self::DELIVERY_FEE)
            : BigDecimal::zero();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'order_status_id');
    }

    /**
     * Búsqueda del historial (sin distinguir mayúsculas ni tildes):
     * - Folio: "#12" o "12" (además de lo siguiente).
     * - Si parece teléfono, compara los dígitos del teléfono del cliente.
     * - Si no, cada palabra debe estar en el cliente (nombre, correo o
     *   teléfono) o en alguna partida (nombre del producto o notas), en
     *   cualquier orden: "jose vinil" encuentra las de José con vinil.
     */
    public function scopeMatching(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        $folio = ltrim($search, '#');

        $query->where(function (Builder $q) use ($search, $folio) {
            $q->when(ctype_digit($folio), fn ($q) => $q->orWhere('orders.id', (int) $folio));

            if (Customer::looksLikePhone($search)) {
                $q->orWhereHas('customer', fn ($c) => $c->matching($search));

                return;
            }

            $q->orWhere(function (Builder $q) use ($search) {
                foreach (Search::words($search) as $word) {
                    $q->where(fn (Builder $q) => $q
                        ->whereHas('customer', fn ($c) => $c->matchingWord($word))
                        ->orWhereHas('items', fn ($i) => $i->where(fn ($i) => $i
                            ->whereHas('product', fn ($p) => Search::whereAnyContains($p, ['name'], $word))
                            ->orWhere(fn ($n) => Search::whereAnyContains($n, ['notes'], $word)))));
                }
            });
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * La entrega que se asigna desde el formulario de la cotización. La tabla
     * permite varias, pero la API maneja una por cotización (la primera).
     */
    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class)->oldestOfMany();
    }

    /** El PDF de la cotización (se reemplaza en cada cambio). */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class)->latestOfMany();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
