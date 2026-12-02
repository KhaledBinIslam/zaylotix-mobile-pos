<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\TableOrder;
use App\Models\TableOrderItem;
use App\Models\User;
use App\Notifications\KitchenOrderReady;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;

/**
 * Kitchen Display Screen — a live-polling read/act screen for whoever's cooking, distinct from the front-of-house
 * served_at (the waiter physically brought the food to the table, tracked in TableOrderController) and from kot_printed_at
 * (sent to the kitchen at all, printed or WhatsApp'd).
 *
 * A dish moves New -> Accepted -> Preparing -> Ready (cooked_at); "Served" is the waiter's own tap. The kitchen may skip a
 * step (Ready straight from New fills in the steps it skipped). When the LAST dish of an order becomes Ready, the cashier and
 * the waiters (everyone with the POS permission) get one notification. A dish belongs to a kitchen section — kitchen, bar or
 * bakery (products.kitchen_section) — and each station can look at its own tickets.
 */
class KdsController extends Controller
{
    public const SECTIONS = ['kitchen', 'bar', 'bakery'];

    public function index()
    {
        $sections = Product::pluck('kitchen_section', 'id');
        $line = fn (TableOrderItem $i) => [
            'id' => $i->id, 'product_name' => $i->product_name, 'qty' => $i->qty, 'source' => $i->source, 'kot_printed_at' => $i->kot_printed_at,
            'note' => $i->note, 'options' => $i->options, 'section' => $sections[$i->product_id] ?? 'kitchen', 'status' => self::status($i),
        ];

        $openOrders = TableOrder::where('status', 'open')
            ->with(['table:id,name', 'items' => fn ($q) => $q->whereNull('sale_id')->whereNull('cooked_at')->orderBy('id')])
            ->whereHas('items', fn ($q) => $q->whereNull('sale_id')->whereNull('cooked_at'))
            ->orderBy('opened_at')
            ->get()
            ->map(fn (TableOrder $o) => [
                'id' => $o->id,
                'table_name' => $o->table?->name,
                'order_source' => $o->order_source,
                'opened_at' => $o->opened_at,
                'kitchen_note' => $o->kitchen_note,
                'customer_name' => $o->customer_name,
                'items' => $o->items->map($line)->values(),
            ]);

        // recently-cooked, still-open orders — a cook glancing at the "Cooked" tab wants "what did I just finish", not a lifetime log
        $cookedOrders = TableOrder::where('status', 'open')
            ->with(['table:id,name', 'items' => fn ($q) => $q->whereNull('sale_id')->whereNotNull('cooked_at')->where('cooked_at', '>=', now()->subHours(6))->orderByDesc('cooked_at')])
            ->whereHas('items', fn ($q) => $q->whereNull('sale_id')->whereNotNull('cooked_at')->where('cooked_at', '>=', now()->subHours(6)))
            ->orderBy('opened_at')
            ->get()
            ->map(fn (TableOrder $o) => [
                'id' => $o->id,
                'table_name' => $o->table?->name,
                'order_source' => $o->order_source,
                'items' => $o->items->map(fn (TableOrderItem $i) => [
                    'id' => $i->id, 'product_name' => $i->product_name, 'qty' => $i->qty, 'cooked_at' => $i->cooked_at, 'served' => $i->served_at !== null, 'section' => $sections[$i->product_id] ?? 'kitchen',
                ]),
            ]);

        return Inertia::render('App/Kds/Index', [
            'openOrders' => $openOrders,
            'cookedOrders' => $cookedOrders,
            'sections' => collect($sections)->unique()->intersect(self::SECTIONS)->values()->all(),
        ]);
    }

    /** the step a line is at, for the screens and the kitchen table */
    public static function status(TableOrderItem $i): string
    {
        return match (true) {
            $i->served_at !== null => 'served',
            $i->cooked_at !== null => 'ready',
            $i->preparing_at !== null => 'preparing',
            $i->accepted_at !== null => 'accepted',
            default => 'new',
        };
    }

    public function accept(TableOrderItem $tableOrderItem)
    {
        $tableOrderItem->update(['accepted_at' => $tableOrderItem->accepted_at ?? now()]);

        return back();
    }

    public function preparing(TableOrderItem $tableOrderItem)
    {
        $now = now();
        $tableOrderItem->update(['accepted_at' => $tableOrderItem->accepted_at ?? $now, 'preparing_at' => $tableOrderItem->preparing_at ?? $now]);

        return back();
    }

    /** Ready */
    public function cook(TableOrderItem $tableOrderItem)
    {
        $now = now();
        $wasReady = $tableOrderItem->cooked_at !== null;
        $tableOrderItem->update([
            'accepted_at' => $tableOrderItem->accepted_at ?? $now, 'preparing_at' => $tableOrderItem->preparing_at ?? $now, 'cooked_at' => $tableOrderItem->cooked_at ?? $now,
        ]);
        if (! $wasReady) {
            $this->notifyIfOrderReady($tableOrderItem->table_order_id);
        }

        return back();
    }

    /** Accept / Preparing / Ready for every open line of one order at once */
    public function stepAll(TableOrder $tableOrder, string $step)
    {
        abort_unless(in_array($step, ['accept', 'preparing', 'ready'], true), 404);
        $now = now();
        $changed = 0;
        DB::transaction(function () use ($tableOrder, $step, $now, &$changed) {
            $lines = TableOrderItem::where('table_order_id', $tableOrder->id)->whereNull('sale_id')->whereNull('cooked_at')->lockForUpdate()->get();
            $changed = $lines->count();
            foreach ($lines as $i) {
                $i->update(match ($step) {
                    'accept' => ['accepted_at' => $i->accepted_at ?? $now],
                    'preparing' => ['accepted_at' => $i->accepted_at ?? $now, 'preparing_at' => $i->preparing_at ?? $now],
                    'ready' => ['accepted_at' => $i->accepted_at ?? $now, 'preparing_at' => $i->preparing_at ?? $now, 'cooked_at' => $now],
                });
            }
        });
        if ($step === 'ready' && $changed > 0) {
            $this->notifyIfOrderReady($tableOrder->id);
        }

        return back();
    }

    /** kept for the existing "all cooked" button / route */
    public function cookAll(TableOrder $tableOrder)
    {
        return $this->stepAll($tableOrder, 'ready');
    }

    /** one notification when nothing of the order is left to cook (not one per dish) */
    private function notifyIfOrderReady(int $orderId): void
    {
        $order = TableOrder::with('table:id,name')->find($orderId);
        if (! $order || $order->status !== 'open') {
            return;
        }
        $lines = TableOrderItem::where('table_order_id', $orderId)->whereNull('sale_id')->get();
        if ($lines->isEmpty() || $lines->whereNull('cooked_at')->isNotEmpty()) {
            return;
        }
        $shopId = Tenancy::id();
        $recipients = User::withoutGlobalScopes()->where('shop_id', $shopId)->get()->filter(fn (User $u) => $u->hasPermission('pos'))->values();
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new KitchenOrderReady($orderId, $order->table?->name ?? 'টেকঅ্যাওয়ে', (int) $lines->sum('qty')));
        }
    }
}
