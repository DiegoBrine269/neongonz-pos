<?php

namespace App\Http\Requests;

use App\Models\Order;
use App\Models\Payment;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Registra (POST /orders/{order}/payments) o edita (PUT/PATCH /payments/{payment})
 * un pago de una cotización. La suma de los pagos no puede pasar del total.
 */
class PaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de los campos de un pago. Las reutiliza StoreOrderRequest para el
     * anticipo, con $prefix = 'payment.'.
     */
    public static function fieldRules(string $required = 'required', string $prefix = ''): array
    {
        return [
            $prefix.'amount' => [$required, 'numeric', 'decimal:0,2', 'gt:0', 'max:'.StoreOrderRequest::MAX_MONEY],
            $prefix.'payment_date' => [$required, 'date_format:Y-m-d'],
            $prefix.'method' => [$required, 'string', Rule::in(array_keys(Payment::METHODS))],
            $prefix.'reference' => ['nullable', 'string', 'max:255'],
            $prefix.'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public static function fieldAttributes(string $prefix = ''): array
    {
        return [
            $prefix.'amount' => 'monto',
            $prefix.'payment_date' => 'fecha de pago',
            $prefix.'method' => 'método de pago',
            $prefix.'reference' => 'referencia',
            $prefix.'notes' => 'notas',
        ];
    }

    public function rules(): array
    {
        return self::fieldRules($this->isMethod('PATCH') ? 'sometimes' : 'required');
    }

    public function attributes(): array
    {
        return self::fieldAttributes();
    }

    public function messages(): array
    {
        return [
            'method.in' => 'El método de pago no es válido.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->has('amount')) {
                    return;
                }

                /** @var Payment|null $payment */
                $payment = $this->route('payment');
                /** @var Order $order */
                $order = $this->route('order') ?? $payment->order;

                $amount = BigDecimal::of((string) ($this->input('amount') ?? $payment?->amount ?? 0));
                $paidByOthers = BigDecimal::of((string) $order->payments()
                    ->when($payment, fn ($q) => $q->whereKeyNot($payment->id))
                    ->sum('amount'));
                $balance = BigDecimal::of((string) $order->total)->minus($paidByOthers);

                if ($amount->isGreaterThan($balance)) {
                    $validator->errors()->add(
                        'amount',
                        'El monto supera el saldo pendiente de $'.number_format((string) $balance, 2).'.'
                    );
                }
            },
        ];
    }
}
