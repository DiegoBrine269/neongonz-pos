<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Regla: `products.requires_dimensions` indica si el producto se cotiza por
 * medidas (ancho × alto, por m²). Si sí, la orden exige ancho y alto mayores
 * a 0; si no, no se piden, se guardan en 0 y se cobra cantidad × precio.
 */

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());
    fakePrivateDisk();
});

/** Partida de `$product` sin medidas (cantidad 2 × $100). */
function itemWithoutDimensions(Product $product, array $overrides = []): array
{
    return [
        'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100,
        ...$overrides,
    ];
}

describe('productos', function () {
    it('por defecto un producto no se cotiza por medidas', function () {
        $this->postJson('/api/products', [
            'product_category_id' => ProductCategory::factory()->create()->id,
            'unit_id' => Unit::factory()->create()->id,
            'name' => 'Taza',
        ])
            ->assertCreated()
            ->assertJsonPath('requires_dimensions', false);
    });

    it('guarda y cambia si se cotiza por medidas', function () {
        $response = $this->postJson('/api/products', [
            'product_category_id' => ProductCategory::factory()->create()->id,
            'unit_id' => Unit::factory()->create()->id,
            'name' => 'Letrero neón',
            'requires_dimensions' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('requires_dimensions', true);

        $id = $response->json('id');
        $this->patchJson("/api/products/{$id}", ['requires_dimensions' => false])
            ->assertOk()
            ->assertJsonPath('requires_dimensions', false);

        $this->getJson('/api/products')->assertJsonPath('0.requires_dimensions', false);
    });

    it('valida que sea booleano', function () {
        $product = Product::factory()->create();

        $this->patchJson("/api/products/{$product->id}", ['requires_dimensions' => 'quizá'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['requires_dimensions']);
    });
});

describe('órdenes', function () {
    it('un producto sin medidas no las pide y se cobra cantidad × precio', function () {
        $product = Product::factory()->create();

        $this->postJson('/api/orders', validOrderPayload([
            'items' => [itemWithoutDimensions($product)],
        ]))
            ->assertCreated()
            ->assertJsonPath('items.0.subtotal', '200.00')
            ->assertJsonPath('items.0.width', '0.00')
            ->assertJsonPath('items.0.height', '0.00');
    });

    it('si se mandan medidas a un producto sin medidas, se ignoran', function () {
        $product = Product::factory()->create();

        $this->postJson('/api/orders', validOrderPayload([
            'items' => [itemWithoutDimensions($product, ['width' => 120, 'height' => 80])],
        ]))
            ->assertCreated()
            ->assertJsonPath('items.0.subtotal', '200.00')
            ->assertJsonPath('items.0.width', '0.00')
            ->assertJsonPath('items.0.height', '0.00');
    });

    it('un producto por medidas exige ancho y alto', function (array $dimensions) {
        $product = Product::factory()->withDimensions()->create();

        $this->postJson('/api/orders', validOrderPayload([
            'items' => [itemWithoutDimensions($product, $dimensions)],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'items.0.width' => 'Escribe el ancho: este producto se cotiza por medidas.',
                'items.0.height' => 'Escribe el alto: este producto se cotiza por medidas.',
            ]);

        $this->assertDatabaseCount('orders', 0);
    })->with([
        'sin medidas' => [[]],
        'en 0' => [['width' => 0, 'height' => 0]],
        'vacías' => [['width' => null, 'height' => null]],
    ]);

    it('un producto por medidas cobra por m²', function () {
        $product = Product::factory()->withDimensions()->create();

        // 1.2 × 0.8 × 2 × $100 = $192
        $this->postJson('/api/orders', validOrderPayload([
            'items' => [itemWithoutDimensions($product, ['width' => 120, 'height' => 80])],
        ]))
            ->assertCreated()
            ->assertJsonPath('items.0.subtotal', '192.00')
            ->assertJsonPath('items.0.width', '120.00');
    });

    it('en una orden con varios productos solo marca los que van por medidas', function () {
        $byPiece = Product::factory()->create();
        $byArea = Product::factory()->withDimensions()->create();

        $this->postJson('/api/orders', validOrderPayload([
            'items' => [itemWithoutDimensions($byPiece), itemWithoutDimensions($byArea, ['width' => 50])],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1.height'])
            ->assertJsonMissingValidationErrors(['items.0.width', 'items.0.height', 'items.1.width']);
    });

    it('al editar también aplica la regla', function () {
        $order = Order::factory()->create();
        $item = OrderItem::factory()->for($order)->create(); // producto sin medidas
        $byArea = Product::factory()->withDimensions()->create();

        $this->putJson("/api/orders/{$order->id}", validOrderPayload([
            'items' => [
                itemWithoutDimensions($item->product, ['id' => $item->id, 'width' => 30, 'height' => 30]),
                itemWithoutDimensions($byArea),
            ],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1.width', 'items.1.height'])
            ->assertJsonMissingValidationErrors(['items.0.width']);
    });
});

describe('migración', function () {
    it('marca por medidas los productos que ya se cotizaron con ancho y alto', function () {
        $migration = require database_path('migrations/2026_12_04_000000_add_requires_dimensions_to_products.php');
        $migration->down();

        $category = ProductCategory::factory()->create();
        $unit = Unit::factory()->create();
        // Sin el modelo: su default incluiría la columna que aún no existe
        $make = fn (string $name) => DB::table('products')->insertGetId([
            'product_category_id' => $category->id, 'unit_id' => $unit->id, 'name' => $name,
        ]);
        $sign = $make('Letrero');
        $mug = $make('Taza');
        $onlyWidth = $make('Solo ancho');

        $order = Order::factory()->create();
        $item = fn (int $productId, $w, $h) => DB::table('order_items')->insert([
            'order_id' => $order->id, 'product_id' => $productId, 'quantity' => 1, 'width' => $w,
            'height' => $h, 'unit_price' => 1, 'unit_cost' => 1, 'subtotal' => 1,
        ]);
        $item($sign, 60, 40);
        $item($mug, 0, 0);
        $item($onlyWidth, 50, 0);

        $migration->up();

        expect(Product::pluck('requires_dimensions', 'name')->all())->toBe([
            'Letrero' => true, 'Taza' => false, 'Solo ancho' => false,
        ]);
    });
});
