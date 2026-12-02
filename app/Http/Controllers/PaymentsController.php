<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaymentRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Services\InvoiceGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Pagos de una cotización (rutas "shallow"):
 *   GET    /orders/{order}/payments
 *   POST   /orders/{order}/payments
 *   GET    /payments/{payment}
 *   PUT    /payments/{payment}
 *   DELETE /payments/{payment}
 *   GET    /payment-methods
 */
class PaymentsController extends Controller
{
    /** El PDF de la cotización muestra lo pagado: se regenera con cada cambio. */
    public function __construct(private InvoiceGenerator $invoices) {}

    /** Métodos de pago para los selects: [{ value, label }]. */
    public function methods(): JsonResponse
    {
        return response()->json(
            collect(Payment::METHODS)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                ->values()
        );
    }

    public function index(Order $order): JsonResponse
    {
        return response()->json(
            $order->payments()->orderBy('payment_date')->orderBy('id')->get()
        );
    }

    public function store(PaymentRequest $request, Order $order): JsonResponse
    {
        $payment = $order->payments()->create($request->validated());
        $this->invoices->refresh($order);

        return response()->json($payment, 201);
    }

    public function show(Payment $payment): JsonResponse
    {
        return response()->json($payment);
    }

    public function update(PaymentRequest $request, Payment $payment): JsonResponse
    {
        $payment->update($request->validated());
        $this->invoices->refresh($payment->order);

        return response()->json($payment);
    }

    public function destroy(Payment $payment): Response
    {
        $payment->delete();
        $this->invoices->refresh($payment->order);

        return response()->noContent();
    }
}
