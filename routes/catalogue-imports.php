<?php

use App\Http\Controllers\Admin\CatalogueImportController;
use App\Http\Controllers\Admin\ProductImportPhotoController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(['auth', 'is_admin'])->name('admin.')->group(function () {
    Route::get('catalogue-imports', [CatalogueImportController::class, 'create'])->name('catalogue-imports.create');
    Route::post('catalogue-imports', [CatalogueImportController::class, 'store'])->name('catalogue-imports.store');
    Route::get('products/{product}/import-photos/{hash}', ProductImportPhotoController::class)
        ->where('hash', '[a-f0-9]{64}')->name('products.import-photo');
});
