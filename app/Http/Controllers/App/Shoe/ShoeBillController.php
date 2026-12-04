<?php

namespace App\Http\Controllers\App\Shoe;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * New Valance (shoe_quick) — "Generate bill / receipt": the list of past bills (search by invoice number or phone, date presets, this counter or both),
 * a tap opens the normal sale page (which already has the receipt and its print/share), and one button starts a LATE ENTRY — the ordinary POS screen in
 * `?late=1` mode, which sends the chosen sale date with the same checkout everyone uses. Read-only here: nothing in this controller writes.
 */
class ShoeBillController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::guard('web')->user();
        abort_unless($user?->hasPermission('sales_history') || $user?->hasPermission('pos'), 403);

        $shop = Tenancy::shop();
        $businessIds = Tenancy::businessShopIds($shop->id);
        $q = trim((string) $request->get('q', ''));
        $all = $request->boolean('all') && count($businessIds) > 1;
        $range = in_array($request->get('range'), ['today', 'yesterday', '7d', 'date', 'all'], true) ? $request->get('range') : 'today';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('date')) ? $request->get('date') : now()->toDateString();

        $sales = Sale::withoutGlobalScopes()
            ->whereIn('shop_id', $all ? $businessIds : [$shop->id])
            ->when($range === 'today', fn ($s) => $s->whereDate('date', now()->toDateString()))
            ->when($range === 'yesterday', fn ($s) => $s->whereDate('date', now()->subDay()->toDateString()))
            ->when($range === '7d', fn ($s) => $s->whereDate('date', '>=', now()->subDays(6)->toDateString()))
            ->when($range === 'date', fn ($s) => $s->whereDate('date', $date))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w->where('invoice_no', 'like', "%{$q}%")
                ->orWhereHas('customer', fn ($c) => $c->withoutGlobalScopes()->where('phone', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%"))))
            ->with(['customer' => fn ($c) => $c->withoutGlobalScopes()])
            ->withSum(['items as pairs' => fn ($i) => $i->withoutGlobalScopes()], 'qty')
            ->withSum(['items as line_discount' => fn ($i) => $i->withoutGlobalScopes()], 'discount')
            ->latest('id')
            ->limit(80)
            ->get();

        $shopNames = Shop::withoutGlobalScopes()->whereIn('id', $businessIds)->pluck('name', 'id');

        return Inertia::render('App/Shoe/Bills', [
            'bills' => $sales->map(fn (Sale $s) => [
                'id' => $s->id,
                'invoice_no' => $s->invoice_no,
                'date' => substr((string) $s->date, 0, 10),
                'time' => substr((string) $s->time, 0, 5),
                'total' => (float) $s->total,
                'discount' => round((float) $s->discount + (float) $s->line_discount, 2),
                'pairs' => (float) $s->pairs,
                'customer' => $s->customer?->name ?: $s->customer?->phone,
                'voided' => $s->voided_at !== null,
                // entered after the day it belongs to (the late-entry screen)
                'late' => $s->created_at && $s->created_at->toDateString() > substr((string) $s->date, 0, 10),
                'mine' => (int) $s->shop_id === (int) $shop->id,
                'branch' => $shopNames[$s->shop_id] ?? '',
            ])->values(),
            'filters' => ['q' => $q, 'range' => $range, 'date' => $date, 'all' => $all],
            'hasBranches' => count($businessIds) > 1,
            'canLate' => (bool) $user->hasPermission('pos') && ! $shop->is_head_office,
        ]);
    }
}
