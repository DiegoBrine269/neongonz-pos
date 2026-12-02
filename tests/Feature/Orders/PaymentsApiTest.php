<?php

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

function validPaymentPayload(array $overrides = []): array
{
    return array_merge([
        'amount' => 500,
        'payment_date' => '2026-12-01',
        'method' => 'transferencia',
        'reference' => 'SPEI 123',
        'notes' => null,
    ], $overrides);
}

it('rechaza peticiones sin token', function () {
    $order = Order::factory()->create();

    $this->getJson("/api/orders/{$order->id}/payments")->assertUnauthorized();
    $this->postJson("/api/orders/{$order->id}/payments", [])->assertUnauthorized();
    $this->getJson('/api/payment-methods')->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
        $this->order = Order::factory()->create(['total' => 1000]);
    });

    it('lista los métodos de pago', function () {
        $this->getJson('/api/payment-methods')
            ->assertOk()
            ->assertJsonCount(count(Payment::METHODS))
            ->assertJsonPath('0', ['value' => 'efectivo', 'label' => 'Efectivo']);
    });

    describe('GET /api/orders/{order}/payments', function () {
        it('lista los pagos de la cotización por fecha', function () {
            Payment::factory()->for($this->order)->create(['payment_date' => '2026-12-05', 'amount' => 200]);
            Payment::factory()->for($this->order)->create(['payment_date' => '2026-12-01', 'amount' => 300]);
            Payment::factory()->create(); // de otra cotización

            $this->getJson("/api/orders/{$this->order->id}/payments")
                ->assertOk()
                ->assertJsonCount(2)
                ->assertJsonPath('0.amount', '300.00')
                ->assertJsonPath('0.payment_date', '2026-12-01');
        });
    });

    describe('POST /api/orders/{order}/payments', function () {
        it('registra un pago', function () {
            $this->postJson("/api/orders/{$this->order->id}/payments", validPaymentPayload())
                ->assertCreated()
                ->assertJsonPath('amount', '500.00')
                ->assertJsonPath('method', 'transferencia')
                ->assertJsonPath('order_id', $this->order->id);

            $this->assertDatabaseHas('payments', ['order_id' => $this->order->id, 'reference' => 'SPEI 123']);
        });

        it('valida campos obligatorios', function () {
            $this->postJson("/api/orders/{$this->order->id}/payments", [])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount', 'payment_date', 'method']);
        });

        it('valida monto positivo con 2 decimales, fecha y método', function () {
            $this->postJson("/api/orders/{$this->order->id}/payments", validPaymentPayload([
                'amount' => 0, 'payment_date' => '01/12/2026', 'method' => 'bitcoin',
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount', 'payment_date', 'method']);

            $this->postJson("/api/orders/{$this->order->id}/payments", validPaymentPayload(['amount' => 10.555]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount']);
        });

        it('permite pagar exactamente el saldo pendiente', function () {
            Payment::factory()->for($this->order)->create(['amount' => 400]);

            $this->postJson("/api/orders/{$this->order->id}/payments", validPaymentPayload(['amount' => 600]))
                ->assertCreated();
        });

        it('no permite pagar más del saldo pendiente', function () {
            Payment::factory()->for($this->order)->create(['amount' => 400]);

            $this->postJson("/api/orders/{$this->order->id}/payments", validPaymentPayload(['amount' => 600.01]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount'])
                ->assertJsonPath('errors.amount.0', 'El monto supera el saldo pendiente de $600.00.');
        });

        it('responde 404 si la cotización no existe', function () {
            $this->postJson('/api/orders/999/payments', validPaymentPayload())->assertNotFound();
        });
    });

    describe('GET / PUT / PATCH / DELETE /api/payments/{payment}', function () {
        it('muestra un pago', function () {
            $payment = Payment::factory()->for($this->order)->create();

            $this->getJson("/api/payments/{$payment->id}")
                ->assertOk()
                ->assertJsonPath('id', $payment->id);
        });

        it('al editar, el saldo no cuenta el propio pago', function () {
            $payment = Payment::factory()->for($this->order)->create(['amount' => 900]);

            // 900 → 1000 cabe porque el saldo se calcula sin este pago
            $this->putJson("/api/payments/{$payment->id}", validPaymentPayload(['amount' => 1000]))
                ->assertOk()
                ->assertJsonPath('amount', '1000.00');

            $this->putJson("/api/payments/{$payment->id}", validPaymentPayload(['amount' => 1000.01]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount']);
        });

        it('permite cambiar un solo campo con PATCH', function () {
            $payment = Payment::factory()->for($this->order)->create(['amount' => 300, 'method' => 'efectivo']);

            $this->patchJson("/api/payments/{$payment->id}", ['method' => 'tarjeta_debito'])
                ->assertOk()
                ->assertJsonPath('method', 'tarjeta_debito')
                ->assertJsonPath('amount', '300.00');
        });

        it('con PATCH sin monto, revisa el monto actual contra el saldo', function () {
            $payment = Payment::factory()->for($this->order)->create(['amount' => 300]);
            // Otro pago que deja el saldo justo para este
            Payment::factory()->for($this->order)->create(['amount' => 700]);

            $this->patchJson("/api/payments/{$payment->id}", ['reference' => 'Recibo 9'])
                ->assertOk();
        });

        it('elimina un pago', function () {
            $payment = Payment::factory()->for($this->order)->create();

            $this->deleteJson("/api/payments/{$payment->id}")->assertNoContent();

            $this->assertModelMissing($payment);
        });
    });
});
