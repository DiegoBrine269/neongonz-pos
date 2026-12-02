<?php

use App\Models\Station;
use App\Models\TransportLine;
use App\Models\TransportSystem;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/** Respuesta de ArcGIS: una "feature" por estación. */
function arcgisFeatures(array $stations, bool $more = false): array
{
    return [
        'features' => array_map(fn ($s) => ['attributes' => $s], $stations),
        ...($more ? ['exceededTransferLimit' => true] : []),
    ];
}

/**
 * Simula la API de CDMX. `$overrides` va antes que las respuestas por
 * defecto, porque Http::fake usa la primera que coincida.
 */
function fakeArcgis(array $overrides = []): void
{
    Http::preventStrayRequests();
    Http::fake($overrides + [
        // Capa 0 = Metro Estaciones
        '*/FeatureServer/0/*' => Http::response(arcgisFeatures([
            ['nombre' => 'Pino Suárez', 'linea' => '01'],
            ['nombre' => 'Pino Suárez', 'linea' => '02'],
            ['nombre' => 'Zócalo', 'linea' => '02'],
            ['nombre' => 'Sin línea'],
            ['linea' => '02', 'ruta' => 'Sin nombre'],
        ])),
        // Capa 2 = Metrobús Estaciones
        '*/FeatureServer/2/*' => Http::response(arcgisFeatures([
            ['nombre' => 'Insurgentes', 'linea' => '1'],
        ])),
        // Capa 10 = Cablebús Estaciones
        '*/FeatureServer/10/*' => Http::response(arcgisFeatures([
            ['nombre' => 'Indios Verdes', 'linea' => '01'],
            ['nombre' => 'Santa Marta', 'linea' => '02'],
        ])),
        '*' => Http::response(arcgisFeatures([])),
    ]);
}

beforeEach(function () {
    Http::preventStrayRequests();
});

it('guarda cada estación con su línea, y la línea con su sistema y color', function () {
    fakeArcgis();
    $this->artisan('app:sync-stations')->assertSuccessful();

    $zocalo = Station::with('transportLine.transportSystem')->firstWhere('name', 'Zócalo');
    expect($zocalo->transportLine->line_number)->toBe('02')
        ->and($zocalo->transportLine->color)->toBe('#00529B')
        ->and($zocalo->transportLine->transportSystem->name)->toBe('Metro');

    // Transbordo: una fila por línea
    expect(Station::where('name', 'Pino Suárez')->count())->toBe(2);

    $insurgentes = Station::with('transportLine.transportSystem')->firstWhere('name', 'Insurgentes');
    expect($insurgentes->transportLine->transportSystem->name)->toBe('Metrobús')
        ->and($insurgentes->transportLine->color)->toBeNull();

    // Sin línea o sin nombre no es una estación
    expect(Station::where('name', 'Sin línea')->exists())->toBeFalse()
        ->and(Station::count())->toBe(6);
});

it('toma las estaciones de Cablebús de la capa 10 (la 1 es "Metro Líneas")', function () {
    fakeArcgis();
    $this->artisan('app:sync-stations')->assertSuccessful();

    $cablebus = TransportSystem::firstWhere('name', 'Cablebús');
    expect($cablebus->lines()->orderBy('line_number')->pluck('line_number')->all())->toBe(['01', '02']);

    $station = Station::with('transportLine')->firstWhere('name', 'Santa Marta');
    expect($station->transportLine->transport_system_id)->toBe($cablebus->id);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/FeatureServer/1/'));
});

it('pide todas las páginas de una capa con más de maxRecordCount registros', function () {
    fakeArcgis([
        '*/FeatureServer/0/*' => Http::sequence()
            ->push(arcgisFeatures([['nombre' => 'Observatorio', 'linea' => '01']], more: true))
            ->push(arcgisFeatures([['nombre' => 'Tacubaya', 'linea' => '01']], more: true))
            ->push(arcgisFeatures([['nombre' => 'Juanacatlán', 'linea' => '01']])),
    ]);

    $this->artisan('app:sync-stations')->assertSuccessful();

    expect(Station::whereIn('name', ['Observatorio', 'Tacubaya', 'Juanacatlán'])->count())->toBe(3);
    // Cada página empieza donde terminó la anterior
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/FeatureServer/0/') && $r['resultOffset'] === 2);
});

it('se puede correr varias veces sin duplicar', function () {
    fakeArcgis();
    $this->artisan('app:sync-stations')->assertSuccessful();
    $this->artisan('app:sync-stations')->assertSuccessful();

    expect(Station::count())->toBe(6)
        ->and(TransportLine::count())->toBe(5)
        ->and(TransportSystem::count())->toBe(6);
});

it('falla si la API responde con error', function () {
    fakeArcgis(['*' => Http::response('caída', 500)]);

    $this->artisan('app:sync-stations');
})->throws(RequestException::class);
