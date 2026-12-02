<?php

use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('rechaza peticiones sin token', function () {
    $this->getJson('/api/units')->assertUnauthorized();
    $this->postJson('/api/units', [])->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
    });

    it('lista las unidades ordenadas por nombre con su número de productos', function () {
        $pieza = Unit::factory()->create(['name' => 'Pieza', 'symbol' => 'pz']);
        Unit::factory()->create(['name' => 'Metro', 'symbol' => 'm']);
        Product::factory()->create(['unit_id' => $pieza->id]);

        $this->getJson('/api/units')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.name', 'Metro')
            ->assertJsonPath('1.products_count', 1);
    });

    it('crea una unidad', function () {
        $this->postJson('/api/units', ['name' => ' Metro cuadrado ', 'symbol' => 'm²'])
            ->assertCreated()
            ->assertJsonPath('name', 'Metro cuadrado')
            ->assertJsonPath('symbol', 'm²');
    });

    it('valida campos obligatorios y que nombre y símbolo sean únicos', function () {
        Unit::factory()->create(['name' => 'Pieza', 'symbol' => 'pz']);

        $this->postJson('/api/units', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'symbol']);

        $this->postJson('/api/units', ['name' => 'Pieza', 'symbol' => 'pz'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'symbol']);
    });

    it('actualiza conservando su propio nombre y símbolo', function () {
        $unit = Unit::factory()->create(['name' => 'Pieza', 'symbol' => 'pz']);

        $this->putJson("/api/units/{$unit->id}", ['name' => 'Pieza', 'symbol' => 'pza'])
            ->assertOk()
            ->assertJsonPath('symbol', 'pza');
    });

    it('permite cambiar un solo campo con PATCH', function () {
        $unit = Unit::factory()->create(['name' => 'Pieza', 'symbol' => 'pz']);

        $this->patchJson("/api/units/{$unit->id}", ['symbol' => 'pza'])
            ->assertOk()
            ->assertJsonPath('name', 'Pieza');
    });

    it('elimina una unidad sin productos', function () {
        $unit = Unit::factory()->create();

        $this->deleteJson("/api/units/{$unit->id}")->assertNoContent();

        $this->assertModelMissing($unit);
    });

    it('no elimina una unidad en uso', function () {
        $product = Product::factory()->create();

        $this->deleteJson("/api/units/{$product->unit_id}")->assertStatus(409);
    });
});
