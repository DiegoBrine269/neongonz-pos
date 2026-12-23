<?php

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

function validOrderPayload(array $overrides = []): array
{
    return array_merge([
        'customer_id' => Customer::factory()->create()->id,
        'order_date' => '2026-12-01',
        'order_status_id' => orderStatusId(),
        'items' => [[
            // Se cotiza por medidas: 60×40 cm
            'product_id' => Product::factory()->withDimensions()->create(['price' => 1500, 'cost' => 800])->id,
            'quantity' => 2,
            'width' => 60,
            'height' => 40,
            'unit_price' => 1500,
            'notes' => 'Rosa neón',
        ]],
    ], $overrides);
}

function itemPayload(OrderItem|Product $source, array $overrides = []): array
{
    $base = $source instanceof OrderItem
        ? ['id' => $source->id, 'product_id' => $source->product_id]
        : ['product_id' => $source->id];

    // Sin dimensiones por defecto: subtotal = cantidad × precio
    return array_merge($base, [
        'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 100,
    ], $overrides);
}

it('rechaza peticiones sin token', function () {
    $this->getJson('/api/orders')->assertUnauthorized();
    $this->postJson('/api/orders', [])->assertUnauthorized();
    $this->getJson('/api/order-statuses')->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
        $this->disk = fakePrivateDisk();
    });

    describe('GET /api/order-statuses', function () {
        it('lista los estados', function () {
            OrderStatus::factory()->create(['name' => 'En curso']);
            OrderStatus::factory()->create(['name' => 'Cancelado']);

            $this->getJson('/api/order-statuses')
                ->assertOk()
                ->assertJsonCount(2)
                ->assertJsonPath('0.name', 'En curso');
        });
    });

    describe('GET /api/orders', function () {
        it('pagina de la más reciente a la más antigua con cliente y estado', function () {
            Order::factory()->create(['order_date' => '2026-11-01']);
            $newest = Order::factory()->create(['order_date' => '2026-12-01']);
            OrderItem::factory()->count(2)->for($newest)->create();

            $this->getJson('/api/orders')
                ->assertOk()
                ->assertJsonPath('total', 2)
                ->assertJsonPath('data.0.id', $newest->id)
                ->assertJsonPath('data.0.items_count', 2)
                ->assertJsonStructure(['data' => [[
                    'id', 'order_date', 'total',
                    'customer' => ['id', 'first_name', 'last_name'],
                    'status' => ['id', 'name'],
                ]], 'current_page', 'last_page', 'per_page']);
        });

        it('filtra por cliente, estado y rango de fechas', function () {
            $customer = Customer::factory()->create();
            $status = OrderStatus::factory()->create();
            Order::factory()->for($customer)->create(['order_status_id' => $status->id, 'order_date' => '2026-12-01']);
            Order::factory()->for($customer)->create(['order_date' => '2026-10-01']);
            Order::factory()->create(['order_date' => '2026-09-01']);

            $this->getJson("/api/orders?customer_id={$customer->id}")->assertJsonPath('total', 2);
            $this->getJson("/api/orders?order_status_id={$status->id}")->assertJsonPath('total', 1);
            $this->getJson('/api/orders?from=2026-11-15&to=2026-12-31')->assertJsonPath('total', 1);
        });

        it('filtra por saldo pendiente o pagadas e incluye lo pagado', function () {
            $pending = Order::factory()->create(['total' => 1000]);
            Payment::factory()->for($pending)->create(['amount' => 400]);
            $paid = Order::factory()->create(['total' => 500]);
            Payment::factory()->for($paid)->create(['amount' => 200]);
            Payment::factory()->for($paid)->create(['amount' => 300]);
            $unpaid = Order::factory()->create(['total' => 300]);

            $this->getJson('/api/orders?payment_status=pending')
                ->assertOk()
                ->assertJsonPath('total', 2)
                ->assertJsonPath('data', fn ($data) => collect($data)->pluck('id')->sort()->values()->all()
                    === collect([$pending->id, $unpaid->id])->sort()->values()->all());

            $this->getJson('/api/orders?payment_status=paid')
                ->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.id', $paid->id)
                ->assertJsonPath('data.0.paid', '500.00');
        });

        it('busca por folio o por nombre, correo o teléfono del cliente', function () {
            $ana = Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'López', 'email' => 'ana@x.com', 'phone' => '5511112222']);
            $luis = Customer::factory()->create(['first_name' => 'Luis', 'last_name' => 'Pérez', 'email' => 'luis@x.com', 'phone' => '5533334444']);
            $order = Order::factory()->for($ana)->create();
            Order::factory()->for($luis)->create();

            $this->getJson("/api/orders?search=%23{$order->id}")->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.id', $order->id);
            $this->getJson('/api/orders?search=ana lópez')->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.customer.first_name', 'Ana');
            $this->getJson('/api/orders?search=luis@')->assertJsonPath('total', 1);
            $this->getJson('/api/orders?search=33334444')->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.customer.first_name', 'Luis');
            $this->getJson('/api/orders?search=nadie')->assertJsonPath('total', 0);
        });

        it('busca el teléfono del cliente por dígitos, sin importar el formato', function () {
            $rosa = Customer::factory()->create(['first_name' => 'Rosa', 'phone' => '55 7777-8888']);
            Order::factory()->for($rosa)->create();
            Order::factory()->for(Customer::factory()->create(['phone' => '5511112222']))->create();

            $this->getJson('/api/orders?search='.urlencode('557777888'))->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.customer.first_name', 'Rosa');
            $this->getJson('/api/orders?search='.urlencode('(55) 7777'))->assertJsonPath('total', 1);
            $this->getJson('/api/orders?search='.urlencode('rosa 5577'))->assertJsonPath('total', 1);
        });

        it('busca sin distinguir tildes ni mayúsculas', function () {
            Order::factory()->for(Customer::factory()->create(['first_name' => 'José', 'last_name' => 'Peña']))->create();
            Order::factory()->for(Customer::factory()->create(['first_name' => 'JOSUÉ', 'last_name' => 'Ruiz']))->create();
            Order::factory()->for(Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pena']))->create();

            $search = fn (string $q) => collect($this->getJson('/api/orders?search='.urlencode($q))->assertOk()->json('data'))
                ->map(fn ($o) => $o['customer']['first_name'])->sort()->values()->all();

            expect($search('jose'))->toBe(['José'])
                ->and($search('JOSÉ PEÑA'))->toBe(['José'])
                ->and($search('josue'))->toBe(['JOSUÉ'])
                ->and($search('peña'))->toBe(['Ana', 'José'])
                ->and($search('Jósé'))->toBe(['José']);
        });

        it('busca en las partidas: nombre del producto y notas', function () {
            $vinil = Product::factory()->create(['name' => 'Vinil impreso']);
            $neon = Product::factory()->create(['name' => 'Letrero neón']);
            $mario = Customer::factory()->create(['first_name' => 'Mario']);
            $withVinil = Order::factory()->for($mario)->create();
            OrderItem::factory()->for($withVinil)->for($neon)->create(['notes' => null]);
            OrderItem::factory()->for($withVinil)->for($vinil)->create(['notes' => null]);
            $withNotes = Order::factory()->for(Customer::factory()->create(['first_name' => 'Lupe']))->create();
            OrderItem::factory()->for($withNotes)->for($neon)->create(['notes' => 'Color azul eléctrico']);
            $otherMario = Order::factory()->for($mario)->create();
            OrderItem::factory()->for($otherMario)->for($neon)->create(['notes' => null]);

            $ids = fn (string $q) => collect($this->getJson('/api/orders?search='.urlencode($q))->assertOk()->json('data'))
                ->pluck('id')->sort()->values()->all();

            expect($ids('vinil'))->toBe([$withVinil->id])
                ->and($ids('NEON'))->toBe(collect([$withVinil->id, $withNotes->id, $otherMario->id])->sort()->values()->all())
                ->and($ids('electrico'))->toBe([$withNotes->id])
                // Cada palabra puede estar en el cliente o en cualquier partida
                ->and($ids('mario vinil'))->toBe([$withVinil->id])
                ->and($ids('vinil neón'))->toBe([$withVinil->id])
                ->and($ids('lupe vinil'))->toBe([]);
        });

        it('valida los filtros', function () {
            $this->getJson('/api/orders?from=ayer&per_page=500&payment_status=debe')
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['from', 'per_page', 'payment_status']);
        });
    });

    describe('POST /api/orders', function () {
        it('crea la cotización calculando subtotal, costo y total en el servidor', function () {
            $payload = validOrderPayload();
            // Valores manipulados por el cliente: se ignoran
            $payload['total'] = 1;
            $payload['items'][0]['subtotal'] = 1;
            $payload['items'][0]['unit_cost'] = 1;
            $payload['items'][] = itemPayload(Product::factory()->create(['cost' => 50]), [
                'quantity' => 1.5, 'unit_price' => 99.99,
            ]);

            // Partida 1 (60×40 cm): 0.6 × 0.4 × 2 × 1500 = 720
            // Partida 2 (sin medidas): 1.5 × 99.99 = 149.985 → 149.99 → $150 (múltiplo de 5)
            $response = $this->postJson('/api/orders', $payload)
                ->assertCreated()
                ->assertJsonPath('total', '870.00')
                ->assertJsonPath('order_date', '2026-12-01')
                ->assertJsonPath('customer.id', $payload['customer_id'])
                ->assertJsonPath('items.0.subtotal', '720.00')
                ->assertJsonPath('items.1.subtotal', '150.00')
                ->assertJsonPath('items.0.unit_cost', '800.00')
                ->assertJsonPath('items.0.notes', 'Rosa neón')
                ->assertJsonPath('items.1.unit_cost', '50.00')
                ->assertJsonStructure(['items' => [['product' => ['id', 'name', 'unit' => ['symbol']]]]]);

            $this->assertDatabaseCount('order_items', 2);
            $this->assertDatabaseHas('orders', ['id' => $response->json('id'), 'total' => 870]);
        });

        it('cobra por m² solo si el producto se cotiza por medidas', function (bool $byArea, array $item, string $subtotal) {
            $product = $byArea ? Product::factory()->withDimensions()->create() : Product::factory()->create();

            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload($product, $item)],
            ]))
                ->assertCreated()
                ->assertJsonPath('items.0.subtotal', $subtotal);
        })->with([
            'por medidas, 250×120 cm, 3 piezas' => [true, ['width' => 250, 'height' => 120, 'quantity' => 3, 'unit_price' => 1234.56], '11115.00'], // 11,111.04 → 11,115
            'por medidas, 33.33×33.33 cm' => [true, ['width' => 33.33, 'height' => 33.33, 'quantity' => 1, 'unit_price' => 100], '15.00'], // 11.11 → 15
            'por pieza, sin medidas' => [false, ['width' => 0, 'height' => 0, 'quantity' => 3, 'unit_price' => 100], '300.00'],
            'por pieza, ignora las medidas' => [false, ['width' => 50, 'height' => 50, 'quantity' => 3, 'unit_price' => 100], '300.00'],
        ]);

        it('rechaza una partida cuyo subtotal no cabe en decimal(10,2)', function () {
            // Cada campo está dentro de su máximo, pero 100 m × 100 m × 10 × $99,999 no cabe
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload(Product::factory()->withDimensions()->create(), [
                    'width' => 10000, 'height' => 10000, 'quantity' => 10, 'unit_price' => 99999,
                ])],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.subtotal'])
                ->assertJsonMissingValidationErrors(['total'])
                ->assertJsonPath('errors', fn ($e) => str_contains($e['items.0.subtotal'][0], '99,999,999.99'));

            $this->assertDatabaseCount('orders', 0);
        });

        it('acepta el subtotal más alto que cabe ya redondeado a múltiplo de 5', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload(Product::factory()->create(), ['quantity' => 1, 'unit_price' => '99999995'])],
            ]))
                ->assertCreated()
                ->assertJsonPath('total', '99999995.00');
        });

        it('rechaza un subtotal que al redondearlo ya no cabe', function () {
            // $99,999,995.01 → $100,000,000
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload(Product::factory()->create(), ['quantity' => 1, 'unit_price' => '99999995.01'])],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.subtotal']);
        });

        it('rechaza un total que no cabe aunque cada partida sí quepa', function () {
            $product = Product::factory()->create();

            $this->postJson('/api/orders', validOrderPayload([
                'items' => [
                    itemPayload($product, ['quantity' => 1, 'unit_price' => 60000000]),
                    itemPayload($product, ['quantity' => 1, 'unit_price' => 60000000]),
                ],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['total'])
                ->assertJsonMissingValidationErrors(['items.0.subtotal', 'items.1.subtotal']);
        });

        it('registra un anticipo opcional con la fecha de la cotización', function () {
            // total: 0.6 × 0.4 × 2 × 1500 = 720
            $response = $this->postJson('/api/orders', validOrderPayload([
                'order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN),
                'payment' => ['amount' => 300, 'method' => 'efectivo', 'reference' => 'Recibo 1'],
            ]))
                ->assertCreated()
                ->assertJsonPath('paid', '300.00')
                ->assertJsonCount(1, 'payments')
                ->assertJsonPath('payments.0.payment_date', '2026-12-01')
                ->assertJsonPath('payments.0.method', 'efectivo');

            $this->assertDatabaseHas('payments', [
                'order_id' => $response->json('id'), 'amount' => 300, 'reference' => 'Recibo 1',
            ]);
        });

        it('sin anticipo no crea pagos', function () {
            $this->postJson('/api/orders', validOrderPayload())
                ->assertCreated()
                ->assertJsonCount(0, 'payments')
                ->assertJsonPath('paid', null);

            $this->assertDatabaseCount('payments', 0);
        });

        it('permite un anticipo igual al total', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN),
                'payment' => ['amount' => 720, 'method' => 'transferencia'],
            ]))->assertCreated();
        });

        it('no permite un anticipo mayor al total', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN),
                'payment' => ['amount' => 720.01, 'method' => 'efectivo'],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['payment.amount'])
                ->assertJsonPath('errors', fn ($e) => str_contains($e['payment.amount'][0], '720.00'));

            $this->assertDatabaseCount('orders', 0);
        });

        it('valida los campos del anticipo', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN),
                'payment' => ['amount' => -5, 'method' => 'trueque', 'payment_date' => 'mañana'],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['payment.amount', 'payment.method', 'payment.payment_date']);

            $this->postJson('/api/orders', validOrderPayload(['order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN), 'payment' => ['reference' => 'x']]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['payment.amount', 'payment.method']);
        });

        it('acepta el anticipo en multipart junto con archivos', function () {
            $payload = validOrderPayload(['order_status_id' => orderStatusId(OrderStatus::CONFIRMING_DESIGN), 'payment' => ['amount' => '100.50', 'method' => 'tarjeta_debito']]);
            $payload['items'][0]['artwork_file'] = UploadedFile::fake()->image('arte.png');

            $this->post('/api/orders', $payload, ['Accept' => 'application/json'])
                ->assertCreated()
                ->assertJsonPath('paid', '100.50');
        });

        it('rechaza más de 2 decimales en medidas, cantidad y precio', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload(Product::factory()->create(), [
                    'width' => 10.125, 'height' => 1.001, 'quantity' => 1.555, 'unit_price' => 9.999,
                ])],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([
                    'items.0.width', 'items.0.height', 'items.0.quantity', 'items.0.unit_price',
                ]);
        });

        it('usa costo 0 si el producto no tiene costo', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload(Product::factory()->create(['cost' => null]))],
            ]))
                ->assertCreated()
                ->assertJsonPath('items.0.unit_cost', '0.00');
        });

        it('guarda el archivo de arte de una partida', function () {
            $payload = validOrderPayload();
            $payload['items'][0]['artwork_file'] = UploadedFile::fake()->create('arte.pdf', 200, 'application/pdf');

            $response = $this->post('/api/orders', $payload, ['Accept' => 'application/json'])
                ->assertCreated();

            $path = OrderItem::find($response->json('items.0.id'))->artwork_file_path;
            expect($path)->toStartWith('artworks/');
            $this->disk->assertExists($path);

            // Bucket privado: URL firmada temporal y sin exponer la ruta
            $response
                ->assertJsonPath('items.0.artwork_url', fn ($url) => str_starts_with($url, "https://signed.test/{$path}?expires="))
                ->assertJsonMissingPath('items.0.artwork_file_path');
        });

        it('la URL del archivo de arte caduca según private_url_ttl', function () {
            Carbon::setTestNow('2026-12-01 10:00:00');
            config(['filesystems.private_url_ttl' => 15]);
            $payload = validOrderPayload();
            $payload['items'][0]['artwork_file'] = UploadedFile::fake()->image('arte.png');

            $url = $this->post('/api/orders', $payload, ['Accept' => 'application/json'])
                ->assertCreated()
                ->json('items.0.artwork_url');

            expect($url)->toEndWith('?expires='.strtotime('2026-12-01 10:15:00'));
        });

        it('sin archivo de arte, artwork_url es null', function () {
            $this->postJson('/api/orders', validOrderPayload())
                ->assertCreated()
                ->assertJsonPath('items.0.artwork_url', null);
        });

        it('valida campos obligatorios', function () {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['customer_id', 'order_date', 'order_status_id', 'items']);
        });

        it('exige al menos un producto', function () {
            $this->postJson('/api/orders', validOrderPayload(['items' => []]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items']);
        });

        it('valida cada partida', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [['product_id' => 999, 'quantity' => 0, 'width' => -1, 'unit_price' => -5]],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([
                    'items.0.product_id', 'items.0.quantity', 'items.0.width', 'items.0.unit_price',
                ]);
        });

        it('valida que cliente y estado existan y el formato de fecha', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'customer_id' => 999, 'order_status_id' => 999, 'order_date' => '01/12/2026',
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['customer_id', 'order_status_id', 'order_date']);
        });

        it('no permite cotizar un producto desactivado', function () {
            $this->postJson('/api/orders', validOrderPayload([
                'items' => [itemPayload(Product::factory()->inactive()->create())],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.product_id']);
        });

        it('rechaza archivos de arte con extensión no permitida', function () {
            $payload = validOrderPayload();
            $payload['items'][0]['artwork_file'] = UploadedFile::fake()->create('virus.exe', 10);

            $this->post('/api/orders', $payload, ['Accept' => 'application/json'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.artwork_file']);

            $this->assertDatabaseCount('orders', 0);
        });
    });

    describe('GET /api/orders/{id}', function () {
        it('muestra la cotización con sus partidas', function () {
            $order = Order::factory()->create();
            OrderItem::factory()->for($order)->create();

            $this->getJson("/api/orders/{$order->id}")
                ->assertOk()
                ->assertJsonPath('id', $order->id)
                ->assertJsonCount(1, 'items')
                ->assertJsonStructure(['customer', 'status', 'items' => [['product' => ['unit']]]]);
        });

        it('responde 404 si no existe', function () {
            $this->getJson('/api/orders/999')->assertNotFound();
        });
    });

    describe('PATCH /api/orders/{id}', function () {
        it('cambia solo el estado sin tocar las partidas', function () {
            $order = Order::factory()->create(['total' => 500]);
            $item = OrderItem::factory()->for($order)->create();
            $status = OrderStatus::factory()->create(['name' => 'Para entrega']);

            $this->patchJson("/api/orders/{$order->id}", ['order_status_id' => $status->id])
                ->assertOk()
                ->assertJsonPath('status.name', 'Para entrega')
                ->assertJsonPath('total', '500.00')
                ->assertJsonPath('items.0.id', $item->id);
        });
    });

    describe('PUT /api/orders/{id}', function () {
        it('actualiza, agrega y elimina partidas y recalcula el total', function () {
            $order = Order::factory()->create();
            $kept = OrderItem::factory()->for($order)->create();
            $removed = OrderItem::factory()->for($order)->create();
            $newProduct = Product::factory()->create(['cost' => 30]);

            $this->putJson("/api/orders/{$order->id}", validOrderPayload([
                'customer_id' => $order->customer_id,
                'items' => [
                    itemPayload($kept, ['quantity' => 3, 'unit_price' => 100]),
                    itemPayload($newProduct, ['quantity' => 1, 'unit_price' => 50]),
                ],
            ]))
                ->assertOk()
                ->assertJsonCount(2, 'items')
                ->assertJsonPath('total', '350.00')
                ->assertJsonPath('items.0.subtotal', '300.00');

            $this->assertModelMissing($removed);
            $this->assertDatabaseHas('order_items', [
                'order_id' => $order->id, 'product_id' => $newProduct->id, 'unit_cost' => 30,
            ]);
        });

        it('conserva el costo original si la partida no cambia de producto', function () {
            $order = Order::factory()->create();
            $item = OrderItem::factory()->for($order)->create(['unit_cost' => 10]);
            $item->product->update(['cost' => 999]);

            $this->putJson("/api/orders/{$order->id}", validOrderPayload(['items' => [itemPayload($item)]]))
                ->assertOk()
                ->assertJsonPath('items.0.unit_cost', '10.00');
        });

        it('permite conservar un producto desactivado pero no agregarlo de nuevo', function () {
            $order = Order::factory()->create();
            $item = OrderItem::factory()->for($order)->create();
            $item->product->update(['is_active' => false]);

            $this->putJson("/api/orders/{$order->id}", validOrderPayload(['items' => [itemPayload($item)]]))
                ->assertOk();

            $this->putJson("/api/orders/{$order->id}", validOrderPayload([
                'items' => [itemPayload($item), itemPayload($item->product)],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.1.product_id'])
                ->assertJsonMissingValidationErrors(['items.0.product_id']);
        });

        it('también valida el subtotal máximo al editar', function () {
            $order = Order::factory()->create();
            $item = OrderItem::factory()->withDimensions()->for($order)->create();

            $this->putJson("/api/orders/{$order->id}", validOrderPayload([
                'items' => [itemPayload($item, [
                    'width' => 10000, 'height' => 10000, 'quantity' => 10, 'unit_price' => 99999,
                ])],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.subtotal']);
        });

        it('no permite que el nuevo total quede por debajo de lo pagado', function () {
            $order = Order::factory()->create(['total' => 1000]);
            $item = OrderItem::factory()->for($order)->create();
            Payment::factory()->for($order)->create(['amount' => 500]);

            $this->putJson("/api/orders/{$order->id}", validOrderPayload([
                'items' => [itemPayload($item, ['quantity' => 1, 'unit_price' => 494.99])], // → $495
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['total']);

            // Queda pagada: no puede seguir en "Pendiente de pago"
            $this->putJson("/api/orders/{$order->id}", validOrderPayload([
                'order_status_id' => orderStatusId(OrderStatus::FINISHED),
                'items' => [itemPayload($item, ['quantity' => 1, 'unit_price' => 500])],
            ]))
                ->assertOk()
                ->assertJsonPath('paid', '500.00');
        });

        it('no permite editar partidas de otra cotización', function () {
            $order = Order::factory()->create();
            $foreign = OrderItem::factory()->create();

            $this->putJson("/api/orders/{$order->id}", validOrderPayload(['items' => [itemPayload($foreign)]]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.id']);
        });

        it('reemplaza el archivo de arte y borra el anterior', function () {
            $this->disk->put('artworks/viejo.pdf', 'x');
            $order = Order::factory()->create();
            $item = OrderItem::factory()->for($order)->create(['artwork_file_path' => 'artworks/viejo.pdf']);

            $this->post("/api/orders/{$order->id}", [
                '_method' => 'PUT',
                ...validOrderPayload(['items' => [itemPayload($item, [
                    'artwork_file' => UploadedFile::fake()->image('nuevo.png'),
                ])]]),
            ], ['Accept' => 'application/json'])->assertOk();

            $newPath = $item->fresh()->artwork_file_path;
            expect($newPath)->toStartWith('artworks/')->not->toBe('artworks/viejo.pdf');
            $this->disk->assertMissing('artworks/viejo.pdf');
            $this->disk->assertExists($newPath);
        });

        it('exige todos los campos', function () {
            $order = Order::factory()->create();

            $this->putJson("/api/orders/{$order->id}", ['order_status_id' => $order->order_status_id])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['customer_id', 'order_date', 'items']);
        });
    });

    describe('DELETE /api/orders/{id}', function () {
        it('elimina la cotización, sus partidas y sus archivos', function () {
            $this->disk->put('artworks/arte.pdf', 'x');
            $order = Order::factory()->create();
            $item = OrderItem::factory()->for($order)->create(['artwork_file_path' => 'artworks/arte.pdf']);

            $this->deleteJson("/api/orders/{$order->id}")->assertNoContent();

            $this->assertModelMissing($order);
            $this->assertModelMissing($item);
            $this->disk->assertMissing('artworks/arte.pdf');
        });

        it('elimina una cotización con pagos junto con sus pagos', function () {
            $order = Order::factory()->create();
            $item = OrderItem::factory()->for($order)->create();
            $payment = $order->payments()->create([
                'amount' => 100, 'payment_date' => '2026-12-01', 'method' => 'efectivo',
            ]);
            $other = Order::factory()->create();
            $otherPayment = $other->payments()->create([
                'amount' => 50, 'payment_date' => '2026-12-01', 'method' => 'efectivo',
            ]);

            $this->deleteJson("/api/orders/{$order->id}")->assertNoContent();

            $this->assertModelMissing($order);
            $this->assertModelMissing($item);
            $this->assertModelMissing($payment);
            $this->assertModelExists($otherPayment);
        });
    });
});
