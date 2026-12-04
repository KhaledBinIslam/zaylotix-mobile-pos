<?php

namespace App\Http\Controllers\App\Shoe;

use App\Http\Controllers\Controller;
use App\Models\ShoeVoidedStock;
use App\Support\Shoe\OldStock;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * New Valance (shoe_quick) — the old-stock page: what is about to be voided, what has been, and the undo. Behind `feature:shoe_quick` + `perm:stock`.
 * Undoing a void puts pairs (money) back on the shelf, so it is for the owner or a user with both `stock` and `accounts`.
 */
class ShoeOldStockController extends Controller
{
    public function index()
    {
        $shop = Tenancy::shop();
        $root = OldStock::rootOf($shop);
        OldStock::runLazily($shop);

        $withCost = (bool) Auth::guard('web')->user()?->hasPermission('accounts');
        $rows = ShoeVoidedStock::withoutGlobalScopes()->where('shop_id', $root->id)->orderByDesc('voided_at')->orderByDesc('id')->limit(200)->get();

        return Inertia::render('App/Shoe/OldStock', [
            'months' => OldStock::MONTHS,
            'warnDays' => OldStock::WARN_DAYS,
            'warnings' => OldStock::warnings($root)->map(fn ($e) => [
                'variant_id' => $e['variant_id'], 'name' => $e['product_name'], 'label' => $e['variant_label'], 'barcode' => $e['barcode'], 'pairs' => $e['stock'],
                'last_activity' => $e['last_activity']->toDateString(), 'due_at' => $e['due_at']->toDateString(), 'days_left' => $e['days_left'],
            ] + ($withCost ? ['value' => round($e['stock'] * $e['cost'], 2)] : []))->values(),
            'voided' => $rows->whereNull('restored_at')->map(fn ($r) => $this->row($r, $withCost))->values(),
            'restored' => $rows->whereNotNull('restored_at')->take(30)->map(fn ($r) => $this->row($r, $withCost))->values(),
            'canRestore' => $this->canRestore(),
            'withCost' => $withCost,
        ]);
    }

    public function restore(int $voided)
    {
        // no implicit model binding: it would run before the feature middleware and answer 404 where a shop without the switch must get 403
        $voided = ShoeVoidedStock::withoutGlobalScopes()->findOrFail($voided);
        $root = OldStock::rootOf(Tenancy::shop());
        // the lookup above skips the tenant scope (the row belongs to the head office, the request may come from a counter), so the business check is explicit: another shop's row is simply not found
        abort_unless((int) $voided->shop_id === (int) $root->id, 404);
        abort_unless($this->canRestore(), 403, 'পুরনো স্টক ফিরিয়ে আনার অনুমতি শুধু মালিক বা হিসাবের অনুমতিপ্রাপ্তদের।');

        try {
            OldStock::restore($voided, Auth::guard('web')->id());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $voided->product_name.' ('.$voided->variant_label.') — '.$voided->qty.' জোড়া ফিরিয়ে আনা হয়েছে।');
    }

    private function canRestore(): bool
    {
        $u = Auth::guard('web')->user();

        return (bool) ($u && ($u->isOwner() || ($u->hasPermission('stock') && $u->hasPermission('accounts'))));
    }

    private function row(ShoeVoidedStock $r, bool $withCost): array
    {
        return [
            'id' => $r->id, 'name' => $r->product_name, 'label' => $r->variant_label, 'barcode' => $r->barcode, 'pairs' => (int) $r->qty,
            'last_activity' => $r->last_activity_at?->toDateString(), 'voided_at' => $r->voided_at?->toDateString(), 'automatic' => $r->voided_by === null,
            'restored_at' => $r->restored_at?->toDateString(),
        ] + ($withCost ? ['value' => round((float) $r->qty * (float) $r->cost, 2)] : []);
    }
}
