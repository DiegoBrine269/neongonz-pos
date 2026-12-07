<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;

/*
 * Agregar o quitar productos desde el detalle de la orden: el frontend manda
 * POST /orders/{id} multipart con `_method=PATCH` y la lista completa de
 * partidas (las guardadas con su `id`, tal cual; la nueva sin `id`).
 */

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());
    $this->disk = fakePrivateDisk();

    $this->order = Order::factory()->create(['total' => 600]);
    // Partida guardada por pieza con notas y archivo de arte: 2 × $300
    $this->disk->put('artworks/viejo.png', 'arte');
    $this->item = OrderItem::factory()->for($this->order)->create([
        'quantity' => 2, 'width' => 0, 'height' => 0, 'unit_price' => 300, 'subtotal' => 600,
        'notes' => 'Rosa', 'artwork_file_path' => 'artworks/viejo.png',
    ]);
});

/** La partida guardada, como la reenvía el frontend para conservarla. */
function keptItem(OrderItem $item): array
{
    return [
        'id' => $item->id, 'product_id' => $item->product_id, 'quantity' => '2',
        'width' => '0', 'height' => '0', 'unit_price' => '300', 'notes' => 'Rosa',
    ];
}

it('agrega un producto con archivo de arte y conserva la partida guardada', function () {
    $product = Product::factory()->withDimensions()->create(['cost' => 100]);

    $response = $this->post("/api/orders/{$this->order->id}", [
        '_method' => 'PATCH',
        'items' => [
            keptItem($this->item),
            [
                'product_id' => $product->id, 'quantity' => '1', 'width' => '100',
                'height' => '50', 'unit_price' => '1000',
                'artwork_file' => UploadedFile::fake()->image('nuevo.png'),
            ],
        ],
    ], ['Accept' => 'application/json'])
        ->assertOk()
        // 600 + 1 × 0.5 × 1 × 1000 = 1100
        ->assertJsonPath('total', '1100.00')
        ->assertJsonCount(2, 'items')
        ->assertJsonPath('items.1.subtotal', '500.00')
        ->assertJsonPath('items.1.unit_cost', '100.00');

    // La guardada no cambia: mismas notas y mismo archivo de arte
    $this->item->refresh();
    expect($this->item->notes)->toBe('Rosa')
        ->and($this->item->artwork_file_path)->toBe('artworks/viejo.png')
        ->and($this->item->subtotal)->toBe('600.00');
    $this->disk->assertExists('artworks/viejo.png');

    $new = OrderItem::find($response->json('items.1.id'));
    $this->disk->assertExists($new->artwork_file_path);
});

it('quita un producto y borra su archivo de arte', function () {
    $other = OrderItem::factory()->for($this->order)->create([
        'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 150, 'subtotal' => 150,
    ]);
    $this->order->update(['total' => 750]);

    $this->post("/api/orders/{$this->order->id}", [
        '_method' => 'PATCH',
        'items' => [[
            'id' => $other->id, 'product_id' => $other->product_id, 'quantity' => '1',
            'width' => '0', 'height' => '0', 'unit_price' => '150',
        ]],
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('total', '150.00')
        ->assertJsonCount(1, 'items');

    $this->assertModelMissing($this->item);
    $this->disk->assertMissing('artworks/viejo.png');
});

it('no deja quitar el último producto', function () {
    $this->post("/api/orders/{$this->order->id}", ['_method' => 'PATCH', 'items' => []], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items']);

    $this->assertModelExists($this->item);
});

it('no deja que el total quede por debajo de lo pagado', function () {
    $other = OrderItem::factory()->for($this->order)->create([
        'quantity' => 1, 'width' => 0, 'height' => 0, 'unit_price' => 150, 'subtotal' => 150,
    ]);
    Payment::factory()->for($this->order)->create(['amount' => 500]);

    $this->post("/api/orders/{$this->order->id}", [
        '_method' => 'PATCH',
        'items' => [[
            'id' => $other->id, 'product_id' => $other->product_id, 'quantity' => '1',
            'width' => '0', 'height' => '0', 'unit_price' => '150',
        ]],
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['total']);

    $this->assertModelExists($this->item);
});

describe('las partidas guardadas conservan su forma de cobro', function () {
    it('una partida por pieza no pide medidas aunque su producto ahora sea por medidas', function () {
        $this->item->product->update(['unit_id' => Unit::factory()->squareMeter()->create()->id]);
        $taza = Product::factory()->create();

        $this->post("/api/orders/{$this->order->id}", [
            '_method' => 'PATCH',
            'items' => [
                keptItem($this->item),
                ['product_id' => $taza->id, 'quantity' => '1', 'unit_price' => '100'],
            ],
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('items.0.subtotal', '600.00')
            ->assertJsonPath('total', '700.00');
    });

    it('una partida por m² sigue cobrándose por m² aunque su producto ya no sea por medidas', function () {
        $product = Product::factory()->create(); // ya no se cotiza por medidas
        $sign = OrderItem::factory()->for($this->order)->for($product)->create([
            'quantity' => 1, 'width' => 100, 'height' => 50, 'unit_price' => 1000, 'subtotal' => 500,
        ]);

        $this->post("/api/orders/{$this->order->id}", [
            '_method' => 'PATCH',
            'items' => [
                keptItem($this->item),
                [
                    'id' => $sign->id, 'product_id' => $product->id, 'quantity' => '1',
                    'width' => '100', 'height' => '50', 'unit_price' => '1000',
                ],
            ],
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('items.1.subtotal', '500.00')
            ->assertJsonPath('items.1.width', '100.00')
            ->assertJsonPath('total', '1100.00');
    });

    it('si la partida cambia de producto, se usa el del producto nuevo', function () {
        $sign = Product::factory()->withDimensions()->create();

        $this->post("/api/orders/{$this->order->id}", [
            '_method' => 'PATCH',
            'items' => [[...keptItem($this->item), 'product_id' => $sign->id]],
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.width', 'items.0.height']);
    });
});
