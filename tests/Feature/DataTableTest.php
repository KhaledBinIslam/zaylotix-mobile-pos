<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\User;
use App\Support\Reports;
use App\Support\Tables\TableRegistry;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The shared data tables: every table opens, searches, filters, sorts, pages and exports from REAL rows, its totals add up to
 * the raw tables (and to the Reports page), nothing leaks between shops, and a person only reaches the tables their role allows.
 */
class DataTableTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private $shop;

    private $owner;

    private array $features = ['reports', 'expenses', 'purchases', 'restaurant_tables', 'ingredient_tracking', 'online_business', 'hr_payroll', 'suppliers', 'accounts', 'accounting_ledger'];

    private function boot(): void
    {
        [$this->shop, $this->owner] = $this->createShopWithOwner(['cash_balance' => 0]);
        foreach ($this->features as $f) {
            $this->grantFeature($this->shop, $f);
        }
    }

    private function as($user = null)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user ?? $this->owner, 'web');
    }

    /** one bill straight into the tables; returns its id */
    private function bill(array $o = []): int
    {
        $o = array_merge(['shop' => $this->shop->id, 'invoice' => 'INV-'.random_int(10000, 99999), 'date' => now()->toDateString(), 'total' => 500, 'voided' => false, 'counted' => 1, 'type' => 'retail', 'customer' => null,
            'lines' => [['Biryani', 2, 250]], 'pay' => [['cash', null]], 'table_order' => null], $o);
        $id = DB::table('sales')->insertGetId([
            'shop_id' => $o['shop'], 'user_id' => $this->owner->id, 'customer_id' => $o['customer'], 'table_order_id' => $o['table_order'], 'invoice_no' => $o['invoice'], 'date' => $o['date'], 'time' => '13:00:00',
            'subtotal' => $o['total'], 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => $o['total'], 'profit' => $o['total'] * 0.5, 'payment_mode' => 'cash',
            'sale_type' => $o['type'], 'counted_in_reports' => $o['counted'], 'voided_at' => $o['voided'] ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($o['lines'] as [$name, $qty, $price]) {
            DB::table('sale_items')->insert(['shop_id' => $o['shop'], 'sale_id' => $id, 'product_name' => $name, 'unit_factor' => 1, 'qty' => $qty, 'price' => $price, 'discount' => 0, 'cost' => $price * 0.4, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($o['pay'] as [$method, $amount]) {
            DB::table('sale_payments')->insert(['shop_id' => $o['shop'], 'sale_id' => $id, 'method' => $method, 'amount' => $amount ?? $o['total'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function rowsOf($response): array
    {
        return $response->original->getData()['page']['props']['rows'];
    }

    private function props($response): array
    {
        return $response->original->getData()['page']['props'];
    }

    public function test_the_hub_lists_only_tables_the_role_and_features_allow(): void
    {
        $this->boot();
        $keys = collect($this->props($this->as()->get('/app/tables')->assertOk())['tables'])->pluck('key')->all();
        $this->assertContains('sales', $keys);
        $this->assertContains('riders', $keys);

        // no online_business feature: those tables vanish and cannot be opened by URL either
        $this->shop->features()->detach(\App\Models\Feature::where('key', 'online_business')->value('id'));
        $this->as()->get('/app/tables/online-orders')->assertStatus(403);
        $this->as()->get('/app/tables/riders')->assertStatus(403);
        $this->as()->get('/app/tables/sales')->assertOk();
        $this->as()->get('/app/tables/nope')->assertNotFound();

        // a cashier with no permissions sees none of the money tables; payroll is owner-only
        Tenancy::set($this->shop->id);
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955555555', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos'], 'lang' => 'bn']);
        Tenancy::clear();
        $this->as($cashier)->get('/app/tables/sales')->assertStatus(403);
        $this->as($cashier)->get('/app/tables/expenses')->assertStatus(403);
        $this->as($cashier)->get('/app/tables/employees')->assertStatus(403);
        $withReports = User::withoutGlobalScopes()->whereKey($cashier->id)->first();
        $withReports->forceFill(['permissions' => ['reports', 'expenses', 'hr']])->save();
        $this->as($withReports)->get('/app/tables/sales')->assertOk();
        $this->as($withReports)->get('/app/tables/employees')->assertStatus(403);
        $this->as()->get('/app/tables/employees')->assertOk();
    }

    public function test_sales_search_filter_sort_paging_and_totals_work_on_real_rows(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $cust = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Karim Hossain', 'phone' => '01722222222', 'due' => 0, 'total_spent' => 0, 'visits' => 0]);
        Tenancy::clear();
        $a = $this->bill(['invoice' => 'INV-A1', 'total' => 300, 'lines' => [['Chicken Biryani', 1, 300]], 'customer' => $cust->id]);
        $b = $this->bill(['invoice' => 'INV-B2', 'total' => 900, 'lines' => [['Beef Bhuna', 3, 300]]]);
        $c = $this->bill(['invoice' => 'INV-C3', 'total' => 450, 'pay' => [['cash', 100]]]);                 // part paid → due 350
        $d = $this->bill(['invoice' => 'INV-D4', 'total' => 700, 'voided' => true]);                          // voided: listed, never counted
        $e = $this->bill(['invoice' => 'INV-E5', 'total' => 250, 'date' => now()->subDays(60)->toDateString()]); // outside the default 30 days

        $r = $this->as()->get('/app/tables/sales')->assertOk();
        $this->assertEqualsCanonicalizing(['INV-C3', 'INV-D4', 'INV-B2', 'INV-A1'], collect($this->rowsOf($r))->pluck('invoice')->all(), 'the voided bill is listed, the 60-day-old one is not');
        $this->assertNotContains('INV-E5', collect($this->rowsOf($r))->pluck('invoice')->all(), 'the default window is the last 30 days');

        // search: invoice, customer, dish
        $this->assertSame(['INV-A1'], collect($this->rowsOf($this->as()->get('/app/tables/sales?q=A1')))->pluck('invoice')->all());
        $this->assertSame(['INV-A1'], collect($this->rowsOf($this->as()->get('/app/tables/sales?q=Karim')))->pluck('invoice')->all());
        $this->assertSame(['INV-B2'], collect($this->rowsOf($this->as()->get('/app/tables/sales?q=Bhuna')))->pluck('invoice')->all());

        // date range reaches the old bill
        $old = $this->as()->get('/app/tables/sales?from='.now()->subDays(90)->toDateString().'&to='.now()->toDateString().'&q=E5');
        $this->assertSame(['INV-E5'], collect($this->rowsOf($old))->pluck('invoice')->all());

        // payment status filter
        $due = collect($this->rowsOf($this->as()->get('/app/tables/sales?filters[payment]=due')))->pluck('invoice')->sort()->values()->all();
        $this->assertSame(['INV-C3'], $due);
        $voided = collect($this->rowsOf($this->as()->get('/app/tables/sales?filters[payment]=voided')))->pluck('invoice')->all();
        $this->assertSame(['INV-D4'], $voided);
        $paid = collect($this->rowsOf($this->as()->get('/app/tables/sales?filters[payment]=paid')))->pluck('invoice')->sort()->values()->all();
        $this->assertSame(['INV-A1', 'INV-B2'], $paid);

        // sorting by total, both ways
        $asc = collect($this->rowsOf($this->as()->get('/app/tables/sales?sort=total&dir=asc')))->pluck('total')->all();
        $this->assertSame([300.0, 450.0, 700.0, 900.0], $asc);
        $desc = collect($this->rowsOf($this->as()->get('/app/tables/sales?sort=total&dir=desc')))->pluck('total')->all();
        $this->assertSame([900.0, 700.0, 450.0, 300.0], $desc);
        // a column the database cannot sort falls back to the default instead of failing
        $this->as()->get('/app/tables/sales?sort=items&dir=asc')->assertOk();

        // page size: 7 is not an allowed size → 25
        $this->assertSame(25, $this->props($this->as()->get('/app/tables/sales?per_page=7'))['meta']['per_page']);

        // totals: the whole filtered set, the voided bill excluded
        $s = $this->props($this->as()->get('/app/tables/sales'))['summary'];
        $this->assertEquals(300 + 900 + 450, $s['total']);
        $this->assertEquals(300 + 900 + 100, $s['paid']);
        $this->assertEquals(350, $s['due']);
        $this->assertSame('3 বিল', $s['invoice']);

        // row extras: expandable item list
        $row = collect($this->rowsOf($this->as()->get('/app/tables/sales?q=Bhuna')))->first();
        $this->assertSame('Beef Bhuna', $row['_details'][0]['name']);
        $this->assertEquals(900, $row['_details'][0]['total']);
    }

    public function test_paging_follows_the_chosen_page_size_without_repeating_or_skipping_rows(): void
    {
        $this->boot();
        foreach (range(1, 23) as $i) {
            $this->bill(['invoice' => 'INV-P'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'total' => 100 + $i]);
        }
        $p1 = $this->props($this->as()->get('/app/tables/sales?per_page=10&sort=total&dir=asc&page=1'));
        $p2 = $this->props($this->as()->get('/app/tables/sales?per_page=10&sort=total&dir=asc&page=2'));
        $p3 = $this->props($this->as()->get('/app/tables/sales?per_page=10&sort=total&dir=asc&page=3'));
        $this->assertSame([10, 23, 3], [$p1['meta']['per_page'], $p1['meta']['total'], $p1['meta']['last_page']]);
        $this->assertSame([10, 10, 3], [count($p1['rows']), count($p2['rows']), count($p3['rows'])]);
        $all = collect([$p1, $p2, $p3])->flatMap(fn ($p) => collect($p['rows'])->pluck('invoice'))->all();
        $this->assertCount(23, array_unique($all), 'every bill appears exactly once across the pages');
        $this->assertSame('INV-P01', $all[0]);
        $this->assertSame('INV-P23', $all[22]);
        $this->assertSame([21, 23], [$p3['meta']['from'], $p3['meta']['to']]);
        // the totals are of the whole set, not of the page
        $this->assertEquals(array_sum(range(101, 123)), $p2['summary']['total']);
    }

    public function test_the_sales_table_total_equals_the_reports_page_and_never_shows_another_shop(): void
    {
        $this->boot();
        $this->bill(['total' => 300]);
        $this->bill(['total' => 700]);
        [$other, $otherOwner] = $this->createShopWithOwner();
        $foreign = $this->bill(['shop' => $other->id, 'invoice' => 'INV-FOREIGN', 'total' => 99999]);

        $from = now()->subDays(30)->toDateString();
        $to = now()->toDateString();
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $reports = Reports::rangeStats($from, $to);
        Tenancy::clear();

        $p = $this->props($this->as()->get('/app/tables/sales'));
        $this->assertEquals(round($reports['salesAmt'], 2), $p['summary']['total'], 'the table and the Reports page agree');
        $this->assertNotContains('INV-FOREIGN', collect($p['rows'])->pluck('invoice')->all());
        // asking for the other shop's branch id changes nothing
        $p2 = $this->props($this->as()->get('/app/tables/sales?branch='.$other->id));
        $this->assertNotContains('INV-FOREIGN', collect($p2['rows'])->pluck('invoice')->all());
        $this->assertEquals(1000, $p2['summary']['total']);
    }

    public function test_exports_carry_the_filtered_rows_and_the_totals(): void
    {
        $this->boot();
        $this->bill(['invoice' => 'INV-X1', 'total' => 300]);
        $this->bill(['invoice' => 'INV-X2', 'total' => 900]);

        $csv = $this->as()->get('/app/tables/sales?export=csv&q=X2');
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $body = $csv->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body, 'a byte-order mark so Excel reads Bengali');
        $this->assertStringContainsString('INV-X2', $body);
        $this->assertStringNotContainsString('INV-X1', $body, 'the export follows the search');
        $this->assertStringContainsString('"900"', $body);

        $x = $this->as()->get('/app/tables/sales?export=xlsx');
        $x->assertOk();
        $this->assertStringContainsString('spreadsheetml', $x->headers->get('Content-Type'));
    }

    public function test_every_table_opens_sorts_and_filters_without_an_error(): void
    {
        $this->boot();
        $this->seedEverything();
        foreach (TableRegistry::all() as $key => $def) {
            $r = $this->as()->get("/app/tables/{$key}")->assertOk();
            $p = $this->props($r);
            $this->assertIsArray($p['rows'], $key);
            foreach ($p['def']['columns'] as $c) {
                if (! empty($c['sortable'])) {
                    foreach (['asc', 'desc'] as $dir) {
                        $this->as()->get("/app/tables/{$key}?sort={$c['key']}&dir={$dir}")->assertOk();
                    }
                }
            }
            foreach ($p['def']['filters'] as $f) {
                foreach ($f['options'] as $o) {
                    $this->as()->get("/app/tables/{$key}?filters[{$f['key']}]=".urlencode($o['value']))->assertOk();
                }
            }
            $this->as()->get("/app/tables/{$key}?q=a&from=2020-01-01&to=2099-01-01&per_page=10&export=csv")->assertOk();
        }
    }

    public function test_riders_ingredients_menu_and_expenses_add_up_to_the_raw_tables(): void
    {
        $this->boot();
        $ids = $this->seedEverything();

        // riders: assigned 3 (2 delivered, 1 on the way); collected = cod of delivered; submitted = the settled one
        $riders = collect($this->rowsOf($this->as()->get('/app/tables/riders')))->keyBy('name');
        $r = $riders['Ronny'];
        $this->assertSame(3, $r['assigned']);
        $this->assertSame(2, $r['delivered']);
        $this->assertSame(1, $r['pending']);
        $this->assertEquals(900.0, $r['collection']);          // 500 + 400 delivered
        $this->assertEquals(500.0, $r['submitted']);           // only the 500 one was handed in
        $this->assertEquals(400.0, $r['outstanding']);
        $this->assertSame('বাকি', $r['status']['v']);
        $owes = collect($this->rowsOf($this->as()->get('/app/tables/riders?filters[balance]=owes')))->pluck('name')->all();
        $this->assertSame(['Ronny'], $owes);
        $this->assertSame([], collect($this->rowsOf($this->as()->get('/app/tables/riders?filters[balance]=clear')))->pluck('name')->diff(['Sohel'])->values()->all());

        // the daily ledger agrees with the summary table
        $ledger = $this->props($this->as()->get('/app/tables/rider-ledger'));
        $this->assertEquals(900.0, $ledger['summary']['collection']);
        $this->assertEquals(400.0, $ledger['summary']['outstanding']);

        // menu: recipe cost = 0.2 kg x 150 + 1 pc x 30 = 60; price 200 → profit 140, food cost 30%
        $menu = collect($this->rowsOf($this->as()->get('/app/tables/menu?q=Burger')))->first();
        $this->assertEquals(60.0, $menu['cost']);
        $this->assertEquals(140.0, $menu['profit']);
        $this->assertEquals(30.0, $menu['margin']);
        $this->assertSame(2, $menu['lines']);

        // recipes
        $rec = collect($this->rowsOf($this->as()->get('/app/tables/recipes?q=Burger')));
        $this->assertCount(2, $rec);
        $this->assertEquals(60.0, $rec->first()['total']);
        $this->assertEquals(60.0, $this->props($this->as()->get('/app/tables/recipes?q=Burger'))['summary']['line_cost']);

        // ingredients: 5 burgers sold x 0.2 kg = 1.0 kg of chicken used; 10 kg bought; value = stock x cost
        $chicken = collect($this->rowsOf($this->as()->get('/app/tables/ingredients?q=Chicken')))->first();
        $this->assertEquals(1.0, $chicken['consumed']);
        $this->assertEquals(10.0, $chicken['purchased']);
        $this->assertEquals(round(8 * 150, 2), $chicken['value']);
        $this->assertSame('কম', $chicken['status']['v'], '8 kg is at/below the reorder point of 10');
        $low = collect($this->rowsOf($this->as()->get('/app/tables/ingredients?filters[status]=low')))->pluck('name')->all();
        $this->assertSame(['Chicken'], $low);

        // expenses: the table's total is the Reports page's expense figure
        $from = now()->subDays(30)->toDateString();
        $to = now()->toDateString();
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $range = Reports::rangeStats($from, $to);
        Tenancy::clear();
        $this->assertEquals(round($range['exp'], 2), $this->props($this->as()->get('/app/tables/expenses'))['summary']['amount']);

        // purchases: paid vs credit
        $pur = $this->props($this->as()->get('/app/tables/purchases'))['summary'];
        $this->assertEquals(1500 + 800, $pur['amount']);
        $this->assertEquals(800, $pur['due']);
        $this->assertEquals(1500, $pur['paid']);

        // employees: this month nothing paid → everyone's net is due
        $emp = $this->props($this->as()->get('/app/tables/employees'));
        $this->assertEquals(20000, $emp['summary']['net']);
        $this->assertEquals(20000, $emp['summary']['due']);
        DB::table('salary_payments')->insert(['shop_id' => $this->shop->id, 'employee_id' => $ids['employee'], 'month' => now()->format('Y-m'), 'basic_salary' => 20000, 'present_days' => 28, 'absent_days' => 2,
            'attendance_deduction' => 1000, 'bonus' => 500, 'advance_deduction' => 0, 'net_paid' => 19500, 'method' => 'cash', 'paid_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $emp2 = collect($this->rowsOf($this->as()->get('/app/tables/employees')))->first();
        $this->assertEquals(19500, $emp2['net']);
        $this->assertEquals(0, $emp2['due']);
        $this->assertSame('পরিশোধিত', $emp2['status']['v']);
    }

    public function test_kitchen_orders_show_food_status_and_preparation_time(): void
    {
        $this->boot();
        $this->seedEverything();
        $rows = collect($this->rowsOf($this->as()->get('/app/tables/kitchen-orders')));
        $this->assertCount(2, $rows);
        $ready = $rows->firstWhere('kitchen.v', 'প্রস্তুত');
        $this->assertNotNull($ready);
        $this->assertSame('12 মিনিট', $ready['prep']);
        $pending = $rows->firstWhere('kitchen.v', 'অপেক্ষমাণ');
        $this->assertStringContainsString('📱', $pending['items'], 'the customer QR order is marked');
        $qr = collect($this->rowsOf($this->as()->get('/app/tables/kitchen-orders?filters[source]=qr')))->pluck('kot')->all();
        $this->assertCount(1, $qr);
    }

    /** a small, hand-countable restaurant: returns ids */
    private function seedEverything(): array
    {
        $sid = $this->shop->id;
        Tenancy::set($sid);
        $chicken = Ingredient::create(['shop_id' => $sid, 'name' => 'Chicken', 'unit' => 'kg', 'stock' => 8, 'cost' => 150, 'reorder_point' => 10]);
        $bun = Ingredient::create(['shop_id' => $sid, 'name' => 'Bun', 'unit' => 'piece', 'stock' => 100, 'cost' => 30, 'reorder_point' => 20]);
        $burger = Product::create(['shop_id' => $sid, 'name' => 'Chicken Burger', 'cost' => 80, 'price' => 200, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => true]);
        DB::table('product_recipes')->insert([
            ['shop_id' => $sid, 'product_id' => $burger->id, 'ingredient_id' => $chicken->id, 'qty_per_unit' => 0.2, 'created_at' => now(), 'updated_at' => now()],
            ['shop_id' => $sid, 'product_id' => $burger->id, 'ingredient_id' => $bun->id, 'qty_per_unit' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        Tenancy::clear();
        // 5 burgers sold across two bills (the recipe says 1.0 kg chicken)
        $s1 = DB::table('sales')->insertGetId(['shop_id' => $sid, 'user_id' => $this->owner->id, 'invoice_no' => 'INV-R1', 'date' => now()->toDateString(), 'time' => '12:00:00', 'subtotal' => 600, 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => 600, 'profit' => 360, 'payment_mode' => 'cash', 'sale_type' => 'retail', 'counted_in_reports' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_items')->insert(['shop_id' => $sid, 'sale_id' => $s1, 'product_id' => $burger->id, 'product_name' => 'Chicken Burger', 'unit_factor' => 1, 'qty' => 3, 'price' => 200, 'discount' => 0, 'cost' => 60, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_payments')->insert(['shop_id' => $sid, 'sale_id' => $s1, 'method' => 'cash', 'amount' => 600, 'created_at' => now(), 'updated_at' => now()]);
        $s2 = DB::table('sales')->insertGetId(['shop_id' => $sid, 'user_id' => $this->owner->id, 'invoice_no' => 'INV-R2', 'date' => now()->toDateString(), 'time' => '12:30:00', 'subtotal' => 400, 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => 400, 'profit' => 240, 'payment_mode' => 'cash', 'sale_type' => 'retail', 'counted_in_reports' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_items')->insert(['shop_id' => $sid, 'sale_id' => $s2, 'product_id' => $burger->id, 'product_name' => 'Chicken Burger', 'unit_factor' => 1, 'qty' => 2, 'price' => 200, 'discount' => 0, 'cost' => 60, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_payments')->insert(['shop_id' => $sid, 'sale_id' => $s2, 'method' => 'cash', 'amount' => 400, 'created_at' => now(), 'updated_at' => now()]);

        // purchases: 10 kg chicken in cash (1,500) and a credit one (800)
        $sup = DB::table('suppliers')->insertGetId(['shop_id' => $sid, 'name' => 'Poultry House', 'payable' => 800, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchases')->insert([
            ['shop_id' => $sid, 'supplier' => 'Poultry House', 'supplier_id' => $sup, 'ingredient_id' => $chicken->id, 'qty' => 10, 'amount' => 1500, 'method' => 'cash', 'status' => 'received', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()],
            ['shop_id' => $sid, 'supplier' => 'Poultry House', 'supplier_id' => $sup, 'ingredient_id' => $bun->id, 'qty' => 40, 'amount' => 800, 'method' => 'credit', 'status' => 'received', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $cat = DB::table('expense_categories')->insertGetId(['shop_id' => $sid, 'name' => 'ভাড়া', 'name_en' => 'Rent', 'emoji' => '🏢', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('expenses')->insert(['shop_id' => $sid, 'expense_category_id' => $cat, 'memo' => 'Shop rent', 'amount' => 12000, 'method' => 'cash', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        // riders: Ronny has 3 orders (500 delivered+settled, 400 delivered, 300 on the way); Sohel has none
        $ronny = DB::table('couriers')->insertGetId(['shop_id' => $sid, 'name' => 'Ronny', 'charge_type' => 'flat', 'charge_config' => json_encode(['amount' => 40]), 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('couriers')->insert(['shop_id' => $sid, 'name' => 'Sohel', 'charge_type' => 'flat', 'charge_config' => json_encode(['amount' => 40]), 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $ch = DB::table('sales_channels')->insertGetId(['shop_id' => $sid, 'name' => 'Facebook', 'platform_type' => 'facebook', 'active' => 1, 'order_prefix' => 'FB', 'order_counter' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $settle = DB::table('courier_settlements')->insertGetId(['shop_id' => $sid, 'courier_id' => $ronny, 'expected_amount' => 500, 'received_amount' => 500, 'difference' => 0, 'settled_by' => $this->owner->id, 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['delivered', 500, true], ['delivered', 400, false], ['in_transit', 300, false]] as $i => [$status, $cod, $settled]) {
            $sale = $this->bill(['invoice' => 'INV-ON'.$i, 'total' => $cod, 'type' => 'online', 'counted' => $status === 'delivered' ? 1 : 0, 'pay' => [['cod', $cod]]]);
            DB::table('online_orders')->insert(['shop_id' => $sid, 'channel_id' => $ch, 'sale_id' => $sale, 'order_number' => 'FB-'.(1001 + $i), 'status' => $status, 'courier_id' => $ronny, 'delivery_charge' => 60, 'cod_amount' => $cod,
                'delivered_at' => $status === 'delivered' ? now() : null, 'cod_settled_at' => $settled ? now() : null, 'courier_settlement_id' => $settled ? $settle : null, 'created_at' => now(), 'updated_at' => now()]);
        }

        // people
        $emp = DB::table('employees')->insertGetId(['shop_id' => $sid, 'name' => 'Kamal', 'phone' => '01700000001', 'designation' => 'Chef', 'salary_type' => 'monthly', 'basic_salary' => 20000, 'joining_date' => now()->subYear()->toDateString(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        // kitchen: table 1 — all cooked in 12 minutes; table 2 — a customer QR order still waiting
        $t1 = DB::table('restaurant_tables')->insertGetId(['shop_id' => $sid, 'name' => 'Table 1', 'status' => 'free', 'created_at' => now(), 'updated_at' => now()]);
        $t2 = DB::table('restaurant_tables')->insertGetId(['shop_id' => $sid, 'name' => 'Table 2', 'status' => 'occupied', 'created_at' => now(), 'updated_at' => now()]);
        $o1 = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'restaurant_table_id' => $t1, 'status' => 'billed', 'opened_at' => now()->subMinutes(30), 'order_source' => 'dine_in', 'created_at' => now(), 'updated_at' => now()]);
        $at = now()->subMinutes(30);
        DB::table('table_order_items')->insert(['shop_id' => $sid, 'table_order_id' => $o1, 'product_id' => $burger->id, 'product_name' => 'Chicken Burger', 'source' => 'staff', 'qty' => 2, 'price' => 200, 'discount' => 0, 'cost' => 60, 'cooked_at' => $at->copy()->addMinutes(12), 'created_at' => $at, 'updated_at' => $at]);
        $o2 = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'restaurant_table_id' => $t2, 'status' => 'open', 'opened_at' => now()->subMinutes(3), 'order_source' => 'dine_in', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('table_order_items')->insert(['shop_id' => $sid, 'table_order_id' => $o2, 'product_id' => $burger->id, 'product_name' => 'Chicken Burger', 'source' => 'qr', 'qty' => 1, 'price' => 200, 'discount' => 0, 'cost' => 60, 'created_at' => now()->subMinutes(3), 'updated_at' => now()->subMinutes(3)]);

        return ['employee' => $emp, 'ronny' => $ronny];
    }
}
