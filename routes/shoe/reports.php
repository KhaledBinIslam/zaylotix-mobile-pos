<?php

// New Valance (shoe_quick) routes — reports. Included from routes/shoe.php, already inside /app/shoe, name prefix app.shoe., feature:shoe_quick.

use App\Http\Controllers\App\Shoe\ShoeOldStockController;
use App\Http\Controllers\App\Shoe\ShoeSalesController;
use App\Http\Controllers\App\Shoe\ShoeStockController;
use Illuminate\Support\Facades\Route;

// {format} (csv|pdf) is checked in the controller, not with a route constraint: a constraint answers 404 before the feature middleware could answer 403
// Available stock — the `stock` grant opens it; the export needs nothing more than the page itself
Route::middleware('perm:stock')->group(function () {
    Route::get('stock', [ShoeStockController::class, 'index'])->name('stock');
    Route::get('stock/export/{format}', [ShoeStockController::class, 'export'])->name('stock.export');

    // the 3-month old-stock void: the list and its undo (the undo is checked again inside — owner, or stock + accounts)
    Route::get('old-stock', [ShoeOldStockController::class, 'index'])->name('oldStock');
    Route::post('old-stock/{voided}/restore', [ShoeOldStockController::class, 'restore'])->whereNumber('voided')->name('oldStock.restore');
});

// Sales summary — `reports` or `sales_history` (checked in the controller: perm: takes one key)
Route::get('sales', [ShoeSalesController::class, 'index'])->name('sales');
Route::get('sales/export/{format}', [ShoeSalesController::class, 'export'])->name('sales.export');
