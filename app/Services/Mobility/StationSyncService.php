<?php

namespace App\Services\Mobility;

use App\Models\Station;
use App\Models\TransportLine;
use App\Models\TransportSystem;
use Illuminate\Support\Facades\Http;

class StationSyncService
{
    private const URL = 'https://serviciosatlas.sgirpc.cdmx.gob.mx/arcgis/rest/services/AtlasCapasPublicas/Movilidad_Integrada_CDMX/FeatureServer';

    /**
     * Todas las "features" de una capa. ArcGIS devuelve como máximo
     * maxRecordCount (1000) por consulta y avisa con exceededTransferLimit
     * si hay más, así que se pide por páginas con resultOffset.
     */
    private function features(int $layerId): array
    {
        $features = [];

        do {
            $page = Http::retry(3, 500)->get(self::URL."/{$layerId}/query", [
                'where' => '1=1',
                'outFields' => '*',
                'returnGeometry' => 'false',
                'orderByFields' => 'objectid',
                'resultOffset' => count($features),
                'f' => 'json',
            ])->throw()->json();

            $batch = $page['features'] ?? [];
            array_push($features, ...$batch);
        } while (($page['exceededTransferLimit'] ?? false) && $batch);

        return $features;
    }

    public function sync(): void
    {

        $layers = [
            'Metro' => [
                'layer_id' => 0,
                'icon' => 'metro.png',
            ],
            'Metrobús' => [
                'layer_id' => 2,
                'icon' => 'metrobus.png',
            ],
            'RTP' => [
                'layer_id' => 4,
                'icon' => 'rtp.png',
            ],
            'Trolebús' => [
                'layer_id' => 6,
                'icon' => 'trolebus.png',
            ],
            'Tren Ligero' => [
                'layer_id' => 8,
                'icon' => 'trolebus.png',
            ],
            // La capa 1 es "Metro Líneas"; la 10 es "STE Cablebús Estaciones"
            'Cablebús' => [
                'layer_id' => 10,
                'icon' => 'cablebus.png',
            ],
        ];

        $metroLineColors = [
            '01' => '#F05A28', // Línea 1 - Rosa
            '02' => '#00529B', // Línea 2 - Azul
            '03' => '#8CC63F', // Línea 3 - Verde olivo
            '04' => '#00A499', // Línea 4 - Cian
            '05' => '#F9D616', // Línea 5 - Amarillo
            '06' => '#E41E26', // Línea 6 - Rojo
            '07' => '#E57200', // Línea 7 - Naranja
            '08' => '#009B77', // Línea 8 - Verde
            '09' => '#6C2E91', // Línea 9 - Café/Marrón
            '12' => '#B9975B', // Línea 12 - Dorado
            'A' => '#7A1F6D', // Línea A - Morado
            'B' => '#B38B00', // Línea B - Gris verdoso
        ];

        foreach ($layers as $name => $layer) {
            $stations = $this->features($layer['layer_id']);

            $transportSystem = TransportSystem::updateOrCreate(
                ['name' => $name],
                ['icon' => $layer['icon']]
            );

            foreach ($stations as $station) {

                if (! isset($station['attributes']['linea'])) {
                    continue;
                }

                $line = TransportLine::updateOrCreate(
                    [
                        'transport_system_id' => $transportSystem->id,
                        'line_number' => $station['attributes']['linea'],
                    ],
                    [
                        'color' => $layer['layer_id'] == 0
                            ? $metroLineColors[$station['attributes']['linea']]
                            : null,
                    ]
                );

                // Sin nombre no es una estación (p. ej. una capa de rutas)
                if (! isset($station['attributes']['nombre'])) {
                    continue;
                }

                // Una fila por estación y línea (las de transbordo aparecen en varias)
                Station::updateOrCreate([
                    'transport_line_id' => $line->id,
                    'name' => $station['attributes']['nombre'],
                ]);
            }
        }
    }
}
