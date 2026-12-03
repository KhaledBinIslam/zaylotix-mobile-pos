<?php

namespace App\Support;

use App\Models\Courier;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Ingredient;
use App\Models\IngredientWaste;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\TableOrder;
use App\Models\WorkPeriod;

/**
 * What a restaurant owner or cashier needs the moment the app opens: today's money, orders by type, what the kitchen is
 * still cooking, best sellers, ingredients that are running out and where the delivery riders stand. Every figure comes from
 * the same source as the screen it links to (Reports::rangeStats for money, the kitchen's own open orders, the ingredient
 * reorder points, the riders' unsettled cash-on-delivery) so the dashboard and the tables can never disagree.
 */
class RestaurantDashboard
{
    /**
     * @param  bool  $withProfit  the estimated gross profit is an accounting figure: only for people who may see Reports
     * @param  array<string,bool>  $has  which optional modules the shop has (ingredient_tracking, online_business, suppliers)
     * @param  array<string,bool>  $caps  what the person may see beyond the basics ('customers': who owes the restaurant)
     */
    public static function build(bool $withProfit, array $has, array $caps = []): array
    {
        $today = now()->toDateString();
        $stats = Reports::rangeStats($today, $today);
        // like for like: yesterday up to the same time of day (comparing a morning with a whole yesterday would always read as a slump)
        $cut = now()->format('H:i:s');
        $soFarToday = (float) Sale::query()->live()->whereDate('date', $today)->sum('total');
        $yesterdaySoFar = (float) Sale::query()->live()->whereDate('date', now()->subDay()->toDateString())->where('time', '<=', $cut)->sum('total');

        $types = Sale::query()->whereDate('date', $today)->where('sale_type', '<>', 'exchange')
            ->selectRaw("sum(case when sale_type = 'online' then 1 else 0 end) as online")
            ->selectRaw("sum(case when sale_type <> 'online' and (select t.order_source from table_orders t where t.id = sales.table_order_id) = 'takeaway' then 1 else 0 end) as takeaway")
            ->selectRaw("sum(case when sale_type <> 'online' and (select t.order_source from table_orders t where t.id = sales.table_order_id) = 'delivery' then 1 else 0 end) as delivery")
            ->selectRaw('count(*) as total')
            ->first();
        $online = (int) ($types->online ?? 0);
        $takeaway = (int) ($types->takeaway ?? 0);
        $delivery = (int) ($types->delivery ?? 0);
        $dineIn = max(0, (int) ($types->total ?? 0) - $online - $takeaway - $delivery);

        $kitchen = TableOrder::query()->where('status', 'open')
            ->whereHas('items', fn ($q) => $q->whereNull('sale_id')->whereNull('cooked_at'))
            ->with(['table:id,name', 'items' => fn ($q) => $q->whereNull('sale_id')->whereNull('cooked_at')])
            ->orderBy('opened_at')->limit(50)->get();

        $best = SaleItem::query()->whereHas('sale', fn ($q) => $q->whereDate('date', $today))
            ->selectRaw('product_name, SUM(qty) as qty, SUM(qty * price) as revenue')->groupBy('product_name')->orderByDesc('qty')->limit(5)->get();
        $bestLabel = 'today';
        if ($best->isEmpty()) {
            $bestLabel = '30days';
            $best = SaleItem::query()->whereHas('sale', fn ($q) => $q->whereDate('date', '>=', now()->subDays(29)->toDateString()))
                ->selectRaw('product_name, SUM(qty) as qty, SUM(qty * price) as revenue')->groupBy('product_name')->orderByDesc('qty')->limit(5)->get();
        }

        $out = [
            'today' => [
                'sales' => round((float) $stats['salesAmt'], 2),
                // yesterday up to this very time, and how today compares with it
                'yesterday_same_time' => round($yesterdaySoFar, 2),
                'vs_yesterday_pct' => $yesterdaySoFar > 0 ? (int) round(($soFarToday - $yesterdaySoFar) / $yesterdaySoFar * 100) : null,
                'orders' => (int) $stats['count'],
                'dine_in' => $dineIn, 'takeaway' => $takeaway, 'delivery' => $delivery, 'online' => $online,
                'expenses' => round((float) $stats['exp'] + (float) $stats['dmg'], 2),
                'gross_profit' => $withProfit ? round((float) $stats['grossProfit'], 2) : null,
            ],
            'kitchen' => [
                'pending_orders' => $kitchen->count(),
                'queue' => $kitchen->take(5)->map(fn ($o) => [
                    'id' => $o->id, 'table' => $o->table?->name ?? ($o->order_source === 'takeaway' ? 'টেকঅ্যাওয়ে' : '—'),
                    'items' => $o->items->sum('qty'), 'minutes' => max(0, (int) round($o->opened_at ? $o->opened_at->diffInMinutes(now(), false) : 0)),
                ])->values()->all(),
            ],
            'best' => ['label' => $bestLabel, 'rows' => $best->map(fn ($b) => ['name' => $b->product_name, 'qty' => (float) $b->qty, 'revenue' => round((float) $b->revenue, 2)])->values()->all()],
            'ingredients' => null,
            'riders' => null,
        ];

        if (! empty($has['ingredient_tracking'])) {
            $low = Ingredient::query()->where(fn ($q) => $q->where('stock', '<=', 0)->orWhere(fn ($w) => $w->whereNotNull('reorder_point')->whereColumn('stock', '<=', 'reorder_point')));
            $out['ingredients'] = [
                'low_count' => (clone $low)->count(),
                'rows' => (clone $low)->orderBy('stock')->limit(6)->get(['name', 'unit', 'stock', 'reorder_point'])
                    ->map(fn ($i) => ['name' => $i->name, 'unit' => $i->unit, 'stock' => round((float) $i->stock, 3), 'reorder' => $i->reorder_point !== null ? (float) $i->reorder_point : null])->all(),
            ];
        }

        if (! empty($has['online_business'])) {
            $todayOrders = OnlineOrder::query()->whereDate('created_at', $today)->selectRaw('count(*) as n')
                ->selectRaw("sum(case when status = 'delivered' then 1 else 0 end) as delivered")
                ->selectRaw("sum(case when status in ('handed_to_courier', 'in_transit') then 1 else 0 end) as on_the_way")
                ->selectRaw("sum(case when status in ('pending', 'confirmed', 'packed') then 1 else 0 end) as preparing")
                ->first();
            $owing = OnlineOrder::query()->where('status', 'delivered')->whereNull('cod_settled_at')->where('cod_amount', '>', 0)->whereNotNull('courier_id')
                ->selectRaw('courier_id, sum(cod_amount) as owed, count(*) as n')->groupBy('courier_id')->orderByDesc('owed')->get();
            $names = Courier::query()->whereIn('id', $owing->pluck('courier_id'))->pluck('name', 'id');
            $out['riders'] = [
                'orders_today' => (int) ($todayOrders->n ?? 0), 'delivered_today' => (int) ($todayOrders->delivered ?? 0),
                'on_the_way' => (int) ($todayOrders->on_the_way ?? 0), 'preparing' => (int) ($todayOrders->preparing ?? 0),
                'outstanding_total' => round((float) $owing->sum('owed'), 2),
                'owing' => $owing->take(4)->map(fn ($r) => ['name' => $names[$r->courier_id] ?? '—', 'owed' => round((float) $r->owed, 2), 'orders' => (int) $r->n])->values()->all(),
            ];
        }

        // who owes the restaurant, and (for the people who see the accounts) whom the restaurant owes — the first thing an owner asks
        $out['dues'] = null;
        if (! empty($caps['customers'])) {
            $owing = Customer::query()->where('due', '>', 0);
            $out['dues'] = [
                'customers' => round((float) (clone $owing)->sum('due'), 2),
                'customer_count' => (int) (clone $owing)->count(),
                'suppliers' => $withProfit && ! empty($has['suppliers']) ? round((float) Supplier::query()->where('payable', '>', 0)->sum('payable'), 2) : null,
            ];
        }

        // what needs a look right now — every line is a real figure from the screens it points to, never a made-up alert
        $attention = [];
        $late = $kitchen->filter(fn ($o) => $o->opened_at && $o->opened_at->diffInMinutes(now(), false) >= 20)->count();
        if ($late > 0) {
            $attention[] = ['key' => 'kitchen_late', 'n' => $late];
        }
        if (($out['ingredients']['low_count'] ?? 0) > 0) {
            $attention[] = ['key' => 'ingredients_low', 'n' => (int) $out['ingredients']['low_count']];
        }
        $soldOut = Product::query()->where('stock_mode', Product::STOCK_MODE_TOGGLE)->where('stock', '<=', 0)->count();
        if ($soldOut > 0) {
            $attention[] = ['key' => 'sold_out', 'n' => $soldOut];
        }
        $waste = (float) IngredientWaste::query()->whereDate('date', $today)->sum('loss') + (float) Damage::query()->whereDate('date', $today)->sum('loss');
        if ($waste > 0) {
            $attention[] = ['key' => 'waste_today', 'amount' => round($waste, 2)];
        }
        $shift = WorkPeriod::query()->whereNull('closed_at')->first();
        if ($shift && $shift->opened_at && $shift->opened_at->diffInHours(now(), false) >= 14) {
            $attention[] = ['key' => 'shift_long', 'n' => (int) $shift->opened_at->diffInHours(now(), false)];
        }
        $out['attention'] = $attention;

        return $out;
    }
}
