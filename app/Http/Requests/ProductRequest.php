<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Sirve para crear (POST) y editar (PUT/PATCH) productos.
 */
class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // En PATCH solo se validan los campos que vienen
        $required = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'product_category_id' => [$required, 'integer', 'exists:product_categories,id'],
            'unit_id' => [$required, 'integer', 'exists:units,id'],
            'name' => [$required, 'string', 'max:255'],
            'sku' => [
                'nullable', 'string', 'max:255',
                Rule::unique('products', 'sku')->ignore($this->route('product')),
            ],
            'description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'is_active' => ['sometimes', 'boolean'],
            // true: en las órdenes pide ancho y alto y se cobra por m²
            'requires_dimensions' => ['sometimes', 'boolean'],
            // Foto opcional (multipart). `image` excluye SVG, que puede llevar scripts.
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_MAX_KB],
            // true para quitar la foto actual sin subir otra (si viene `photo`, se reemplaza)
            'remove_photo' => ['sometimes', 'boolean'],
        ];
    }

    public const PHOTO_MAX_KB = 5120; // 5 MB

    public function attributes(): array
    {
        return [
            'product_category_id' => 'categoría',
            'unit_id' => 'unidad',
            'name' => 'nombre',
            'sku' => 'SKU',
            'description' => 'descripción',
            'price' => 'precio',
            'cost' => 'costo',
            'is_active' => 'activo',
            'requires_dimensions' => 'se cotiza por medidas',
            'photo' => 'foto',
            'remove_photo' => 'quitar foto',
        ];
    }
}
