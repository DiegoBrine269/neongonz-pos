<?php

use App\Models\OrderStatus;
use App\Support\PrivateFiles;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Simula el disco privado (App\Support\PrivateFiles). El disco falso no sabe
 * firmar URLs, así que la "firma" incluye la ruta y la caducidad para poder
 * comprobarlas: https://signed.test/{ruta}?expires={timestamp}
 */
function fakePrivateDisk(): FilesystemAdapter
{
    $disk = Storage::fake(PrivateFiles::diskName());
    $disk->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration) => "https://signed.test/{$path}?expires={$expiration->getTimestamp()}"
    );

    return $disk;
}

/**
 * Siembra el catálogo de estados (IDs fijos de OrderStatus) y regresa `$id`.
 * Útil al crear órdenes por la API, donde el estado depende del anticipo.
 */
function orderStatusId(int $id = OrderStatus::PENDING_PAYMENT): int
{
    (new OrderStatusSeeder)->run();

    return $id;
}
