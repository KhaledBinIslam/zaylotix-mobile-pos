<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The DOLCE demo account (shop:setup-dolce-demo + shop:demo-dolce): head office, central warehouse and two outlets. The tests check what an owner looking at it would
 * notice (the structure, the logins, goods that travelled warehouse -> outlet and were accepted, the books agreeing) and what matters to everyone else: not one row of
 * any other shop moves, and the brand colour switch is on this account only.
 */
class DolceDemoTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private function main(): Shop
    {
        return Shop::withoutGlobalScopes()->where('phone', '01800000701')->firstOrFail();
    }

    public function test_setup_builds_the_four_places_the_logins_the_logo_and_the_catalogue_and_can_be_rerun(): void
    {
        $this->artisan('shop:setup-dolce-demo', ['--password' => 'dolce-test'])->assertSuccessful();
        $main = $this->main();
        $kids = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->get();

        $this->assertTrue((bool) $main->is_head_office);
        $this->assertSame('demo', $main->account_type);
        $this->assertCount(3, $kids);
        $this->assertSame(1, $kids->where('is_warehouse', true)->count());
        $this->assertSame(['DOLCE · Ladies & Kids', 'DOLCE men'], $kids->where('is_warehouse', false)->pluck('name')->values()->all());
        foreach ([$main, ...$kids] as $s) {
            $this->assertNotNull($s->logo_path, "logo of #{$s->id}");
            $this->assertTrue($s->hasFeature('dolce_theme'));
            $this->assertTrue($s->hasFeature('no_due_sales'));
            $this->assertTrue($s->hasFeature('mobile_drawer'));
            $this->assertSame(['stock', 'reports'], $s->fresh()->mobile_nav_items);
        }
        // the delivery-confirmation switch is read on the head office only, like shared_catalog
        $this->assertTrue($main->hasFeature('transfer_confirmation'));
        $this->assertFalse($kids->first()->hasFeature('transfer_confirmation'));

        foreach (['01800000701', '01800000702', '01800000711', '01800000712', '01800000721', '01800000722'] as $phone) {
            $this->assertNotNull(User::withoutGlobalScopes()->where('phone', $phone)->first(), "login {$phone}");
        }
        $this->assertSame('owner', User::withoutGlobalScopes()->where('phone', '01800000701')->value('role'));

        $warehouse = $kids->firstWhere('is_warehouse', true);
        $products = Product::withoutGlobalScopes()->where('shop_id', $warehouse->id)->count();
        $variants = ProductVariant::withoutGlobalScopes()->where('shop_id', $warehouse->id)->count();
        $this->assertGreaterThanOrEqual(35, $products);
        $this->assertGreaterThan(300, $variants);
        $this->assertSame(0.0, (float) ProductVariant::withoutGlobalScopes()->where('shop_id', $warehouse->id)->sum('stock'), 'goods come in through purchases, not out of thin air');
        $this->assertSame(5, Supplier::withoutGlobalScopes()->where('shop_id', $warehouse->id)->count());

        // a second run changes nothing
        $this->artisan('shop:setup-dolce-demo')->assertSuccessful();
        $this->assertSame(4, Shop::withoutGlobalScopes()->whereIn('id', [$main->id, ...$kids->pluck('id')])->count());
        $this->assertSame($products, Product::withoutGlobalScopes()->where('shop_id', $warehouse->id)->count());
        $this->assertSame($variants, ProductVariant::withoutGlobalScopes()->where('shop_id', $warehouse->id)->count());
        $this->assertSame(6, User::withoutGlobalScopes()->whereIn('shop_id', [$main->id, ...$kids->pluck('id')])->count());
    }

    public function test_the_brand_colour_switch_is_only_on_dolce_and_other_shops_do_not_change(): void
    {
        [$other] = $this->createShopWithOwner(['cash_balance' => 4200]);
        $this->assertFalse($other->hasFeature('dolce_theme'));
        $before = Shop::withoutGlobalScopes()->find($other->id)->only(['cash_balance', 'bank_balance', 'invoice_counter', 'logo_path', 'name']);
        $features = $other->features()->pluck('features.id')->sort()->values()->all();

        $this->artisan('shop:setup-dolce-demo', ['--password' => 'x-dolce-1'])->assertSuccessful();

        $this->assertEquals($before, Shop::withoutGlobalScopes()->find($other->id)->only(['cash_balance', 'bank_balance', 'invoice_counter', 'logo_path', 'name']));
        $this->assertSame($features, $other->features()->pluck('features.id')->sort()->values()->all());
        $this->assertFalse($other->fresh()->hasFeature('dolce_theme'));
    }

    public function test_the_history_is_consistent_goods_travel_to_the_outlets_and_nothing_else_moves(): void
    {
        [$other] = $this->createShopWithOwner(['cash_balance' => 9000]);
        $p = Product::create(['shop_id' => $other->id, 'name' => 'Plain', 'cost' => 10, 'price' => 20, 'stock' => 9]);
        $before = [
            'shop' => Shop::withoutGlobalScopes()->find($other->id)->only(['cash_balance', 'bank_balance', 'invoice_counter']),
            'p' => $p->fresh()->only(['stock', 'price']),
            'sales' => Sale::withoutGlobalScopes()->where('shop_id', $other->id)->count(),
        ];

        $this->artisan('shop:setup-dolce-demo', ['--password' => 'dolce-test'])->assertSuccessful();
        $main = $this->main();
        $kids = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->get();
        $warehouse = $kids->firstWhere('is_warehouse', true);
        $outlets = $kids->where('is_warehouse', false)->values();
        $ids = [$main->id, ...$kids->pluck('id')];

        $this->artisan('shop:demo-dolce', ['--days' => 6])->assertSuccessful();

        // both outlets sold; the head office and the warehouse never do
        $sales = Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->get();
        $this->assertGreaterThan(40, $sales->count());
        $this->assertSame($outlets->pluck('id')->sort()->values()->all(), $sales->pluck('shop_id')->unique()->sort()->values()->all());

        // goods went warehouse -> outlet and were all accepted
        $this->assertSame(0, StockTransfer::withoutGlobalScopes()->whereIn('to_shop_id', $ids)->where('status', 'pending')->count());
        $this->assertGreaterThan(100, StockTransfer::withoutGlobalScopes()->where('from_shop_id', $warehouse->id)->where('status', 'completed')->count());
        $ladies = $outlets->firstWhere('name', 'DOLCE · Ladies & Kids');
        $men = $outlets->firstWhere('name', 'DOLCE men');
        $codes = fn (Shop $s) => Product::withoutGlobalScopes()->where('shop_id', $s->id)->where('barcode', 'like', 'D%')->pluck('barcode')->map(fn ($b) => substr($b, 0, 2))->unique()->sort()->values()->all();
        $this->assertSame(['DK', 'DL'], $codes($ladies), 'the ladies outlet carries ladies and kids articles only');
        $this->assertSame(['DM'], $codes($men), 'the men outlet carries men articles only');
        $this->assertSame(0, Product::withoutGlobalScopes()->whereIn('shop_id', $outlets->pluck('id'))->whereNull('category_id')->count(), 'every article an outlet received has its category');

        // the books agree
        $this->assertSame(0, ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('stock', '<', 0)->count());
        foreach ($ids as $id) {
            $s = Shop::withoutGlobalScopes()->find($id);
            $this->assertGreaterThanOrEqual(0, (float) $s->cash_balance, "cash of #{$id}");
            $this->assertGreaterThanOrEqual(0, (float) $s->bank_balance, "bank of #{$id}");
        }
        foreach (Product::withoutGlobalScopes()->whereIn('shop_id', $ids)->has('variants')->with('variants')->get() as $prod) {
            $this->assertEqualsWithDelta((float) $prod->variants->sum('stock'), (float) $prod->stock, 0.001, "{$prod->name}: the article's stock is the sum of its sizes");
        }
        // some of the buying was on credit, and the supplier's payable is what is left of it
        $this->assertGreaterThan(0, (float) Supplier::withoutGlobalScopes()->where('shop_id', $warehouse->id)->sum('payable'));

        // a second run refuses to double up; --wipe-only leaves the shop empty but keeps logins, logo and features
        $this->artisan('shop:demo-dolce')->assertFailed();
        $this->artisan('shop:demo-dolce', ['--clear' => true, '--wipe-only' => true])->assertSuccessful();
        $this->assertSame(0, Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());
        $this->assertSame(0, Product::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());
        $this->assertSame(6, User::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());
        $this->assertNotNull($this->main()->logo_path);
        $this->assertTrue($this->main()->hasFeature('dolce_theme'));

        // the other shop did not change by a single value
        $this->assertEquals($before, [
            'shop' => Shop::withoutGlobalScopes()->find($other->id)->only(['cash_balance', 'bank_balance', 'invoice_counter']),
            'p' => $p->fresh()->only(['stock', 'price']),
            'sales' => Sale::withoutGlobalScopes()->where('shop_id', $other->id)->count(),
        ], 'the DOLCE demo changed another shop');
    }

    public function test_rollback_is_refused_while_sales_exist(): void
    {
        $this->artisan('shop:setup-dolce-demo', ['--password' => 'dolce-test'])->assertSuccessful();
        $main = $this->main();
        $outlet = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->where('is_warehouse', false)->first();
        Sale::withoutGlobalScopes()->create(['shop_id' => $outlet->id, 'invoice_no' => 'T-1', 'subtotal' => 100, 'total' => 100, 'paid' => 100, 'date' => now()->toDateString(), 'time' => '10:00:00']);

        $this->artisan('shop:setup-dolce-demo', ['--rollback' => true])->assertFailed();
        $this->assertNotNull($this->main());

        Sale::withoutGlobalScopes()->where('shop_id', $outlet->id)->delete();
        $this->artisan('shop:setup-dolce-demo', ['--rollback' => true])->assertSuccessful();
        $this->assertNull(Shop::withoutGlobalScopes()->where('phone', '01800000701')->first());
    }
}
