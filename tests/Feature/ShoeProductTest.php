<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\ShoeRestockLog;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * New Valance — Add product and fast restock. The screen adds no stock logic of its own (it hands the colour x size grid to the Stock page's bulk-add), so
 * these tests prove the things that are NEW: a chip selection becomes the right variants, one pooled stock shows at both counters and the head office, a
 * restock tops up instead of duplicating, "same as last time" is remembered across counters, cost never leaves a user without the accounts permission, a
 * duplicate name is refused, the label link pre-ticks exactly the pairs just added — and a shop without the switch sees none of it.
 */
class ShoeProductTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private Shop $main;

    private Shop $b1;

    private Shop $b2;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('shop:setup-newvalance', ['--password' => 'valance-pass'])->assertSuccessful();
        $this->main = Shop::withoutGlobalScopes()->where('phone', '01900777001')->firstOrFail();
        $branches = Shop::withoutGlobalScopes()->where('parent_shop_id', $this->main->id)->orderBy('id')->get();
        [$this->b1, $this->b2] = [$branches[0], $branches[1]];
        $this->owner = User::where('shop_id', $this->main->id)->where('role', 'owner')->firstOrFail();
    }

    /** act as the owner standing at the given counter */
    private function at(Shop $counter, ?User $user = null)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user ?? $this->owner, 'web')->withSession(['active_branch_id' => $counter->id]);
    }

    private function copyIn(Shop $shop, string $name): ?Product
    {
        return Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', $name)->first();
    }

    private function variantAt(Shop $shop, string $name, string $color, string $size): ?ProductVariant
    {
        $p = $this->copyIn($shop, $name);

        return $p ? ProductVariant::withoutGlobalScopes()->where('product_id', $p->id)->where('color', $color)->where('size', $size)->first() : null;
    }

    private function newBody(array $over = []): array
    {
        return array_merge([
            'name' => 'Lady Heel',
            'price' => 1475,
            'cells' => [
                ['color' => 'Black', 'size' => '36', 'qty' => 2],
                ['color' => 'Black', 'size' => '37', 'qty' => 1],
                ['color' => 'Brown', 'size' => '36', 'qty' => 3],
            ],
        ], $over);
    }

    public function test_a_chip_selection_becomes_the_right_variants_with_printable_barcodes(): void
    {
        $res = $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk()->assertJsonPath('ok', true);
        $res->assertJsonPath('pairs', 6);

        $product = $this->copyIn($this->b1, 'Lady Heel');
        $this->assertNotNull($product);
        $variants = ProductVariant::withoutGlobalScopes()->where('product_id', $product->id)->get();
        $this->assertCount(3, $variants);
        $this->assertSame(6, (int) $variants->sum('stock'));
        $this->assertSame(6, (int) $product->fresh()->stock);
        foreach ($variants as $v) {
            $this->assertSame('ZV'.$v->id, $v->barcode, 'every pair has a scannable ZV code');
        }
        $this->assertSame(2, (int) $this->variantAt($this->b1, 'Lady Heel', 'Black', '36')->stock);
        $this->assertSame(3, (int) $this->variantAt($this->b1, 'Lady Heel', 'Brown', '36')->stock);
    }

    public function test_one_pooled_stock_shows_at_the_other_counter_and_the_head_office(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();

        foreach ([$this->b2, $this->main] as $shop) {
            $this->assertNotNull($this->copyIn($shop, 'Lady Heel'), "the article exists at {$shop->name}");
            $this->assertSame(2, (int) $this->variantAt($shop, 'Lady Heel', 'Black', '36')?->stock, "same stock figure at {$shop->name}");
            $this->assertSame(3, (int) $this->variantAt($shop, 'Lady Heel', 'Brown', '36')?->stock);
        }
    }

    public function test_stock_bought_at_the_head_office_alone_reaches_both_counters_and_a_restock_there_tops_up_all(): void
    {
        // the owner buys stock in one place only: the head office. Both counters must then show it and sell from it, with no stock work of their own.
        $this->at($this->main)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk()->assertJsonPath('pairs', 6);

        foreach ([$this->b1, $this->b2, $this->main] as $shop) {
            $this->assertNotNull($this->copyIn($shop, 'Lady Heel'), "the article exists at {$shop->name}");
            $this->assertSame(2, (int) $this->variantAt($shop, 'Lady Heel', 'Black', '36')?->stock, "same stock figure at {$shop->name}");
            $this->assertSame(3, (int) $this->variantAt($shop, 'Lady Heel', 'Brown', '36')?->stock);
        }
        $this->assertSame($this->variantAt($this->b1, 'Lady Heel', 'Black', '36')->barcode, $this->variantAt($this->b2, 'Lady Heel', 'Black', '36')->barcode, 'one barcode for the same pair at both counters');

        $atMain = $this->copyIn($this->main, 'Lady Heel');
        $this->at($this->main)->postJson(route('app.shoe.products.restock', $atMain->id), ['cells' => [['color' => 'Black', 'size' => '36', 'qty' => 5]]])->assertOk();
        foreach ([$this->b1, $this->b2, $this->main] as $shop) {
            $this->assertSame(7, (int) $this->variantAt($shop, 'Lady Heel', 'Black', '36')?->stock, "2 + 5 at {$shop->name}");
        }
    }

    public function test_a_restock_from_the_other_counter_tops_up_every_copy_and_never_duplicates(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();
        $atB2 = $this->copyIn($this->b2, 'Lady Heel');

        $this->at($this->b2)->postJson(route('app.shoe.products.restock', $atB2->id), ['cells' => [
            ['color' => 'Black', 'size' => '36', 'qty' => 4],   // an existing cell: tops up
            ['color' => 'Black', 'size' => '38', 'qty' => 2],   // a new cell
        ]])->assertOk()->assertJsonPath('pairs', 6);

        foreach ([$this->b1, $this->b2, $this->main] as $shop) {
            $this->assertSame(6, (int) $this->variantAt($shop, 'Lady Heel', 'Black', '36')?->stock, "2 + 4 at {$shop->name}");
            $this->assertSame(2, (int) $this->variantAt($shop, 'Lady Heel', 'Black', '38')?->stock, "the new size is there at {$shop->name}");
            $this->assertSame(4, ProductVariant::withoutGlobalScopes()->where('product_id', $this->copyIn($shop, 'Lady Heel')->id)->count(), "no duplicate cells at {$shop->name}");
        }
        $this->assertSame(1, Product::withoutGlobalScopes()->where('shop_id', $this->b1->id)->where('name', 'Lady Heel')->count());
    }

    public function test_same_as_last_time_is_remembered_and_visible_from_the_other_counter(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();
        $this->assertSame(1, ShoeRestockLog::withoutGlobalScopes()->count());
        $this->assertSame(['Black' => ['36' => 2, '37' => 1], 'Brown' => ['36' => 3]], ShoeRestockLog::withoutGlobalScopes()->first()->pattern);

        $atB2 = $this->copyIn($this->b2, 'Lady Heel');
        $this->at($this->b2)->getJson(route('app.shoe.products.pattern', $atB2->id))->assertOk()
            ->assertJsonPath('last.pairs', 6)
            ->assertJsonPath('last.pattern.Brown.36', 3)
            ->assertJsonPath('grid.Black.37', 1)
            ->assertJsonPath('stock', 6);
    }

    public function test_a_duplicate_name_is_refused_with_the_existing_article_and_nothing_is_created(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();
        $before = Product::withoutGlobalScopes()->count();

        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody(['name' => '  lady   HEEL ']))
            ->assertStatus(422)->assertJsonPath('code', 'exists')->assertJsonPath('product.name', 'Lady Heel');
        $this->assertSame($before, Product::withoutGlobalScopes()->count());
        $this->assertSame(1, ShoeRestockLog::withoutGlobalScopes()->count());
    }

    public function test_nothing_selected_is_refused_and_leaves_no_half_made_article(): void
    {
        $before = Product::withoutGlobalScopes()->count();
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody(['cells' => [['color' => 'Black', 'size' => '36', 'qty' => 0]]]))->assertStatus(422);
        $this->assertSame($before, Product::withoutGlobalScopes()->count());
        $this->assertSame(0, ShoeRestockLog::withoutGlobalScopes()->count());
    }

    public function test_cost_is_kept_only_for_a_user_with_the_accounts_permission(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody(['name' => 'Owner Shoe', 'cost' => 731]))->assertOk();
        $this->assertSame(731.0, (float) $this->copyIn($this->b1, 'Owner Shoe')->cost);

        $staff = User::create(['shop_id' => $this->main->id, 'name' => 'Counter', 'phone' => '01955500001', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['stock', 'pos'], 'lang' => 'bn']);
        $this->at($this->b1, $staff)->postJson(route('app.shoe.products.store'), $this->newBody(['name' => 'Staff Shoe', 'cost' => 99]))->assertOk();
        $this->assertSame(0.0, (float) $this->copyIn($this->b1, 'Staff Shoe')->cost, 'a cost sent by someone without `accounts` is ignored');

        // and the grid payload never carries cost for them, but does for the owner
        $staffShoe = $this->copyIn($this->b1, 'Staff Shoe');
        $this->at($this->b1, $staff)->getJson(route('app.shoe.products.pattern', $staffShoe->id))->assertOk()->assertJsonPath('cost', null);
        $ownerShoe = $this->copyIn($this->b1, 'Owner Shoe');
        $this->at($this->b1)->getJson(route('app.shoe.products.pattern', $ownerShoe->id))->assertOk()->assertJsonPath('cost', 731);

        // the page props: cost permission flag only, no cost anywhere in the picker cards
        $this->at($this->b1, $staff)->get(route('app.shoe.add'))->assertOk()->assertInertia(fn ($p) => $p->component('App/Shoe/AddProduct')->where('canCost', false)
            ->has('recent', fn ($r) => $r->each(fn ($card) => $card->missing('cost')->etc())));
    }

    public function test_a_restock_with_a_supplier_on_credit_grows_the_payable_and_a_blank_cost_leaves_cost_alone(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody(['cost' => 700]))->assertOk();
        $product = $this->copyIn($this->b1, 'Lady Heel');
        $supplier = Supplier::withoutGlobalScopes()->create(['shop_id' => $this->b1->id, 'name' => 'Mirpur Wholesale']);

        $this->at($this->b1)->postJson(route('app.shoe.products.restock', $product->id), [
            'supplier_id' => $supplier->id, 'payment_method' => 'credit',
            'cells' => [['color' => 'Black', 'size' => '36', 'qty' => 3]],
        ])->assertOk();

        $this->assertSame(2100.0, (float) $supplier->fresh()->payable, '3 pairs x cost 700 on credit');
        $this->assertSame(700.0, (float) $product->fresh()->cost);
        $this->assertSame($supplier->id, ShoeRestockLog::withoutGlobalScopes()->latest('id')->first()->supplier_id);
    }

    public function test_search_finds_by_name_and_by_scanned_code_and_a_scan_from_the_other_counter_resolves_to_this_counters_copy(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();
        $v1 = $this->variantAt($this->b1, 'Lady Heel', 'Black', '36');

        $this->at($this->b1)->getJson(route('app.shoe.products.suggest', ['q' => 'heel']))->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.name', 'Lady Heel')->assertJsonPath('products.0.stock', 6);
        $this->at($this->b1)->getJson(route('app.shoe.products.suggest', ['q' => 'zzz']))->assertOk()->assertJsonCount(0, 'products');
        $this->at($this->b1)->getJson(route('app.shoe.products.suggest', ['q' => $v1->barcode]))->assertOk()->assertJsonPath('products.0.name', 'Lady Heel');

        $atB2 = $this->copyIn($this->b2, 'Lady Heel');
        $this->at($this->b2)->getJson(route('app.shoe.products.suggest', ['q' => $v1->barcode]))->assertOk()->assertJsonPath('products.0.id', $atB2->id);
    }

    public function test_colour_and_category_chips_added_on_the_spot_stay_for_the_whole_business(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.colors.store'), ['name' => 'Teal'])->assertOk();
        $this->at($this->b2)->postJson(route('app.shoe.colors.store'), ['name' => 'teal'])->assertOk(); // same colour, any case: not twice

        foreach ([$this->main, $this->b1, $this->b2] as $shop) {
            $list = array_map('trim', explode(',', (string) Shop::withoutGlobalScopes()->find($shop->id)->default_variant_colors));
            $this->assertSame(1, count(array_keys($list, 'Teal')), "Teal once at {$shop->name}");
        }
        $this->at($this->b2)->get(route('app.shoe.add'))->assertOk()->assertInertia(fn ($p) => $p->where('colors', fn ($c) => collect($c)->pluck('name')->contains('Teal')));

        $r = $this->at($this->b1)->postJson(route('app.shoe.categories.store'), ['name' => 'Sandals'])->assertOk();
        $again = $this->at($this->b1)->postJson(route('app.shoe.categories.store'), ['name' => 'sandals'])->assertOk();
        $this->assertSame($r->json('category.id'), $again->json('category.id'));
        $this->assertSame(1, ProductCategory::withoutGlobalScopes()->where('shop_id', $this->b1->id)->whereRaw('LOWER(name) = ?', ['sandals'])->count());
    }

    public function test_the_label_link_ticks_exactly_the_pairs_just_added_and_only_this_shops_variants(): void
    {
        $res = $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();
        $url = $res->json('label_url');
        $this->assertStringContainsString('sel=', $url);

        $ids = [
            $this->variantAt($this->b1, 'Lady Heel', 'Black', '36')->id => 2,
            $this->variantAt($this->b1, 'Lady Heel', 'Black', '37')->id => 1,
            $this->variantAt($this->b1, 'Lady Heel', 'Brown', '36')->id => 3,
        ];
        foreach ($ids as $id => $copies) {
            $this->assertStringContainsString($id.'%3A'.$copies, $url);
        }

        // the label page receives them as `shoeSel` — and a variant of the OTHER counter is dropped, never trusted
        $foreign = $this->variantAt($this->b2, 'Lady Heel', 'Black', '36')->id;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->at($this->b1)->get(route('app.barcodeLabels.index', ['sel' => $query['sel']]))->assertOk()
            ->assertInertia(fn ($p) => $p->has('shoeSel', 3));
        $this->at($this->b1)->get(route('app.barcodeLabels.index', ['sel' => $foreign.':2']))->assertOk()
            ->assertInertia(fn ($p) => $p->missing('shoeSel'));
    }

    public function test_the_label_page_of_a_shop_without_the_switch_never_receives_the_new_prop(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'barcode_printing');
        Tenancy::clear();
        Tenancy::forgetShopCache();

        $this->actingAs($owner, 'web')->get(route('app.barcodeLabels.index', ['sel' => '1:2']))->assertOk()
            ->assertInertia(fn ($p) => $p->missing('shoeSel'));
    }

    public function test_every_product_route_answers_403_to_a_shop_without_the_switch(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        Tenancy::clear();
        Tenancy::forgetShopCache();

        $this->actingAs($owner, 'web');
        $this->get('/app/shoe/add')->assertForbidden();
        $this->getJson('/app/shoe/products/suggest?q=a')->assertForbidden();
        $this->postJson('/app/shoe/products', $this->newBody())->assertForbidden();
        $this->postJson('/app/shoe/colors', ['name' => 'Teal'])->assertForbidden();
        $this->postJson('/app/shoe/categories', ['name' => 'Sandals'])->assertForbidden();
        $this->assertSame(0, ShoeRestockLog::withoutGlobalScopes()->count());
    }

    public function test_the_page_opens_in_restock_mode_for_an_article_and_hands_over_its_pattern(): void
    {
        $this->at($this->b1)->postJson(route('app.shoe.products.store'), $this->newBody())->assertOk();
        $p = $this->copyIn($this->b1, 'Lady Heel');

        $this->at($this->b1)->get(route('app.shoe.add', ['product' => $p->id]))->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Shoe/AddProduct')->where('pre.name', 'Lady Heel')->where('pre.stock', 6)->has('pre.last')->has('colors')->has('categories')->has('recent', 1));
    }
}
