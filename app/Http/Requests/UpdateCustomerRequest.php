<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * PUT valida todo; PATCH solo los campos que vienen. El correo es opcional
 * en ambos (con null se quita); el teléfono no se puede quitar.
 */
class UpdateCustomerRequest extends StoreCustomerRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'first_name' => [$required, 'string', 'max:255'],
            'last_name' => [$required, 'string', 'max:255'],
            'email' => [
                'sometimes', 'nullable', 'email', 'max:255',
                Rule::unique('customers', 'email')->ignore($this->route('customer')),
            ],
            'phone' => [$required, 'required', 'string', 'max:20'],
        ];
    }
}
