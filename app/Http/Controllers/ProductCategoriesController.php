<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductCategoryRequest;
use App\Models\ProductCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ProductCategoriesController extends Controller
{
    /**
     * Categorías activas ordenadas por nombre, con cuántos productos tiene cada una.
     * ?all=1 incluye también las desactivadas (para la pantalla de administración).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['all' => ['sometimes', 'boolean']]);

        $categories = ProductCategory::query()
            ->withCount('products')
            ->unless($request->boolean('all'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get();

        return response()->json($categories);
    }

    public function store(ProductCategoryRequest $request): JsonResponse
    {
        $category = ProductCategory::create($request->validated());

        return response()->json($category->loadCount('products'), 201);
    }

    public function show(ProductCategory $productCategory): JsonResponse
    {
        return response()->json($productCategory->loadCount('products'));
    }

    public function update(ProductCategoryRequest $request, ProductCategory $productCategory): JsonResponse
    {
        $productCategory->update($request->validated());

        return response()->json($productCategory->loadCount('products'));
    }

    public function destroy(ProductCategory $productCategory): JsonResponse|Response
    {
        if ($productCategory->products()->exists()) {
            return response()->json([
                'message' => 'Esta categoría tiene productos y no se puede eliminar. Desactívala en su lugar.',
            ], 409);
        }

        $productCategory->delete();

        return response()->noContent();
    }
}
