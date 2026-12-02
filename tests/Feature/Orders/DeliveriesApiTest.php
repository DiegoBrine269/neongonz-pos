<?php

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\Station;
use App\Models\TransportLine;
use App\Models\TransportSystem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;

/** Cotización válida de 1 partida (100.00) con la entrega indicada. */
function orderWithDelivery(?array $delivery = null, array $overrides = []): array
{
    return array_merge([
        'customer_id' => Customer::factory()->create()->id,
        'order_date' => '2026-12-01',
        'order_status_id' => OrderStatus::factory()->create()->id,
        'items' => [[
            'product_id' => Product::factory()->create()->id,
            'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 100,
        ]],
        ...($delivery === null ? [] : ['delivery' => $delivery]),
    ], $overrides);
}

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());
    fakePrivateDisk();

    $metro = TransportSystem::factory()->create(['name' => 'Metro', 'icon' => 'metro.png']);
    $line = TransportLine::factory()->for($metro)->create(['line_number' => '2', 'color' => '#00529B']);
    $this->station = Station::factory()->for($line)->create(['name' => 'Zócalo']);
});

describe('POST /api/orders con entrega', function () {
    it('asigna la entrega y la devuelve con estación, sistema y línea', function () {
        $response = $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-05 15:30',
        ]))->assertCreated();

        $response
            ->assertJsonPath('delivery.station_id', $this->station->id)
            ->assertJsonPath('delivery.delivery_datetime', '2026-12-05 15:30')
            ->assertJsonPath('delivery.station.name', 'Zócalo')
            ->assertJsonPath('delivery.station.transport_line.line_number', '2')
            ->assertJsonPath('delivery.station.transport_line.transport_system.name', 'Metro')
            ->assertJsonPath('delivery.station.transport_line.color', '#00529B');

        $this->assertDatabaseHas('deliveries', [
            'order_id' => $response->json('id'),
            'station_id' => $this->station->id,
        ]);
    });

    it('acepta el formato de datetime-local (con T)', function () {
        $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-05T09:00',
        ]))
            ->assertCreated()
            ->assertJsonPath('delivery.delivery_datetime', '2026-12-05 09:00');
    });

    it('acepta la entrega en multipart junto con archivos', function () {
        $payload = orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-05 15:30',
        ]);
        $payload['items'][0]['artwork_file'] = UploadedFile::fake()->image('arte.png');

        $this->post('/api/orders', $payload, ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('delivery.station.name', 'Zócalo');
    });

    it('sin entrega no crea ninguna', function (array $extra) {
        $this->postJson('/api/orders', orderWithDelivery(overrides: $extra))
            ->assertCreated()
            ->assertJsonPath('delivery', null);

        expect(Delivery::count())->toBe(0);
    })->with([
        'sin la llave' => [[]],
        'con null' => [['delivery' => null]],
    ]);

    it('exige estación y fecha y hora si viene la entrega', function () {
        $this->postJson('/api/orders', orderWithDelivery(['station_id' => null, 'delivery_datetime' => '']))
            ->assertUnprocessable()
            ->assertJsonPath('errors', fn ($errors) => $errors['delivery.station_id'] === ['Elige la estación de entrega.']
                && $errors['delivery.delivery_datetime'] === ['Elige la fecha y hora de entrega.']);
    });

    it('valida que la estación exista y el formato de fecha y hora', function () {
        $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => 9999,
            'delivery_datetime' => '05/12/2026 3pm',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery.station_id', 'delivery.delivery_datetime']);

        expect(Order::count())->toBe(0);
    });

    it('rechaza campos de más en la entrega (p. ej. order_id)', function () {
        $other = Order::factory()->create();

        $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-05 15:30',
            'order_id' => $other->id,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery']);
    });

    it('no permite una entrega antes de la fecha de la cotización', function () {
        $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-11-30 18:00',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'delivery.delivery_datetime' => 'La entrega no puede ser antes de la fecha de la cotización.',
            ]);
    });

    it('permite entregar el mismo día de la cotización', function () {
        $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-01 00:00',
        ]))->assertCreated();
    });

    it('no guarda nada si falla la entrega', function () {
        Delivery::creating(fn () => throw new RuntimeException('BD caída'));

        $this->withoutExceptionHandling();
        expect(fn () => $this->postJson('/api/orders', orderWithDelivery([
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-05 15:30',
        ])))->toThrow(RuntimeException::class);

        expect(Order::count())->toBe(0)
            ->and(OrderItem::count())->toBe(0);
    });
});

describe('PATCH / PUT /api/orders/{id} con entrega', function () {
    beforeEach(function () {
        $this->order = Order::factory()->create(['order_date' => '2026-12-01', 'total' => 100]);
        $this->item = OrderItem::factory()->for($this->order)->create([
            'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 100, 'subtotal' => 100,
        ]);
    });

    it('asigna una entrega a una cotización que no tenía', function () {
        $this->patchJson("/api/orders/{$this->order->id}", ['delivery' => [
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-12-10 12:00',
        ]])
            ->assertOk()
            ->assertJsonPath('delivery.station.name', 'Zócalo')
            ->assertJsonPath('delivery.delivery_datetime', '2026-12-10 12:00')
            // Las partidas no se tocan; el total suma la cuota (menos de $500)
            ->assertJsonPath('items.0.id', $this->item->id)
            ->assertJsonPath('delivery_fee', '25.00')
            ->assertJsonPath('total', '125.00');
    });

    it('cambia la estación y la hora sin crear otra entrega', function () {
        $delivery = Delivery::factory()->for($this->order)->create();
        $other = Station::factory()->create(['name' => 'Indios Verdes']);

        $this->patchJson("/api/orders/{$this->order->id}", ['delivery' => [
            'station_id' => $other->id,
            'delivery_datetime' => '2026-12-11 17:45',
        ]])
            ->assertOk()
            ->assertJsonPath('delivery.id', $delivery->id)
            ->assertJsonPath('delivery.station.name', 'Indios Verdes')
            ->assertJsonPath('delivery.delivery_datetime', '2026-12-11 17:45');

        expect(Delivery::count())->toBe(1);
    });

    it('quita la entrega con delivery null', function () {
        $delivery = Delivery::factory()->for($this->order)->create();

        $this->patchJson("/api/orders/{$this->order->id}", ['delivery' => null])
            ->assertOk()
            ->assertJsonPath('delivery', null);

        $this->assertModelMissing($delivery);
    });

    it('quita la entrega con delivery vacío en multipart', function () {
        $delivery = Delivery::factory()->for($this->order)->create();

        $this->post("/api/orders/{$this->order->id}", ['_method' => 'PATCH', 'delivery' => ''], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('delivery', null);

        $this->assertModelMissing($delivery);
    });

    it('si no viene delivery, la entrega no se toca', function () {
        $delivery = Delivery::factory()->for($this->order)->create(['delivery_datetime' => '2026-12-09 10:00']);
        $status = OrderStatus::factory()->create();

        $this->patchJson("/api/orders/{$this->order->id}", ['order_status_id' => $status->id])
            ->assertOk()
            ->assertJsonPath('delivery.id', $delivery->id)
            ->assertJsonPath('delivery.delivery_datetime', '2026-12-09 10:00');
    });

    it('en PUT la entrega es opcional', function () {
        $delivery = Delivery::factory()->for($this->order)->create();

        $this->putJson("/api/orders/{$this->order->id}", [
            'customer_id' => $this->order->customer_id,
            'order_date' => '2026-12-01',
            'order_status_id' => $this->order->order_status_id,
            'items' => [[
                'id' => $this->item->id, 'product_id' => $this->item->product_id,
                'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 100,
            ]],
        ])->assertOk()->assertJsonPath('delivery.id', $delivery->id);
    });

    it('compara contra la fecha guardada si no se manda order_date', function () {
        $this->patchJson("/api/orders/{$this->order->id}", ['delivery' => [
            'station_id' => $this->station->id,
            'delivery_datetime' => '2026-11-30 10:00',
        ]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery.delivery_datetime']);
    });

    it('compara contra la nueva fecha si se cambia order_date', function () {
        $this->patchJson("/api/orders/{$this->order->id}", [
            'order_date' => '2026-12-15',
            'delivery' => ['station_id' => $this->station->id, 'delivery_datetime' => '2026-12-10 10:00'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery.delivery_datetime']);
    });

    it('no cambia la entrega si la validación falla', function () {
        $delivery = Delivery::factory()->for($this->order)->create(['station_id' => $this->station->id]);

        $this->patchJson("/api/orders/{$this->order->id}", ['delivery' => [
            'station_id' => 9999,
            'delivery_datetime' => '2026-12-10 10:00',
        ]])->assertUnprocessable();

        expect($delivery->fresh()->station_id)->toBe($this->station->id);
    });
});

describe('GET /api/orders', function () {
    it('incluye la entrega con su estación', function () {
        $order = Order::factory()->create();
        Delivery::factory()->for($order)->for($this->station)->create(['delivery_datetime' => '2026-12-05 15:30']);
        Order::factory()->create(['order_date' => '2026-01-01']);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.delivery.station.name', 'Zócalo')
            ->assertJsonPath('data.0.delivery.delivery_datetime', '2026-12-05 15:30')
            ->assertJsonPath('data.1.delivery', null);
    });
});

describe('DELETE /api/orders/{id}', function () {
    it('elimina la entrega junto con la cotización', function () {
        $order = Order::factory()->create();
        $delivery = Delivery::factory()->for($order)->create();

        $this->deleteJson("/api/orders/{$order->id}")->assertNoContent();

        $this->assertModelMissing($order);
        $this->assertModelMissing($delivery);
    });
});
