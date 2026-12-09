<?php

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Station;
use App\Models\User;
use Brick\Math\BigDecimal;
use Laravel\Sanctum\Sanctum;

/** Cotización con una partida de `$price` (sin medidas, cantidad 1). */
function feeOrderPayload(float|string $price, bool $delivery = true, array $overrides = []): array
{
    return array_merge([
        'customer_id' => Customer::factory()->create()->id,
        'order_date' => '2026-12-01',
        'order_status_id' => orderStatusId(),
        'items' => [[
            'product_id' => Product::factory()->create()->id,
            'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => $price,
        ]],
        ...($delivery ? ['delivery' => [
            'station_id' => Station::factory()->create()->id,
            'delivery_datetime' => '2026-12-05 15:30',
        ]] : []),
    ], $overrides);
}

/** Cotización guardada con una partida de `$subtotal` y, si se pide, entrega. */
function feeOrder(string $subtotal, bool $delivery = false): Order
{
    $fee = Order::deliveryFeeFor(BigDecimal::of($subtotal), $delivery);
    $order = Order::factory()->create([
        'order_date' => '2026-12-01',
        'delivery_fee' => (string) $fee,
        'total' => (string) BigDecimal::of($subtotal)->plus($fee),
    ]);
    OrderItem::factory()->for($order)->create([
        'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => $subtotal, 'subtotal' => $subtotal,
    ]);
    if ($delivery) {
        Delivery::factory()->for($order)->create();
    }

    return $order;
}

function deliveryPatch(): array
{
    return ['delivery' => [
        'station_id' => Station::factory()->create()->id,
        'delivery_datetime' => '2026-12-05 15:30',
    ]];
}

describe('Order::deliveryFeeFor', function () {
    it('cobra $25 solo con entrega y por debajo de $500', function (string $subtotal, bool $delivery, string $fee) {
        expect((string) Order::deliveryFeeFor(BigDecimal::of($subtotal), $delivery))->toBe($fee);
    })->with([
        'con entrega, $499.99' => ['499.99', true, '25.00'],
        'con entrega, $500 exactos' => ['500.00', true, '0'],
        'con entrega, $1,200' => ['1200.00', true, '0'],
        'sin entrega, $100' => ['100.00', false, '0'],
    ]);
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
        fakePrivateDisk();
    });

    describe('POST /api/orders', function () {
        it('suma la cuota de entrega al total si los productos suman menos de $500', function () {
            $response = $this->postJson('/api/orders', feeOrderPayload(495))
                ->assertCreated()
                ->assertJsonPath('delivery_fee', '25.00')
                ->assertJsonPath('total', '520.00');

            $this->assertDatabaseHas('orders', [
                'id' => $response->json('id'),
                'delivery_fee' => 25,
                'total' => 520,
            ]);
        });

        it('decide la cuota con el subtotal ya redondeado', function () {
            // $495.01 se cobra como $500: ya no paga cuota
            $this->postJson('/api/orders', feeOrderPayload(495.01))
                ->assertCreated()
                ->assertJsonPath('delivery_fee', '0.00')
                ->assertJsonPath('total', '500.00');
        });

        it('no cobra cuota desde $500 o sin entrega', function (float $price, bool $delivery, string $total) {
            $this->postJson('/api/orders', feeOrderPayload($price, $delivery))
                ->assertCreated()
                ->assertJsonPath('delivery_fee', '0.00')
                ->assertJsonPath('total', $total);
        })->with([
            '$500 exactos con entrega' => [500, true, '500.00'],
            '$100 sin entrega' => [100, false, '100.00'],
        ]);

        it('el anticipo puede cubrir la cuota, pero no pasarse del total', function () {
            $this->postJson('/api/orders', feeOrderPayload(100, overrides: [
                'order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN),
                'payment' => ['amount' => 125, 'method' => 'efectivo'],
            ]))->assertCreated()->assertJsonPath('paid', '125.00');

            $this->postJson('/api/orders', feeOrderPayload(100, overrides: [
                'order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN),
                'payment' => ['amount' => 125.01, 'method' => 'efectivo'],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['payment.amount' => 'El anticipo no puede ser mayor que el total ($125.00).']);
        });
    });

    describe('PATCH / PUT /api/orders/{id}', function () {
        it('al asignar una entrega agrega la cuota', function () {
            $order = feeOrder('300.00');

            $this->patchJson("/api/orders/{$order->id}", deliveryPatch())
                ->assertOk()
                ->assertJsonPath('delivery_fee', '25.00')
                ->assertJsonPath('total', '325.00');
        });

        it('al quitar la entrega quita la cuota', function () {
            $order = feeOrder('300.00', delivery: true);
            expect($order->total)->toBe('325.00');

            $this->patchJson("/api/orders/{$order->id}", ['delivery' => null])
                ->assertOk()
                ->assertJsonPath('delivery_fee', '0.00')
                ->assertJsonPath('total', '300.00');
        });

        it('al cambiar la estación conserva la cuota', function () {
            $order = feeOrder('300.00', delivery: true);

            $this->patchJson("/api/orders/{$order->id}", deliveryPatch())
                ->assertOk()
                ->assertJsonPath('delivery_fee', '25.00')
                ->assertJsonPath('total', '325.00');
        });

        it('recalcula la cuota cuando cambian los productos', function () {
            $order = feeOrder('300.00', delivery: true);
            $item = $order->items()->first();
            $put = fn (int $price) => $this->putJson("/api/orders/{$order->id}", [
                'customer_id' => $order->customer_id,
                'order_date' => '2026-12-01',
                'order_status_id' => $order->order_status_id,
                'items' => [[
                    'id' => $item->id, 'product_id' => $item->product_id,
                    'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => $price,
                ]],
            ]);

            // Llega a $500: ya no paga cuota
            $put(500)->assertOk()->assertJsonPath('delivery_fee', '0.00')->assertJsonPath('total', '500.00');
            // Baja de $500: vuelve a pagarla
            $put(450)->assertOk()->assertJsonPath('delivery_fee', '25.00')->assertJsonPath('total', '475.00');
        });

        it('cambiar solo el estado no recalcula el total', function () {
            // Cotización vieja, anterior a la cuota: con entrega pero sin cuota
            $order = feeOrder('300.00');
            Delivery::factory()->for($order)->create();

            $this->patchJson("/api/orders/{$order->id}", ['order_status_id' => OrderStatus::factory()->create()->id])
                ->assertOk()
                ->assertJsonPath('delivery_fee', '0.00')
                ->assertJsonPath('total', '300.00');
        });

        it('no deja quitar la entrega si el total quedaría por debajo de lo pagado', function () {
            $order = feeOrder('300.00', delivery: true);
            Payment::factory()->for($order)->create(['amount' => 325]);

            $this->patchJson("/api/orders/{$order->id}", ['delivery' => null])
                ->assertUnprocessable()
                ->assertJsonValidationErrors([
                    'total' => 'El nuevo total ($300.00) es menor que lo ya pagado ($325.00). Ajusta o elimina pagos primero.',
                ]);

            expect($order->fresh()->total)->toBe('325.00');
            expect($order->deliveries()->count())->toBe(1);
        });

        it('al subir productos con entrega, compara lo pagado contra el total con cuota', function () {
            // Pagado 320 de 325; los productos bajan a 295 → total 320: justo lo pagado
            $order = feeOrder('300.00', delivery: true);
            Payment::factory()->for($order)->create(['amount' => 320]);
            $item = $order->items()->first();

            $this->patchJson("/api/orders/{$order->id}", ['items' => [[
                'id' => $item->id, 'product_id' => $item->product_id,
                'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 295,
            ]]])->assertOk()->assertJsonPath('total', '320.00');
        });
    });

    it('un pago puede cubrir el saldo con la cuota incluida', function () {
        $order = feeOrder('100.00', delivery: true);

        $this->postJson("/api/orders/{$order->id}/payments", [
            'amount' => 125, 'method' => 'efectivo', 'payment_date' => '2026-12-01',
        ])->assertCreated();
    });

    it('el listado y el detalle incluyen la cuota', function () {
        $order = feeOrder('100.00', delivery: true);

        $this->getJson("/api/orders/{$order->id}")->assertJsonPath('delivery_fee', '25.00');
        $this->getJson('/api/orders')->assertJsonPath('data.0.delivery_fee', '25.00');
    });
});
