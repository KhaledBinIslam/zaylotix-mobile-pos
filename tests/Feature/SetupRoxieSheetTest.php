<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Roxie round 2: the paper stock sheet's products, the new switches and a week of believable history, all written through the
 * app's own checkout / return / payment / booking code (never raw inserts).
 */
class SetupRoxieSheetTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private const PHONE = '01855425651';

    private function shop(): Shop
    {
        return Shop::withoutGlobalScopes()->where('phone', self::PHONE)->firstOrFail();
    }

    public function test_it_refuses_to_run_before_the_base_roxie_shop_exists(): void
    {
        $this->artisan('shop:setup-roxie-sheet')->assertFailed();
    }

    public function test_every_line_on_the_paper_sheet_is_a_category_with_stock(): void
    {
        $this->artisan('shop:setup-roxie')->assertSuccessful();
        $this->artisan('shop:setup-roxie-sheet', ['--no-sales' => true])->assertSuccessful();
        $shop = $this->shop();

        $names = ProductCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('name')->all();
        foreach (['Chunky Shoes', 'Fita Shoe', 'Factory Slipper', 'Chaina Slipper', 'Crocs', 'Sneakers', 'Belt', 'Wallet', 'Chelsea', 'Half Shoes', 'Shoe Shiner', 'Shoe Colour', 'Shoe Brush', 'Key Ring', 'Socks (মোজা)'] as $line) {
            $this->assertContains($line, $names, "the sheet's line '{$line}' is missing");
        }
        // shoes: colour x size grid; wallet: Long / Short; small things: plain products with a stock figure
        $sneaker = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'SK-10001')->firstOrFail();
        $this->assertSame(12, ProductVariant::withoutGlobalScopes()->where('product_id', $sneaker->id)->count()); // 2 colours x 6 sizes
        $wallet = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'WL-10001')->firstOrFail();
        $this->assertEqualsCanonicalizing(['Long', 'Short'], ProductVariant::withoutGlobalScopes()->where('product_id', $wallet->id)->pluck('size')->unique()->values()->all());
        $belt = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', 'Leather Belt')->firstOrFail();
        $this->assertEquals(24, (float) $belt->stock);
        $this->assertSame(0, ProductVariant::withoutGlobalScopes()->where('product_id', $belt->id)->count());
        foreach (['advance_booking', 'quick_hold', 'mobile_drawer', 'returns'] as $key) {
            $this->assertTrue($shop->hasFeature($key), "feature {$key}");
        }
        $this->assertSame(0, Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    public function test_the_week_of_history_runs_through_the_real_code_and_the_books_add_up(): void
    {
        $this->artisan('shop:setup-roxie')->assertSuccessful();
        $this->artisan('shop:setup-roxie-sheet')->assertSuccessful(); // fails on any problem the real code raised
        $shop = $this->shop();

        $this->assertGreaterThanOrEqual(12, Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $bookings = Booking::withoutGlobalScopes()->where('shop_id', $shop->id)->get();
        $this->assertCount(3, $bookings);
        $this->assertSame(1, $bookings->where('status', 'delivered')->count());
        $this->assertSame(2, $bookings->where('status', 'open')->count());
        $this->assertSame(1, $bookings->where('status', 'open')->filter(fn ($b) => $b->expected_date->isPast())->count()); // one is overdue
        $this->assertGreaterThanOrEqual(2, SalesReturn::withoutGlobalScopes()->where('shop_id', $shop->id)->count()); // the refund and the exchange

        // every customer's due is what the open bookings and credit sales still owe — never negative
        $this->assertSame(0, Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->where('due', '<', 0)->count());
        $this->assertGreaterThan(0, (float) Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->sum('due'));
        // stock never went negative anywhere
        $this->assertSame(0, ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->where('stock', '<', 0)->count());
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('stock', '<', 0)->count());

        // the owner can open the screens the demo is for
        $owner = User::where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        $this->actingAs($owner, 'web')->get('/app/bookings')->assertOk();
        $this->actingAs($owner, 'web')->get('/app/pos')->assertOk();
        $this->actingAs($owner, 'web')->get('/app/sales')->assertOk();
        $this->actingAs($owner, 'web')->get('/app/customers')->assertOk();
        $this->actingAs($owner, 'web')->get('/app/returns')->assertOk();
    }

    public function test_a_rerun_never_doubles_the_sales_or_the_products(): void
    {
        $this->artisan('shop:setup-roxie')->assertSuccessful();
        $this->artisan('shop:setup-roxie-sheet')->assertSuccessful();
        $shop = $this->shop();
        $sales = Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count();
        $products = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count();
        $variants = ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count();

        $this->artisan('shop:setup-roxie-sheet')->assertSuccessful();

        $this->assertSame($sales, Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame($products, Product::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame($variants, ProductVariant::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    public function test_dry_run_writes_nothing_and_no_other_shop_is_touched(): void
    {
        $this->artisan('shop:setup-roxie')->assertSuccessful();
        [$other] = $this->createShopWithOwner();
        $before = [Product::withoutGlobalScopes()->count(), ProductCategory::withoutGlobalScopes()->count(), Sale::withoutGlobalScopes()->count()];

        $this->artisan('shop:setup-roxie-sheet', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($before, [Product::withoutGlobalScopes()->count(), ProductCategory::withoutGlobalScopes()->count(), Sale::withoutGlobalScopes()->count()]);

        $this->artisan('shop:setup-roxie-sheet')->assertSuccessful();
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $other->id)->count());
        $this->assertSame(0, Sale::withoutGlobalScopes()->where('shop_id', $other->id)->count());
        $this->assertSame(0, Booking::withoutGlobalScopes()->where('shop_id', $other->id)->count());
        $this->assertFalse($other->fresh()->hasFeature('advance_booking'));
    }
}
