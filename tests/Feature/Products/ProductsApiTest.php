<?php

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function validProductPayload(array $overrides = []): array
{
    return array_merge([
        'product_category_id' => ProductCategory::factory()->create()->id,
        'unit_id' => Unit::factory()->create()->id,
        'name' => 'Letrero neón 60cm',
        'sku' => 'NEON-060',
        'description' => 'Neón flex rosa',
        'price' => 1500,
        'cost' => 800.5,
        'is_active' => true,
    ], $overrides);
}

it('rechaza peticiones sin token', function () {
    $this->getJson('/api/products')->assertUnauthorized();
    $this->postJson('/api/products', [])->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
    });

    describe('GET /api/products', function () {
        it('lista los productos ordenados por nombre con categoría y unidad', function () {
            Product::factory()->create(['name' => 'Zeta']);
            Product::factory()->create(['name' => 'Alfa']);

            $this->getJson('/api/products')
                ->assertOk()
                ->assertJsonCount(2)
                ->assertJsonPath('0.name', 'Alfa')
                ->assertJsonPath('1.name', 'Zeta')
                ->assertJsonStructure([[
                    'id', 'name', 'sku', 'price', 'is_active',
                    'category' => ['id', 'name'],
                    'unit' => ['id', 'name', 'symbol'],
                ]]);
        });
    });

    describe('POST /api/products', function () {
        it('crea un producto', function () {
            $payload = validProductPayload();

            $this->postJson('/api/products', $payload)
                ->assertCreated()
                ->assertJsonPath('name', 'Letrero neón 60cm')
                ->assertJsonPath('price', '1500.00')
                ->assertJsonPath('is_active', true)
                ->assertJsonPath('unit.id', $payload['unit_id']);

            $this->assertDatabaseHas('products', ['sku' => 'NEON-060', 'cost' => 800.5]);
        });

        it('acepta precio, costo, sku y descripción vacíos', function () {
            $this->postJson('/api/products', validProductPayload([
                'sku' => null, 'price' => null, 'cost' => null, 'description' => null,
            ]))->assertCreated();
        });

        it('valida campos obligatorios', function () {
            $this->postJson('/api/products', [])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['product_category_id', 'unit_id', 'name']);
        });

        it('valida que categoría y unidad existan y que el precio no sea negativo', function () {
            $this->postJson('/api/products', validProductPayload([
                'product_category_id' => 999, 'unit_id' => 999, 'price' => -1,
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['product_category_id', 'unit_id', 'price']);
        });

        it('no permite SKU duplicado', function () {
            Product::factory()->create(['sku' => 'NEON-060']);

            $this->postJson('/api/products', validProductPayload())
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['sku']);
        });
    });

    describe('GET /api/products/{id}', function () {
        it('muestra un producto', function () {
            $product = Product::factory()->create();

            $this->getJson("/api/products/{$product->id}")
                ->assertOk()
                ->assertJsonPath('id', $product->id)
                ->assertJsonPath('category.id', $product->product_category_id);
        });

        it('responde 404 si no existe', function () {
            $this->getJson('/api/products/999')->assertNotFound();
        });
    });

    describe('PUT /api/products/{id}', function () {
        it('actualiza un producto conservando su propio SKU', function () {
            $product = Product::factory()->create(['sku' => 'NEON-060']);

            $this->putJson("/api/products/{$product->id}", validProductPayload(['name' => 'Nuevo nombre']))
                ->assertOk()
                ->assertJsonPath('name', 'Nuevo nombre')
                ->assertJsonPath('sku', 'NEON-060');
        });

        it('no permite tomar el SKU de otro producto', function () {
            Product::factory()->create(['sku' => 'OCUPADO']);
            $product = Product::factory()->create();

            $this->putJson("/api/products/{$product->id}", validProductPayload(['sku' => 'OCUPADO']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['sku']);
        });
    });

    describe('PATCH /api/products/{id}', function () {
        it('permite actualizar un solo campo', function () {
            $product = Product::factory()->create();

            $this->patchJson("/api/products/{$product->id}", ['is_active' => false])
                ->assertOk()
                ->assertJsonPath('is_active', false)
                ->assertJsonPath('name', $product->name);
        });
    });

    describe('DELETE /api/products/{id}', function () {
        it('elimina un producto sin ventas', function () {
            $product = Product::factory()->create();

            $this->deleteJson("/api/products/{$product->id}")->assertNoContent();

            $this->assertModelMissing($product);
        });

        it('no elimina un producto que ya tiene ventas', function () {
            $product = Product::factory()->create();

            // Venta mínima: estado → cliente → orden → partida
            // (cuando existan factories de Order/OrderItem, se reemplaza por OrderItem::factory())
            $statusId = DB::table('order_statuses')->insertGetId(['name' => 'Pendiente']);
            $customerId = DB::table('customers')->insertGetId([
                'first_name' => 'Ana', 'last_name' => 'López', 'email' => 'ana@example.com', 'phone' => '5512345678',
            ]);
            $orderId = DB::table('orders')->insertGetId([
                'customer_id' => $customerId, 'order_status_id' => $statusId,
                'order_date' => now()->toDateString(), 'total' => 1,
            ]);
            DB::table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $product->id, 'quantity' => 1, 'width' => 0,
                'height' => 0, 'unit_price' => 1, 'unit_cost' => 1, 'subtotal' => 1,
            ]);

            $this->deleteJson("/api/products/{$product->id}")
                ->assertStatus(409)
                ->assertJsonPath('message', fn ($m) => str_contains($m, 'Desactívalo'));

            $this->assertModelExists($product);
        });
    });
});
