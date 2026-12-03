<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Support\Reports;
use App\Support\Tables\TableRegistry;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * The accounting tables — profit & loss, balance sheet, day-by-day and month-by-month sales, expense summary, food cost.
 * Their promise is the same as the Daily Khata's: they add up to figures the owner already has (the Reports page, the Accounts page),
 * built from REAL bills, returns, voids, expenses and damage that went through the real screens — never numbers typed in.
 */
class AccountingTablesTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private function props($response): array
    {
        return $response->original->getData()['page']['props'];
    }

    private function table(string $key, array $query = [], $user = null): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($user ?? $this->owner, 'web')->get('/app/tables/'.$key.($query ? '?'.http_build_query($query) : ''));
        $r->assertOk();

        return $this->props($r);
    }

    /** the statement line whose English label is $en */
    private function line(array $rows, string $en): array
    {
        $found = collect($rows)->first(fn ($x) => (is_array($x['line'] ?? null) ? ($x['line']['en'] ?? null) : ($x['line'] ?? null)) === $en);
        $this->assertNotNull($found, "the statement has no line '{$en}'");

        return $found;
    }

    /** a trading week with everything an owner meets: sales, a void, a refund, categorised and plain expenses, a damage */
    private function tradingWeek(): array
    {
        $this->p3Boot(['reports', 'expenses']);
        $p = $this->p3Product('Burger', 60, 100, 100);
        $a = $this->p3Sell([['product_id' => $p->id, 'qty' => 3]], [['method' => 'cash', 'amount' => 300]]);
        $b = $this->p3Sell([['product_id' => $p->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $void = $this->p3Sell([['product_id' => $p->id, 'qty' => 5]], [['method' => 'cash', 'amount' => 500]]);
        $this->p3Void($void)->assertSessionHas('success');
        $this->p3Return($a, [['sale_item_id' => $this->p3ItemId($a), 'qty' => 1, 'condition' => 'resalable']])->assertOk();
        $rent = ExpenseCategory::create(['shop_id' => $this->shop->id, 'name' => 'ভাড়া', 'name_en' => 'Rent', 'emoji' => '🏢']);
        $this->p3As()->post('/app/expenses', ['amount' => 200, 'method' => 'cash', 'memo' => 'rent', 'expense_category_id' => $rent->id])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/expenses', ['amount' => 70, 'method' => 'bank', 'memo' => 'tea'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/damages', ['product_id' => $p->id, 'qty' => 1, 'reason' => 'dropped'])->assertSessionHasNoErrors();
        // an older day, so the day-by-day and month-by-month tables have more than one row
        DB::table('sales')->where('id', $b->id)->update(['date' => now()->subDays(3)->toDateString()]);

        return [$p, $a, $b];
    }

    public function test_profit_and_loss_equals_the_reports_page_and_every_line_adds_up(): void
    {
        $this->tradingWeek();
        $from = now()->subDays(5)->toDateString();
        $to = now()->toDateString();
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $r = Reports::rangeStats($from, $to);
        Tenancy::clear();

        $p = $this->table('profit-loss', ['from' => $from, 'to' => $to]);
        $this->assertTrue($p['def']['statement']);
        $rows = $p['rows'];

        $this->assertEquals(round($r['grossSales'], 2), $this->line($rows, 'Gross sales')['amount']);
        $this->assertEquals(round($r['returnsTotal'], 2), $this->line($rows, 'Less: sales returns / refunds')['amount']);
        $this->assertEquals(round($r['salesAmt'], 2), $this->line($rows, 'Net sales')['amount']);
        $this->assertEquals(round($r['cogs'], 2), $this->line($rows, 'Less: food & goods cost (COGS)')['amount']);
        $this->assertEquals(round($r['grossProfit'], 2), $this->line($rows, 'Gross profit')['amount']);
        $this->assertEquals(round($r['exp'], 2), $this->line($rows, 'Total expenses')['amount']);
        $this->assertEquals(round($r['dmg'], 2), $this->line($rows, 'Damage & wastage')['amount']);
        $this->assertEquals(round($r['net'], 2), $this->line($rows, 'Net profit')['amount']);
        $this->assertLessThan(0, $r['net'], 'this week the costs (rent, tea, damage) beat the margin — a loss must show as a negative, not be hidden');

        // the arithmetic of the statement itself
        $net = $this->line($rows, 'Net sales')['amount'];
        $this->assertEqualsWithDelta($net - $this->line($rows, 'Less: food & goods cost (COGS)')['amount'], $this->line($rows, 'Gross profit')['amount'], 0.01);
        $this->assertEqualsWithDelta($this->line($rows, 'Gross profit')['amount'] - $this->line($rows, 'Total expenses')['amount'] - $this->line($rows, 'Damage & wastage')['amount'], $this->line($rows, 'Net profit')['amount'], 0.01);

        // the category lines (rent 200 + the uncategorised tea 70) are exactly the total
        $cats = collect($rows)->filter(fn ($x) => ($x['_indent'] ?? 0) === 1 && is_string($x['line'] ?? null))->values();
        $this->assertSame(['ভাড়া', 'অন্যান্য / Uncategorised'], $cats->pluck('line')->all());
        $this->assertEquals(270, $cats->sum('amount'));
        $this->assertEquals(270, $this->line($rows, 'Total expenses')['amount']);

        // the voided bill is nowhere: 3 + 2 sold, 1 refunded
        $this->assertEquals(500, $this->line($rows, 'Gross sales')['amount']);
        $this->assertEquals(100, $this->line($rows, 'Less: sales returns / refunds')['amount']);
    }

    public function test_profit_and_loss_of_all_branches_is_the_sum_of_the_branches(): void
    {
        $this->tradingWeek();
        [$branch, $branchOwner] = $this->createShopWithOwner(['parent_shop_id' => $this->shop->id, 'cash_balance' => 0]);
        foreach (['reports', 'expenses'] as $f) {
            $this->grantFeature($branch, $f);
        }
        $bid = $branch->id;
        $sale = DB::table('sales')->insertGetId(['shop_id' => $bid, 'user_id' => $branchOwner->id, 'invoice_no' => 'INV-B1', 'date' => now()->toDateString(), 'time' => '12:00:00', 'subtotal' => 1000, 'discount' => 0, 'is_complimentary' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => 1000, 'profit' => 400, 'payment_mode' => 'cash', 'sale_type' => 'retail', 'counted_in_reports' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_items')->insert(['shop_id' => $bid, 'sale_id' => $sale, 'product_name' => 'Pizza', 'unit_factor' => 1, 'qty' => 1, 'price' => 1000, 'discount' => 0, 'cost' => 600, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('expenses')->insert(['shop_id' => $bid, 'amount' => 50, 'method' => 'cash', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        $q = ['from' => now()->subDays(5)->toDateString(), 'to' => now()->toDateString()];
        $main = $this->table('profit-loss', $q + ['branch' => (string) $this->shop->id])['rows'];
        $second = $this->table('profit-loss', $q + ['branch' => (string) $bid])['rows'];
        $all = $this->table('profit-loss', $q + ['branch' => 'all'])['rows'];

        foreach (['Gross sales', 'Net sales', 'Gross profit', 'Total expenses', 'Net profit'] as $en) {
            $this->assertEqualsWithDelta($this->line($main, $en)['amount'] + $this->line($second, $en)['amount'], $this->line($all, $en)['amount'], 0.01, $en);
        }
        $this->assertEquals(1000, $this->line($second, 'Gross sales')['amount']);
        $this->assertEquals(50, $this->line($second, 'Total expenses')['amount']);
    }

    public function test_daily_and_monthly_summaries_add_up_to_the_profit_and_loss(): void
    {
        $this->tradingWeek();
        $q = ['from' => now()->subDays(5)->toDateString(), 'to' => now()->toDateString()];
        $pl = $this->table('profit-loss', $q)['rows'];

        $daily = $this->table('daily-sales', $q);
        $this->assertCount(6, $daily['rows'], 'one row per day, quiet days included');
        $this->assertSame(now()->toDateString(), $daily['rows'][0]['date'], 'newest day first');
        $this->assertEquals($this->line($pl, 'Net sales')['amount'], round(collect($daily['rows'])->sum('sales'), 2));
        $this->assertEquals($this->line($pl, 'Net profit')['amount'], round(collect($daily['rows'])->sum('net'), 2));
        $this->assertEquals($this->line($pl, 'Net profit')['amount'], $daily['summary']['net']);
        $this->assertSame(2, (int) $daily['summary']['count'], 'two real bills — the voided one is not counted');
        $this->assertEquals(300, collect($daily['rows'])->firstWhere('date', now()->toDateString())['avg'], 'today: one 300 bill (the voided one is not a bill)');

        $monthly = $this->table('monthly-sales', $q);
        $this->assertEquals(round(collect($daily['rows'])->sum('gross_sales'), 2), round(collect($monthly['rows'])->sum('gross_sales'), 2));
        $this->assertEquals($this->line($pl, 'Net profit')['amount'], round(collect($monthly['rows'])->sum('net'), 2));
        $this->assertSame(substr(now()->toDateString(), 0, 7), $monthly['rows'][0]['month'], 'newest month first');
        $this->assertSame(array_sum(array_column($monthly['rows'], 'days')), 6);
    }

    public function test_the_expense_summary_matches_the_profit_and_loss_and_splits_cash_from_bank(): void
    {
        $this->tradingWeek();
        $q = ['from' => now()->subDays(5)->toDateString(), 'to' => now()->toDateString()];
        $pl = $this->table('profit-loss', $q)['rows'];
        $s = $this->table('expense-summary', $q);

        $this->assertEquals($this->line($pl, 'Total expenses')['amount'], $s['summary']['amount']);
        $this->assertSame(['ভাড়া', 'অন্যান্য / Uncategorised'], array_column($s['rows'], 'category'), 'biggest first');
        $rent = $s['rows'][0];
        $this->assertEquals(200, $rent['amount']);
        $this->assertEquals(200, $rent['cash']);
        $this->assertEquals(0, $rent['bank']);
        $tea = $s['rows'][1];
        $this->assertEquals(70, $tea['bank'], 'the tea was paid from the bank');
        $this->assertEqualsWithDelta(100.0, collect($s['rows'])->sum('share'), 0.2);
        $this->assertEquals(270, $s['summary']['cash'] + $s['summary']['bank']);
    }

    public function test_the_balance_sheet_equals_the_accounts_page_including_a_restaurants_ingredient_stock(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking'], ['capital' => 5000]);
        $this->p3Product('Burger', 60, 100, 10);
        $customer = $this->p3Customer('01711111112', 450);
        $this->p3Supplier('Poultry', 800);
        Tenancy::set($this->shop->id);
        DB::table('ingredients')->insert(['shop_id' => $this->shop->id, 'name' => 'Chicken', 'unit' => 'kg', 'stock' => 3, 'cost' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ingredients')->insert(['shop_id' => $this->shop->id, 'name' => 'Oil (overdrawn)', 'unit' => 'l', 'stock' => -2, 'cost' => 150, 'created_at' => now(), 'updated_at' => now()]);
        Tenancy::clear();

        $accounts = $this->props($this->p3As()->get('/app/accounts')->assertOk());
        $bs = $this->table('balance-sheet');
        $rows = $bs['rows'];
        $this->assertTrue($bs['def']['singleBranch']);

        $this->assertEquals($accounts['cash'], $this->line($rows, 'Cash in hand')['amount']);
        $this->assertEquals($accounts['stockValue'], $this->line($rows, 'Stock (dishes / products) at cost')['amount']);
        $this->assertEquals(450, $this->line($rows, 'Owed by customers')['amount']);
        $this->assertEquals($accounts['receivable'], $this->line($rows, 'Owed by customers')['amount']);
        $this->assertEquals($accounts['payable'], $this->line($rows, 'Owed to suppliers')['amount']);
        $this->assertEquals($accounts['capital'], $this->line($rows, 'Capital put in')['amount']);
        $this->assertEquals(300, $this->line($rows, 'Ingredients (raw materials) in stock')['amount'], 'only stock on hand counts — an overdrawn ingredient is not a negative asset');

        // since the owner's decision of 2026-12-02 the Accounts page carries the same ingredient line, so the two are equal
        $this->assertEquals(300, $accounts['ingredientStock']);
        $this->assertEquals($accounts['assets'], $this->line($rows, 'Total assets')['amount']);
        $this->assertEquals($accounts['netWorth'], $this->line($rows, 'Owner\'s equity (assets − liabilities)')['amount']);
        $this->assertEquals($accounts['retained'], $this->line($rows, 'Retained profit and other (balancing figure)')['amount']);
        // and the sheet balances: equity = capital + the balancing figure
        $equity = $this->line($rows, 'Owner\'s equity (assets − liabilities)')['amount'];
        $this->assertEqualsWithDelta($equity, $this->line($rows, 'Capital put in')['amount'] + $this->line($rows, 'Retained profit and other (balancing figure)')['amount'], 0.01);
        $this->assertEqualsWithDelta($this->line($rows, 'Total assets')['amount'] - $this->line($rows, 'Total liabilities')['amount'], $equity, 0.01);
    }

    public function test_a_shop_without_ingredient_stock_gets_exactly_the_accounts_page_figures_and_all_branches_is_not_offered(): void
    {
        $this->p3Boot(['reports']);
        $this->p3Product('Burger', 60, 100, 10);
        $accounts = $this->props($this->p3As()->get('/app/accounts')->assertOk());
        [$branch] = $this->createShopWithOwner(['parent_shop_id' => $this->shop->id]);
        $this->assertNotNull($branch);

        $rows = $this->table('balance-sheet', ['branch' => 'all'])['rows'];
        $this->assertEquals($accounts['assets'], $this->line($rows, 'Total assets')['amount']);
        $this->assertEquals($accounts['netWorth'], $this->line($rows, 'Owner\'s equity (assets − liabilities)')['amount']);
        $this->assertEquals($accounts['retained'], $this->line($rows, 'Retained profit and other (balancing figure)')['amount']);
        $labels = collect($rows)->map(fn ($x) => is_array($x['line']) ? $x['line']['en'] : $x['line']);
        $this->assertFalse($labels->contains('Ingredients (raw materials) in stock'), 'no ingredient line when there is none');
        $this->assertSame((string) $this->shop->id, $this->table('balance-sheet', ['branch' => 'all'])['state']['branch'], '"all branches" falls back to the current branch');
    }

    public function test_food_cost_per_dish_is_the_bill_lines_grouped_and_excludes_voided_bills(): void
    {
        $this->p3Boot(['reports']);
        $burger = $this->p3Product('Burger', 60, 100, 100);
        $pizza = $this->p3Product('Pizza', 300, 500, 100);
        $this->p3Sell([['product_id' => $burger->id, 'qty' => 3], ['product_id' => $pizza->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 800]]);
        $this->p3Sell([['product_id' => $burger->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $void = $this->p3Sell([['product_id' => $pizza->id, 'qty' => 4]], [['method' => 'cash', 'amount' => 2000]]);
        $this->p3Void($void)->assertSessionHas('success');

        $t = $this->table('food-cost');
        $this->assertFalse($t['def']['statement']);
        $byDish = collect($t['rows'])->keyBy('dish');
        $this->assertSame(['Pizza', 'Burger'], collect($t['rows'])->pluck('dish')->all(), 'best revenue first');
        $this->assertEquals(5, $byDish['Burger']['qty']);
        $this->assertEquals(500, $byDish['Burger']['revenue']);
        $this->assertEquals(300, $byDish['Burger']['cost']);
        $this->assertEquals(60.0, $byDish['Burger']['cost_pct']);
        $this->assertEquals(200, $byDish['Burger']['profit']);
        $this->assertEquals(1, $byDish['Pizza']['qty'], 'the voided pizza bill is not counted');
        $this->assertEquals(60.0, $byDish['Pizza']['cost_pct']);

        $s = $t['summary'];
        $this->assertEquals(1000, $s['revenue']);
        $this->assertEquals(600, $s['cost']);
        $this->assertEquals(400, $s['profit']);
        $this->assertEquals(60.0, $s['cost_pct']);

        // sorting by food-cost % and by name, and a search, all in the database
        $this->assertSame(['Burger', 'Pizza'], collect($this->table('food-cost', ['sort' => 'dish', 'dir' => 'asc'])['rows'])->pluck('dish')->all());
        $this->assertSame(['Pizza'], collect($this->table('food-cost', ['q' => 'izz'])['rows'])->pluck('dish')->all());
        $this->assertSame(['Burger', 'Pizza'], collect($this->table('food-cost', ['sort' => 'qty', 'dir' => 'desc'])['rows'])->pluck('dish')->all());
    }

    public function test_the_statements_export_to_csv_and_excel_with_the_same_lines(): void
    {
        $this->tradingWeek();
        $q = ['from' => now()->subDays(5)->toDateString(), 'to' => now()->toDateString()];
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $csv = $this->actingAs($this->owner, 'web')->get('/app/tables/profit-loss?'.http_build_query($q + ['export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $body = $csv->getContent();
        $this->assertStringContainsString('নিট মুনাফা (Net profit)', $body);
        $this->assertStringContainsString('"ভাড়া","200"', $body);
        $this->assertSame(substr_count($body, "\r\n"), count($this->table('profit-loss', $q)['rows']) + 1, 'a header line plus every statement line');

        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($this->owner, 'web')->get('/app/tables/daily-sales?'.http_build_query($q + ['export' => 'xlsx']))->assertOk();
        $this->actingAs($this->owner, 'web')->get('/app/tables/balance-sheet?export=csv')->assertOk();
    }

    public function test_only_people_with_the_permission_and_feature_reach_the_accounting_tables(): void
    {
        $this->p3Boot(['reports']);
        $keys = collect($this->props($this->p3As()->get('/app/tables')->assertOk())['tables'])->pluck('key')->all();
        foreach (['profit-loss', 'balance-sheet', 'daily-sales', 'monthly-sales', 'food-cost'] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertContains('accounts', collect($this->props($this->p3As()->get('/app/tables'))['tables'])->pluck('group')->all(), 'a group of its own in the hub');

        // a cashier: none of them
        Tenancy::set($this->shop->id);
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955555551', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos'], 'lang' => 'bn']);
        Tenancy::clear();
        foreach (['profit-loss', 'balance-sheet', 'daily-sales', 'monthly-sales', 'expense-summary', 'food-cost'] as $k) {
            Tenancy::clear();
            Tenancy::forgetShopCache();
            $this->actingAs($cashier, 'web')->get('/app/tables/'.$k)->assertStatus(403);
        }

        // reports permission opens the report tables, but not the balance sheet (accounts permission)
        $cashier = User::withoutGlobalScopes()->whereKey($cashier->id)->first();
        $cashier->forceFill(['permissions' => ['reports']])->save();
        foreach (['profit-loss', 'daily-sales', 'monthly-sales', 'food-cost'] as $k) {
            Tenancy::clear();
            Tenancy::forgetShopCache();
            $this->actingAs($cashier, 'web')->get('/app/tables/'.$k)->assertOk();
        }
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($cashier, 'web')->get('/app/tables/balance-sheet')->assertStatus(403);

        // no feature, no table (the balance sheet needs the accounts feature)
        $this->shop->features()->detach(\App\Models\Feature::where('key', 'accounts')->value('id'));
        $this->table('profit-loss');
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($this->owner, 'web')->get('/app/tables/balance-sheet')->assertStatus(403);
    }

    public function test_nothing_leaks_between_shops(): void
    {
        $this->tradingWeek();
        [$other, $otherOwner] = $this->createShopWithOwner();
        foreach (['reports', 'expenses', 'accounts'] as $f) {
            $this->grantFeature($other, $f);
        }
        Tenancy::set($other->id);
        Customer::create(['shop_id' => $other->id, 'name' => 'Stranger', 'phone' => '01899999999', 'due' => 9999]);
        Tenancy::clear();

        $q = ['from' => now()->subDays(5)->toDateString(), 'to' => now()->toDateString()];
        $rows = $this->table('profit-loss', $q, $otherOwner)['rows'];
        $this->assertEquals(0, $this->line($rows, 'Gross sales')['amount'], 'the other shop sold nothing');
        $this->assertEquals(0, $this->line($rows, 'Total expenses')['amount']);
        $this->assertEquals(0, collect($this->table('daily-sales', $q, $otherOwner)['rows'])->sum('gross_sales'));
        $this->assertSame([], $this->table('food-cost', [], $otherOwner)['rows']);

        // the first shop's balance sheet does not see the stranger's customer due
        $mine = $this->table('balance-sheet')['rows'];
        $this->assertEquals(0, $this->line($mine, 'Owed by customers')['amount']);
    }

    public function test_every_registered_table_still_opens_with_the_new_statement_mode(): void
    {
        $this->p3Boot(['reports', 'expenses', 'purchases', 'restaurant_tables', 'ingredient_tracking', 'online_business', 'hr_payroll', 'suppliers', 'accounting_ledger']);
        foreach (TableRegistry::all() as $key => $def) {
            Tenancy::clear();
            Tenancy::forgetShopCache();
            $this->actingAs($this->owner, 'web')->get('/app/tables/'.$key)->assertOk();
            $this->actingAs($this->owner, 'web')->get('/app/tables/'.$key.'?export=csv')->assertOk();
        }
    }
}
