<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Support\Shoe\OldStock;
use Illuminate\Console\Command;

/**
 * New Valance (shoe_quick) — the 3-month old-stock void, from a cron line. The same code the stock page runs lazily once a day; a second run the same
 * day finds nothing left to void, so cron and the page never double up.
 *
 * It looks ONLY at businesses whose main shop has the `shoe_quick` switch; every other shop is never loaded, let alone changed.
 *
 *   php artisan shoe:void-old-stock            void what is due
 *   php artisan shoe:void-old-stock --dry      only list what would be voided
 *   php artisan shoe:void-old-stock --shop=ID  one business (its main shop id)
 */
class ShoeVoidOldStock extends Command
{
    protected $signature = 'shoe:void-old-stock {--dry : only list what would be voided} {--shop= : the main shop id of one business}';

    protected $description = 'New Valance: void shoe colour x sizes with no sale, stock-in or exchange for 3 months (reversible from the Old stock page).';

    public function handle(): int
    {
        $shops = Shop::withoutGlobalScopes()->whereNull('parent_shop_id')
            ->whereHas('features', fn ($q) => $q->where('key', 'shoe_quick'))
            ->when($this->option('shop'), fn ($q, $id) => $q->where('id', (int) $id))
            ->orderBy('id')->get();

        if ($shops->isEmpty()) {
            $this->info('No shop with the shoe_quick switch — nothing to do.');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry');
        foreach ($shops as $root) {
            $rows = OldStock::run($root, null, $dry);
            $pairs = (int) $rows->sum('stock');
            $this->info(($dry ? '[dry] would void ' : 'voided ').$rows->count().' colour x size ('.$pairs.' pairs) — '.$root->name.' (#'.$root->id.')');
            if ($dry || $this->getOutput()->isVerbose()) {
                foreach ($rows as $e) {
                    $this->line('  '.$e['product_name'].' / '.$e['variant_label'].' — '.$e['stock'].' pairs, last activity '.$e['last_activity']->toDateString());
                }
            }
        }

        return self::SUCCESS;
    }
}
