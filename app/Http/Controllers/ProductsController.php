<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductRequest;
use App\Models\Product;
use App\Support\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Throwable;

class ProductsController extends Controller
{
    /**
     * Productos ordenados por nombre, con categoría y unidad.
     * Filtros opcionales: ?active=1|0, ?product_category_id=, ?search= (nombre o SKU).
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'product_category_id' => ['sometimes', 'integer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $search = trim((string) ($filters['search'] ?? ''));

        $products = Product::query()
            ->with(['category', 'unit'])
            ->when(array_key_exists('active', $filters), fn ($q) => $q->where('is_active', (bool) $filters['active']))
            ->when($filters['product_category_id'] ?? null, fn ($q, $v) => $q->where('product_category_id', $v))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "%{$search}%")))
            ->orderBy('name')
            ->get();

        return response()->json($products);
    }

    public function store(ProductRequest $request): JsonResponse
    {
        $product = new Product($this->fields($request));

        $this->savingPhoto($request->file('photo'), function (?string $path) use ($product) {
            $product->photo = $path;
            $product->save();
        });

        return response()->json($product->load(['category', 'unit']), 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json($product->load(['category', 'unit']));
    }

    /**
     * Para subir una foto al editar, envía POST con `_method=PUT` (o PATCH):
     * PHP no procesa multipart en PUT. `remove_photo=1` quita la foto actual.
     */
    public function update(ProductRequest $request, Product $product): JsonResponse
    {
        $product->fill($this->fields($request));
        $oldPhoto = $product->photo;
        $newPhoto = $request->file('photo');
        $removePhoto = $request->boolean('remove_photo');

        $this->savingPhoto($newPhoto, function (?string $path) use ($product, $newPhoto, $removePhoto) {
            if ($newPhoto) {
                $product->photo = $path;
            } elseif ($removePhoto) {
                $product->photo = null;
            }
            $product->save();
        });

        // La foto anterior se borra solo si ya se guardó el cambio
        if ($oldPhoto && $oldPhoto !== $product->photo) {
            PrivateFiles::disk()->delete($oldPhoto);
        }

        return response()->json($product->load(['category', 'unit']));
    }

    public function destroy(Product $product): JsonResponse|Response
    {
        // order_items.product_id es onDelete('restrict')
        if ($product->orderItems()->exists()) {
            return response()->json([
                'message' => 'Este producto ya aparece en cotizaciones y no se puede eliminar. Desactívalo en su lugar.',
            ], 409);
        }

        $product->delete();

        if ($product->photo) {
            PrivateFiles::disk()->delete($product->photo);
        }

        return response()->noContent();
    }

    /** Campos validados del producto (sin la foto, que se maneja aparte). */
    private function fields(ProductRequest $request): array
    {
        return collect($request->validated())->except(['photo', 'remove_photo'])->all();
    }

    /**
     * Sube la foto (si hay) al disco privado y ejecuta $save con su ruta.
     * Si $save falla, borra la foto recién subida para no dejar huérfanos.
     */
    private function savingPhoto(?UploadedFile $photo, callable $save): void
    {
        $path = $photo?->store(Product::PHOTO_DIR, PrivateFiles::diskName());

        try {
            $save($path ?: null);
        } catch (Throwable $e) {
            if ($path) {
                PrivateFiles::disk()->delete($path);
            }
            throw $e;
        }
    }
}
