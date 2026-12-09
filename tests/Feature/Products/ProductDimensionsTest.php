<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/*
 * Regla: un producto se cotiza por medidas (ancho × alto, por m²) si su unidad
 * es el metro cuadrado (símbolo "m²", Unit::SQUARE_METER_SYMBOL). No se captura:
 * la API lo expone como `requires_dimensions`, calculado de la unidad. Si sí, la
 * orden exige ancho y alto mayores a 0; si no, no se piden, se guardan en 0 y
 * se cobra cantidad × precio.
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
    /** Crea un producto por la API con la unidad dada. */
    function createProductWithUnit(Unit $unit, array $extra = [])
    {
        return test()->postJson('/api/products', [
            'product_category_id' => ProductCategory::factory()->create()->id,
            'unit_id' => $unit->id,
            'name' => 'Producto',
            ...$extra,
        ]);
    }

    it('un producto con unidad m² se cotiza por medidas', function () {
        createProductWithUnit(Unit::factory()->squareMeter()->create())
            ->assertCreated()
            ->assertJsonPath('requires_dimensions', true);
    });

    it('con cualquier otra unidad no se cotiza por medidas', function (string $name, string $symbol) {
        createProductWithUnit(Unit::factory()->create(['name' => $name, 'symbol' => $symbol]))
            ->assertCreated()
            ->assertJsonPath('requires_dimensions', false);
    })->with([
        'pieza' => ['Pieza', 'pz'],
        'metro lineal' => ['Metro lineal', 'm'],
    ]);

    it('ya no se puede capturar: lo que mande el cliente se ignora', function () {
        createProductWithUnit(Unit::factory()->create(['symbol' => 'pz']), ['requires_dimensions' => true])
            ->assertCreated()
            ->assertJsonPath('requires_dimensions', false);
    });

    it('cambia al cambiar la unidad del producto', function () {
        $product = Product::factory()->create();
        $m2 = Unit::factory()->squareMeter()->create();

        $this->patchJson("/api/products/{$product->id}", ['unit_id' => $m2->id])
            ->assertOk()
            ->assertJsonPath('requires_dimensions', true);

        $this->getJson('/api/products')->assertJsonPath('0.requires_dimensions', true);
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

        // 1.2 × 0.8 × 2 × $100 = $192 → $195 (múltiplo de 5)
        $this->postJson('/api/orders', validOrderPayload([
            'items' => [itemWithoutDimensions($product, ['width' => 120, 'height' => 80])],
        ]))
            ->assertCreated()
            ->assertJsonPath('items.0.subtotal', '195.00')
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
    it('quita la columna y al revertir la llena según la unidad', function () {
        $migration = require database_path('migrations/2026_12_07_000000_drop_requires_dimensions_from_products.php');
        expect(Schema::hasColumn('products', 'requires_dimensions'))->toBeFalse();

        $sign = Product::factory()->withDimensions()->create(['name' => 'Letrero']);
        $mug = Product::factory()->create(['name' => 'Taza']);

        $migration->down();
        expect(DB::table('products')->pluck('requires_dimensions', 'name')->map(fn ($v) => (bool) $v)->all())
            ->toBe(['Letrero' => true, 'Taza' => false]);

        $migration->up();
        expect(Schema::hasColumn('products', 'requires_dimensions'))->toBeFalse();
    });
});
