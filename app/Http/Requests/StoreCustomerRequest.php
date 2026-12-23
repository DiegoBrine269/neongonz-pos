<?php

namespace App\Http\Requests;

use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Normaliza el correo para que la regla unique no dependa de mayúsculas.
        if (is_string($this->email)) {
            $this->merge(['email' => mb_strtolower(trim($this->email))]);
        }

        // Solo los últimos 10 dígitos (sin espacios ni lada internacional)
        if (is_string($this->phone)) {
            $this->merge(['phone' => Customer::normalizePhone($this->phone)]);
        }
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            // El teléfono es obligatorio y único; el correo es opcional pero único
            'email' => ['nullable', 'email', 'max:255', Rule::unique('customers', 'email')],
            'phone' => ['required', 'string', 'digits:'.Customer::PHONE_DIGITS, Rule::unique('customers', 'phone')],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.digits' => 'El teléfono debe tener al menos 10 dígitos.',
            'phone.unique' => 'Ya hay un cliente con este teléfono.',
        ];
    }

    public function attributes(): array
    {
        return [
            'first_name' => 'nombre',
            'last_name' => 'apellido',
            'email' => 'correo',
            'phone' => 'teléfono',
        ];
    }
}
