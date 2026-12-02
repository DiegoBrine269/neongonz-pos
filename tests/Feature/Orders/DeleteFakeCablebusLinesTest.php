<?php

use App\Models\Station;
use App\Models\TransportLine;
use App\Models\TransportSystem;

function runDeleteFakeCablebusLines(): void
{
    (require database_path('migrations/2026_12_02_000001_delete_fake_cablebus_lines.php'))->up();
}

it('borra las líneas del Metro que quedaron bajo Cablebús', function () {
    $cablebus = TransportSystem::factory()->create(['name' => 'Cablebús']);
    foreach (['1', '9', '12', 'A', 'B'] as $number) {
        TransportLine::factory()->for($cablebus)->create(['line_number' => $number]);
    }
    $real = TransportLine::factory()->for($cablebus)->create(['line_number' => '01']);
    Station::factory()->for($real)->create(['name' => 'Indios Verdes']);

    runDeleteFakeCablebusLines();

    expect($cablebus->lines()->pluck('line_number')->all())->toBe(['01']);
});

it('no toca las líneas de otros sistemas ni las que tienen estaciones', function () {
    $metro = TransportSystem::factory()->create(['name' => 'Metro']);
    $metroLine = TransportLine::factory()->for($metro)->create(['line_number' => '1']);

    $cablebus = TransportSystem::factory()->create(['name' => 'Cablebús']);
    $used = TransportLine::factory()->for($cablebus)->create(['line_number' => '2']);
    Station::factory()->for($used)->create();

    runDeleteFakeCablebusLines();

    $this->assertModelExists($metroLine);
    $this->assertModelExists($used);
});

it('no hace nada si no existe Cablebús', function () {
    $line = TransportLine::factory()->create(['line_number' => '1']);

    runDeleteFakeCablebusLines();

    $this->assertModelExists($line);
});
