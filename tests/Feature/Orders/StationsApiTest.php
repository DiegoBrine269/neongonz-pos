<?php

use App\Models\Station;
use App\Models\TransportLine;
use App\Models\TransportSystem;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('rechaza peticiones sin token', function () {
    $this->getJson('/api/stations')->assertUnauthorized();
});

describe('GET /api/stations', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());

        $this->metro = TransportSystem::factory()->create(['name' => 'Metro']);
        $this->metrobus = TransportSystem::factory()->create(['name' => 'Metrobús']);
        $this->line3 = TransportLine::factory()->for($this->metro)->create(['line_number' => '3', 'color' => '#8CC63F']);
        $line1 = TransportLine::factory()->for($this->metro)->create(['line_number' => '1']);
        $mb = TransportLine::factory()->for($this->metrobus)->create(['line_number' => '1', 'color' => null]);

        Station::factory()->for($this->line3)->create(['name' => 'Centro Médico']);
        Station::factory()->for($mb)->create(['name' => 'Centro SCOP']);
        Station::factory()->for($line1)->create(['name' => 'Balderas']);
        // Transbordo: una fila por línea
        Station::factory()->for($this->line3)->create(['name' => 'Balderas']);
    });

    it('lista por nombre con su línea y el sistema de la línea', function () {
        $this->getJson('/api/stations')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonPath('0.name', 'Balderas')
            ->assertJsonPath('0.transport_line.line_number', '1')
            ->assertJsonPath('1.name', 'Balderas')
            ->assertJsonPath('1.transport_line.line_number', '3')
            ->assertJsonPath('2.name', 'Centro Médico')
            ->assertJsonPath('2.transport_line.color', '#8CC63F')
            ->assertJsonPath('2.transport_line.transport_system.name', 'Metro')
            ->assertJsonPath('3.transport_line.transport_system.name', 'Metrobús')
            ->assertJsonMissingPath('0.transport_system_id');
    });

    it('busca sin distinguir mayúsculas y exige cada palabra', function () {
        $this->getJson('/api/stations?search=centro')
            ->assertOk()
            ->assertJsonCount(2);

        $this->getJson('/api/stations?search='.urlencode('centro scop'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Centro SCOP');
    });

    it('filtra por sistema de transporte (a través de la línea)', function () {
        $this->getJson("/api/stations?transport_system_id={$this->metrobus->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Centro SCOP');
    });

    it('filtra por línea', function () {
        $this->getJson("/api/stations?transport_line_id={$this->line3->id}")
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.name', 'Balderas')
            ->assertJsonPath('1.name', 'Centro Médico');
    });

    it('limita los resultados (30 por defecto, máx. 100)', function () {
        Station::factory()->count(30)->for($this->line3)->create();

        $this->getJson('/api/stations')->assertOk()->assertJsonCount(30);
        $this->getJson('/api/stations?limit=2')->assertOk()->assertJsonCount(2);
        $this->getJson('/api/stations?limit=101')->assertUnprocessable()->assertJsonValidationErrors(['limit']);
    });
});
