<?php

namespace App\Http\Controllers;

use App\Models\OrderStatus;
use Illuminate\Http\JsonResponse;

class OrderStatusesController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(OrderStatus::orderBy('id')->get());
    }
}
