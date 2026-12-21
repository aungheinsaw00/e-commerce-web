<?php

use App\Http\Controllers\Admin\ShipmentController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(['auth', 'is_admin'])->name('admin.')->group(function () {
    Route::post('orders/{order}/preorders/allocate', [ShipmentController::class, 'allocate'])->name('orders.preorders.allocate');
    Route::post('orders/{order}/shipment', [ShipmentController::class, 'store'])->name('orders.shipment.store');
    Route::post('orders/{order}/shipment/deliver', [ShipmentController::class, 'deliver'])->name('orders.shipment.deliver');
});
