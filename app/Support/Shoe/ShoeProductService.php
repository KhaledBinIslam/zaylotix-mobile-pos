<?php

namespace App\Support\Shoe;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShoeRestockLog;
use App\Support\Tenancy;

/**
 * New Valance (shoe_quick) — the read-side helpers of the Add product / Restock screen: the colour chips of the shop, the categories, a product's colour x
 * size grid with its stock, and the last restock pattern. Nothing here writes, and nothing here is reached by a shop without the `shoe_quick` switch
 * (the only caller is ShoeProductController, behind feature:shoe_quick).
 */
class ShoeProductService
{
    /** the colour chips every shop of this kind starts with (config of the setup command; the shop's own list lives in default_variant_colors) */
    public const DEFAULT_COLORS = ['Black', 'Brown', 'White', 'Beige', 'Gold', 'Rose', 'Red', 'Silver', 'Pink', 'Khaki', 'Mustard', 'Green', 'Purple', 'Blue'];

    /** the short form shown on a chip; the stored value is always the full name */
    public const SHORT = ['Black' => 'Blk', 'Brown' => 'Brw', 'Gold' => 'Gld', 'Silver' => 'Sil'];

    /** colours and sizes live on the business's MAIN shop, so both counters (and the head office) show the same chips */
    public static function rootShop(?Shop $shop = null): ?Shop
    {
        $shop ??= Tenancy::shop();
        if (! $shop) {
            return null;
        }

        return $shop->parent_shop_id ? (Shop::withoutGlobalScopes()->find($shop->parent_shop_id) ?? $shop) : $shop;
    }

    /** @return list<string> full colour names, in the order the shop keeps them */
    public static function colorNames(?Shop $shop = null): array
    {
        $raw = (string) (self::rootShop($shop)?->default_variant_colors ?? '');
        $names = array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($n) => $n !== ''));

        return $names ?: self::DEFAULT_COLORS;
    }

    /** @return list<array{name: string, short: string}> */
    public static function colorChips(?Shop $shop = null): array
    {
        return array_map(fn ($n) => ['name' => $n, 'short' => self::SHORT[$n] ?? $n], self::colorNames($shop));
    }

    /** Ladies / Gents / Baby / Accessories first, then the shop's own, each once */
    public static function categories(): array
    {
        $rank = ['ladies' => 1, 'gents' => 2, 'baby' => 3, 'accessories' => 4];
        $rows = ProductCategory::orderBy('name')->get(['id', 'name', 'name_en', 'parent_id']);

        return $rows->sortBy(fn ($c) => ($rank[mb_strtolower((string) ($c->name_en ?: $c->name))] ?? 9).'-'.mb_strtolower($c->name))
            ->values()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name_en ?: $c->name])->all();
    }

    /**
     * A product's grid: { "Black": { "36": 3, "37": 0 } } — only the cells that exist — plus its figures. Cost only when $withCost.
     *
     * @return array<string, mixed>
     */
    public static function patternOf(Product $product, bool $withCost): array
    {
        $variants = ProductVariant::where('product_id', $product->id)->orderBy('color')->orderBy('size')->get(['id', 'size', 'color', 'stock', 'barcode']);
        $grid = [];
        foreach ($variants as $v) {
            $grid[(string) $v->color][(string) $v->size] = (int) $v->stock;
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'price' => (float) $product->price,
            'cost' => $withCost ? (float) $product->cost : null,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name_en ?: $product->category?->name,
            'supplier_id' => $product->supplier_id,
            'stock' => (int) $variants->sum('stock'),
            'grid' => $grid,
        ];
    }

    /** the newest restock of this article at ANY counter (the branch copies are different rows of one pooled article) */
    public static function lastRestock(Product $product): ?ShoeRestockLog
    {
        return ShoeRestockLog::withoutGlobalScopes()->whereIn('shop_id', Tenancy::businessShopIds())
            ->whereIn('product_id', $product->stockPoolMemberIds()->all())
            ->latest('id')->first();
    }

    /** the supplier of the newest restock anywhere in the business (null when none was ever picked) */
    public static function lastSupplierId(): ?int
    {
        return ShoeRestockLog::withoutGlobalScopes()->whereIn('shop_id', Tenancy::businessShopIds())->whereNotNull('supplier_id')->latest('id')->value('supplier_id');
    }

    /** the label page URL that pre-ticks exactly these variants, one label per pair: ?sel=12:3,13:2 */
    public static function labelUrl(array $variantQty): string
    {
        $parts = [];
        foreach ($variantQty as $id => $qty) {
            if ((int) $qty > 0) {
                $parts[] = (int) $id.':'.(int) $qty;
            }
        }

        return route('app.barcodeLabels.index', ['sel' => implode(',', $parts)]);
    }

    /** "Black: 36 x2, 37 x1" lines for the activity log */
    public static function describe(array $cells): string
    {
        $by = [];
        foreach ($cells as $c) {
            $by[$c['color']][] = $c['size'].' x'.$c['stock'];
        }

        return implode('; ', array_map(fn ($color, $s) => $color.': '.implode(', ', $s), array_keys($by), $by));
    }
}
