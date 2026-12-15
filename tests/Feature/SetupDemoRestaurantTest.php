<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Shop;
use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SetupDemoRestaurantTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_carries_supplier_payments_credit_customers_and_shifts_that_reconcile(): void
    {
        Artisan::call('shop:setup-demo-restaurant', ['--months' => 1]);
        $shop = Shop::withoutGlobalScopes()->where('phone', '01800000501')->firstOrFail();
        $id = $shop->id;

        // suppliers: every payment's before / after chain is arithmetic, and what is still owed = bought on credit − paid
        $this->assertGreaterThan(0, DB::table('supplier_payments')->where('shop_id', $id)->count());
        $this->assertSame(0, DB::table('supplier_payments')->where('shop_id', $id)->whereRaw('abs(payable_before - amount - payable_after) > 0.01')->count());
        foreach (DB::table('suppliers')->where('shop_id', $id)->get() as $s) {
            $credit = (float) DB::table('purchases')->where('supplier_id', $s->id)->where('method', 'credit')->where('status', 'received')->sum('amount');
            $paid = (float) DB::table('supplier_payments')->where('supplier_id', $s->id)->sum('amount');
            $this->assertEqualsWithDelta($credit - $paid, (float) $s->payable, 0.01, "supplier {$s->name}: owed = bought on credit − paid");
            $this->assertGreaterThanOrEqual(0, (float) $s->payable);
        }

        // customers: each due is what its own bills left unpaid minus what it collected; one regular customer is settled in full
        $customers = DB::table('customers')->where('shop_id', $id)->whereIn('phone', ['01711000201', '01711000202', '01711000203', '01711000204'])->get();
        $this->assertCount(4, $customers);
        foreach ($customers as $c) {
            $billed = (float) DB::table('sales')->where('customer_id', $c->id)->sum('total');
            $tendered = (float) DB::table('sale_payments')->whereIn('sale_id', DB::table('sales')->where('customer_id', $c->id)->pluck('id'))->sum('amount');
            $collected = (float) DB::table('payments')->where('customer_id', $c->id)->sum('amount');
            $this->assertEqualsWithDelta($billed - $tendered - $collected, (float) $c->due, 0.01, "{$c->name}: due = billed − paid at the counter − collected");
            $this->assertEqualsWithDelta($billed, (float) $c->total_spent, 0.01);
            $this->assertSame(0, DB::table('payments')->where('customer_id', $c->id)->whereRaw('abs(due_before - amount - due_after) > 0.01')->count(), 'every collection carries its before / after');
        }
        $this->assertEquals(0, (float) $customers->firstWhere('phone', '01711000204')->due, 'the catering customer paid everything');
        $this->assertGreaterThan(0, (float) $customers->sum('due'));

        // ingredient wastage: every row is quantity x the cost it was written off at, and it is part of the period's damage & wastage
        $waste = DB::table('ingredient_wastes')->where('shop_id', $id)->get();
        $this->assertGreaterThan(5, $waste->count(), 'a kitchen throws something away every few days');
        $this->assertSame(0, DB::table('ingredient_wastes')->where('shop_id', $id)->whereRaw('abs(qty * unit_cost - loss) > 0.01')->count());
        $this->assertGreaterThan(0, (float) $waste->sum('loss'));
        Tenancy::clear();
        Tenancy::set($id);
        $stats = Reports::rangeStats(now()->subDays(60)->toDateString(), now()->toDateString());
        Tenancy::clear();
        $this->assertEqualsWithDelta((float) $waste->sum('loss'), $stats['wasteIngredients'], 0.05, 'the whole write-off history is inside the 60-day window');
        $this->assertGreaterThanOrEqual($stats['wasteIngredients'], $stats['dmg']);

        // shifts: 20 closed days and today's still open; each closed shift's stored difference is counted − (float + what the app's cash moved)
        $shifts = DB::table('work_periods')->where('shop_id', $id)->orderBy('opened_at')->get();
        $this->assertCount(21, $shifts);
        $this->assertNull($shifts->last()->closed_at, 'today\'s shift is still running');
        $previous = null;
        foreach ($shifts->take(20) as $w) {
            $moved = (float) $w->cash_balance_at_close - (float) $w->cash_balance_at_open;
            $this->assertEqualsWithDelta((float) $w->closing_cash - (float) $w->opening_cash - $moved, (float) $w->variance, 0.01);
            $this->assertGreaterThanOrEqual(0, (float) $w->opening_cash + $moved, 'the drawer never goes below zero');
            if ($previous) {
                $this->assertEqualsWithDelta((float) $previous->cash_balance_at_close, (float) $w->cash_balance_at_open, 0.01, 'a shift opens where the last one closed');
            }
            $previous = $w;
        }
        $this->assertEqualsWithDelta((float) $previous->cash_balance_at_close, (float) $shifts->last()->cash_balance_at_open, 0.01);
        $this->assertGreaterThan(0, $shifts->take(20)->where('variance', '!=', 0)->count(), 'a few days are short or over');
        $this->assertGreaterThan(5, $shifts->take(20)->where('variance', 0)->count(), 'most days match');

        // the books reconcile: the shop's cash balance IS the opening float plus every cash flow the tables hold
        $all = \App\Console\Commands\SetupDemoRestaurant::cashMovementByDay($id, '2000-01-01', '2100-01-01');
        $this->assertEqualsWithDelta(100000 + array_sum($all), (float) DB::table('shops')->where('id', $id)->value('cash_balance'), 0.05, 'cash balance = 1,00,000 + all cash movements');
        // …and today's balance is the last shift's closing plus what moved since (nothing is hidden between the last close and now)
        $this->assertEqualsWithDelta((float) $shifts->last()->cash_balance_at_open + ($all[now()->toDateString()] ?? 0.0), (float) DB::table('shops')->where('id', $id)->value('cash_balance'), 0.05);

        // a second run, and a full rebuild, change nothing (no duplicates, same books)
        $counts = fn () => [DB::table('supplier_payments')->where('shop_id', $id)->count(), DB::table('payments')->where('shop_id', $id)->count(), DB::table('work_periods')->where('shop_id', $id)->count(), DB::table('customers')->where('shop_id', $id)->count(), DB::table('ingredient_wastes')->where('shop_id', $id)->count()];
        $before = $counts();
        $cash = (float) DB::table('shops')->where('id', $id)->value('cash_balance');
        Artisan::call('shop:setup-demo-restaurant', ['--months' => 1]);
        $this->assertSame($before, $counts());
        $this->assertEqualsWithDelta($cash, (float) DB::table('shops')->where('id', $id)->value('cash_balance'), 0.01);

        Artisan::call('shop:setup-demo-restaurant', ['--months' => 1, '--rebuild-history' => true]);
        $this->assertSame($before, $counts());
        $all = \App\Console\Commands\SetupDemoRestaurant::cashMovementByDay($id, '2000-01-01', '2100-01-01');
        $this->assertEqualsWithDelta(100000 + array_sum($all), (float) DB::table('shops')->where('id', $id)->value('cash_balance'), 0.05, 'still reconciles after a rebuild');
    }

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
        $this->assertSame(0, DB::table('sales')->where('shop_id', $shop->id)->whereRaw('abs(total - (select sum(si.qty*si.price) from sale_items si where si.sale_id = sales.id) + discount - service_charge) > 0.01')->count(), 'every bill equals its lines minus its discount plus its service / delivery charge');
        // every counter bill is paid in full — only the regular customers' credit bills (those with a customer) are left partly or wholly unpaid
        $this->assertSame(0, DB::table('sales')->where('shop_id', $shop->id)->whereNull('customer_id')->whereRaw('abs(total - (select sum(amount) from sale_payments p where p.sale_id = sales.id)) > 0.01')->count(), 'every bill is paid in full');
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

    /**
     * The demo's books (the derived double-entry ledger): every voucher balances, every position account opens at what the restaurant
     * started with (1,00,000 in the drawer, 5,00,000 in the bank, 6,00,000 capital, nobody owing anybody), and the books' profit is the
     * Reports' profit once the courier shortage is set aside — so a prospect's accountant finds nothing that does not tie out.
     */
    public function test_the_demo_restaurants_books_balance_and_tie_to_every_recorded_balance(): void
    {
        // the seeded history covers the last month, so how many vouchers it holds follows the calendar (286-290 in mid December): a fixed day
        $this->travelTo('2026-12-13 15:00:00');
        Artisan::call('shop:setup-demo-restaurant', ['--months' => 1]);
        $shop = Shop::withoutGlobalScopes()->where('phone', '01800000501')->firstOrFail();
        $this->assertTrue($shop->hasFeature('accounting_ledger'), 'the demo restaurant gets the books');

        Tenancy::clear();
        $t = Books::trial([$shop->id], '2000-01-01', now()->toDateString());
        $row = fn (string $code) => collect($t['rows'])->firstWhere('code', $code);
        $this->assertSame(0, $t['unbalanced']);
        $this->assertGreaterThan(300, $t['vouchers']);
        $this->assertEquals(100000, $row(Chart::CASH)['opening']);
        $this->assertEquals(500000, $row(Chart::BANK)['opening']);
        $this->assertEquals(600000, $row(Chart::CAPITAL)['opening']);
        foreach ([Chart::AR, Chart::COD, Chart::AP, Chart::CUST_ADV, Chart::ONLINE_ADV, Chart::IN_TRANSIT, Chart::EMP_ADV, Chart::LOANS_GIVEN, Chart::LOANS_TAKEN] as $code) {
            $this->assertEquals(0, $row($code)['opening'], "{$code} opens at nothing — every taka owed or held has its voucher");
        }
        $this->assertEqualsWithDelta($row(Chart::INV_GOODS)['opening'] + $row(Chart::INV_ING)['opening'], $t['plug'], 0.01, 'the balancing line is just the stock the restaurant opened with');

        $c = Books::check([$shop->id], '2000-01-01', now()->toDateString());
        $this->assertEquals(0.0, $c['unexplained']);
        $by = array_column($c['items'], 'amount', 'key');
        $this->assertArrayNotHasKey('payroll', $by);
        $this->assertEquals(0.0, $by['vat']);
        $this->assertSame(0, DB::table('salary_payments')->where('shop_id', $shop->id)->count());
    }
}
