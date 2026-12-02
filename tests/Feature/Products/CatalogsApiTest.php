<?php

use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());
});

it('lista solo las categorías activas, por nombre', function () {
    ProductCategory::factory()->create(['name' => 'Vinil']);
    ProductCategory::factory()->create(['name' => 'Acrílico']);
    ProductCategory::factory()->create(['name' => 'Oculta', 'is_active' => false]);

    $this->getJson('/api/product-categories')
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.name', 'Acrílico');
});

it('lista las unidades', function () {
    Unit::factory()->create(['name' => 'Pieza', 'symbol' => 'pz']);

    $this->getJson('/api/units')
        ->assertOk()
        ->assertJsonPath('0.symbol', 'pz');
});
