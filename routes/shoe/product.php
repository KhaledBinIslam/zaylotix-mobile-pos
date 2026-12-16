<?php

// New Valance (shoe_quick) routes — product. Included from routes/shoe.php, already inside /app/shoe, name prefix app.shoe., feature:shoe_quick.
use App\Http\Controllers\App\Shoe\ShoeProductController;
use Illuminate\Support\Facades\Route;

Route::middleware('perm:stock')->group(function () {
    Route::get('add', [ShoeProductController::class, 'create'])->name('add');
    Route::get('products/suggest', [ShoeProductController::class, 'suggest'])->name('products.suggest');
    // the id is looked up inside the controller, not route-model-bound: binding runs BEFORE the feature middleware, so a shop without the switch would get a
    // 404 for a missing row instead of the 403 every other shoe route gives it
    Route::get('products/{productId}/pattern', [ShoeProductController::class, 'pattern'])->whereNumber('productId')->name('products.pattern');
    Route::get('products/next-name', [ShoeProductController::class, 'nextName'])->name('products.nextName');
    Route::post('products', [ShoeProductController::class, 'store'])->name('products.store');
    Route::post('products/{productId}/restock', [ShoeProductController::class, 'restock'])->whereNumber('productId')->name('products.restock');
    Route::post('colors', [ShoeProductController::class, 'addColor'])->name('colors.store');
    Route::post('categories', [ShoeProductController::class, 'addCategory'])->name('categories.store');
});
