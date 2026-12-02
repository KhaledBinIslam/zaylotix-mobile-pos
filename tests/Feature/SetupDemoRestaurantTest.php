<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Shop;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SetupDemoRestaurantTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_restaurant_is_complete_consistent_and_rerunnable(): void
    {
        Artisan::call('shop:setup-demo-restaurant', ['--months' => 1]);
        $shop = Shop::withoutGlobalScopes()->where('phone', '01800000501')->firstOrFail();

        $this->assertSame('demo', $shop->account_type);
        $this->assertTrue($shop->hasFeature('restaurant_tables'));
        $this->assertSame(46, DB::table('products')->where('shop_id', $shop->id)->count());
        $this->assertSame(12, DB::table('restaurant_tables')->where('shop_id', $shop->id)->whereNotNull('qr_token')->count());
        $this->assertSame(2, DB::table('table_orders')->where('shop_id', $shop->id)->where('status', 'open')->count(), 'a QR order and a cooking order are waiting');
        $this->assertGreaterThan(500, DB::table('sales')->where('shop_id', $shop->id)->count());
        $this->assertSame(0, DB::table('sales')->where('shop_id', $shop->id)->whereRaw('abs(total - (select sum(si.qty*si.price) from sale_items si where si.sale_id = sales.id) + discount) > 0.01')->count(), 'every bill equals its lines minus its discount');
        $this->assertSame(0, DB::table('sales')->where('shop_id', $shop->id)->whereRaw('abs(total - (select sum(amount) from sale_payments p where p.sale_id = sales.id)) > 0.01')->count(), 'every bill is paid in full');
        $this->assertGreaterThan(0, DB::table('expenses')->where('shop_id', $shop->id)->count());

        // the menu carries real options: sizes with their full prices, add-ons, prep times, drinks go to the bar, the live QR order has a sized line
        $burger = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name_en', 'Chicken Burger')->firstOrFail();
        $this->assertSame(['Regular', 'Large'], collect($burger->menu_variations)->pluck('name')->all());
        $this->assertEquals(240, collect($burger->menu_variations)->firstWhere('name', 'Large')['price']);
        $this->assertEquals($burger->price, collect($burger->menu_variations)->firstWhere('name', 'Regular')['price'], 'the dish price is its everyday size');
        $this->assertSame(12, $burger->prep_minutes);
        $this->assertSame('bar', Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name_en', 'Tea')->value('kitchen_section'));
        $this->assertSame(1, DB::table('table_order_items')->where('shop_id', $shop->id)->whereNotNull('options')->count());

        // the Daily Khata adds up to the Reports page for the demo's whole span
        Tenancy::clear();
        Tenancy::set($shop->id);
        $from = now()->subMonths(1)->toDateString();
        $to = now()->toDateString();
        $k = Reports::dailyKhata([$shop->id], $from, $to)['totals'];
        $r = Reports::rangeStats($from, $to);
        $this->assertEquals(round($r['salesAmt'], 2), $k['sales']);
        $this->assertEquals(round($r['net'], 2), $k['net']);
        $this->assertGreaterThan(0, $k['net'], 'a healthy demo');
        Tenancy::clear();

        // a second run changes nothing (history is kept, the live orders are not duplicated)
        $sales = DB::table('sales')->where('shop_id', $shop->id)->count();
        Artisan::call('shop:setup-demo-restaurant', ['--months' => 1]);
        $this->assertSame($sales, DB::table('sales')->where('shop_id', $shop->id)->count());
        $this->assertSame(2, DB::table('table_orders')->where('shop_id', $shop->id)->where('status', 'open')->count());
        $this->assertSame(1, Shop::withoutGlobalScopes()->where('phone', '01800000501')->count());
    }
}
