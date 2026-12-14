<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Support\StockValuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * New Valance was moved to a demo account (2026-12-14). A demo HEAD OFFICE that shares stock must keep sharing it with its
 * own demo counters; a demo clone must still never reach a real business (the 2026-11-22 incident).
 */
class DemoPooledFamilyTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    /** @return array{0: Shop, 1: Shop, 2: Shop} */
    private function family(string $headType, string $branchType): array
    {
        [$main] = $this->createShopWithOwner(['account_type' => $headType]);
        $this->grantFeature($main, 'shared_catalog');
        $this->grantFeature($main, 'shared_stock_pool');
        [$a] = $this->createShopWithOwner(['parent_shop_id' => $main->id, 'account_type' => $branchType]);
        [$b] = $this->createShopWithOwner(['parent_shop_id' => $main->id, 'account_type' => $branchType]);

        return [$main, $a, $b];
    }

    /** @return array{0: Product, 1: ProductVariant} */
    private function article(Shop $main): array
    {
        $p = Product::create(['shop_id' => $main->id, 'name' => 'Shoe', 'cost' => 500, 'price' => 1000, 'stock' => 10]);
        $v = ProductVariant::create(['shop_id' => $main->id, 'product_id' => $p->id, 'size' => '40', 'color' => 'Black', 'stock' => 10]);

        return [$p, $v];
    }

    private function copyOf(Product $p, Shop $branch): ?Product
    {
        return Product::withoutGlobalScopes()->where('shop_id', $branch->id)->where('master_product_id', $p->id)->first();
    }

    private function sell(Shop $branch, Product $copy, int $qty): void
    {
        $variant = ProductVariant::withoutGlobalScopes()->where('product_id', $copy->id)->firstOrFail();
        $this->actingAs($branch->users()->first(), 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $copy->id, 'product_variant_id' => $variant->id, 'qty' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => 1000 * $qty]],
        ])->assertOk();
    }

    private function assertStock(float $expected, Product $p): void
    {
        foreach (Product::withoutGlobalScopes()->where('id', $p->id)->orWhere('master_product_id', $p->id)->get() as $row) {
            $this->assertEquals($expected, (float) $row->stock, "shop {$row->shop_id}");
            $this->assertEquals($expected, (float) ProductVariant::withoutGlobalScopes()->where('product_id', $row->id)->value('stock'), "variant in shop {$row->shop_id}");
        }
    }

    public function test_a_demo_family_shares_stock_like_a_real_one(): void
    {
        [$main, $a, $b] = $this->family('demo', 'demo');
        [$p] = $this->article($main);
        $this->assertNotNull($this->copyOf($p, $a));
        $this->assertNotNull($this->copyOf($p, $b));

        $this->sell($a, $this->copyOf($p, $a), 3);

        $this->assertStock(7, $p);
        $this->assertEqualsCanonicalizing([$main->id, $a->id, $b->id], StockValuation::memberIds($main->id));
    }

    public function test_a_working_family_moved_to_demo_keeps_sharing(): void
    {
        [$main, $a, $b] = $this->family('paid', 'paid');
        [$p] = $this->article($main);
        $this->sell($a, $this->copyOf($p, $a), 1);

        Shop::whereIn('id', [$main->id, $a->id, $b->id])->update(['account_type' => 'demo']);
        \App\Support\Tenancy::clear();
        \App\Support\Tenancy::forgetShopCache();
        $this->sell($b, $this->copyOf($p, $b), 2);

        $this->assertStock(7, $p);
    }

    public function test_a_demo_clone_under_a_real_head_office_still_never_joins(): void
    {
        [$main, $a] = $this->family('paid', 'demo');
        [$p] = $this->article($main);

        $this->assertNull($this->copyOf($p, $a));
        $this->assertCount(0, Product::validBranchCopyIds($p->id, $main->id));
        $this->assertNotContains($a->id, StockValuation::memberIds($main->id));
    }
}
