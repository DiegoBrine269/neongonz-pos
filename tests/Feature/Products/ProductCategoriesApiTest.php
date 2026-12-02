<?php

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('rechaza peticiones sin token', function () {
    $this->getJson('/api/product-categories')->assertUnauthorized();
    $this->postJson('/api/product-categories', [])->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
    });

    describe('GET /api/product-categories', function () {
        it('por defecto lista solo las activas con su número de productos', function () {
            $neon = ProductCategory::factory()->create(['name' => 'Neón']);
            ProductCategory::factory()->create(['is_active' => false]);
            Product::factory()->count(2)->create(['product_category_id' => $neon->id]);

            $this->getJson('/api/product-categories')
                ->assertOk()
                ->assertJsonCount(1)
                ->assertJsonPath('0.name', 'Neón')
                ->assertJsonPath('0.products_count', 2);
        });

        it('con ?all=1 incluye las desactivadas, ordenadas por nombre', function () {
            ProductCategory::factory()->create(['name' => 'Neón']);
            ProductCategory::factory()->create(['name' => 'Acrílico', 'is_active' => false]);

            $this->getJson('/api/product-categories?all=1')
                ->assertOk()
                ->assertJsonCount(2)
                ->assertJsonPath('0.name', 'Acrílico')
                ->assertJsonPath('0.is_active', false);
        });
    });

    describe('POST /api/product-categories', function () {
        it('crea una categoría', function () {
            $this->postJson('/api/product-categories', ['name' => '  Neón flex ', 'description' => 'Letreros'])
                ->assertCreated()
                ->assertJsonPath('name', 'Neón flex')
                ->assertJsonPath('products_count', 0);

            $this->assertDatabaseHas('product_categories', ['name' => 'Neón flex', 'is_active' => true]);
        });

        it('valida nombre obligatorio y único', function () {
            ProductCategory::factory()->create(['name' => 'Neón']);

            $this->postJson('/api/product-categories', [])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['name']);

            $this->postJson('/api/product-categories', ['name' => 'Neón'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['name']);
        });
    });

    describe('PUT / PATCH /api/product-categories/{id}', function () {
        it('actualiza conservando su propio nombre', function () {
            $category = ProductCategory::factory()->create(['name' => 'Neón']);

            $this->putJson("/api/product-categories/{$category->id}", ['name' => 'Neón', 'description' => 'Nueva'])
                ->assertOk()
                ->assertJsonPath('description', 'Nueva');
        });

        it('permite desactivar con PATCH', function () {
            $category = ProductCategory::factory()->create();

            $this->patchJson("/api/product-categories/{$category->id}", ['is_active' => false])
                ->assertOk()
                ->assertJsonPath('is_active', false)
                ->assertJsonPath('name', $category->name);
        });

        it('responde 404 si no existe', function () {
            $this->getJson('/api/product-categories/999')->assertNotFound();
        });
    });

    describe('DELETE /api/product-categories/{id}', function () {
        it('elimina una categoría sin productos', function () {
            $category = ProductCategory::factory()->create();

            $this->deleteJson("/api/product-categories/{$category->id}")->assertNoContent();

            $this->assertModelMissing($category);
        });

        it('no elimina una categoría con productos', function () {
            $product = Product::factory()->create();

            $this->deleteJson("/api/product-categories/{$product->product_category_id}")
                ->assertStatus(409)
                ->assertJsonPath('message', fn ($m) => str_contains($m, 'Desactívala'));
        });
    });
});
