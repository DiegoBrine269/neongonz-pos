<?php

namespace App\Http\Requests;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Product;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Crea una cotización con sus partidas y, opcionalmente, un anticipo
 * (`payment`: amount, method, reference, notes, payment_date) y una entrega
 * (`delivery`: station_id, delivery_datetime "YYYY-MM-DD HH:MM").
 *
 * El total, el subtotal y el costo unitario NO se reciben del cliente:
 * el controller los calcula a partir del precio, la cantidad y el producto.
 */
class StoreOrderRequest extends FormRequest
{
    /** Máximo de una columna decimal(10,2): subtotal, total, precio, etc. */
    public const MAX_MONEY = '99999999.99';

    public const ARTWORK_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'svg', 'pdf', 'ai', 'eps', 'cdr'];

    public const ARTWORK_MAX_KB = 20480; // 20 MB

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Si el anticipo no trae fecha, se toma la de la cotización.
        $payment = $this->input('payment');
        if (is_array($payment) && empty($payment['payment_date'])) {
            $this->merge(['payment' => [...$payment, 'payment_date' => $this->input('order_date')]]);
        }

        // Acepta también el formato de <input type="datetime-local"> (2026-12-05T15:30)
        $datetime = $this->input('delivery.delivery_datetime');
        if (is_string($datetime)) {
            $this->merge(['delivery' => [...$this->input('delivery'), 'delivery_datetime' => str_replace('T', ' ', $datetime)]]);
        }
    }

    public function rules(): array
    {
        $orderRules = $this->orderRules('required');
        // Al crear, el estado depende de si hay anticipo (OrderStatus::allowedOnCreate)
        $orderRules['order_status_id'][] = Rule::in(OrderStatus::allowedOnCreate($this->hasDeposit()));

        return [
            ...$orderRules,
            'items' => ['required', 'array', 'min:1'],
            ...$this->itemRules(),
            // Anticipo opcional: si viene `payment`, sus campos son obligatorios
            'payment' => ['sometimes', 'array'],
            ...PaymentRequest::fieldRules('required_with:payment', 'payment.'),
            ...$this->deliveryRules(),
        ];
    }

    /** true si la petición trae anticipo (`payment` con datos). */
    protected function hasDeposit(): bool
    {
        return ! empty($this->input('payment'));
    }

    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateDimensions($validator),
            fn (Validator $validator) => $this->validateAmounts($validator),
            fn (Validator $validator) => $this->validateDeliveryDate($validator),
        ];
    }

    /** @var Collection<int, Product>|null */
    private ?Collection $itemProducts = null;

    /** Productos de las partidas recibidas, por ID (se consultan una vez). */
    protected function itemProducts(): Collection
    {
        $ids = array_filter(array_column((array) $this->input('items'), 'product_id'), 'is_numeric');

        return $this->itemProducts ??= Product::with('unit')->whereIn('id', $ids)->get()->keyBy('id');
    }

    /** true si la partida se cobra por m² (la unidad de su producto es m²; ver Product::requires_dimensions). */
    protected function itemByArea(array $item): bool
    {
        return (bool) $this->itemProducts()->get($item['product_id'] ?? null)?->requires_dimensions;
    }

    /**
     * Si el producto se cotiza por medidas, ancho y alto son obligatorios y
     * mayores a 0. Si no, se ignoran (se guardan en 0).
     */
    protected function validateDimensions(Validator $validator): void
    {
        $items = $this->input('items');
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $i => $item) {
            if (! is_array($item) || $validator->errors()->has("items.$i.product_id") || ! $this->itemByArea($item)) {
                continue;
            }

            foreach (['width' => 'ancho', 'height' => 'alto'] as $field => $label) {
                $key = "items.$i.$field";
                if (! $validator->errors()->has($key) && ! ((float) ($item[$field] ?? 0) > 0)) {
                    $validator->errors()->add($key, "Escribe el $label: este producto se cotiza por medidas.");
                }
            }
        }
    }

    /**
     * Entrega opcional. `delivery: null` (o vacío en multipart) significa
     * "sin entrega"; al editar, la quita.
     */
    protected function deliveryRules(): array
    {
        return [
            'delivery' => ['sometimes', 'nullable', 'array:station_id,delivery_datetime'],
            'delivery.station_id' => ['required_with:delivery', 'integer', 'exists:stations,id'],
            'delivery.delivery_datetime' => ['required_with:delivery', 'date_format:'.Delivery::DATETIME_FORMAT],
        ];
    }

    /** La entrega no puede ser antes de la fecha de la cotización. */
    protected function validateDeliveryDate(Validator $validator): void
    {
        $datetime = $this->input('delivery.delivery_datetime');
        $orderDate = $this->input('order_date') ?? $this->route('order')?->order_date?->format('Y-m-d');

        if (! $datetime || ! $orderDate || $validator->errors()->hasAny(['delivery.delivery_datetime', 'order_date'])) {
            return;
        }

        if (substr($datetime, 0, 10) < $orderDate) {
            $validator->errors()->add('delivery.delivery_datetime', 'La entrega no puede ser antes de la fecha de la cotización.');
        }
    }

    /**
     * El subtotal de cada partida y el total deben caber en decimal(10,2).
     * Cada campo tiene su propio máximo, pero su producto (ancho × alto ×
     * cantidad × precio) podría pasarse.
     *
     * Después compara los pagos contra el total que quedará, con la cuota de
     * entrega incluida (Order::deliveryFeeFor).
     */
    protected function validateAmounts(Validator $validator): void
    {
        $items = $this->input('items');
        if (is_array($items)) {
            $itemsTotal = $this->itemsTotal($validator, $items);
        } elseif ($this->has('delivery')) {
            // Solo cambia la entrega: la cuota se calcula con las partidas actuales
            $itemsTotal = $this->currentItemsTotal();
        } else {
            return;
        }

        if (! $itemsTotal) {
            return;
        }

        $total = $itemsTotal->plus(Order::deliveryFeeFor($itemsTotal, $this->willHaveDelivery()));
        $this->validatePaymentsAgainstTotal($validator, $total);
    }

    /**
     * Suma de las partidas recibidas, o null si alguna tiene errores o la suma
     * no cabe (en ese caso agrega el error correspondiente).
     */
    protected function itemsTotal(Validator $validator, array $items): ?BigDecimal
    {
        $max = BigDecimal::of(self::MAX_MONEY);
        $total = BigDecimal::zero();
        $totalIsReliable = true; // false si falta calcular alguna partida o una ya se pasó

        foreach ($items as $i => $item) {
            $fields = array_map(fn ($f) => "items.$i.$f", ['product_id', 'quantity', 'unit_price', 'width', 'height']);
            if (! is_array($item) || $validator->errors()->hasAny($fields)) {
                $totalIsReliable = false; // ya hay un error en esos campos

                continue;
            }

            $subtotal = OrderItem::calculateSubtotal($item, $this->itemByArea($item));
            $total = $total->plus($subtotal);

            if ($subtotal->isGreaterThan($max)) {
                $totalIsReliable = false; // ese error basta
                $validator->errors()->add(
                    "items.$i.subtotal",
                    'El subtotal ($'.number_format((string) $subtotal, 2).') supera el máximo de $'
                        .number_format(self::MAX_MONEY, 2).'. Revisa medidas, cantidad o precio.'
                );
            }
        }

        if (! $totalIsReliable) {
            return null;
        }

        // La cuota de entrega solo aplica por debajo de $500, así que no afecta este máximo
        if ($total->isGreaterThan($max)) {
            $validator->errors()->add(
                'total',
                'El total ($'.number_format((string) $total, 2).') supera el máximo de $'
                    .number_format(self::MAX_MONEY, 2).'. Divide la cotización en varias.'
            );

            return null;
        }

        return $total;
    }

    /** Suma de las partidas guardadas (al crear no hay). */
    protected function currentItemsTotal(): ?BigDecimal
    {
        return null;
    }

    /** true si la cotización tendrá entrega después de guardar. */
    protected function willHaveDelivery(): bool
    {
        return ! empty($this->input('delivery'));
    }

    /** El anticipo no puede ser mayor que el total de la cotización (con la cuota de entrega). */
    protected function validatePaymentsAgainstTotal(Validator $validator, BigDecimal $total): void
    {
        $amount = $this->input('payment.amount');
        if ($amount === null || $validator->errors()->has('payment.amount')) {
            return;
        }

        if (BigDecimal::of((string) $amount)->isGreaterThan($total)) {
            $validator->errors()->add(
                'payment.amount',
                'El anticipo no puede ser mayor que el total ($'.number_format((string) $total, 2).').'
            );
        }
    }

    protected function orderRules(string $required): array
    {
        return [
            'customer_id' => [$required, 'integer', 'exists:customers,id'],
            'order_date' => [$required, 'date_format:Y-m-d'],
            'order_status_id' => [$required, 'integer', 'exists:order_statuses,id'],
        ];
    }

    protected function itemRules(): array
    {
        return [
            'items.*.product_id' => [
                'required', 'integer',
                Rule::exists('products', 'id')->where('is_active', true),
            ],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.self::MAX_MONEY],
            // Solo obligatorios si el producto se cotiza por medidas (validateDimensions)
            'items.*.width' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::MAX_MONEY],
            'items.*.height' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::MAX_MONEY],
            'items.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::MAX_MONEY],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.artwork_file' => [
                'nullable', 'file',
                'extensions:'.implode(',', self::ARTWORK_EXTENSIONS),
                'max:'.self::ARTWORK_MAX_KB,
            ],
        ];
    }

    public function attributes(): array
    {
        return [
            'customer_id' => 'cliente',
            'order_date' => 'fecha',
            'order_status_id' => 'estado',
            'items' => 'productos',
            'items.*.id' => 'partida',
            'items.*.product_id' => 'producto',
            'items.*.quantity' => 'cantidad',
            'items.*.width' => 'ancho',
            'items.*.height' => 'alto',
            'items.*.unit_price' => 'precio unitario',
            'items.*.notes' => 'notas',
            'items.*.artwork_file' => 'archivo de arte',
            'payment' => 'anticipo',
            ...PaymentRequest::fieldAttributes('payment.'),
            'payment.amount' => 'monto del anticipo',
            'delivery' => 'entrega',
            'delivery.station_id' => 'estación',
            'delivery.delivery_datetime' => 'fecha y hora de entrega',
        ];
    }

    public function messages(): array
    {
        return [
            'order_status_id.in' => $this->hasDeposit()
                ? 'Con anticipo, el estado debe ser Por confirmar diseño, En proceso, Lista para entrega o Finalizada.'
                : 'Sin anticipo, la orden se crea como Pendiente de pago.',
            'payment.method.in' => 'El método de pago no es válido.',
            'delivery.station_id.required_with' => 'Elige la estación de entrega.',
            'delivery.delivery_datetime.required_with' => 'Elige la fecha y hora de entrega.',
            'delivery.delivery_datetime.date_format' => 'La fecha y hora de entrega no es válida.',
        ];
    }
}
