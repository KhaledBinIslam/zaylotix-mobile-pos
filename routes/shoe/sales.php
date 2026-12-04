<?php

// New Valance (shoe_quick) routes — sales. Included from routes/shoe.php, already inside /app/shoe, name prefix app.shoe., feature:shoe_quick.

use App\Http\Controllers\App\Shoe\ShoeBillController;
use Illuminate\Support\Facades\Route;

// "Generate bill / receipt": past bills, search, date presets, the way into a late entry (the POS in ?late=1 mode)
Route::get('bills', [ShoeBillController::class, 'index'])->name('bills');
