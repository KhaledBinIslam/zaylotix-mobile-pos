<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\TableOrder;
use App\Models\TableOrderItem;
use App\Support\MenuBoardData;
use App\Support\Tenancy;
use Inertia\Inertia;

/**
 * Customer Display Screen — read-only, meant for a second monitor/tablet facing the customer: the menu like a food-delivery app's
 * (photos, sizes, prices, what is popular) on one side, the live status of today's orders on the other. No cart, no prices editable,
 * nothing here can change any order — it only ever reads. The dishes come from the same place as the customer's QR menu
 * (MenuBoardData), so the two can never disagree about a price or a sold-out dish.
 */
class CdsController extends Controller
{
    public function index()
    {
        $shop = Tenancy::shop();
        // a dish that is sold out is not shown to the customer here (the QR menu shows it greyed so people know it exists); 'untracked' dishes
        // are always available, so a stock of 0 never hides them
        $items = MenuBoardData::items($shop->id, false)->reject(fn ($i) => $i['sold_out'])->values();

        return Inertia::render('App/Cds/Index', [
            'shop' => ['name' => $shop->name, 'logo_url' => $shop->logo_url, 'area' => $shop->area],
            'products' => $items,
            'popular' => MenuBoardData::popularIds($shop->id, $items),
            'todaysOrders' => TableOrder::where('status', 'open')
                ->whereDate('opened_at', now()->toDateString())
                ->with(['table:id,name', 'items' => fn ($q) => $q->whereNull('sale_id')->orderBy('id')])
                ->orderBy('opened_at')
                ->get()
                ->map(fn (TableOrder $o) => [
                    'id' => $o->id,
                    'table_name' => $o->table?->name,
                    'order_source' => $o->order_source,
                    'opened_at' => $o->opened_at,
                    'items' => $o->items->map(fn (TableOrderItem $i) => [
                        'id' => $i->id,
                        'product_name' => $i->product_name,
                        'qty' => $i->qty,
                        'status' => $i->served_at ? 'served' : ($i->cooked_at ? 'cooked' : 'pending'),
                    ]),
                ]),
        ]);
    }
}
