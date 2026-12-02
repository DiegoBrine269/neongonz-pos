<?php

namespace App\Http\Requests;

use App\Models\Product;
use Brick\Math\BigDecimal;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Edita una cotización.
 *
 * - PUT: valida todo; `items` es la lista completa (las partidas que no
 *   vengan se eliminan).
 * - PATCH: solo valida lo que venga. Si no manda `items`, las partidas no
 *   se tocan (útil para cambiar solo el estado).
 *
 * Cada partida existente se identifica con `items.*.id`. Una partida sin `id`
 * es nueva.
 *
 * Entrega (PUT y PATCH): si no viene `delivery`, no se toca; con datos, se
 * asigna o se cambia; con `delivery: null` (o vacío en multipart), se quita.
 *
 * Nota: para subir archivos al editar, envía POST con `_method=PUT`
 * (o PATCH), porque PHP no procesa multipart en PUT.
 */
class UpdateOrderRequest extends StoreOrderRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        $itemRules = $this->itemRules();
        // Que el producto esté activo se revisa en after(): una partida que ya
        // existe puede conservar un producto que luego se desactivó.
        $itemRules['items.*.product_id'] = ['required', 'integer', 'exists:products,id'];

        return [
            ...$this->orderRules($required),
            'items' => [$required, 'array', 'min:1'],
            'items.*.id' => [
                'nullable', 'integer', 'distinct',
                Rule::exists('order_items', 'id')->where('order_id', $this->route('order')->id),
            ],
            ...$itemRules,
            // Opcional también en PUT: si no viene, la entrega no se toca
            ...$this->deliveryRules(),
        ];
    }

    /** Para recalcular la cuota cuando solo cambia la entrega. */
    protected function currentItemsTotal(): ?BigDecimal
    {
        return BigDecimal::of((string) $this->route('order')->items()->sum('subtotal'));
    }

    /** Si no viene `delivery`, se conserva la que ya tiene. */
    protected function willHaveDelivery(): bool
    {
        return $this->has('delivery')
            ? ! empty($this->input('delivery'))
            : $this->route('order')->deliveries()->exists();
    }

    /**
     * Al editar no se recibe anticipo; en su lugar, el nuevo total (con la
     * cuota de entrega) no puede quedar por debajo de lo que el cliente ya pagó.
     */
    protected function validatePaymentsAgainstTotal(Validator $validator, BigDecimal $total): void
    {
        $paid = BigDecimal::of((string) $this->route('order')->payments()->sum('amount'));

        if ($total->isLessThan($paid)) {
            $validator->errors()->add(
                'total',
                'El nuevo total ($'.number_format((string) $total, 2).') es menor que lo ya pagado ($'
                    .number_format((string) $paid, 2).'). Ajusta o elimina pagos primero.'
            );
        }
    }

    public function after(): array
    {
        return [
            // Subtotales y total dentro del máximo (StoreOrderRequest)
            ...parent::after(),

            // Producto desactivado: solo se permite si la partida ya lo tenía
            function (Validator $validator) {
                $items = $this->input('items');
                if (! is_array($items) || $validator->errors()->hasAny(['items.*.product_id', 'items.*.id'])) {
                    return;
                }

                $current = $this->route('order')->items()->pluck('product_id', 'id');
                $inactive = Product::where('is_active', false)
                    ->whereIn('id', array_column($items, 'product_id'))
                    ->pluck('id');

                foreach ($items as $i => $item) {
                    $id = $item['id'] ?? null;
                    $keepsProduct = $id && $current->get($id) == $item['product_id'];

                    if (! $keepsProduct && $inactive->contains($item['product_id'])) {
                        $validator->errors()->add("items.$i.product_id", 'El producto seleccionado está desactivado.');
                    }
                }
            },
        ];
    }
}
