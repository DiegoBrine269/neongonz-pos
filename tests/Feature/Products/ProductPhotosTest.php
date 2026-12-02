<?php

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

function photoPayload(array $overrides = []): array
{
    return array_merge([
        'product_category_id' => ProductCategory::factory()->create()->id,
        'unit_id' => Unit::factory()->create()->id,
        'name' => 'Letrero con foto',
        'price' => 1500,
    ], $overrides);
}

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());

    $this->disk = fakePrivateDisk();
});

describe('POST /api/products con foto', function () {
    it('guarda la foto en el disco privado y devuelve una URL firmada temporal', function () {
        Carbon::setTestNow('2026-12-01 10:00:00');
        config(['filesystems.private_url_ttl' => 30]);

        $response = $this->post('/api/products', photoPayload([
            'photo' => UploadedFile::fake()->image('letrero.jpg', 800, 600),
        ]), ['Accept' => 'application/json'])->assertCreated();

        $product = Product::find($response->json('id'));
        expect($product->photo)->toStartWith('products/');
        $this->disk->assertExists($product->photo);

        $expires = Carbon::parse('2026-12-01 10:30:00')->getTimestamp();
        $response
            ->assertJsonPath('photo_url', "https://signed.test/{$product->photo}?expires={$expires}")
            // La ruta interna del bucket no se expone
            ->assertJsonMissingPath('photo');
    });

    it('sin foto, photo_url es null', function () {
        $this->postJson('/api/products', photoPayload())
            ->assertCreated()
            ->assertJsonPath('photo_url', null);

        expect($this->disk->allFiles())->toBeEmpty();
    });

    it('acepta jpg, png y webp', function (string $file) {
        $this->post('/api/products', photoPayload([
            'photo' => UploadedFile::fake()->image($file),
        ]), ['Accept' => 'application/json'])->assertCreated();
    })->with(['foto.jpg', 'foto.png', 'foto.webp']);

    it('rechaza archivos que no son imagen, SVG e imágenes de más de 5 MB', function (UploadedFile $file) {
        $this->post('/api/products', photoPayload(['photo' => $file]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['photo']);

        expect($this->disk->allFiles())->toBeEmpty();
    })->with([
        'PDF' => fn () => UploadedFile::fake()->create('ficha.pdf', 100, 'application/pdf'),
        'SVG' => fn () => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
        'GIF' => fn () => UploadedFile::fake()->image('anim.gif'),
        'más de 5 MB' => fn () => UploadedFile::fake()->image('grande.jpg')->size(5121),
    ]);

    it('borra la foto subida si falla el guardado en la base de datos', function () {
        Product::saving(fn () => throw new RuntimeException('BD caída'));

        $this->withoutExceptionHandling();
        expect(fn () => $this->post('/api/products', photoPayload([
            'photo' => UploadedFile::fake()->image('letrero.jpg'),
        ]), ['Accept' => 'application/json']))->toThrow(RuntimeException::class);

        expect($this->disk->allFiles())->toBeEmpty();
    });
});

describe('PUT / PATCH /api/products/{id} con foto', function () {
    beforeEach(function () {
        $this->disk->put('products/vieja.jpg', 'x');
        $this->product = Product::factory()->create();
        $this->product->forceFill(['photo' => 'products/vieja.jpg'])->save();
    });

    it('reemplaza la foto (POST + _method=PUT) y borra la anterior', function () {
        $response = $this->post("/api/products/{$this->product->id}", [
            '_method' => 'PUT',
            ...photoPayload(['photo' => UploadedFile::fake()->image('nueva.png')]),
        ], ['Accept' => 'application/json'])->assertOk();

        $newPath = $this->product->fresh()->photo;
        expect($newPath)->not->toBe('products/vieja.jpg')->toStartWith('products/');
        $this->disk->assertExists($newPath);
        $this->disk->assertMissing('products/vieja.jpg');
        expect($response->json('photo_url'))->toContain($newPath);
    });

    it('quita la foto con remove_photo', function () {
        $this->patchJson("/api/products/{$this->product->id}", ['remove_photo' => true])
            ->assertOk()
            ->assertJsonPath('photo_url', null);

        expect($this->product->fresh()->photo)->toBeNull();
        $this->disk->assertMissing('products/vieja.jpg');
    });

    it('conserva la foto si no se manda nada de foto', function () {
        $this->patchJson("/api/products/{$this->product->id}", ['name' => 'Otro nombre'])
            ->assertOk()
            ->assertJsonPath('name', 'Otro nombre');

        expect($this->product->fresh()->photo)->toBe('products/vieja.jpg');
        $this->disk->assertExists('products/vieja.jpg');
    });

    it('si llegan foto nueva y remove_photo, gana la foto nueva', function () {
        $this->post("/api/products/{$this->product->id}", [
            '_method' => 'PATCH',
            'remove_photo' => '1',
            'photo' => UploadedFile::fake()->image('nueva.webp'),
        ], ['Accept' => 'application/json'])->assertOk();

        expect($this->product->fresh()->photo)->toStartWith('products/')->not->toBe('products/vieja.jpg');
    });

    it('no borra la foto anterior si la nueva es inválida', function () {
        $this->post("/api/products/{$this->product->id}", [
            '_method' => 'PATCH',
            'photo' => UploadedFile::fake()->create('virus.exe', 10),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->disk->assertExists('products/vieja.jpg');
        expect($this->disk->allFiles())->toHaveCount(1);
    });
});

describe('DELETE /api/products/{id}', function () {
    it('borra la foto junto con el producto', function () {
        $this->disk->put('products/foto.jpg', 'x');
        $product = Product::factory()->create();
        $product->forceFill(['photo' => 'products/foto.jpg'])->save();

        $this->deleteJson("/api/products/{$product->id}")->assertNoContent();

        $this->disk->assertMissing('products/foto.jpg');
    });
});

it('el listado incluye photo_url de cada producto', function () {
    $this->disk->put('products/a.jpg', 'x');
    $withPhoto = Product::factory()->create(['name' => 'A con foto']);
    $withPhoto->forceFill(['photo' => 'products/a.jpg'])->save();
    Product::factory()->create(['name' => 'B sin foto']);

    $this->getJson('/api/products')
        ->assertOk()
        ->assertJsonPath('0.photo_url', fn ($url) => str_contains($url, 'products/a.jpg'))
        ->assertJsonPath('1.photo_url', null);
});
