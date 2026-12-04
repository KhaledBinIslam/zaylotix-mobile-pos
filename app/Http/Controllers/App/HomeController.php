<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function index()
    {
        $shop = Tenancy::shop();

        // Only the owner sees the first-run wizard — a cashier logging in
        // for the first time on a shop the owner already set up shouldn't
        // be walked through "how to use this app" as if it were new to them.
        if (Auth::guard('web')->user()?->role === 'owner' && ! $shop?->onboarded_at) {
            return redirect()->route('app.onboarding');
        }

        // New Valance: the button-only dashboard of a shoe-counter shop (feature `shoe_quick`). Returned before any of the retail queries below,
        // and only for a shop that has the switch — every other shop falls straight through to the code it always ran.
        if ($shop?->hasFeature('shoe_quick')) {
            return app(\App\Http\Controllers\App\Shoe\ShoeDashboardController::class)->index();
        }

        $today = now()->toDateString();
        $weekAgo = now()->subDays(6)->toDateString();
        $monthAgo = now()->subDays(29)->toDateString();

        // Reports::rangeStats() is the single source of truth for revenue
        // (net of returns, with an exchange's own replacement-item sale
        // folded in) and bill count (exchange excluded, see
        // ReturnController::createExchangeSale) — calling it here instead of
        // re-deriving these numbers keeps Home/Reports/Export always showing
        // the exact same figures for the same range.
        $todayStats = Reports::rangeStats($today, $today);
        $weekStats = Reports::rangeStats($weekAgo, $today);
        $monthStats = Reports::rangeStats($monthAgo, $today);
        // 'untracked'/'toggle' restaurant items (see Product::STOCK_MODE_*)
        // have no reorder concept — a cooked dish's stock isn't a count to
        // run low on, and a "sold out today" toggle isn't a purchasing
        // alert, so only 'tracked' products (every product, on every
        // non-restaurant shop) count here
        //
        // Product::scopeLowStock()/scopeOutOfStock() - shared with
        // ProductController::index()'s $stats and stock_status filter
        // (the tile tapping this now opens to, see StockStatusFilterTest),
        // so this count and what tapping it shows can never drift apart.
        $lowStock = Product::lowStock()->count();
        $outOfStock = Product::outOfStock()->count();

        $recentSales = Sale::with('customer')->latest('id')->limit(4)->get();
        $topDue = Customer::where('due', '>', 0)->orderByDesc('due')->limit(3)->get();

        // "Online" block — see docs/FIX_PLAN.md's Phase 37 design note.
        // Deliberately as light as the rest of this screen (counts, not a
        // profit figure — see the comment above about profit belonging in
        // Reports, not Home) — "what needs attention right now" (orders
        // still in flight) plus a same-day delivered snapshot.
        $onlineStats = null;
        if ($shop?->hasFeature('online_business')) {
            $pendingCount = OnlineOrder::whereNotIn('status', ['delivered', 'returned', 'cancelled'])->count();
            $deliveredToday = OnlineOrder::whereDate('delivered_at', $today)->with('sale')->get()->filter(fn (OnlineOrder $o) => $o->sale);

            $onlineStats = [
                'pendingCount' => $pendingCount,
                'deliveredTodayCount' => $deliveredToday->count(),
                'deliveredTodayRevenue' => round((float) $deliveredToday->sum(fn (OnlineOrder $o) => (float) $o->sale->total), 2),
            ];
        }

        // best-sellers over the last 30 days, falling back to all-time if the
        // shop is too new to have a month of history yet
        $bestSellers = SaleItem::whereHas('sale', fn ($q) => $q->whereDate('date', '>=', $monthAgo))
            ->selectRaw('product_id, product_name, SUM(qty) as total_qty, SUM(qty * price) as total_revenue')
            ->groupBy('product_id', 'product_name')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get();

        if ($bestSellers->isEmpty()) {
            $bestSellers = SaleItem::whereHas('sale') // live bills only (D14)
                ->selectRaw('product_id, product_name, SUM(qty) as total_qty, SUM(qty * price) as total_revenue')
                ->groupBy('product_id', 'product_name')
                ->orderByDesc('total_qty')
                ->limit(5)
                ->get();
        }

        return Inertia::render('App/Home', [
            // shop is reachable by any staff regardless of permission grants
            // — never the raw model, see Shop::toArrayForUser()
            'shop' => $shop?->toArrayForUser(Auth::guard('web')->user()),
            'todaySale' => $todayStats['salesAmt'],
            'billsToday' => $todayStats['count'],
            'weekSale' => $weekStats['salesAmt'],
            'monthSale' => $monthStats['salesAmt'],
            // profit/margin deliberately not sent here anymore — Khaled's
            // explicit request: Profit & Loss belongs in Reports (checked
            // end-of-day), not the home screen a cashier sees the instant
            // the app opens. Reports/Index.vue already computes its own
            // full P&L independently of this controller, so this is a
            // clean removal, not something that needed "moving" logic.
            'totalDue' => (float) Customer::sum('due'),
            'dueCustomerCount' => Customer::where('due', '>', 0)->count(),
            // used to be $lowStock + $outOfStock — silently folding
            // out-of-stock products into the "Low Stock" tile's own count,
            // even though there's a separate "Out of Stock" tile right next
            // to it for exactly those products. That mismatch went unnoticed
            // while neither tile was clickable; now that tapping "Low Stock"
            // opens Stock filtered to stock_status=low (which never includes
            // an out-of-stock product — see Product::scopeLowStock()), the
            // tile's own number has to mean the same "strictly low" thing.
            'lowStockCount' => $lowStock,
            'outOfStockCount' => $outOfStock,
            'productCount' => Product::count(),
            'customerCount' => Customer::count(),
            'recentSales' => $recentSales,
            'topDue' => $topDue,
            'bestSellers' => $bestSellers,
            'onlineStats' => $onlineStats,
            // a restaurant gets its own dashboard (kitchen, order types, ingredients, riders) instead of the retail tiles
            'restaurant' => $shop?->isRestaurant()
                ? \App\Support\RestaurantDashboard::build(
                    (bool) Auth::guard('web')->user()?->hasPermission('reports'),
                    ['ingredient_tracking' => $shop->hasFeature('ingredient_tracking'), 'online_business' => $shop->hasFeature('online_business'), 'suppliers' => $shop->hasFeature('suppliers')],
                    ['customers' => (bool) Auth::guard('web')->user()?->hasPermission('customers')],
                )
                : null,
        ]);
    }
}
