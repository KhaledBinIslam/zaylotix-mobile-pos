<?php

use App\Http\Controllers\App\Shoe\ShoeDashboardController;
use Illuminate\Support\Facades\Route;

/*
 * New Valance (feature `shoe_quick`) — every route of the shoe-counter account lives under /app/shoe and behind the `feature:shoe_quick` middleware,
 * so for any other shop each of them answers 403 and nothing else about the app is different. Loaded once, from inside the `app` group of
 * routes/web.php (so the shop + subscription middleware, the `app.` name prefix and the /app prefix already apply).
 * Each area has its own file so the parts can be worked on separately.
 */
Route::middleware('feature:shoe_quick')->prefix('shoe')->name('shoe.')->group(function () {
    require __DIR__.'/shoe/product.php';  // add product, restock, colours, categories, label prefill
    require __DIR__.'/shoe/sales.php';    // bills, late entry, exchange helpers
    require __DIR__.'/shoe/reports.php';  // available stock, sales summary, exports, old-stock void
});
