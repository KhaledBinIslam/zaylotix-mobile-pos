<?php

namespace Tests\Feature;

use App\Models\ArticleSeriesCounter;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Support\ArticleSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Roxie — a prospective client's shoe-shop demo: three lines (Roxie Slipper / Roxie Shoes / Chelsea) with
 * sub-categories, article-wise stock in Black / Chocolate / White x sizes 39-44, built by one idempotent command.
 * The point of these tests is the prospect's first ten minutes: the shop opens, the catalog is complete, and the very
 * first article they type through the real form works.
 */
class SetupRoxieShopTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private const PHONE = '01855425651';

    private function setup_(array $extra = []): Shop
    {
        $this->artisan('shop:setup-roxie', $extra)->assertSuccessful();

        return Shop::withoutGlobalScopes()->where('phone', self::PHONE)->firstOrFail();
    }

    private function products(Shop $shop)
    {
        return Product::withoutGlobalScopes()->where('shop_id', $shop->id)->whereNull('deleted_at');
    }

    public function test_builds_the_demo_shop_and_the_owner_login(): void
    {
        $shop = $this->setup_();

        $this->assertSame('Roxie', $shop->name);
        $this->assertSame('Rijowan Roxie', $shop->owner_name);
        $this->assertSame('demo', $shop->account_type);
        $this->assertSame('active', $shop->status);
        $this->assertSame('footwear', $shop->businessType?->slug);
        $this->assertNull($shop->parent_shop_id);

        $owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        $this->assertSame(self::PHONE, $owner->phone);
        $this->assertSame('Rijowan Roxie', $owner->name);
        $this->assertTrue(Hash::check('123456', $owner->password));

        // the article workflow + two-level categories + variants — and nothing the prospect did not ask for
        foreach (['article_series', 'sub_categories', 'product_variants', 'barcode_printing', 'purchases', 'suppliers', 'reports'] as $key) {
            $this->assertTrue($shop->hasFeature($key), "missing feature: {$key}");
        }
        foreach (['shared_catalog', 'shared_stock_pool', 'online_business', 'rentals', 'brands'] as $key) {
            $this->assertFalse($shop->hasFeature($key), "unexpected feature: {$key}");
        }

        // colours and sizes preset for the stock grid, exactly as the prospect wrote them
        $this->assertSame('39,40,41,42,43,44', $shop->default_variant_sizes);
        $this->assertSame('Black, Chocolate, White', $shop->default_variant_colors);
    }

    public function test_the_three_lines_have_sub_categories_and_the_generic_starter_categories_are_gone(): void
    {
        $shop = $this->setup_();
        $categories = ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->get();

        $lines = $categories->whereNull('parent_id');
        $this->assertEqualsCanonicalizing(['Roxie Slipper', 'Roxie Shoes', 'Chelsea'], $lines->pluck('name')->all());

        $children = fn (string $line) => $categories->where('parent_id', $lines->firstWhere('name', $line)->id)->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Flat Slipper', 'Sandal'], $children('Roxie Slipper'));
        $this->assertEqualsCanonicalizing(['Formal Shoes', 'Casual Shoes', 'Loafer'], $children('Roxie Shoes'));
        $this->assertEqualsCanonicalizing(['Leather Chelsea', 'Suede Chelsea'], $children('Chelsea'));

        // 3 lines + 7 sub-categories, and none of the footwear type's starter list ("ছেলেদের জুতা", "অন্যান্য" ...)
        $this->assertCount(10, $categories);
        $this->assertNull($categories->firstWhere('name', 'অন্যান্য'));
        $this->assertNull($categories->firstWhere('name', 'ছেলেদের জুতা'));
    }

    public function test_every_article_sits_in_a_sub_category_in_all_three_colours_and_all_six_sizes(): void
    {
        $shop = $this->setup_();

        $this->assertSame(21, $this->products($shop)->count()); // 7 sub-categories x 3 articles
        $unit = Unit::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'জোড়া')->firstOrFail();

        foreach ($this->products($shop)->get() as $product) {
            // (the tenant scope hides the relation when no shop is active in a test, so look the category up directly)
            $category = ProductCategory::withoutGlobalScopes()->findOrFail($product->category_id);
            $this->assertNotNull($category->parent_id, "{$product->name} must sit in a sub-category, not directly in a line");
            $this->assertSame($unit->id, $product->unit_id, "{$product->name} is sold by the pair");

            $variants = ProductVariant::withoutGlobalScopes()->where('product_id', $product->id)->whereNull('deleted_at')->get();
            $this->assertCount(18, $variants, $product->name);
            $this->assertEqualsCanonicalizing(['Black', 'Chocolate', 'White'], $variants->pluck('color')->unique()->values()->all());
            $this->assertEqualsCanonicalizing(['39', '40', '41', '42', '43', '44'], $variants->pluck('size')->unique()->values()->all());
            $this->assertEquals(108, (float) $product->stock); // the mirror = 18 variants x 6 pairs
        }

        // every pair has its own scannable barcode, none shared
        $barcodes = ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('barcode');
        $this->assertCount(378, $barcodes);
        $this->assertCount(378, $barcodes->unique());
        $this->assertSame(0, $barcodes->filter(fn ($b) => ! preg_match('/^[A-Z0-9-]+$/', (string) $b))->count());
        $this->assertSame('ROX-SL-10001-BLK-39', ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)
            ->where('color', 'Black')->where('size', '39')->whereHas('product', fn ($q) => $q->withoutGlobalScopes()->where('name', 'SL-10001'))->value('barcode'));
    }

    public function test_the_next_article_numbers_start_after_the_sample_articles(): void
    {
        $shop = $this->setup_();

        $this->assertSame(10004, ArticleSerial::peekNext($shop, 'SL', 10001));
        $this->assertSame(20004, ArticleSerial::peekNext($shop, 'SL', 20001));
        $this->assertSame(30004, ArticleSerial::peekNext($shop, 'SH', 30001));
        $this->assertSame(20004, ArticleSerial::peekNext($shop, 'CH', 20001));
    }

    /** The prospect's first act: open the screens and type a new article through the real form. */
    public function test_the_prospect_can_open_the_screens_and_add_an_article_with_a_cost_that_needs_every_digit(): void
    {
        $shop = $this->setup_();
        $owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        $sandal = ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'Sandal')->firstOrFail();

        $this->actingAs($owner, 'web')->get('/app/articles/create')->assertOk();
        $this->actingAs($owner, 'web')->get('/app/categories')->assertOk();

        // cost 1279 — digits 2, 7 and 9 have no letter in the app's default map; the demo shop has a full one
        $this->actingAs($owner, 'web')->post('/app/articles', [
            'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'manufacturer_code' => 'RX',
            'category_id' => $sandal->id,
            'cost' => 1279,
            'price' => 1990,
            'colorsText' => 'Black, Chocolate, White',
            'sizesText' => '39-44',
            'variants' => [
                ['color' => 'Black', 'size' => '39', 'qty' => 2],
                ['color' => 'Chocolate', 'size' => '40', 'qty' => 3],
                ['color' => 'White', 'size' => '44', 'qty' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $new = $this->products($shop)->where('name', 'SL-20004')->firstOrFail(); // the Sandal band continues after its three samples
        $this->assertSame($sandal->id, $new->category_id);
        $this->assertSame('RX-SL-20004-NATKZ', $new->barcode); // 1 2 7 9 -> N A T K, then the Z every cost code ends with
        $this->assertSame(3, ProductVariant::withoutGlobalScopes()->where('product_id', $new->id)->count());
        $this->assertEqualsCanonicalizing(['BLK', 'CHO', 'WHT'], ProductVariant::withoutGlobalScopes()->where('product_id', $new->id)
            ->pluck('barcode')->map(fn ($b) => substr((string) $b, strlen($new->barcode) + 1, 3))->all());

        // and a second one with the serial box left empty never reuses a sample article's number
        $this->actingAs($owner, 'web')->post('/app/articles', [
            'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'manufacturer_code' => 'RX',
            'category_id' => $sandal->id,
            'cost' => 800,
            'price' => 1500,
            'variants' => [['color' => 'Black', 'size' => '41', 'qty' => 1]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->products($shop)->where('name', 'SL-20005')->count());
        $this->assertSame(1, $this->products($shop)->where('name', 'SL-20001')->count());
    }

    /** The demo is only worth showing if a pair can really be sold: scan its sticker, bill it, stock drops, profit is right. */
    public function test_a_scanned_pair_can_be_sold_and_stock_and_profit_follow(): void
    {
        $shop = $this->setup_();
        $owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();

        $scan = $this->actingAs($owner, 'web')->getJson('/app/pos/barcode/ROX-SH-10001-CHO-42');
        $scan->assertOk()->assertJson(['found' => true]);
        $variantId = (int) $scan->json('variant_id');
        $variant = ProductVariant::withoutGlobalScopes()->findOrFail($variantId);
        $this->assertSame('Chocolate', $variant->color);
        $this->assertSame('42', (string) $variant->size);

        $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', [
            'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'items' => [['product_id' => $variant->product_id, 'product_variant_id' => $variantId, 'qty' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 4200]], // Formal Shoes: 2 x 2100
        ])->assertOk();

        $this->assertEquals(4, (float) $variant->fresh()->stock);  // 6 - 2
        $this->assertEquals(106, (float) Product::withoutGlobalScopes()->find($variant->product_id)->stock); // the article's mirror: 108 - 2
        $sale = Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->latest('id')->firstOrFail();
        $this->assertEquals(4200.0, (float) $sale->total);
        $this->assertEquals(2000.0, (float) $sale->profit); // SH-10001 costs 1100 and sells at 2100: 2 x 1000
    }

    public function test_a_rerun_tops_up_without_duplicating_and_leaves_the_prospects_login_and_extras_alone(): void
    {
        $shop = $this->setup_();
        $owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        $owner->update(['password' => 'chosen-by-prospect']);
        $this->grantFeature($shop, 'brands'); // switched on later from the admin panel

        $again = $this->setup_();

        $this->assertSame($shop->id, $again->id);
        $this->assertSame(1, Shop::withoutGlobalScopes()->where('phone', self::PHONE)->count());
        $this->assertSame(1, User::where('shop_id', $shop->id)->where('role', 'owner')->count());
        $this->assertSame(21, $this->products($shop)->count());
        $this->assertSame(378, ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame(10, ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertTrue($again->fresh()->hasFeature('brands'), 'a re-run must not strip a feature granted afterwards');
        $this->assertTrue(Hash::check('chosen-by-prospect', $owner->fresh()->password), 'a re-run without --password must not touch the login');

        $this->setup_(['--password' => 'reset-on-purpose']);
        $this->assertTrue(Hash::check('reset-on-purpose', $owner->fresh()->password));
    }

    public function test_dry_run_writes_nothing_and_other_shops_are_never_touched(): void
    {
        [$other, $otherOwner] = $this->createShopWithOwner();
        $before = [Shop::withoutGlobalScopes()->count(), Product::withoutGlobalScopes()->count(), ProductCategory::withoutGlobalScopes()->count()];

        $this->artisan('shop:setup-roxie', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($before, [Shop::withoutGlobalScopes()->count(), Product::withoutGlobalScopes()->count(), ProductCategory::withoutGlobalScopes()->count()]);

        $roxie = $this->setup_();
        $this->assertNotSame($other->id, $roxie->id);
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $other->id)->count());
        $this->assertSame(0, ProductCategory::withoutGlobalScopes()->where('shop_id', $other->id)->count());
        $this->assertSame($otherOwner->phone, Shop::withoutGlobalScopes()->find($other->id)->phone);
    }

    public function test_rollback_removes_the_demo_but_refuses_once_a_sale_exists(): void
    {
        $shop = $this->setup_();
        $this->assertGreaterThan(0, ArticleSeriesCounter::where('main_shop_id', $shop->id)->count());

        $this->artisan('shop:setup-roxie', ['--rollback' => true])->assertSuccessful();
        $this->assertNull(Shop::withoutGlobalScopes()->find($shop->id));
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame(0, ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame(0, ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame(0, ArticleSeriesCounter::where('main_shop_id', $shop->id)->count());

        $shop = $this->setup_();
        Sale::create([
            'shop_id' => $shop->id, 'invoice_no' => 'INV-1', 'date' => now()->toDateString(),
            'time' => now()->format('H:i'), 'subtotal' => 100, 'discount' => 0, 'vat' => 0,
            'total' => 100, 'profit' => 10, 'payment_mode' => 'cash', 'counted_in_reports' => true,
        ]);
        $this->artisan('shop:setup-roxie', ['--rollback' => true])->assertFailed();
        $this->assertNotNull(Shop::withoutGlobalScopes()->find($shop->id));
        $this->assertSame(21, $this->products($shop)->count());
    }
}
