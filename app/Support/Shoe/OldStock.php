<?php

namespace App\Support\Shoe;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShoeRestockLog;
use App\Models\ShoeVoidedStock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * New Valance (shoe_quick) — the old-stock rule. Owner's answer (2026-12-04): "an article (colour x size) with no sale, no stock-in and no exchange for
 * 3 months is voided". Safety, in this order:
 *
 *  1. It only ever runs for a business whose MAIN shop has the `shoe_quick` switch — {@see self::enabledFor()}. Every query below names its shop ids
 *     explicitly (the business's own ids), so it cannot read or touch another shop's stock; there is no query without a shop filter.
 *  2. Nothing is hard-deleted and no row is soft-deleted: a void zeroes the pooled stock through the same applyStockDelta every sale uses (both counters
 *     see it at once), writes a shoe_voided_stock row with the pairs, cost, price and barcode, and logs it. The article and its barcode stay exactly as
 *     they were, so "undo" (restore) puts the pairs back.
 *  3. The owner is warned WARN_DAYS before ({@see self::warnings()}); a restore counts as activity, so an undone void is not voided again the next day.
 *
 * "Activity" of a colour x size = the latest of: its creation, a sale of it on a live bill (an exchange's replacement sale included), a stock-in
 * (stock_intakes), a return / exchange row, a restock entry (shoe_restock_logs), a restore of an earlier void. The colour x size is one pooled thing across
 * the business's counters, so activity on ANY counter's row counts (rows are matched by master article + colour + size, the way the pool matches them).
 *
 * Nothing runs on a clock by itself: {@see self::runLazily()} evaluates at most once a day per business when the stock / old-stock page opens, and
 * `php artisan shoe:void-old-stock` does the same from a cron line.
 */
final class OldStock
{
    public const MONTHS = 3;

    public const WARN_DAYS = 14;

    public const REASON = '৩ মাস কোনো বিক্রি, স্টক-ইন বা এক্সচেঞ্জ হয়নি';

    /** the switch is read from the business's MAIN shop (the branches get it too, but the main shop is the one source of truth here) */
    public static function enabledFor(Shop $root): bool
    {
        return $root->parent_shop_id === null && $root->hasFeature('shoe_quick');
    }

    public static function rootOf(Shop $shop): Shop
    {
        return $shop->parent_shop_id ? (Shop::withoutGlobalScopes()->find($shop->parent_shop_id) ?? $shop) : $shop;
    }

    /** the business's shop ids: the main shop and its (non-demo) counters */
    public static function shopIds(Shop $root): array
    {
        return Shop::withoutGlobalScopes()->where(fn ($q) => $q->where('id', $root->id)->orWhere('parent_shop_id', $root->id))->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * Every colour x size of the business that still has stock, with its last activity and when it falls due.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function analyse(Shop $root, ?Carbon $now = null): Collection
    {
        $now ??= now();
        $ids = self::shopIds($root);

        $rows = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->whereIn('v.shop_id', $ids)->whereNull('v.deleted_at')->whereNull('p.deleted_at')
            ->get(['v.id', 'v.shop_id', 'v.product_id', 'v.size', 'v.color', 'v.barcode', 'v.stock', 'v.cost', 'v.price', 'v.created_at', 'p.master_product_id', 'p.name', 'p.cost as pcost', 'p.price as pprice']);
        if ($rows->isEmpty()) {
            return collect();
        }

        $keyOf = fn ($r) => ($r->master_product_id ?? $r->product_id).'|'.mb_strtolower(trim((string) $r->color)).'|'.mb_strtolower(trim((string) $r->size));
        $keyByVariant = $rows->mapWithKeys(fn ($r) => [$r->id => $keyOf($r)]);
        $masterByProduct = $rows->mapWithKeys(fn ($r) => [$r->product_id => $r->master_product_id ?? $r->product_id]);

        $last = []; // key => Carbon
        $bump = function (?string $key, $date) use (&$last) {
            if ($key === null || ! $date) {
                return;
            }
            $d = Carbon::parse($date);
            if (! isset($last[$key]) || $d->gt($last[$key])) {
                $last[$key] = $d;
            }
        };

        foreach ($rows as $r) {
            $bump($keyByVariant[$r->id], $r->created_at);
        }
        // sales of it on live bills (a void / an uncounted online order is not a sale)
        foreach (DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->whereIn('s.shop_id', $ids)->whereNotNull('i.product_variant_id')->whereNull('s.voided_at')->where('s.counted_in_reports', true)
            ->groupBy('i.product_variant_id')->selectRaw('i.product_variant_id as vid, MAX(s.date) as d')->get() as $x) {
            $bump($keyByVariant[$x->vid] ?? null, $x->d);
        }
        // stock-ins
        foreach (DB::table('stock_intakes')->whereIn('shop_id', $ids)->whereNotNull('product_variant_id')
            ->groupBy('product_variant_id')->selectRaw('product_variant_id as vid, MAX(created_at) as d')->get() as $x) {
            $bump($keyByVariant[$x->vid] ?? null, $x->d);
        }
        // returns and exchanges
        foreach (DB::table('returns')->whereIn('shop_id', $ids)->whereNotNull('product_variant_id')
            ->groupBy('product_variant_id')->selectRaw('product_variant_id as vid, MAX(date) as d')->get() as $x) {
            $bump($keyByVariant[$x->vid] ?? null, $x->d);
        }
        // a restock entry names its colour x size cells
        foreach (ShoeRestockLog::withoutGlobalScopes()->whereIn('shop_id', $ids)->get(['product_id', 'pattern', 'created_at']) as $log) {
            $master = $masterByProduct[$log->product_id] ?? $log->product_id;
            foreach ((array) $log->pattern as $color => $sizes) {
                foreach ((array) $sizes as $size => $qty) {
                    if ((int) $qty > 0) {
                        $bump($master.'|'.mb_strtolower(trim((string) $color)).'|'.mb_strtolower(trim((string) $size)), $log->created_at);
                    }
                }
            }
        }
        // an undone void is a fresh start for that colour x size
        foreach (ShoeVoidedStock::withoutGlobalScopes()->whereIn('shop_id', [$root->id])->whereNotNull('restored_at')->get(['product_variant_id', 'restored_at']) as $v) {
            $bump($keyByVariant[$v->product_variant_id] ?? null, $v->restored_at);
        }

        // one entry per colour x size: the main shop's row is the anchor (the pool keeps every counter's row equal to it)
        $out = [];
        foreach ($rows->groupBy($keyOf) as $key => $group) {
            $anchor = $group->firstWhere('shop_id', $root->id) ?? $group->sortBy('id')->first();
            if ((float) $anchor->stock <= 0 || ! isset($last[$key])) {
                continue;
            }
            $due = $last[$key]->copy()->addMonthsNoOverflow(self::MONTHS);
            $out[] = [
                'key' => $key,
                'variant_id' => (int) $anchor->id,
                'product_id' => (int) $anchor->product_id,
                'product_name' => $anchor->name,
                'variant_label' => trim(implode(' / ', array_filter([$anchor->color, $anchor->size]))),
                'barcode' => $anchor->barcode,
                'stock' => (int) round((float) $anchor->stock),
                'cost' => (float) ($anchor->cost ?? $anchor->pcost),
                'price' => (float) ($anchor->price ?? $anchor->pprice),
                'last_activity' => $last[$key],
                'due_at' => $due,
                'days_left' => (int) ceil(($due->getTimestamp() - $now->getTimestamp()) / 86400),
            ];
        }

        return collect($out)->sortBy('due_at')->values();
    }

    /** colour x sizes that fall due within the next WARN_DAYS (not yet due) — the owner's early warning */
    public static function warnings(Shop $root, ?Carbon $now = null): Collection
    {
        $now ??= now();

        return self::analyse($root, $now)->filter(fn ($e) => $e['days_left'] > 0 && $e['days_left'] <= self::WARN_DAYS)->values();
    }

    /** those already past the 3 months */
    public static function due(Shop $root, ?Carbon $now = null): Collection
    {
        $now ??= now();

        return self::analyse($root, $now)->filter(fn ($e) => $e['days_left'] <= 0)->values();
    }

    /**
     * Voids everything that is due. Returns the entries it voided (or would void, when $dry).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function run(Shop $root, ?int $userId = null, bool $dry = false, ?Carbon $now = null): Collection
    {
        if (! self::enabledFor($root)) {
            return collect(); // the switch is the first and only gate
        }

        $due = self::due($root, $now);
        if ($dry) {
            return $due;
        }

        $done = collect();
        foreach ($due as $e) {
            $record = DB::transaction(function () use ($e, $root, $userId) {
                $variant = ProductVariant::withoutGlobalScopes()->lockForUpdate()->find($e['variant_id']);
                $product = Product::withoutGlobalScopes()->find($e['product_id']);
                // re-read under the lock: a sale a moment ago, or a void by someone else, leaves nothing to do
                if (! $variant || ! $product || $variant->trashed() || $product->trashed() || (float) $variant->stock <= 0) {
                    return null;
                }
                $qty = (int) round((float) $variant->stock);

                $row = ShoeVoidedStock::create([
                    'shop_id' => $root->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant->id,
                    'product_name' => $product->name,
                    'variant_label' => $e['variant_label'],
                    'barcode' => $variant->barcode,
                    'qty' => $qty,
                    'cost' => $e['cost'],
                    'price' => $e['price'],
                    'last_activity_at' => $e['last_activity'],
                    'reason' => mb_substr(self::REASON, 0, 80),
                    'voided_at' => now(),
                    'voided_by' => $userId,
                ]);
                // the same pooled, locked adjustment every sale makes: both counters' rows (variant and article) drop to the new figure together
                $variant->applyStockDelta(-$qty);
                $product->applyStockDelta(-$qty);
                self::log($root, $userId, 'shoe.oldstock.void', "পুরনো স্টক void: {$product->name} ({$e['variant_label']}) — {$qty} জোড়া, শেষ কার্যকলাপ {$e['last_activity']->toDateString()}", $row, ['qty' => $qty, 'variant_id' => $variant->id]);

                return $row;
            });
            if ($record) {
                $done->push($e + ['voided_id' => $record->id]);
            }
        }

        return $done;
    }

    /** Puts a void back. Throws a RuntimeException (Bengali message) when it cannot. */
    public static function restore(ShoeVoidedStock $row, ?int $userId = null): void
    {
        DB::transaction(function () use ($row, $userId) {
            $row = ShoeVoidedStock::withoutGlobalScopes()->lockForUpdate()->find($row->id);
            if (! $row || $row->restored_at) {
                throw new \RuntimeException('এটি আগেই ফিরিয়ে আনা হয়েছে।');
            }
            $variant = ProductVariant::withoutGlobalScopes()->find($row->product_variant_id);
            $product = Product::withoutGlobalScopes()->find($row->product_id);
            if (! $variant || ! $product) {
                throw new \RuntimeException('এই জুতাটি এখন আর নেই, তাই ফিরিয়ে আনা গেল না।');
            }
            $variant->applyStockDelta((int) $row->qty);
            $product->applyStockDelta((int) $row->qty);
            $row->update(['restored_at' => now(), 'restored_by' => $userId]);
            $root = Shop::withoutGlobalScopes()->find($row->shop_id);
            self::log($root, $userId, 'shoe.oldstock.restore', "void ফেরানো হয়েছে: {$row->product_name} ({$row->variant_label}) — {$row->qty} জোড়া", $row, ['qty' => (int) $row->qty]);
        });
    }

    /**
     * The lazy evaluation: at most ONCE a day per business (an atomic cache lock), never for a business without the switch, never allowed to break
     * the page that triggered it.
     */
    public static function runLazily(Shop $shop, ?int $userId = null): void
    {
        try {
            $root = self::rootOf($shop);
            if (! self::enabledFor($root)) {
                return;
            }
            if (! Cache::add('shoe_oldstock_run:'.$root->id.':'.now()->toDateString(), 1, now()->addDay())) {
                return;
            }
            self::run($root, $userId);
        } catch (\Throwable $e) {
            Log::error('shoe old-stock lazy run failed', ['shop_id' => $shop->id, 'error' => $e->getMessage()]);
        }
    }

    /** explicit shop_id (the business's main shop) — Activity::log reads the ambient tenant, which a cron run does not have */
    private static function log(?Shop $root, ?int $userId, string $action, string $description, ShoeVoidedStock $subject, array $meta): void
    {
        ActivityLog::create([
            'shop_id' => $root?->id ?? $subject->shop_id,
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => ShoeVoidedStock::class,
            'subject_id' => $subject->id,
            'description' => $description,
            'meta' => $meta,
        ]);
    }
}
