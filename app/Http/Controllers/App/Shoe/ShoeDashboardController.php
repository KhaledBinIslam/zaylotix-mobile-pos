<?php

namespace App\Http\Controllers\App\Shoe;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * New Valance (shoe_quick) — the button-only dashboard. Reached ONLY from HomeController::index(), and only when the shop has the switch; every
 * other shop never gets here and its Home page, props and queries are untouched.
 */
class ShoeDashboardController extends Controller
{
    public function index()
    {
        $user = Auth::guard('web')->user();
        $shop = Tenancy::shop();

        // The owner's login belongs to the head office, which never rings a sale. The first time they land with no branch chosen, take them to the first
        // counter so the POS button just works; the header picker still lets them move to the head office (it stores the choice, so this runs once).
        if ($user?->role === 'owner' && $shop?->is_head_office && ! session()->has('active_branch_id')) {
            $first = Shop::withoutGlobalScopes()->where('parent_shop_id', $shop->id)->orderBy('id')->first();
            if ($first) {
                session()->put('active_branch_id', $first->id);

                return redirect()->route('app.home');
            }
        }

        return Inertia::render('App/Shoe/Dashboard', [
            'shopName' => $shop?->parent_shop_id ? ($shop->parentShop?->name ?? $shop->name) : $shop?->name,
            'branchName' => $shop?->parent_shop_id || $shop?->is_head_office ? $shop->name : null,
            'isHeadOffice' => (bool) $shop?->is_head_office,
            'isCounter' => (bool) $shop?->parent_shop_id,
            'branchList' => collect($this->branches($user, $shop)),
        ]);
    }

    /** the head office and the counters of this business, for the owner's switch row (the shell header, which also has the picker, is hidden on this page) */
    private function branches($user, ?Shop $shop): array
    {
        if ($user?->role !== 'owner' || ! $shop) {
            return [];
        }
        $rootId = $shop->parent_shop_id ?: $shop->id;

        return Shop::withoutGlobalScopes()->where(fn ($q) => $q->where('id', $rootId)->orWhere('parent_shop_id', $rootId))
            ->orderByRaw('id = ? desc', [$rootId])->orderBy('id')->get(['id', 'name'])
            ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'head' => $b->id === $rootId, 'current' => $b->id === $shop->id])->all();
    }
}
