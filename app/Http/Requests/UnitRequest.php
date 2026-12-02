<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Sirve para crear (POST) y editar (PUT/PATCH) unidades de medida.
 */
class UnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_map(
            fn ($v) => is_string($v) ? trim($v) : $v,
            $this->only(['name', 'symbol'])
        ));
    }

    public function rules(): array
    {
        $required = $this->isMethod('PATCH') ? 'sometimes' : 'required';
        $unit = $this->route('unit');

        return [
            'name' => [$required, 'string', 'max:255', Rule::unique('units', 'name')->ignore($unit)],
            'symbol' => [$required, 'string', 'max:20', Rule::unique('units', 'symbol')->ignore($unit)],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nombre',
            'symbol' => 'símbolo',
        ];
    }
}
