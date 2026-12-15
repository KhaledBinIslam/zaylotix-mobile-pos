<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Support\CatalogSync;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Baby Park, 2026-12-15: the two branches share one stock, yet "low stock" and "out of stock" showed different numbers. The POS quick item names are
 * generic ("Ladies", "Baby"); pushing a new one to the branch matched the branch's copy of the PREVIOUS "Ladies" by name and re-pointed it, so the
 * older article lost its branch copy, and the next sale carried the old count into the new article (stock 10, 9, 8 … on items made 1 and sold 1).
 */
class PoolSameNameQuickItemTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    /** @return array{0: Shop, 1: User, 2: Shop} */
    private function chain(): array
    {
        [$main, $owner] = $this->createShopWithOwner();
        $this->grantFeature($main, 'shared_catalog');
        $this->grantFeature($main, 'shared_stock_pool');
        [$branch] = $this->createShopWithOwner(['parent_shop_id' => $main->id]);

        return [$main->fresh(), $owner, $branch];
    }

    private function as(User $owner, int $shopId): static
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($owner, 'web')->withSession(['active_branch_id' => $shopId]);
    }

    /** the cashier's two taps: type a name and price, then ring it up */
    private function quickSell(User $owner, int $shopId, string $name, float $price, int $make = 1, int $sell = 1): int
    {
        $id = $this->as($owner, $shopId)->postJson('/app/pos/quick-item', ['name' => $name, 'price' => $price, 'qty' => $make])->assertOk()->json('product.id');
        $this->as($owner, $shopId)->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $id, 'qty' => $sell]],
            'payments' => [['method' => 'cash', 'amount' => $price * $sell]],
        ])->assertOk();

        return $id;
    }

    /** every master has exactly one live copy in the branch, carrying its own price and its own count */
    private function assertOneCopyEach(Shop $main, Shop $branch): void
    {
        $masters = Product::withoutGlobalScopes()->where('shop_id', $main->id)->whereNull('deleted_at')->orderBy('id')->get();
        $copies = Product::withoutGlobalScopes()->where('shop_id', $branch->id)->whereNull('deleted_at')->get();
        $this->assertSame($masters->count(), $copies->count(), 'the two shops list the same number of articles');
        foreach ($masters as $m) {
            $mine = $copies->where('master_product_id', $m->id);
            $this->assertCount(1, $mine, "one branch copy for {$m->name} #{$m->id}");
            $this->assertEquals((float) $m->price, (float) $mine->first()->price);
            $this->assertEquals((float) $m->stock, (float) $mine->first()->stock, "same stock for #{$m->id}");
        }
    }

    public function test_same_named_quick_items_each_keep_their_own_copy_and_their_own_stock(): void
    {
        [$main, $owner, $branch] = $this->chain();

        $first = $this->quickSell($owner, $main->id, 'Ladies', 1200, make: 11, sell: 1);
        $second = $this->quickSell($owner, $main->id, 'Ladies', 400);
        $third = $this->quickSell($owner, $main->id, 'Ladies', 800);

        $this->assertEquals(10, (float) Product::withoutGlobalScopes()->find($first)->stock);
        $this->assertEquals(0, (float) Product::withoutGlobalScopes()->find($second)->stock, 'made 1, sold 1');
        $this->assertEquals(0, (float) Product::withoutGlobalScopes()->find($third)->stock, 'made 1, sold 1');
        $this->assertOneCopyEach($main, $branch);
    }

    public function test_the_same_name_entered_at_the_branch_gets_its_own_article_too(): void
    {
        [$main, $owner, $branch] = $this->chain();

        $this->quickSell($owner, $main->id, 'Baby', 500, make: 3, sell: 1);
        $atBranch = $this->quickSell($owner, $branch->id, 'Baby', 700);
        $this->quickSell($owner, $main->id, 'Baby', 900);

        $this->assertEquals(0, (float) Product::withoutGlobalScopes()->find($atBranch)->stock);
        $this->assertOneCopyEach($main, $branch);
    }

    public function test_the_owners_sync_button_does_not_move_a_link_between_same_named_articles(): void
    {
        [$main, $owner, $branch] = $this->chain();

        $this->quickSell($owner, $main->id, 'Crocs', 500, make: 5, sell: 1);
        $this->quickSell($owner, $main->id, 'Crocs', 800);
        $links = fn () => Product::withoutGlobalScopes()->where('shop_id', $branch->id)->orderBy('id')->pluck('master_product_id', 'id')->all();
        $before = $links();

        CatalogSync::syncBusiness($main);

        $this->assertSame($before, $links());
        $this->assertOneCopyEach($main, $branch);
    }

    public function test_the_sync_button_gives_two_uncopied_same_named_articles_one_copy_each(): void
    {
        [$main, , $branch] = $this->chain();
        config(['pos.pool_auto_adopt' => false]); // entered while the hooks were off: nothing at the branch yet
        Product::create(['shop_id' => $main->id, 'name' => 'Slippers', 'cost' => 100, 'price' => 200, 'stock' => 4]);
        Product::create(['shop_id' => $main->id, 'name' => 'Slippers', 'cost' => 150, 'price' => 300, 'stock' => 7]);

        CatalogSync::syncBusiness($main);
        CatalogSync::syncBusiness($main);

        $this->assertOneCopyEach($main, $branch);
    }

    public function test_the_repair_gives_back_the_copies_and_the_counts_and_changes_nothing_without_apply(): void
    {
        [$main, $owner, $branch] = $this->chain();

        $first = $this->quickSell($owner, $main->id, 'Ladies', 1200, make: 11, sell: 1);
        $second = $this->quickSell($owner, $main->id, 'Ladies', 400);
        // what the old bug left behind: the older article has no branch copy, and the newer one carries the older one's count
        $copyOfFirst = Product::withoutGlobalScopes()->where('shop_id', $branch->id)->where('master_product_id', $first)->firstOrFail();
        $copyOfSecond = Product::withoutGlobalScopes()->where('shop_id', $branch->id)->where('master_product_id', $second)->firstOrFail();
        Product::withoutGlobalScopes()->whereKey($copyOfSecond->id)->forceDelete();
        Product::withoutGlobalScopes()->whereKey($copyOfFirst->id)->update(['master_product_id' => $second, 'stock' => 9, 'price' => 400, 'cost' => 400]);
        Product::withoutGlobalScopes()->whereKey($second)->update(['stock' => 9]);
        $snapshot = fn () => Product::withoutGlobalScopes()->orderBy('id')->get(['id', 'master_product_id', 'stock'])->toArray();
        $broken = $snapshot();

        $this->artisan('products:repair-quick-item-pool', ['--shop' => $main->id])->assertSuccessful();
        $this->assertSame($broken, $snapshot(), 'a dry run changes nothing');

        $this->artisan('products:repair-quick-item-pool', ['--shop' => $main->id, '--apply' => true])->assertSuccessful();
        $this->assertEquals(10, (float) Product::withoutGlobalScopes()->find($first)->stock);
        $this->assertEquals(0, (float) Product::withoutGlobalScopes()->find($second)->stock);
        $this->assertOneCopyEach($main, $branch);

        $after = $snapshot();
        $this->artisan('products:repair-quick-item-pool', ['--shop' => $main->id, '--apply' => true])->assertSuccessful();
        $this->assertSame($after, $snapshot(), 'running it again changes nothing');
    }
}
