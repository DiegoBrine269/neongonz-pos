<?php

namespace App\Http\Controllers;

use App\Models\Station;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Estaciones para elegir el punto de entrega, con su línea y sistema
 * (transport_line.transport_system). Son cientos, así que el frontend busca
 * en el servidor: ?search=, ?transport_system_id=, ?transport_line_id=,
 * ?limit= (máx. 100).
 */
class StationsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'transport_system_id' => ['sometimes', 'integer'],
            'transport_line_id' => ['sometimes', 'integer'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $words = preg_split('/\s+/', trim((string) ($filters['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);

        $stations = Station::query()
            ->with('transportLine.transportSystem')
            // Cada palabra debe estar en el nombre (sin distinguir mayúsculas)
            ->when($words, function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->whereLike('name', "%{$word}%");
                }
            })
            ->when($filters['transport_line_id'] ?? null, fn ($q, $v) => $q->where('transport_line_id', $v))
            ->when($filters['transport_system_id'] ?? null, fn ($q, $v) => $q->whereHas(
                'transportLine', fn ($l) => $l->where('transport_system_id', $v)
            ))
            ->orderBy('name')
            ->orderBy('id')
            ->limit($filters['limit'] ?? 30)
            ->get();

        return response()->json($stations);
    }
}
