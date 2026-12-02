<?php

namespace App\Http\Controllers;

use App\Http\Requests\UnitRequest;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class UnitsController extends Controller
{
    /** Unidades ordenadas por nombre, con cuántos productos las usan. */
    public function index(): JsonResponse
    {
        return response()->json(Unit::withCount('products')->orderBy('name')->get());
    }

    public function store(UnitRequest $request): JsonResponse
    {
        $unit = Unit::create($request->validated());

        return response()->json($unit->loadCount('products'), 201);
    }

    public function show(Unit $unit): JsonResponse
    {
        return response()->json($unit->loadCount('products'));
    }

    public function update(UnitRequest $request, Unit $unit): JsonResponse
    {
        $unit->update($request->validated());

        return response()->json($unit->loadCount('products'));
    }

    public function destroy(Unit $unit): JsonResponse|Response
    {
        if ($unit->products()->exists()) {
            return response()->json([
                'message' => 'Esta unidad la usan productos y no se puede eliminar.',
            ], 409);
        }

        $unit->delete();

        return response()->noContent();
    }
}
