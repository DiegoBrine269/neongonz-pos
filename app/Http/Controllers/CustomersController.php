<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CustomersController extends Controller
{
    /**
     * Lista de clientes ordenada por nombre.
     * Acepta ?search= para filtrar por nombre, apellido, correo o teléfono
     * (ver Customer::scopeMatching).
     */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $customers = Customer::query()
            ->when($search !== '', fn ($query) => $query->matching($search))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        return response()->json($customers);
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $customer = Customer::create($request->validated());

        return response()->json($customer, 201);
    }

    public function show(Customer $customer): JsonResponse
    {
        return response()->json($customer);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $customer->update($request->validated());

        return response()->json($customer);
    }

    public function destroy(Customer $customer): JsonResponse|Response
    {
        // orders.customer_id es onDelete('restrict'): avisamos antes de que truene la BD.
        if ($customer->orders()->exists()) {
            return response()->json([
                'message' => 'Este cliente tiene cotizaciones registradas y no se puede eliminar.',
            ], 409);
        }

        $customer->delete();

        return response()->noContent();
    }
}
