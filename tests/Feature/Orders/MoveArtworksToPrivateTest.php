<?php

use App\Models\OrderItem;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->public = Storage::fake('public');
    $this->private = fakePrivateDisk();
});

it('mueve los archivos de arte del disco público al privado', function () {
    $this->public->put('artworks/a.png', 'contenido');
    OrderItem::factory()->create(['artwork_file_path' => 'artworks/a.png']);

    $this->artisan('artworks:move-to-private')->assertSuccessful();

    $this->private->assertExists('artworks/a.png');
    expect($this->private->get('artworks/a.png'))->toBe('contenido');
    $this->public->assertMissing('artworks/a.png');
});

it('omite los que ya están en el privado y avisa de los que no existen', function () {
    $this->private->put('artworks/ya.png', 'x');
    OrderItem::factory()->create(['artwork_file_path' => 'artworks/ya.png']);
    OrderItem::factory()->create(['artwork_file_path' => 'artworks/perdido.png']);
    OrderItem::factory()->create(['artwork_file_path' => null]);

    $this->artisan('artworks:move-to-private')
        ->expectsOutputToContain('No existe en el origen: artworks/perdido.png')
        ->assertSuccessful();

    $this->private->assertExists('artworks/ya.png');
});

it('con --dry-run no mueve nada', function () {
    $this->public->put('artworks/a.png', 'x');
    OrderItem::factory()->create(['artwork_file_path' => 'artworks/a.png']);

    $this->artisan('artworks:move-to-private --dry-run')
        ->expectsOutputToContain('[simulación] Movido: artworks/a.png')
        ->assertSuccessful();

    $this->public->assertExists('artworks/a.png');
    $this->private->assertMissing('artworks/a.png');
});
