<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Sale;
use App\Models\TableOrder;
use App\Models\User;
use App\Support\MenuBoardData;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The restaurant demo reviewed as the people who work in it (owner, manager, cashier, waiter) — what the audit found and what was changed:
 * the tables floor in the order a person counts, the owner's home screen answering the questions an owner asks, the customer's menu and the
 * counter display showing the same dishes, and the bill the way a cashier settles it (part cash, part bKash).
 */
class RestaurantUxImprovementsTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private $shop;

    private $owner;

    private function boot(array $features = []): void
    {
        [$this->shop, $this->owner] = $this->createShopWithOwner(['catalog_slug' => 'spice-test', 'cash_balance' => 1000, 'bank_balance' => 0]);
        foreach (array_merge(['restaurant_tables', 'reports', 'customers'], $features) as $f) {
            $this->grantFeature($this->shop, $f);
        }
    }

    private function as($user = null)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user ?? $this->owner, 'web');
    }

    private function props($response): array
    {
        return $response->original->getData()['page']['props'];
    }

    // ------------------------------------------------------------------------------------------------ the tables floor

    public function test_the_tables_floor_lists_tables_in_the_order_a_person_counts_even_in_bengali_digits(): void
    {
        $this->boot();
        foreach (['টেবিল ১০', 'টেবিল ২', 'টেবিল ১১', 'টেবিল ১', 'Table 3', 'টেবিল ১২'] as $name) {
            RestaurantTable::create(['shop_id' => $this->shop->id, 'name' => $name, 'status' => 'free', 'qr_token' => 't'.uniqid()]);
        }

        $names = array_column($this->props($this->as()->get('/app/restaurant/tables'))['tables'], 'name');
        $this->assertSame(['Table 3', 'টেবিল ১', 'টেবিল ২', 'টেবিল ১০', 'টেবিল ১১', 'টেবিল ১২'], $names, '2 before 10, not "১০, ১১, ১২" between "১" and "২"');
    }

    public function test_a_table_that_has_been_open_a_long_time_says_so_so_the_floor_can_colour_it(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $table = RestaurantTable::create(['shop_id' => $this->shop->id, 'name' => 'T1', 'status' => 'occupied', 'qr_token' => 'tok1']);
        $order = TableOrder::create(['shop_id' => $this->shop->id, 'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now()->subMinutes(130), 'order_source' => 'dine_in']);
        DB::table('table_orders')->where('id', $order->id)->update(['created_at' => now()->subMinutes(130)]);
        Tenancy::clear();

        $row = $this->props($this->as()->get('/app/restaurant/tables'))['tables'][0];
        $this->assertGreaterThanOrEqual(129, $row['opened_minutes']);
        $this->assertSame('occupied', $row['status']);
    }

    // ------------------------------------------------------------------------------------------------ the owner's home

    public function test_the_owners_home_says_what_is_owed_how_today_compares_and_what_needs_a_look(): void
    {
        $this->boot(['ingredient_tracking']);
        Tenancy::set($this->shop->id);
        Customer::create(['shop_id' => $this->shop->id, 'name' => 'Karim', 'phone' => '01711111111', 'due' => 1200]);
        Customer::create(['shop_id' => $this->shop->id, 'name' => 'Rahim', 'phone' => '01722222222', 'due' => 300]);
        Customer::create(['shop_id' => $this->shop->id, 'name' => 'Settled', 'phone' => '01733333333', 'due' => 0]);
        // yesterday sold 1,000 in the morning (before any time of day this test can run) — today sold 400
        $dish = Product::create(['shop_id' => $this->shop->id, 'name' => 'Dish', 'cost' => 60, 'price' => 100, 'stock' => 100]);
        $yesterday = Sale::create(['shop_id' => $this->shop->id, 'invoice_no' => 'INV-Y', 'date' => now()->subDay()->toDateString(), 'time' => '00:01:00', 'subtotal' => 1000, 'discount' => 0, 'total' => 1000, 'profit' => 400, 'payment_mode' => 'cash', 'sale_type' => 'retail']);
        $today = Sale::create(['shop_id' => $this->shop->id, 'invoice_no' => 'INV-T', 'date' => now()->toDateString(), 'time' => '00:02:00', 'subtotal' => 400, 'discount' => 0, 'total' => 400, 'profit' => 160, 'payment_mode' => 'cash', 'sale_type' => 'retail']);
        // a dish switched off for today, and an order that has waited 45 minutes in the kitchen
        Product::create(['shop_id' => $this->shop->id, 'name' => 'Gone', 'cost' => 10, 'price' => 20, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_TOGGLE]);
        $table = RestaurantTable::create(['shop_id' => $this->shop->id, 'name' => 'T9', 'status' => 'occupied', 'qr_token' => 'tok9']);
        $order = TableOrder::create(['shop_id' => $this->shop->id, 'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now()->subMinutes(45), 'order_source' => 'dine_in']);
        \App\Models\TableOrderItem::create(['shop_id' => $this->shop->id, 'table_order_id' => $order->id, 'product_id' => $dish->id, 'product_name' => 'Dish', 'price' => 100, 'cost' => 60, 'qty' => 1, 'source' => 'staff']);
        Tenancy::clear();

        $r = $this->props($this->as()->get('/app/home'))['restaurant'];
        $this->assertEquals(1500.0, $r['dues']['customers'], 'who owes the restaurant');
        $this->assertSame(2, $r['dues']['customer_count'], 'the one who owes nothing is not counted');
        $this->assertEquals(400.0, $r['today']['sales']);
        $this->assertEquals(1000.0, $r['today']['yesterday_same_time'], 'yesterday up to this time of day');
        $this->assertSame(-60, $r['today']['vs_yesterday_pct'], '400 against 1,000');
        $keys = array_column($r['attention'], 'key');
        $this->assertContains('kitchen_late', $keys, 'an order waiting over 20 minutes in the kitchen');
        $this->assertContains('sold_out', $keys, 'a dish switched off for today');
    }

    public function test_dues_are_for_people_who_may_see_customers_and_a_new_shop_has_nothing_that_needs_a_look(): void
    {
        $this->boot();
        Customer::create(['shop_id' => $this->shop->id, 'name' => 'Karim', 'phone' => '01711111111', 'due' => 500]);
        // a cashier without the customers permission
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955555555', 'password' => 'password', 'role' => 'staff', 'lang' => 'bn', 'permissions' => ['pos']]);

        $this->assertNull($this->props($this->as($cashier)->get('/app/home'))['restaurant']['dues']);
        $owner = $this->props($this->as()->get('/app/home'))['restaurant'];
        $this->assertEquals(500.0, $owner['dues']['customers']);
        $this->assertSame([], $owner['attention'], 'nothing to look at: no late orders, no sold-out dishes, no waste');
    }

    // ------------------------------------------------------------------------------------------------ what the customer sees

    public function test_the_qr_menu_and_the_counter_display_show_the_same_dishes_and_the_popular_ones_are_real_best_sellers(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $listed = [];
        foreach (['Biryani' => 250, 'Tea' => 20, 'Naan' => 30, 'Kabab' => 120, 'Salad' => 40] as $name => $price) {
            $listed[$name] = Product::create(['shop_id' => $this->shop->id, 'name' => $name, 'cost' => 5, 'price' => $price, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => true]);
        }
        $hidden = Product::create(['shop_id' => $this->shop->id, 'name' => 'Secret', 'cost' => 5, 'price' => 99, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => false]);
        $off = Product::create(['shop_id' => $this->shop->id, 'name' => 'Off today', 'cost' => 5, 'price' => 50, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_TOGGLE, 'show_in_catalog' => true]);
        // real bills: Naan 9 sold, Tea 6, Biryani 4, Kabab 1 — and a voided bill of Salad that must not count
        $bill = function (string $inv, Product $p, int $qty, bool $void = false) {
            $sale = Sale::create(['shop_id' => $this->shop->id, 'invoice_no' => $inv, 'date' => now()->toDateString(), 'time' => '12:00:00', 'subtotal' => $p->price * $qty, 'discount' => 0, 'total' => $p->price * $qty, 'profit' => 1, 'payment_mode' => 'cash', 'sale_type' => 'retail', 'voided_at' => $void ? now() : null]);
            DB::table('sale_items')->insert(['shop_id' => $this->shop->id, 'sale_id' => $sale->id, 'product_id' => $p->id, 'product_name' => $p->name, 'unit_factor' => 1, 'qty' => $qty, 'price' => $p->price, 'cost' => 5, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        };
        $bill('I1', $listed['Naan'], 9);
        $bill('I2', $listed['Tea'], 6);
        $bill('I3', $listed['Biryani'], 4);
        $bill('I4', $listed['Kabab'], 1);
        $bill('I5', $listed['Salad'], 50, true);
        Tenancy::clear();

        // the customer's QR menu: only what the owner shows, sold-out dishes flagged (not hidden), the best sellers named
        $qr = $this->props($this->get('/menu/spice-test'));
        $this->assertEqualsCanonicalizing(['Biryani', 'Tea', 'Naan', 'Kabab', 'Salad', 'Off today'], array_column($qr['items'], 'name'));
        $this->assertNotContains('Secret', array_column($qr['items'], 'name'), 'a dish the owner does not show never reaches a customer');
        $this->assertTrue(collect($qr['items'])->firstWhere('name', 'Off today')['sold_out']);
        $this->assertSame([$listed['Naan']->id, $listed['Tea']->id, $listed['Biryani']->id, $listed['Kabab']->id], $qr['popular'], 'best sellers of the last 30 days, voided bills left out');

        // the counter display: the same dishes, minus what is sold out today
        $cds = $this->props($this->as()->get('/app/cds'));
        $this->assertEqualsCanonicalizing(['Biryani', 'Tea', 'Naan', 'Kabab', 'Salad'], array_column($cds['products'], 'name'));
        $this->assertSame($qr['popular'], $cds['popular']);
        $this->assertSame($this->shop->name, $cds['shop']['name']);
    }

    public function test_too_little_history_means_no_popular_row_rather_than_a_ranking_of_one(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $p = Product::create(['shop_id' => $this->shop->id, 'name' => 'Only', 'cost' => 5, 'price' => 20, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => true]);
        $items = MenuBoardData::items($this->shop->id);
        $this->assertSame([], MenuBoardData::popularIds($this->shop->id, $items));
        $this->assertSame([$p->id], $items->pluck('id')->all());
        Tenancy::clear();
    }

    // ------------------------------------------------------------------------------------------------ the bill

    public function test_a_table_bill_can_be_settled_part_cash_part_bkash_and_each_part_goes_where_it_belongs(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $dish = Product::create(['shop_id' => $this->shop->id, 'name' => 'Burger', 'cost' => 80, 'price' => 200, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED]);
        $table = RestaurantTable::create(['shop_id' => $this->shop->id, 'name' => 'T1', 'status' => 'occupied', 'qr_token' => 'tok-split']);
        $order = TableOrder::create(['shop_id' => $this->shop->id, 'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now(), 'order_source' => 'dine_in']);
        Tenancy::clear();
        $this->as()->postJson("/app/restaurant/orders/{$order->id}/items", ['product_id' => $dish->id, 'qty' => 2])->assertOk(); // 400

        $cash0 = (float) $this->shop->fresh()->cash_balance;
        $bank0 = (float) $this->shop->fresh()->bank_balance;
        // 10% off (40) -> 360, paid 100 in cash and the rest by bKash — what the cashier's bill sheet sends
        $this->as()->postJson("/app/restaurant/orders/{$order->id}/bill", ['discount' => 40, 'payments' => [['method' => 'cash', 'amount' => 100], ['method' => 'bkash', 'amount' => 260]]])->assertOk();

        $sale = Sale::withoutGlobalScopes()->where('table_order_id', $order->id)->firstOrFail();
        $this->assertEquals(360.0, (float) $sale->total);
        $this->assertEquals(['cash' => 100.0, 'bkash' => 260.0], DB::table('sale_payments')->where('sale_id', $sale->id)->pluck('amount', 'method')->map(fn ($a) => (float) $a)->all());
        $this->assertEquals($cash0 + 100, (float) $this->shop->fresh()->cash_balance);
        $this->assertEquals($bank0 + 260, (float) $this->shop->fresh()->bank_balance);
    }
}
