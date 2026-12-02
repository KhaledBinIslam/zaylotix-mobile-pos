<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\IngredientWaste;
use App\Support\Activity;
use App\Support\ShopLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes off an ingredient that was thrown away (spoiled, past its date, spilled …): the shelf stock goes down by that quantity and
 * the loss — quantity x the ingredient's cost today — is recorded, and from then on it reduces net profit (Reports, Daily Khata, the
 * Profit & Loss table, the Accounts page). Owner decision 2026-12-02.
 *
 * Not a cash movement, but the lock order is what matters: shop row first (ShopLock), then the ingredient row.
 */
class IngredientWasteController extends Controller
{
    public function store(Request $request, Ingredient $ingredient)
    {
        $data = $request->validate([
            'qty' => ['required', 'numeric', 'min:0.001', 'max:1000000'],
            'reason' => ['required', 'in:'.implode(',', IngredientWaste::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        DB::transaction(function () use ($ingredient, $data) {
            ShopLock::acquire();

            $locked = Ingredient::whereKey($ingredient->id)->lockForUpdate()->firstOrFail();
            $qty = round((float) $data['qty'], 3);

            // wasting more than is on the shelf is a record that does not add up — the shelf figure needs correcting first
            if ($qty > (float) $locked->stock + 0.0005) {
                throw ValidationException::withMessages([
                    'qty' => "স্টকে এত নেই: {$locked->name}-এ আছে মাত্র ".rtrim(rtrim(number_format((float) $locked->stock, 3, '.', ''), '0'), '.')." {$locked->unit}।",
                ]);
            }

            $unitCost = (float) $locked->cost;
            $loss = round($qty * $unitCost, 2);
            $locked->decrement('stock', $qty);

            $waste = IngredientWaste::create([
                'ingredient_id' => $locked->id,
                'user_id' => Auth::guard('web')->id() ?? Auth::guard('sanctum')->id(),
                'ingredient_name' => $locked->name,
                'unit' => $locked->unit,
                'reason' => $data['reason'],
                'qty' => $qty,
                'unit_cost' => $unitCost,
                'loss' => $loss,
                'note' => $data['note'] ?? null,
                'date' => now()->toDateString(),
            ]);

            Activity::log('ingredient.waste', "উপাদান নষ্ট: {$locked->name} × {$qty} {$locked->unit}, ক্ষতি ".number_format($loss, 2), $waste);
        });

        return back()->with('success', 'নষ্ট হওয়া উপাদান লেখা হয়েছে — স্টক কমেছে, ক্ষতি লাভ থেকে বাদ যাবে।');
    }
}
