<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * New Valance: a head office + two counters on ONE shared stock, built by one idempotent command that takes the names as arguments. The tests are the
 * client's first day: the three names (and the placeholders when none are given), the login, the two counters selling from one stock, each counter keeping
 * its own sales and cash, and a label that carries the shop-name text and never a cost.
 */
class SetupNewValanceShopTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private const PHONE = '01900777001';

    private function build(array $args = []): array
    {
        $this->artisan('shop:setup-newvalance', array_merge(['--password' => 'valance-pass'], $args))->assertSuccessful();
        $main = Shop::withoutGlobalScopes()->where('phone', self::PHONE)->firstOrFail();
        $branches = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->get();

        return [$main, $branches[0], $branches[1]];
    }

    /** a pair of Black/41 stocked once in the main shop — the pool copies it to both counters */
    private function stockedPair(Shop $main, int $stock): array
    {
        $product = Product::create(['shop_id' => $main->id, 'name' => 'Lady Heel', 'cost' => 731, 'price' => 1475, 'stock' => $stock]);
        ProductVariant::create(['shop_id' => $main->id, 'product_id' => $product->id, 'size' => '41', 'color' => 'Black', 'stock' => $stock, 'barcode' => 'ZV7001']);
        $copy = fn (Shop $s) => ProductVariant::withoutGlobalScopes()->where('shop_id', $s->id)->where('barcode', 'ZV7001')->firstOrFail();

        return [$product, $copy];
    }

    private function sellAt(User $owner, Shop $counter, ProductVariant $variant, int $qty, array $extra = [])
    {
        \App\Support\Tenancy::clear();
        \App\Support\Tenancy::forgetShopCache();

        return $this->actingAs($owner, 'web')->withSession(['active_branch_id' => $counter->id])->postJson('/app/pos/checkout', array_merge([
            'items' => [['product_id' => $variant->product_id, 'product_variant_id' => $variant->id, 'qty' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => 1475 * $qty]],
        ], $extra));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('shop:setup-newvalance', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Shop::withoutGlobalScopes()->where('phone', self::PHONE)->count());
    }

    public function test_without_names_the_placeholders_are_used_and_the_login_works(): void
    {
        [$main, $b1, $b2] = $this->build();

        $this->assertSame('New Valance', $main->name);
        $this->assertSame('New Valance Branch 1', $b1->name);
        $this->assertSame('New Valance Branch 2', $b2->name);
        $this->assertSame('paid', $main->account_type); // a demo account is never pooled
        $this->assertTrue((bool) $main->is_head_office);
        $this->assertFalse((bool) $b1->is_head_office);
        $this->assertSame('footwear', $main->businessType?->slug);

        $owner = User::where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();
        $this->assertSame(self::PHONE, $owner->phone);
        $this->assertTrue(Hash::check('valance-pass', $owner->password));
        $this->assertSame(0, User::where('shop_id', $b1->id)->count(), 'a counter has no login of its own — the one owner switches');
    }

    public function test_the_names_are_arguments_never_hard_coded_and_the_label_text_is_its_own_setting(): void
    {
        [$main, $b1, $b2] = $this->build(['main' => 'Valance Group', 'branch1' => 'Valance Mirpur', 'branch2' => 'Valance Uttara', '--label-name' => 'VALANCE SHOES']);

        $this->assertSame(['Valance Group', 'Valance Mirpur', 'Valance Uttara'], [$main->name, $b1->name, $b2->name]);
        // the barcode label text is a separate setting: it starts as given, and a counter resolves it through the main shop
        $this->assertSame('VALANCE SHOES', $main->labelHeader());
        $this->assertSame('VALANCE SHOES', $b1->fresh()->labelHeader());

        // renaming the shop afterwards does not touch the label text; editing the label text does not touch the shop name
        $main->update(['name' => 'Valance Renamed']);
        $this->assertSame('VALANCE SHOES', $b2->fresh()->labelHeader());
        $main->update(['label_header' => 'VALANCE NEW']);
        $this->assertSame('VALANCE NEW', $b1->fresh()->labelHeader());
        $this->assertSame('Valance Renamed', $main->fresh()->name);
    }

    public function test_the_label_text_defaults_to_the_main_shop_name(): void
    {
        [$main, $b1] = $this->build(['main' => 'Valance Group']);
        $this->assertSame('Valance Group', $b1->fresh()->labelHeader());
    }

    public function test_a_rerun_is_idempotent_keeps_the_password_and_only_renames_when_asked(): void
    {
        [$main, $b1, $b2] = $this->build(['main' => 'A', 'branch1' => 'B1', 'branch2' => 'B2']);
        $hash = User::where('shop_id', $main->id)->where('role', 'owner')->value('password');

        $this->artisan('shop:setup-newvalance', ['--password' => null])->assertSuccessful();
        $this->assertSame(3, Shop::withoutGlobalScopes()->where('id', $main->id)->orWhere('parent_shop_id', $main->id)->count());
        $this->assertSame('B1', $b1->fresh()->name, 'a rerun without names keeps the names');
        $this->assertSame($hash, User::where('shop_id', $main->id)->where('role', 'owner')->value('password'));

        $this->artisan('shop:setup-newvalance', ['branch2' => 'Second counter'])->assertSuccessful();
        $this->assertSame('Second counter', $b2->fresh()->name);
        $this->assertSame(3, Shop::withoutGlobalScopes()->where('id', $main->id)->orWhere('parent_shop_id', $main->id)->count());
    }

    public function test_features_the_four_categories_the_pair_unit_and_no_cost_code_feature(): void
    {
        [$main, $b1] = $this->build();

        foreach (['shoe_quick', 'shared_catalog', 'shared_stock_pool', 'product_variants', 'barcode_printing', 'returns', 'reports'] as $k) {
            $this->assertTrue($main->hasFeature($k), "main has {$k}");
        }
        $this->assertTrue($b1->hasFeature('shoe_quick'));
        $this->assertFalse($b1->hasFeature('shared_stock_pool'), 'the pool switch is main-shop-only, like Baby Park');
        // article_series writes the cost into the barcode as a cost code — this shop's labels must never carry a cost
        $this->assertFalse($main->hasFeature('article_series'));
        $this->assertNull($main->cost_code_digit_map);

        $cats = ProductCategory::withoutGlobalScopes()->where('shop_id', $main->id)->orderBy('id')->pluck('name')->all();
        $this->assertSame(['Ladies', 'Gents', 'Baby', 'Accessories'], $cats);
        $this->assertSame(['Ladies', 'Gents', 'Baby', 'Accessories'], ProductCategory::withoutGlobalScopes()->where('shop_id', $b1->id)->orderBy('id')->pluck('name')->all(), 'the counters get the same categories');
        $this->assertSame(1, DB::table('units')->where('shop_id', $main->id)->where('name', 'জোড়া')->count());

        $colors = array_map('trim', explode(',', $main->default_variant_colors));
        $this->assertSame(['Black', 'Brown', 'White', 'Beige', 'Gold', 'Rose', 'Red', 'Silver', 'Pink', 'Khaki', 'Mustard', 'Green', 'Purple', 'Blue'], $colors);
        $this->assertSame(50, count(explode(',', $main->default_variant_sizes)));
    }

    public function test_the_two_counters_sell_from_one_stock_and_keep_their_own_sales_and_cash(): void
    {
        [$main, $b1, $b2] = $this->build();
        $owner = User::where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();
        [$product, $copy] = $this->stockedPair($main, 5);

        $this->assertSame(5, (int) $copy($b1)->stock);
        $this->assertSame(5, (int) $copy($b2)->stock);

        // a sale at counter 1 drops what counter 2 (and the head office) see, at once
        $this->sellAt($owner, $b1, $copy($b1), 2)->assertOk();
        foreach ([$main, $b1, $b2] as $shop) {
            $this->assertSame(3, (int) $copy($shop)->stock, "stock seen by {$shop->name}");
        }
        $this->assertSame(3, (int) Product::withoutGlobalScopes()->where('shop_id', $b2->id)->where('master_product_id', $product->id)->value('stock'));

        // …and a sale at counter 2 drops it for counter 1
        $this->sellAt($owner, $b2, $copy($b2), 1)->assertOk();
        $this->assertSame(2, (int) $copy($b1)->stock);

        // each counter keeps its own sales and its own cash; bill numbers never repeat
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('shop_id', $b1->id)->count());
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('shop_id', $b2->id)->count());
        $this->assertSame(0, Sale::withoutGlobalScopes()->where('shop_id', $main->id)->count());
        $this->assertEqualsWithDelta(2950.0, (float) $b1->fresh()->cash_balance, 0.001);
        $this->assertEqualsWithDelta(1475.0, (float) $b2->fresh()->cash_balance, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $main->fresh()->cash_balance, 0.001);
        $invoices = Sale::withoutGlobalScopes()->whereIn('shop_id', [$b1->id, $b2->id])->pluck('invoice_no');
        $this->assertCount(2, $invoices->unique());
    }

    public function test_the_head_office_never_rings_a_sale(): void
    {
        [$main] = $this->build();
        $owner = User::where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();
        [, $copy] = $this->stockedPair($main, 5);

        \App\Support\Tenancy::clear();
        \App\Support\Tenancy::forgetShopCache();
        $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $copy($main)->product_id, 'product_variant_id' => $copy($main)->id, 'qty' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 1475]],
        ])->assertStatus(422);
        $this->assertSame(5, (int) $copy($main)->stock);
    }

    public function test_the_label_screen_carries_the_shop_name_text_and_never_a_cost(): void
    {
        [$main, $b1] = $this->build(['--label-name' => 'VALANCE SHOES']);
        $owner = User::where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();
        $this->stockedPair($main, 4);

        \App\Support\Tenancy::clear();
        \App\Support\Tenancy::forgetShopCache();
        $json = '';
        $this->actingAs($owner, 'web')->withSession(['active_branch_id' => $b1->id])->get('/app/barcode-labels')->assertOk()
            ->assertInertia(function ($page) use (&$json) {
                $props = $page->toArray()['props'];
                $this->assertSame('VALANCE SHOES', $props['shop']['resolved_label_header']);
                $json = json_encode($props['products'] ?? $props, JSON_UNESCAPED_UNICODE);
            });

        // the 731 cost the product was entered with, and any cost field, never reach the label data
        $this->assertStringNotContainsString('"cost"', $json);
        $this->assertStringNotContainsString('731', $json);
        $this->assertStringNotContainsString('cost_code', $json);
        // the variant barcode is a plain ZV code — no cost code embedded
        $this->assertStringContainsString('ZV7001', $json);
    }

    public function test_rollback_refuses_after_a_sale_and_otherwise_removes_everything(): void
    {
        [$main, $b1] = $this->build();
        $this->artisan('shop:setup-newvalance', ['--rollback' => true])->assertSuccessful();
        $this->assertSame(0, Shop::withoutGlobalScopes()->where('phone', self::PHONE)->count());
        $this->assertSame(0, Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->count());

        [$main, $b1] = $this->build();
        $owner = User::where('shop_id', $main->id)->where('role', 'owner')->firstOrFail();
        [, $copy] = $this->stockedPair($main, 3);
        $this->sellAt($owner, $b1, $copy($b1), 1)->assertOk();
        $this->artisan('shop:setup-newvalance', ['--rollback' => true])->assertFailed();
        $this->assertSame(1, Shop::withoutGlobalScopes()->where('phone', self::PHONE)->count());
    }
}
