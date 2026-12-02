<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** The restaurant home screen: every figure is hand-countable from a small day of trading, and only restaurants get it. */
class RestaurantDashboardTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private $shop;

    private $owner;

    private function as($user)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user, 'web');
    }

    private function bill(array $o): int
    {
        $o = array_merge(['invoice' => 'INV-'.random_int(10000, 99999), 'date' => now()->toDateString(), 'total' => 100, 'counted' => 1, 'voided' => false, 'type' => 'retail', 'table_order' => null], $o);
        $id = DB::table('sales')->insertGetId([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'table_order_id' => $o['table_order'], 'invoice_no' => $o['invoice'], 'date' => $o['date'], 'time' => '13:00:00',
            'subtotal' => $o['total'], 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => $o['total'], 'profit' => $o['total'] * 0.6, 'payment_mode' => 'cash',
            'sale_type' => $o['type'], 'counted_in_reports' => $o['counted'], 'voided_at' => $o['voided'] ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert(['shop_id' => $this->shop->id, 'sale_id' => $id, 'product_name' => $o['dish'] ?? 'Biryani', 'unit_factor' => 1, 'qty' => $o['qty'] ?? 1, 'price' => $o['total'], 'discount' => 0, 'cost' => $o['total'] * 0.4, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_todays_numbers_kitchen_ingredients_and_riders_are_counted_from_the_records(): void
    {
        [$this->shop, $this->owner] = $this->createShopWithOwner(['cash_balance' => 0]);
        foreach (['restaurant_tables', 'reports', 'ingredient_tracking', 'online_business'] as $f) {
            $this->grantFeature($this->shop, $f);
        }
        $sid = $this->shop->id;
        $t1 = DB::table('restaurant_tables')->insertGetId(['shop_id' => $sid, 'name' => 'Table 1', 'status' => 'occupied', 'created_at' => now(), 'updated_at' => now()]);
        $t2 = DB::table('restaurant_tables')->insertGetId(['shop_id' => $sid, 'name' => 'Table 2', 'status' => 'occupied', 'created_at' => now(), 'updated_at' => now()]);
        $take = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'status' => 'billed', 'opened_at' => now(), 'order_source' => 'takeaway', 'created_at' => now(), 'updated_at' => now()]);

        // today: dine-in 500, takeaway 300, online 200 (counted); a voided 999 and yesterday's 700 never count
        $this->bill(['total' => 500, 'dish' => 'Biryani', 'qty' => 2]);
        $this->bill(['total' => 300, 'table_order' => $take, 'dish' => 'Biryani', 'qty' => 1]);
        $this->bill(['total' => 200, 'type' => 'online', 'dish' => 'Kabab', 'qty' => 1]);
        $this->bill(['total' => 999, 'voided' => true]);
        $this->bill(['total' => 700, 'date' => now()->subDay()->toDateString()]);
        DB::table('expenses')->insert([['shop_id' => $sid, 'amount' => 120, 'method' => 'cash', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()], ['shop_id' => $sid, 'amount' => 50, 'method' => 'cash', 'date' => now()->subDay()->toDateString(), 'created_at' => now(), 'updated_at' => now()]]);

        // kitchen: two orders still cooking (3 + 1 pieces), one fully cooked
        $o1 = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'restaurant_table_id' => $t1, 'status' => 'open', 'opened_at' => now()->subMinutes(25), 'order_source' => 'dine_in', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('table_order_items')->insert([['shop_id' => $sid, 'table_order_id' => $o1, 'product_name' => 'Biryani', 'source' => 'staff', 'qty' => 2, 'price' => 220, 'discount' => 0, 'cost' => 100, 'created_at' => now(), 'updated_at' => now()], ['shop_id' => $sid, 'table_order_id' => $o1, 'product_name' => 'Borhani', 'source' => 'staff', 'qty' => 1, 'price' => 40, 'discount' => 0, 'cost' => 20, 'created_at' => now(), 'updated_at' => now()]]);
        $o2 = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'restaurant_table_id' => $t2, 'status' => 'open', 'opened_at' => now()->subMinutes(5), 'order_source' => 'dine_in', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('table_order_items')->insert(['shop_id' => $sid, 'table_order_id' => $o2, 'product_name' => 'Tea', 'source' => 'qr', 'qty' => 1, 'price' => 25, 'discount' => 0, 'cost' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $o3 = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'status' => 'open', 'opened_at' => now(), 'order_source' => 'takeaway', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('table_order_items')->insert(['shop_id' => $sid, 'table_order_id' => $o3, 'product_name' => 'Naan', 'source' => 'staff', 'qty' => 4, 'price' => 35, 'discount' => 0, 'cost' => 12, 'cooked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        // ingredients: one low, one out, one fine
        DB::table('ingredients')->insert([
            ['shop_id' => $sid, 'name' => 'Rice', 'unit' => 'kg', 'stock' => 8, 'cost' => 100, 'reorder_point' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['shop_id' => $sid, 'name' => 'Chicken', 'unit' => 'kg', 'stock' => 0, 'cost' => 190, 'reorder_point' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['shop_id' => $sid, 'name' => 'Oil', 'unit' => 'liter', 'stock' => 50, 'cost' => 170, 'reorder_point' => 10, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // riders: Ali delivered 400 today (not yet handed in); Babu owes an older 200; one order on the way, one still being prepared
        $ali = DB::table('couriers')->insertGetId(['shop_id' => $sid, 'name' => 'Ali', 'charge_type' => 'flat', 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $babu = DB::table('couriers')->insertGetId(['shop_id' => $sid, 'name' => 'Babu', 'charge_type' => 'flat', 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $ch = DB::table('sales_channels')->insertGetId(['shop_id' => $sid, 'name' => 'Facebook', 'platform_type' => 'facebook', 'active' => 1, 'order_prefix' => 'FB', 'order_counter' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        // each online order owns a bill; these stay out of the day's counted sales so the figures above are unchanged
        $on = fn ($n, $status, $courier, $cod, $at) => DB::table('online_orders')->insert(['shop_id' => $sid, 'channel_id' => $ch, 'sale_id' => $this->bill(['total' => $cod, 'type' => 'online', 'counted' => 0]), 'order_number' => 'FB-'.$n, 'status' => $status, 'courier_id' => $courier, 'delivery_charge' => 60, 'cod_amount' => $cod, 'created_at' => $at, 'updated_at' => $at]);
        $on(1, 'delivered', $ali, 400, now());
        $on(2, 'in_transit', $ali, 300, now());
        $on(3, 'pending', null, 250, now());
        $on(4, 'delivered', $babu, 200, now()->subDays(3));

        $p = $this->as($this->owner)->get('/app/home')->assertOk()->original->getData()['page']['props']['restaurant'];

        $this->assertEquals(1000, $p['today']['sales'], 'dine-in 500 + takeaway 300 + online 200; voided and yesterday excluded');
        $this->assertSame(3, $p['today']['orders']);
        $this->assertSame([1, 1, 0, 1], [$p['today']['dine_in'], $p['today']['takeaway'], $p['today']['delivery'], $p['today']['online']]);
        $this->assertEquals(120, $p['today']['expenses']);
        $this->assertEquals(600, $p['today']['gross_profit'], '60% of 1000');

        $this->assertSame(2, $p['kitchen']['pending_orders'], 'the fully cooked takeaway order is not waiting');
        $this->assertSame([3, 1], collect($p['kitchen']['queue'])->pluck('items')->all(), 'oldest first');
        $this->assertGreaterThanOrEqual(25, $p['kitchen']['queue'][0]['minutes']);

        $this->assertSame('today', $p['best']['label']);
        $this->assertSame('Biryani', $p['best']['rows'][0]['name']);
        $this->assertEquals(3, $p['best']['rows'][0]['qty']);

        $this->assertSame(2, $p['ingredients']['low_count']);
        $this->assertSame(['Chicken', 'Rice'], collect($p['ingredients']['rows'])->pluck('name')->all(), 'the empty one first');

        $this->assertSame([3, 1, 1, 1], [$p['riders']['orders_today'], $p['riders']['delivered_today'], $p['riders']['on_the_way'], $p['riders']['preparing']]);
        $this->assertEquals(600, $p['riders']['outstanding_total']);
        $this->assertSame(['Ali', 'Babu'], collect($p['riders']['owing'])->pluck('name')->all());
        $this->assertEquals([400, 200], collect($p['riders']['owing'])->pluck('owed')->map(fn ($v) => (float) $v)->all());

        // a cashier without the Reports permission never gets the profit figure
        Tenancy::set($sid);
        $cashier = User::create(['shop_id' => $sid, 'name' => 'Cashier', 'phone' => '01977777777', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos'], 'lang' => 'bn']);
        Tenancy::clear();
        $c = $this->as($cashier)->get('/app/home')->assertOk()->original->getData()['page']['props']['restaurant'];
        $this->assertNull($c['today']['gross_profit']);
        $this->assertEquals(1000, $c['today']['sales']);
    }

    public function test_only_restaurants_get_the_restaurant_dashboard(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $props = $this->as($owner)->get('/app/home')->assertOk()->original->getData()['page']['props'];
        $this->assertNull($props['restaurant']);
        $this->assertArrayHasKey('todaySale', $props);
    }
}
