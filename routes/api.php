<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomersController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\OrderStatusesController;
use App\Http\Controllers\PaymentsController;
use App\Http\Controllers\ProductCategoriesController;
use App\Http\Controllers\ProductsController;
use App\Http\Controllers\StationsController;
use App\Http\Controllers\UnitsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Cerrar sesión no exige estar autorizado (así un usuario desactivado puede salir)
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

// Todo lo demás: sesión válida y usuario autorizado (users.is_active)
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/user', fn (Request $request) => $request->user());
    Route::get('/dashboard', DashboardController::class);

    Route::apiResource('customers', CustomersController::class);
    Route::apiResource('orders', OrdersController::class);
    Route::get('/orders/{order}/invoice', [OrdersController::class, 'invoice']);
    Route::apiResource('orders.payments', PaymentsController::class)->shallow();
    Route::get('/payment-methods', [PaymentsController::class, 'methods']);
    Route::get('/order-statuses', [OrderStatusesController::class, 'index']);
    Route::get('/stations', [StationsController::class, 'index']);
    Route::apiResource('products', ProductsController::class);
    Route::apiResource('product-categories', ProductCategoriesController::class)
        ->parameters(['product-categories' => 'product_category']);
    Route::apiResource('units', UnitsController::class);
});
