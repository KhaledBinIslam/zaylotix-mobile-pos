<?php

namespace Tests\Concerns;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalesReturn;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * New Valance report tests: a head office + two counters on one pooled stock, with shoe_quick on, and helpers that write bills / returns straight into
 * the tables (so a test controls the dates) — the figures the pages show are then compared with what the tables say.
 */
trait ShoeReportFixture
{
    use CreatesShops;

    protected Shop $main;

    protected Shop $c1;

    protected Shop $c2;

    protected User $owner;

    protected int $inv = 5000;

    protected function nvBoot(array $extraFeatures = []): void
    {
        [$this->main, $this->owner] = $this->createShopWithOwner(['name' => 'New Valance HO', 'is_head_office' => true]);
        foreach (array_merge(['shoe_quick', 'shared_catalog', 'shared_stock_pool', 'product_variants', 'reports', 'accounts', 'returns', 'export'], $extraFeatures) as $f) {
            $this->grantFeature($this->main, $f);
        }
        $this->c1 = $this->nvCounter('Counter 1');
        $this->c2 = $this->nvCounter('Counter 2');
        // shop:setup-newvalance gives the counters the same switches as the head office
        foreach ([$this->c1, $this->c2] as $c) {
            foreach (array_merge(['shoe_quick', 'shared_catalog', 'shared_stock_pool', 'product_variants', 'reports', 'accounts', 'returns', 'export'], $extraFeatures) as $f) {
                $this->grantFeature($c, $f);
            }
        }
    }

    protected function nvCounter(string $name, ?Shop $parent = null): Shop
    {
        $parent ??= $this->main;

        return Shop::create([
            'name' => $name, 'phone' => 'PENDING-'.uniqid(), 'parent_shop_id' => $parent->id,
            'sales_mode' => 'both', 'lang' => 'bn', 'plan' => 'trial', 'status' => 'active',
            'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(),
            'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0, 'vat_mode' => 'none', 'invoice_counter' => 1000, 'onboarded_at' => now(),
        ]);
    }

    /** a staff login on a shop with the given permission keys */
    protected function nvStaff(Shop $shop, array $permissions, string $name = 'Staff'): User
    {
        return User::create(['shop_id' => $shop->id, 'name' => $name, 'phone' => '018'.random_int(10000000, 99999999), 'password' => 'password', 'role' => 'cashier', 'permissions' => $permissions, 'lang' => 'bn']);
    }

    protected function nvAs(User $u): static
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($u, 'web');
    }

    /**
     * An article on the main shop with colour x size cells; the pool creates the counters' copies by itself.
     *
     * @param  array<string,array<string,int>>  $cells  ['Black' => ['40' => 5, '41' => 3]]
     * @return array<string,ProductVariant> main-shop variants keyed "Black|40"
     */
    protected function nvArticle(string $name, float $cost, float $price, array $cells, ?Shop $shop = null): array
    {
        $shop ??= $this->main;
        $p = Product::create(['shop_id' => $shop->id, 'name' => $name, 'cost' => $cost, 'price' => $price, 'stock' => 0]);
        $out = [];
        $n = 0;
        foreach ($cells as $color => $sizes) {
            foreach ($sizes as $size => $qty) {
                $out["$color|$size"] = ProductVariant::create(['shop_id' => $shop->id, 'product_id' => $p->id, 'size' => (string) $size, 'color' => $color, 'stock' => $qty, 'barcode' => 'NV'.$p->id.'-'.(++$n)]);
            }
        }
        $this->nvSyncProductStock($p);

        return $out;
    }

    /** every pool copy of the article: its stock = the sum of its cells */
    protected function nvSyncProductStock(Product $p): void
    {
        foreach (Product::withoutGlobalScopes()->where(fn ($q) => $q->where('id', $p->id)->orWhere('master_product_id', $p->id))->get() as $copy) {
            $copy->forceFill(['stock' => (float) DB::table('product_variants')->where('product_id', $copy->id)->whereNull('deleted_at')->sum('stock')])->save();
        }
    }

    /** the counter's own copy of a main-shop cell */
    protected function nvCopy(ProductVariant $main, Shop $counter): ProductVariant
    {
        $copyProduct = Product::withoutGlobalScopes()->where('shop_id', $counter->id)->where('master_product_id', $main->product_id)->firstOrFail();

        return ProductVariant::withoutGlobalScopes()->where('product_id', $copyProduct->id)->where('size', $main->size)->where('color', $main->color)->firstOrFail();
    }

    /**
     * A live bill with one line on a counter, dated $date. Returns [Sale, SaleItem].
     *
     * @param  array<string,mixed>  $sale  overrides for the bill row (discount, vat, payment_mode, voided_at, sale_type…)
     */
    protected function nvSell(Shop $counter, ProductVariant $mainCell, int $qty, float $price, string $date, array $sale = [], float $lineDiscount = 0): array
    {
        $cell = $this->nvCopy($mainCell, $counter);
        $cost = (float) ($cell->cost ?? DB::table('products')->where('id', $cell->product_id)->value('cost'));
        $subtotal = $qty * $price - $lineDiscount;
        $billDiscount = (float) ($sale['discount'] ?? 0);
        $vat = (float) ($sale['vat'] ?? 0);
        $total = $subtotal - $billDiscount + $vat;
        $s = Sale::withoutGlobalScopes()->create(array_merge([
            'shop_id' => $counter->id, 'invoice_no' => 'T'.(++$this->inv), 'date' => $date, 'time' => '12:00:00',
            'subtotal' => $subtotal, 'discount' => 0, 'vat' => 0, 'total' => $total,
            'profit' => $total - $vat - $qty * $cost, 'payment_mode' => 'cash', 'sale_type' => 'retail', 'counted_in_reports' => true,
        ], $sale, ['total' => $total]));
        $item = SaleItem::create([
            'shop_id' => $counter->id, 'sale_id' => $s->id, 'product_id' => $cell->product_id, 'product_variant_id' => $cell->id,
            'product_name' => DB::table('products')->where('id', $cell->product_id)->value('name'), 'variant_label' => $cell->color.' / '.$cell->size,
            'qty' => $qty, 'price' => $price, 'discount' => $lineDiscount, 'cost' => $cost,
        ]);

        return [$s, $item];
    }

    protected function nvReturn(Sale $sale, SaleItem $item, int $qty, float $refund, string $date, string $type = 'return'): SalesReturn
    {
        return SalesReturn::withoutGlobalScopes()->create([
            'shop_id' => $sale->shop_id, 'sale_id' => $sale->id, 'sale_item_id' => $item->id, 'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id, 'qty' => $qty, 'refund' => $refund, 'cost' => $qty * (float) $item->cost,
            'date' => $date, 'type' => $type, 'condition' => 'resalable',
        ]);
    }

    /** writes created_at straight into the pool's rows (the model would stamp "now") */
    protected function nvAge(ProductVariant $mainCell, string $when): void
    {
        $ids = $mainCell->stockPoolMemberIds()->all();
        DB::table('product_variants')->whereIn('id', $ids)->update(['created_at' => $when, 'updated_at' => $when]);
    }
}
