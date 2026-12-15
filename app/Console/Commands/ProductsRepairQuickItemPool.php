<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Shop;
use App\Support\CatalogSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Repairs what the same-name sync bug left behind in a pooled business (Baby Park, 2026-12-15 — see CatalogSync::findExistingBranchProduct()):
 *
 *  1. a branch-made quick item whose link was moved onto a later item of the same name goes back to its own article;
 *  2. every head-office article with no copy in a branch gets one, at the head-office count;
 *  3. a quick item whose count is wrong is set to  made − sold + returned  — ONLY when nothing but sales and returns ever touched it. Anything
 *     with another kind of stock movement or a hand edit is listed for a shelf count and left alone.
 *
 * Without --apply it prints what it would do and changes nothing. With --apply it first writes every affected row to a CSV.
 */
class ProductsRepairQuickItemPool extends Command
{
    protected $signature = 'products:repair-quick-item-pool {--shop= : the main shop id} {--apply}';

    protected $description = 'Dry-run by default: re-links and recounts quick items damaged by the same-name branch sync bug in one pooled business.';

    public function handle(): int
    {
        $main = Shop::withoutGlobalScopes()->find((int) $this->option('shop'));
        if (! $main || $main->parent_shop_id || ! $main->hasFeature('shared_catalog') || ! $main->hasFeature('shared_stock_pool')) {
            $this->error('--shop must be a main shop with shared_catalog and shared_stock_pool on.');

            return self::FAILURE;
        }
        $branches = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->where('account_type', Shop::demoOperatorFor($main), 'demo')->get();
        if ($branches->isEmpty()) {
            $this->info('No branches — nothing to do.');

            return self::SUCCESS;
        }
        $apply = (bool) $this->option('apply');

        DB::beginTransaction();
        try {
            // a dry run does the same work and is rolled back, so what it prints is exactly what --apply will do
            if ($apply) {
                $this->preImage($main, $branches->pluck('id')->all());
            }
            $this->relinkBranchItems($main, $branches);
            $this->copyMissing($main, $branches);
            $this->recount($main, $branches->pluck('id')->all());
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->newLine();
        $this->info($apply ? '✅ Applied.' : 'DRY RUN — nothing was changed. Re-run with --apply to do it.');

        return self::SUCCESS;
    }

    private function live(int $shopId)
    {
        return Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereNull('deleted_at');
    }

    private function preImage(Shop $main, array $branchIds): void
    {
        $rows = DB::table('products')->whereIn('shop_id', array_merge([$main->id], $branchIds))->orderBy('id')->get(['id', 'shop_id', 'master_product_id', 'name', 'stock', 'price', 'cost']);
        $path = storage_path('app/private/backups/quick-item-pool-repair-'.$main->id.'-'.now()->format('Y-m-d_His').'.csv');
        File::ensureDirectoryExists(dirname($path));
        $fh = fopen($path, 'w');
        fputcsv($fh, ['id', 'shop_id', 'master_product_id', 'name', 'stock', 'price', 'cost']);
        foreach ($rows as $r) {
            fputcsv($fh, array_values((array) $r));
        }
        fclose($fh);
        $this->info("Before-values saved: {$path}");
    }

    private function relinkBranchItems(Shop $main, $branches): void
    {
        $adopted = ActivityLog::withoutGlobalScopes()->where('shop_id', $main->id)->where('action', 'product.manual_pool_adopt')->get()
            ->mapWithKeys(fn ($a) => [(int) ($a->meta['branch_product_id'] ?? 0) => (int) ($a->meta['master_product_id'] ?? 0)]);

        foreach ($branches as $branch) {
            $made = ActivityLog::withoutGlobalScopes()->where('shop_id', $branch->id)->where('action', 'pos.quickItemCreated')->pluck('subject_id');
            foreach ($this->live($branch->id)->whereIn('id', $made)->orderBy('id')->get() as $copy) {
                // its own article: the one a manual adopt recorded, else the same-named one born in the same few seconds
                $own = isset($adopted[$copy->id])
                    ? $this->live($main->id)->whereKey($adopted[$copy->id])->first()
                    : $this->live($main->id)->where('name', $copy->name)
                        ->whereBetween('created_at', [$copy->created_at->copy()->subSeconds(2), $copy->created_at->copy()->addSeconds(5)])->first();
                if (! $own || (int) $copy->master_product_id === $own->id || $this->live($branch->id)->where('master_product_id', $own->id)->exists()) {
                    continue;
                }
                $this->line("re-link: branch #{$copy->id} {$copy->name} : article #{$copy->master_product_id} -> its own #{$own->id}");
                Product::withoutGlobalScopes()->whereKey($copy->id)->update(['master_product_id' => $own->id, 'stock' => $own->stock]);
                CatalogSync::syncOneProduct($main, $own); // its name and price were overwritten by the later item's
            }
        }
    }

    private function copyMissing(Shop $main, $branches): void
    {
        $missing = $this->live($main->id)->orderBy('id')->get()->filter(
            fn (Product $m) => $branches->contains(fn (Shop $b) => ! $this->live($b->id)->where('master_product_id', $m->id)->exists())
        );
        $this->line('articles with no copy in a branch: '.$missing->count());
        foreach ($missing as $m) {
            CatalogSync::syncOneProduct($main, $m);
        }
    }

    private function recount(Shop $main, array $branchIds): void
    {
        $shopIds = array_merge([$main->id], $branchIds);
        $quick = ActivityLog::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->where('action', 'pos.quickItemCreated')->orderBy('id')->get();
        // every table that records something happening to a product — a sale and a return are explained; anything else is not
        $movementTables = collect(Schema::getTables(Schema::getCurrentSchemaName()))->pluck('name')
            ->filter(fn ($t) => ! in_array($t, ['sale_items', 'returns', 'products', 'product_variants'], true) && Schema::hasColumn($t, 'product_id'))->values();

        $fixed = 0;
        $skipped = 0;
        $seen = [];
        foreach ($quick as $log) {
            $row = Product::withoutGlobalScopes()->whereKey($log->subject_id)->whereNull('deleted_at')->first();
            if (! $row) {
                continue;
            }
            $masterId = $row->master_product_id ?: $row->id;
            if (isset($seen[$masterId])) {
                continue;
            }
            $seen[$masterId] = true;
            $family = Product::withoutGlobalScopes()->whereNull('deleted_at')->whereIn('shop_id', $shopIds)
                ->where(fn ($q) => $q->whereKey($masterId)->orWhere('master_product_id', $masterId))->get();
            $ids = $family->pluck('id');
            $made = $quick->whereIn('subject_id', $ids->all())->sum(fn ($a) => (float) ($a->meta['qty'] ?? 0));
            $sold = (float) DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->whereIn('sale_items.product_id', $ids)->whereNull('sales.voided_at')->sum('sale_items.qty');
            $returned = (float) DB::table('returns')->whereIn('product_id', $ids)->sum('qty');
            $should = round($made - $sold + $returned, 3);
            if ($family->every(fn (Product $p) => abs((float) $p->stock - $should) < 0.001)) {
                continue;
            }

            $other = $movementTables->first(fn ($t) => DB::table($t)->whereIn('product_id', $ids)->exists())
                ?? ActivityLog::withoutGlobalScopes()->where('subject_type', Product::class)->whereIn('subject_id', $ids)
                    ->whereNotIn('action', ['pos.quickItemCreated', 'product.manual_pool_adopt', 'product.pool_repair'])->value('action');
            $name = $family->firstWhere('id', $masterId)?->name ?? $row->name;
            $now = (float) ($family->firstWhere('id', $masterId)?->stock ?? $row->stock);
            if ($other) {
                $skipped++;
                $this->warn("COUNT BY HAND: #{$masterId} {$name} stock={$now} (also touched by: {$other})");

                continue;
            }

            $fixed++;
            $this->line("recount: #{$masterId} {$name} {$now} -> {$should}  (made {$made}, sold {$sold}, returned {$returned})");
            Product::withoutGlobalScopes()->whereIn('id', $ids)->update(['stock' => $should]);
            ActivityLog::create([
                'shop_id' => $main->id, 'user_id' => null, 'action' => 'product.pool_repair',
                'subject_type' => Product::class, 'subject_id' => $masterId,
                'description' => "স্টক ঠিক করা হলো ({$name}): {$now} → {$should} (একই নামের আইটেমের সিঙ্ক বাগ)",
                'meta' => ['from' => $now, 'to' => $should, 'made' => $made, 'sold' => $sold, 'returned' => $returned],
                'created_at' => now(),
            ]);
        }
        $this->line("quick items recounted: {$fixed} · left for a shelf count: {$skipped}");
    }
}
