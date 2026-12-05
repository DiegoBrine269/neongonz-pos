<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\OrderStatusSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * Regla: al crear una orden sin anticipo, el estado solo puede ser
 * "Pendiente de pago" (1). Con anticipo, solo 2, 3, 4 o 5
 * (Por confirmar diseño, En proceso, Lista para entrega, Finalizada).
 * Validación en StoreOrderRequest.
 *
 * Al editar se puede elegir cualquier estado, salvo que una orden ya pagada
 * (pagado >= total) no puede quedar en "Pendiente de pago" (UpdateOrderRequest).
 */

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());
    fakePrivateDisk();
    orderStatusId();
});

/** Payload válido (total $720) con o sin anticipo de $100. */
function statusRulePayload(int $statusId, bool $deposit): array
{
    return validOrderPayload([
        'order_status_id' => $statusId,
        ...($deposit ? ['payment' => ['amount' => 100, 'method' => 'efectivo']] : []),
    ]);
}

it('siembra el catálogo de estados con IDs fijos', function () {
    (new OrderStatusSeeder)->run(); // correrlo dos veces no duplica

    expect(OrderStatus::orderBy('id')->pluck('name', 'id')->all())->toBe([
        1 => 'Pendiente de pago',
        2 => 'Por confirmar diseño',
        3 => 'En proceso',
        4 => 'Lista para entrega',
        5 => 'Finalizada',
        6 => 'Cancelada',
    ]);
});

describe('sin anticipo', function () {
    it('crea la orden como Pendiente de pago', function () {
        $this->postJson('/api/orders', statusRulePayload(OrderStatus::PENDING_PAYMENT, false))
            ->assertCreated()
            ->assertJsonPath('order_status_id', OrderStatus::PENDING_PAYMENT);
    });

    it('rechaza cualquier otro estado', function (int $statusId) {
        $this->postJson('/api/orders', statusRulePayload($statusId, false))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'order_status_id' => 'Sin anticipo, la orden se crea como Pendiente de pago.',
            ]);

        $this->assertDatabaseCount('orders', 0);
    })->with([2, 3, 4, 5, 6]);
});

describe('con anticipo', function () {
    it('acepta los estados 2 a 5', function (int $statusId) {
        $this->postJson('/api/orders', statusRulePayload($statusId, true))
            ->assertCreated()
            ->assertJsonPath('order_status_id', $statusId)
            ->assertJsonPath('paid', '100.00');
    })->with([2, 3, 4, 5]);

    it('rechaza Pendiente de pago y Cancelada', function (int $statusId) {
        $this->postJson('/api/orders', statusRulePayload($statusId, true))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'order_status_id' => 'Con anticipo, el estado debe ser Por confirmar diseño, En proceso, Lista para entrega o Finalizada.',
            ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    })->with([1, 6]);

    it('aplica la regla también en multipart', function () {
        $this->post('/api/orders', statusRulePayload(OrderStatus::PENDING_PAYMENT, true), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['order_status_id']);
    });
});

it('al editar se puede cambiar a cualquier estado', function () {
    $order = Order::factory()->create(['order_status_id' => OrderStatus::PENDING_PAYMENT]);

    $this->patchJson("/api/orders/{$order->id}", ['order_status_id' => OrderStatus::CANCELLED])
        ->assertOk()
        ->assertJsonPath('order_status_id', OrderStatus::CANCELLED);
});

describe('orden pagada', function () {
    beforeEach(function () {
        $this->order = Order::factory()->create([
            'order_status_id' => OrderStatus::FINISHED, 'total' => 600, 'delivery_fee' => 0,
        ]);
        $this->item = OrderItem::factory()->for($this->order)->create([
            'quantity' => 2, 'width' => 0, 'height' => 0, 'unit_price' => 300, 'subtotal' => 600,
        ]);
    });

    it('no puede regresar a Pendiente de pago', function () {
        Payment::factory()->for($this->order)->create(['amount' => 600]);

        $this->patchJson("/api/orders/{$this->order->id}", ['order_status_id' => OrderStatus::PENDING_PAYMENT])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'order_status_id' => 'La orden ya está pagada: no puede quedar como Pendiente de pago.',
            ]);

        expect($this->order->fresh()->order_status_id)->toBe(OrderStatus::FINISHED);
    });

    it('sí puede cambiar a otro estado', function () {
        Payment::factory()->for($this->order)->create(['amount' => 600]);

        $this->patchJson("/api/orders/{$this->order->id}", ['order_status_id' => OrderStatus::CANCELLED])
            ->assertOk();
    });

    it('con saldo pendiente sí puede quedar en Pendiente de pago', function () {
        Payment::factory()->for($this->order)->create(['amount' => 599.99]);

        $this->patchJson("/api/orders/{$this->order->id}", ['order_status_id' => OrderStatus::PENDING_PAYMENT])
            ->assertOk();
    });

    it('usa el nuevo total si en la misma petición suben las partidas', function () {
        Payment::factory()->for($this->order)->create(['amount' => 600]);

        $this->patchJson("/api/orders/{$this->order->id}", [
            'order_status_id' => OrderStatus::PENDING_PAYMENT,
            'items' => [[
                'id' => $this->item->id, 'product_id' => $this->item->product_id,
                'quantity' => 3, 'unit_price' => 300,
            ]],
        ])
            ->assertOk()
            ->assertJsonPath('total', '900.00')
            ->assertJsonPath('order_status_id', OrderStatus::PENDING_PAYMENT);
    });
});
