<?php

use App\Http\Controllers\Admin\ExchangeRateController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'is_admin'])->group(function () {
    Route::get('/exchange-rates', [ExchangeRateController::class, 'edit'])->name('exchange-rates.edit');
    Route::patch('/exchange-rates', [ExchangeRateController::class, 'update'])->name('exchange-rates.update');
});
