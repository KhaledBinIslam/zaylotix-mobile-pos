<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\Employee;
use App\Models\Ingredient;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\SalesChannel;
use App\Models\TableOrder;
use App\Models\User;
use App\Support\Ledger\Anchors;
use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use App\Support\Ledger\Journal;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * The derived double-entry books (owner decision 2026-12-02: "do it the way other restaurant systems do"): chart of accounts, journal,
 * general ledger, trial balance, cash & bank book, cash flow, customer / supplier ledgers and the check against the Reports page.
 *
 * Nothing is stored: the vouchers are the shop's own records read as debits and credits. So the tests drive the REAL screens (POS, table
 * billing, returns, voids, collections, purchases, expenses, the cash ledger, loans, partners, payroll, wastage, online orders and courier
 * settlements) and then ask the questions an accountant asks:
 *   1. does every voucher balance, and does the trial balance add up?
 *   2. do the books account for EVERY change the app made to a recorded balance? — the opening balance of every position account over the
 *      shop's whole life must equal what the shop started with. A flow the books misread (or miss) shows up as a wrong opening balance.
 *   3. against the Reports page: the books' net profit equals the Reports' net profit once the listed reconciling items are applied.
 */
class DoubleEntryBooksTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private const FROM = '2000-01-01';

    /** what the test shop starts with */
    private array $start = [];

    private function boot(array $shopAttrs = []): void
    {
        $this->p3Boot(
            ['reports', 'due', 'expenses', 'accounts', 'partners', 'hr_payroll', 'online_business', 'ingredient_tracking', 'accounting_ledger', 'cashier_management', 'restaurant_tables'],
            $shopAttrs + ['cash_balance' => 30000, 'bank_balance' => 2000]
        );
    }

    private function trial(?string $from = null, ?string $to = null): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return Books::trial([$this->shop->id], $from ?? self::FROM, $to ?? now()->toDateString());
    }

    private function row(array $trial, string $code): array
    {
        return collect($trial['rows'])->firstWhere('code', $code);
    }

    private function table(string $key, array $query = [], $user = null, bool $ok = true)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($user ?? $this->owner, 'web')->get('/app/tables/'.$key.($query ? '?'.http_build_query($query) : ''));
        if (! $ok) {
            return $r;
        }
        $r->assertOk();

        return $r->original->getData()['page']['props'];
    }

    /** a text cell: a plain string, or a {bn,en} label */
    private function en($cell): string
    {
        return is_array($cell) ? (string) ($cell['en'] ?? '') : (string) $cell;
    }

    /** the statement line whose cell in column $key reads $label in English */
    private function find(array $rows, string $key, string $label): array
    {
        $found = collect($rows)->first(fn ($r) => $this->en($r[$key] ?? '') === $label);
        $this->assertNotNull($found, "no line '{$label}' in column '{$key}'");

        return $found;
    }

    /**
     * Runs a month of the real flows of a restaurant that also sells over the counter and online, through the app's own endpoints.
     *
     * @return array<string,mixed> what a test needs afterwards
     */
    private function runFlows(): array
    {
        // ---- what exists before anything is done
        $a = $this->p3Product('Dish A', 60, 100, 500);
        $b = $this->p3Product('Dish B', 20, 50, 500);
        $customer = $this->p3Customer('01711111111');
        $supplier = $this->p3Supplier('Fresh Supplier');
        Tenancy::set($this->shop->id);
        $chicken = Ingredient::create(['shop_id' => $this->shop->id, 'name' => 'Chicken', 'unit' => 'kg', 'stock' => 0, 'cost' => 0]);
        Tenancy::clear();
        // a cooked dish: it costs what its recipe costs (half a kilo of chicken at 120), and a table bill does not count it as stock
        $dish = $this->p3Product('Chicken Grill', 60, 300, 0, ['stock_mode' => Product::STOCK_MODE_UNTRACKED]);
        DB::table('product_recipes')->insert(['shop_id' => $this->shop->id, 'product_id' => $dish->id, 'ingredient_id' => $chicken->id, 'qty_per_unit' => 0.5, 'created_at' => now(), 'updated_at' => now()]);
        $employee = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Karim', 'salary_type' => 'monthly', 'basic_salary' => 15000, 'joining_date' => now()->toDateString(), 'status' => 'active']);
        $ctx = ['a' => $a, 'b' => $b, 'customer' => $customer, 'supplier' => $supplier, 'dish' => $dish, 'chicken' => $chicken];
        $this->start = Anchors::today([$this->shop->id]);

        // ---- counter bills
        $ctx['s1'] = $this->p3Sell([['product_id' => $a->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $ctx['s2'] = $this->p3Sell([['product_id' => $a->id, 'qty' => 1], ['product_id' => $b->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 50], ['method' => 'bkash', 'amount' => 100]]);
        $ctx['s3'] = $this->p3Sell([['product_id' => $a->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 185]], ['discount' => 15]);
        $ctx['s4'] = $this->p3Sell([['product_id' => $a->id, 'qty' => 4]], [['method' => 'cash', 'amount' => 150]], ['customer_phone' => '01711111111', 'customer_name' => 'QA Customer']);

        // ---- the customer pays some of the credit back, one bit by bKash, one in cash
        $this->p3As()->post("/app/customers/{$customer->id}/payments", ['amount' => 100, 'method' => 'bkash'])->assertSessionHasNoErrors();
        $this->p3As()->post("/app/customers/{$customer->id}/payments", ['amount' => 50, 'method' => 'cash'])->assertSessionHasNoErrors();

        // ---- a refund, and a bill that was a mistake
        $this->p3Return($ctx['s1'], [['sale_item_id' => $this->p3ItemId($ctx['s1']), 'qty' => 1, 'condition' => 'resalable']])->assertOk();
        $this->p3Void($ctx['s3'])->assertSessionHas('success');

        // ---- buying: cash, on credit, a payment to the supplier, goods sent back, an old unexplained due
        $this->p3As()->post('/app/purchases', ['amount' => 600, 'method' => 'cash', 'status' => 'received', 'product_id' => $a->id, 'qty' => 10, 'cost' => 60])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/purchases', ['amount' => 400, 'method' => 'credit', 'status' => 'received', 'supplier_id' => $supplier->id, 'product_id' => $b->id, 'qty' => 20, 'cost' => 20])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/purchases', ['amount' => 90, 'method' => 'cash', 'status' => 'pending', 'supplier_id' => $supplier->id, 'product_id' => $b->id, 'qty' => 3, 'cost' => 30])->assertSessionHasNoErrors(); // not received: nothing happens yet
        $this->p3As()->post("/app/suppliers/{$supplier->id}/payments", ['amount' => 150, 'method' => 'bkash'])->assertSessionHasNoErrors();
        $this->p3As()->postJson('/app/supplier-returns', ['supplier_id' => $supplier->id, 'settlement_method' => 'payable', 'reason' => 'QA', 'lines' => [['product_id' => $b->id, 'qty' => 5, 'amount' => 100]]])->assertSessionHasNoErrors();
        $this->p3As()->post("/app/suppliers/{$supplier->id}/due", ['amount' => 70, 'memo' => 'old chalan'])->assertSessionHasNoErrors(); // owed, with nothing in stock to show for it

        // ---- expenses, damage, the owner's money
        $this->p3As()->post('/app/expenses', ['amount' => 70, 'method' => 'cash', 'memo' => 'tea'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/expenses', ['amount' => 30, 'method' => 'bank', 'memo' => 'net'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/damages', ['product_id' => $b->id, 'qty' => 2, 'reason' => 'dropped'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'deposit', 'amount' => 5000, 'note' => 'owner capital'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'withdraw', 'amount' => 1000, 'note' => 'owner draw'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'cash_to_bank', 'amount' => 2000, 'from_label' => 'Drawer', 'to_label' => 'City Bank'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'bank_to_cash', 'amount' => 500, 'from_label' => 'City Bank', 'to_label' => 'Drawer'])->assertSessionHasNoErrors();

        // ---- partners and loans
        $this->p3As()->post('/app/accounts/partners', ['name' => 'Rahim', 'ownership_percent' => 40, 'invested_amount' => 4000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $partner = \App\Models\Partner::first();
        $this->p3As()->post("/app/accounts/partners/{$partner->id}/transactions", ['type' => 'withdrawal', 'amount' => 800, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/loans', ['party_name' => 'Karim', 'type' => 'given', 'principal' => 1000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/loans', ['party_name' => 'City Bank', 'type' => 'taken', 'principal' => 3000, 'method' => 'bank'])->assertSessionHasNoErrors();
        $given = \App\Models\Loan::where('type', 'given')->first();
        $this->p3As()->post("/app/accounts/loans/{$given->id}/payments", ['amount' => 400, 'method' => 'cash'])->assertSessionHasNoErrors();

        // ---- payroll: an advance, then a salary that takes it back
        $this->p3As()->post("/app/employees/{$employee->id}/advances", ['amount' => 2000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->p3As()->post("/app/employees/{$employee->id}/salary", ['month' => now()->format('Y-m'), 'bonus' => 500, 'advance_deduction' => 2000, 'net_paid' => 13500, 'method' => 'cash'])->assertSessionHasNoErrors();

        // ---- ingredients bought, a dish that uses them billed at a table (service charge and VAT), some thrown away
        $this->p3As()->post('/app/purchases', ['amount' => 1200, 'method' => 'cash', 'status' => 'received', 'ingredient_id' => $chicken->id, 'qty' => 10, 'cost' => 120])->assertSessionHasNoErrors();
        Tenancy::set($this->shop->id);
        $table = RestaurantTable::create(['shop_id' => $this->shop->id, 'name' => 'T1', 'status' => 'occupied', 'qr_token' => 'tok'.uniqid()]);
        $order = TableOrder::create(['shop_id' => $this->shop->id, 'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now(), 'order_source' => 'dine_in']);
        Tenancy::clear();
        $this->p3As()->postJson("/app/restaurant/orders/{$order->id}/items", ['product_id' => $dish->id, 'qty' => 2])->assertOk();
        $this->shop->update(['vat_mode' => 'full', 'vat_rate' => 15, 'service_charge_rate' => 10]);
        $this->p3As()->post("/app/restaurant/orders/{$order->id}/bill", ['payments' => [['method' => 'bkash', 'amount' => 660]]])->assertSessionHasNoErrors(); // 600 + 10% service; 78.26 of the 600 is VAT
        $this->shop->update(['vat_mode' => 'none', 'service_charge_rate' => null]);
        $ctx['table_sale'] = \App\Models\Sale::withoutGlobalScopes()->where('table_order_id', $order->id)->firstOrFail();
        $this->p3As()->post("/app/ingredients/{$chicken->id}/waste", ['qty' => 1, 'reason' => 'spoiled'])->assertSessionHasNoErrors();

        // ---- an online order: part prepaid by bKash, the rest cash on delivery; and a second one still on its way
        $channel = SalesChannel::create(['shop_id' => $this->shop->id, 'name' => 'Page A', 'platform_type' => 'facebook', 'order_prefix' => 'FB-']);
        $courier = Courier::create(['shop_id' => $this->shop->id, 'name' => 'Pathao', 'charge_type' => 'flat', 'charge_config' => ['amount' => 60]]);
        $this->p3As()->post(route('app.onlineOrders.store'), [
            'channel_id' => $channel->id, 'customer_phone' => '01822222222', 'items' => [['product_id' => $a->id, 'qty' => 2]],
            'delivery_charge' => 60, 'paid_amount' => 100, 'paid_method' => 'bkash', 'cod_amount' => 160, 'courier_id' => $courier->id,
        ])->assertSessionHasNoErrors();
        $delivered = OnlineOrder::orderBy('id')->first();
        foreach (['confirmed', 'packed', 'handed_to_courier', 'in_transit'] as $status) {
            $this->p3As()->patch(route('app.onlineOrders.transition', $delivered->id), ['status' => $status])->assertRedirect();
        }
        $this->p3As()->post(route('app.onlineOrders.deliver', $delivered->id))->assertRedirect();
        $this->p3As()->post(route('app.couriers.settle', $courier->id), ['order_ids' => [$delivered->id], 'received_amount' => 150])->assertRedirect(); // 10 short
        $this->p3As()->post(route('app.onlineOrders.store'), [
            'channel_id' => $channel->id, 'customer_phone' => '01833333333', 'items' => [['product_id' => $b->id, 'qty' => 4]],
            'delivery_charge' => 60, 'paid_amount' => 200, 'paid_method' => 'cash', 'cod_amount' => 60, 'courier_id' => $courier->id,
        ])->assertSessionHasNoErrors(); // prepaid in cash, goods already out of the shelf, not delivered yet
        $ctx['delivered'] = $delivered;

        return $ctx;
    }

    private function vouchers(string $type, ?string $ref = null): array
    {
        Tenancy::clear();
        $book = Journal::build([$this->shop->id], self::FROM, now()->toDateString());

        return array_values(array_filter($book['vouchers'], fn ($v) => $v['type'] === $type && ($ref === null || $v['ref'] === $ref)));
    }

    /** the debit (positive) / credit (negative) a voucher put on an account */
    private function net(array $voucher, string $account): float
    {
        return round(array_sum(array_map(fn ($l) => $l['a'] === $account ? $l['dr'] - $l['cr'] : 0.0, $voucher['lines'])), 2);
    }

    // ------------------------------------------------------------------------------------------------------------------ the books

    public function test_every_voucher_balances_and_the_books_account_for_every_change_the_app_made_to_a_recorded_balance(): void
    {
        $this->boot();
        $this->runFlows();

        Tenancy::clear();
        $book = Journal::build([$this->shop->id], self::FROM, now()->toDateString());
        $this->assertNotEmpty($book['vouchers']);
        foreach ($book['vouchers'] as $v) {
            $dr = round(array_sum(array_column($v['lines'], 'dr')), 2);
            $cr = round(array_sum(array_column($v['lines'], 'cr')), 2);
            $this->assertSame($dr, $cr, "voucher {$v['ref']} ({$v['type']}) does not balance: Dr {$dr} Cr {$cr}");
        }

        $t = $this->trial();
        $this->assertSame(0, $t['unbalanced']);
        $this->assertEquals(round(array_sum(array_column($t['rows'], 'dr')), 2), round(array_sum(array_column($t['rows'], 'cr')), 2), 'total debits = total credits');

        // the heart of it: over the whole life of the shop, each position account OPENS at what the shop started with — so every movement the
        // app made to a recorded balance has a voucher, and no voucher moves a balance the app did not
        $problems = [];
        foreach (Chart::anchored() as $code) {
            $opening = (float) $this->row($t, $code)['opening'];
            $expected = (float) ($this->start[$code] ?? 0);
            if (abs($opening - $expected) > 0.005) {
                $problems[] = sprintf('%s %s: opens at %.2f, the shop started with %.2f', $code, Chart::fixed()[$code]['en'], $opening, $expected);
            }
        }
        $this->assertSame([], $problems, "the books disagree with the app's own balances:\n".implode("\n", $problems));
        $this->assertEquals(0.0, $t['plug'] - round(array_sum(array_map(fn ($c) => ($c === Chart::CASH || $c === Chart::BANK || $c === Chart::INV_GOODS || $c === Chart::INV_ING) ? ($this->start[$c] ?? 0) : 0, Chart::anchored())), 2), 'the balancing line holds exactly what the shop started with (its opening cash, bank and stock)');
    }

    public function test_the_books_net_profit_equals_the_reports_net_profit_once_the_listed_differences_are_applied(): void
    {
        $this->boot();
        $this->runFlows();

        Tenancy::clear();
        $c = Books::check([$this->shop->id], self::FROM, now()->toDateString());
        $by = array_column($c['items'], 'amount', 'key');

        $this->assertEquals(0.0, $c['unexplained'], 'ledger net '.$c['ledger_net'].' vs expected '.$c['expected'].' (Reports '.$c['reports_net'].'): '.json_encode($by));
        $this->assertEquals(-78.26, $by['vat'], 'the VAT on the table bill is the government\'s, not profit — the Reports count it as profit');
        $this->assertArrayNotHasKey('payroll', $by, 'payroll through the HR screen (13,500 paid + 2,000 advance taken back) is in the Reports profit now (2026-12-03), so it is no longer a difference');
        $this->assertEquals(-70.0, $by['unstocked'], 'the old chalan owed to the supplier bought no stock');
        $this->assertEquals(-10.0, $by['courier'], 'the courier handed over 10 less than the parcel was worth');
    }

    public function test_a_bill_on_credit_a_table_bill_and_an_online_order_are_booked_the_way_an_accountant_would(): void
    {
        $this->boot();
        $ctx = $this->runFlows();
        DB::table('sales')->where('id', $ctx['table_sale']->id)->update(['date' => now()->subDays(2)->toDateString()]);
        DB::table('sales')->where('id', OnlineOrder::orderBy('id')->first()->sale_id)->update(['date' => now()->subDays(3)->toDateString()]);

        // a bill left on credit: its own voucher, the customer owes 250, the cost of the goods leaves the stock
        [$credit] = $this->vouchers('credit-sale', $ctx['s4']->invoice_no);
        $this->assertSame(150.0, $this->net($credit, Chart::CASH));
        $this->assertSame(250.0, $this->net($credit, Chart::AR));
        $this->assertSame(-400.0, $this->net($credit, Chart::SALES_COUNTER));
        $this->assertSame(240.0, $this->net($credit, Chart::COGS));
        $this->assertSame(-240.0, $this->net($credit, Chart::INV_GOODS));
        $this->assertSame('QA Customer', $credit['lines'][array_search(Chart::AR, array_column($credit['lines'], 'a'))]['party']['name']);

        // the table bill: the service charge is not income, the VAT is owed to the government, the cost is chicken out of the kitchen
        $bill = collect($this->vouchers('sales'))->first(fn ($v) => $this->net($v, Chart::SERVICE) === -60.0 && $this->net($v, Chart::VAT) !== 0.0);
        $this->assertNotNull($bill, 'the table bill voucher');
        $this->assertSame(660.0, $this->net($bill, Chart::BANK));
        $this->assertSame(-78.26, $this->net($bill, Chart::VAT));
        $this->assertSame(-521.74, $this->net($bill, Chart::SALES_COUNTER), '600 less the 78.26 VAT inside it');
        $this->assertSame(120.0, $this->net($bill, Chart::COGS));
        $this->assertSame(-120.0, $this->net($bill, Chart::INV_ING));

        // the delivered online order: the delivery charge is a pass-through, the customer's cash-on-delivery is with the courier until it settles
        $online = collect($this->vouchers('sales'))->first(fn ($v) => $this->net($v, Chart::COD) !== 0.0);
        $this->assertNotNull($online, 'the online order voucher');
        $this->assertSame(100.0, $this->net($online, Chart::BANK));
        $this->assertSame(160.0, $this->net($online, Chart::COD));
        $this->assertSame(-60.0, $this->net($online, Chart::SERVICE));
        $this->assertSame(-200.0, $this->net($online, Chart::SALES_ONLINE));
        [$settle] = $this->vouchers('courier-settlement');
        $this->assertSame(150.0, $this->net($settle, Chart::CASH));
        $this->assertSame(10.0, $this->net($settle, Chart::COURIER_SHORT));
        $this->assertSame(-160.0, $this->net($settle, Chart::COD));

        // the second online order has not been delivered: it is not a sale, but its prepayment and the goods already out are on the books
        [$pending] = $this->vouchers('online-pending');
        $this->assertSame(200.0, $this->net($pending, Chart::CASH));
        $this->assertSame(-200.0, $this->net($pending, Chart::ONLINE_ADV));
        $this->assertSame(80.0, $this->net($pending, Chart::IN_TRANSIT));
        $this->assertSame(-80.0, $this->net($pending, Chart::INV_GOODS));
    }

    public function test_a_period_in_the_past_opens_with_the_balances_of_that_day_and_the_trial_balance_still_adds_up(): void
    {
        $this->boot();
        $this->runFlows();
        $recorded = Anchors::today([$this->shop->id]);

        // everything was done today, so yesterday's closing balance is where the shop started: today's recorded balance with every movement taken back out
        $yesterday = now()->subDay()->toDateString();
        $t = $this->trial($yesterday, $yesterday);
        foreach (Chart::anchored() as $code) {
            $this->assertEquals((float) ($this->start[$code] ?? 0), (float) $this->row($t, $code)['closing'], "closing balance of {$code} yesterday");
            $this->assertEquals((float) ($this->start[$code] ?? 0), (float) $this->row($t, $code)['opening'], "opening balance of {$code} yesterday (nothing moved)");
        }
        $this->assertSame(0, $t['vouchers']);

        // a period that starts today: it opens at the start, closes at today's recorded balance, and still adds up
        $today = $this->trial(now()->toDateString(), now()->toDateString());
        foreach (Chart::anchored() as $code) {
            $this->assertEquals((float) ($this->start[$code] ?? 0), (float) $this->row($today, $code)['opening'], "opening of {$code}");
            $this->assertEquals((float) ($recorded[$code] ?? 0), (float) $this->row($today, $code)['closing'], "closing of {$code} = what the app records now");
        }
        $this->assertEquals(round(array_sum(array_column($today['rows'], 'dr')), 2), round(array_sum(array_column($today['rows'], 'cr')), 2));

        // a period in the future: nothing has moved there, so it simply carries today's recorded balances
        $future = now()->addDays(2)->toDateString();
        $f = $this->trial($future, $future);
        foreach (Chart::anchored() as $code) {
            $this->assertEquals((float) ($recorded[$code] ?? 0), (float) $this->row($f, $code)['closing'], "closing of {$code} in the future = the recorded balance");
        }
    }

    // ------------------------------------------------------------------------------------------------------------------ the tables

    public function test_the_trial_balance_table_adds_up_and_ends_at_the_apps_own_balances(): void
    {
        $this->boot();
        $this->runFlows();
        $recorded = Anchors::today([$this->shop->id]);

        $t = $this->table('trial-balance', ['from' => self::FROM, 'to' => now()->toDateString()]);
        $total = $this->find($t['rows'], 'name', 'Total');
        $this->assertEquals($total['dr'], $total['cr'], 'period debits = credits');
        $this->assertEquals($total['open_dr'], $total['open_cr']);
        $this->assertEquals($total['close_dr'], $total['close_cr'], 'closing debits = credits');

        $cash = $this->find($t['rows'], 'name', 'Cash in hand');
        $this->assertEquals($recorded[Chart::CASH], $cash['close_dr']);
        $this->assertEquals($this->start[Chart::CASH], $cash['open_dr']);
        $bank = $this->find($t['rows'], 'name', 'Bank & mobile banking');
        $this->assertEquals($recorded[Chart::BANK], $bank['close_dr']);
        $this->assertSame('4010', $this->find($t['rows'], 'name', 'Sales — dine-in & takeaway')['code']);
    }

    public function test_the_general_ledger_of_an_account_runs_from_its_opening_to_the_balance_the_app_keeps(): void
    {
        $this->boot();
        $this->runFlows();
        $recorded = Anchors::today([$this->shop->id]);

        foreach ([Chart::CASH, Chart::BANK, Chart::AR, Chart::AP, Chart::INV_GOODS, Chart::INV_ING, Chart::IN_TRANSIT] as $code) {
            $t = $this->table('general-ledger', ['filters' => ['account' => $code], 'from' => self::FROM, 'to' => now()->toDateString()]);
            $opening = $t['rows'][0];
            $closing = $this->find($t['rows'], 'memo', 'Totals and closing balance');
            $this->assertEquals((float) ($this->start[$code] ?? 0), (float) $opening['balance'], "{$code} opens at the start");
            $this->assertEquals((float) ($recorded[$code] ?? 0), (float) $closing['balance'], "{$code} closes at what the app records");
            // and the running balance of the last line is the closing balance
            $lines = array_values(array_filter($t['rows'], fn ($r) => isset($r['date'])));
            if ($lines) {
                $this->assertEquals((float) $closing['balance'], (float) end($lines)['balance']);
            }
        }
    }

    public function test_the_cash_book_and_bank_book_are_the_drawer_and_the_bank(): void
    {
        $this->boot();
        $this->runFlows();
        $shop = DB::table('shops')->where('id', $this->shop->id)->first();

        $cash = $this->table('cash-book', ['filters' => ['book' => 'cash'], 'from' => self::FROM, 'to' => now()->toDateString()]);
        $this->assertEquals((float) $shop->cash_balance, (float) $this->find($cash['rows'], 'memo', 'Totals and closing balance')['balance']);
        $this->assertEquals(30000.0, (float) $cash['rows'][0]['balance'], 'the drawer opened with 30,000');
        $bank = $this->table('cash-book', ['filters' => ['book' => 'bank'], 'from' => self::FROM, 'to' => now()->toDateString()]);
        $this->assertEquals((float) $shop->bank_balance, (float) $this->find($bank['rows'], 'memo', 'Totals and closing balance')['balance']);
        $this->assertEquals(2000.0, (float) $bank['rows'][0]['balance']);
    }

    public function test_the_cash_flow_adds_the_period_to_the_opening_and_ends_at_cash_plus_bank(): void
    {
        $this->boot();
        $this->runFlows();
        $shop = DB::table('shops')->where('id', $this->shop->id)->first();

        $f = $this->table('cash-flow', ['from' => self::FROM, 'to' => now()->toDateString()]);
        $open = $this->find($f['rows'], 'line', 'Opening balance');
        $net = $this->find($f['rows'], 'line', 'Net change in the period');
        $close = $this->find($f['rows'], 'line', 'Closing balance');
        $this->assertEquals(32000.0, $open['total']);
        $this->assertEquals($open['cash'] + $net['cash'], $close['cash']);
        $this->assertEquals($open['bank'] + $net['bank'], $close['bank']);
        $this->assertEquals((float) $shop->cash_balance, $close['cash']);
        $this->assertEquals((float) $shop->bank_balance, $close['bank']);
        $this->assertEquals($close['cash'] + $close['bank'], $close['total']);
        // the owner's money is its own section, apart from running the business
        $this->find($f['rows'], 'line', 'Net from owner, partners and loans');
        $this->find($f['rows'], 'line', 'Owner put money in');
        $this->find($f['rows'], 'line', 'Moved between cash and bank (net zero)');
    }

    public function test_the_customer_and_supplier_ledgers_end_at_what_is_owed(): void
    {
        $this->boot();
        $ctx = $this->runFlows();
        $customer = DB::table('customers')->find($ctx['customer']->id);
        $supplier = DB::table('suppliers')->find($ctx['supplier']->id);

        $c = $this->table('customer-ledger', ['filters' => ['party' => 'c:'.$customer->id], 'from' => self::FROM, 'to' => now()->toDateString()]);
        $this->assertEquals(0.0, (float) $c['rows'][0]['balance'], 'he owed nothing at the start');
        $this->assertEquals((float) $customer->due, (float) $this->find($c['rows'], 'memo', 'Totals and closing balance')['balance'], 'it ends at his recorded due');
        $this->assertEquals(100.0, (float) $customer->due, '250 on credit, 100 + 50 paid back');
        $this->assertCount(3, array_filter($c['rows'], fn ($r) => isset($r['date'])), 'the credit bill and the two collections');

        $s = $this->table('supplier-ledger', ['filters' => ['party' => 's:'.$supplier->id], 'from' => self::FROM, 'to' => now()->toDateString()]);
        $this->assertEquals(0.0, (float) $s['rows'][0]['balance']);
        $this->assertEquals((float) $supplier->payable, (float) $this->find($s['rows'], 'memo', 'Totals and closing balance')['balance'], 'it ends at what is recorded as owed');
        $this->assertEquals(220.0, (float) $supplier->payable, '400 bought on credit + 70 old due − 150 paid − 100 goods sent back');

        // each ledger offers the people who have a balance or moved
        $opts = collect($c['def']['filters'][0]['options'])->pluck('value')->all();
        $this->assertContains('c:'.$customer->id, $opts);
    }

    public function test_the_books_check_table_says_nothing_is_unexplained_and_lists_every_reason_it_can_differ(): void
    {
        $this->boot();
        $this->runFlows();

        $t = $this->table('books-check', ['from' => self::FROM, 'to' => now()->toDateString()]);
        $this->assertEquals(0.0, (float) $this->find($t['rows'], 'line', 'Unexplained difference (must be 0)')['amount']);
        $this->assertStringContainsString('not balanced: 0', $this->en(collect($t['rows'])->last()['line']));
        $reports = (float) $this->find($t['rows'], 'line', 'Net profit on the Reports page')['amount'];
        $books = (float) $this->find($t['rows'], 'line', 'Net profit in the books (income − costs)')['amount'];
        $this->assertNotEquals($reports, $books, 'VAT, the old chalan and the courier shortage really do make them differ');
        $this->assertEqualsWithDelta($reports - 78.26 - 70 - 10, $books, 0.01);
    }

    public function test_the_journal_lists_balanced_vouchers_and_filters_by_type(): void
    {
        $this->boot();
        $this->runFlows();

        $j = $this->table('journal-entries', ['from' => self::FROM, 'to' => now()->toDateString()]);
        $heads = count(array_filter($j['rows'], fn ($r) => ($r['_kind'] ?? '') === 'head'));
        $total = $this->find($j['rows'], 'desc', 'Total ('.$heads.' vouchers)');
        $this->assertEquals($total['debit'], $total['credit'], 'every debit has its credit');
        $this->assertGreaterThan(20, count($j['rows']));

        $only = $this->table('journal-entries', ['from' => self::FROM, 'to' => now()->toDateString(), 'filters' => ['type' => 'expense']]);
        $expenseHeads = array_values(array_filter($only['rows'], fn ($r) => ($r['_kind'] ?? '') === 'head'));
        $this->assertCount(2, $expenseHeads, 'tea and the internet bill');
        $this->assertEquals(100.0, $this->find($only['rows'], 'desc', 'Total (2 vouchers)')['debit']);
    }

    public function test_the_chart_of_accounts_shows_what_the_app_keeps_today_and_what_is_not_in_the_books_yet(): void
    {
        $this->boot();
        $this->runFlows();
        $recorded = Anchors::today([$this->shop->id]);

        $c = $this->table('chart-of-accounts');
        $cash = $this->find($c['rows'], 'name', 'Cash in hand');
        $this->assertSame('1010', $cash['code']);
        $this->assertSame('Debit', $this->en($cash['side']));
        $this->assertEquals($recorded[Chart::CASH], $cash['balance']);
        $this->assertSame('Credit', $this->en($this->find($c['rows'], 'name', 'Payable to suppliers')['side']));
        $this->assertNull($this->find($c['rows'], 'name', 'Sales — dine-in & takeaway')['balance'], 'sales is activity of a period, not a position');
        $this->find($c['rows'], 'name', 'Not in these books yet');
        $this->assertNotEmpty(array_filter($c['rows'], fn ($r) => str_contains($this->en($r['name'] ?? ''), 'Rentals, instalment plans')));
    }

    // ------------------------------------------------------------------------------------------------------------------ who may see them

    public function test_the_books_are_for_shops_with_the_feature_and_people_with_the_accounts_permission_only(): void
    {
        $this->boot();
        $this->runFlows();
        $keys = ['chart-of-accounts', 'journal-entries', 'general-ledger', 'trial-balance', 'cash-book', 'cash-flow', 'customer-ledger', 'supplier-ledger', 'books-check'];

        foreach ($keys as $key) {
            $this->table($key); // opens (the table() helper asserts 200)
        }
        $listed = fn ($user = null) => collect($this->actingAs($user ?? $this->owner, 'web')->get('/app/tables')->original->getData()['page']['props']['tables'])->where('group', 'books')->pluck('key')->sort()->values()->all();
        $this->assertSame(collect($keys)->sort()->values()->all(), $listed(), 'the hub lists the nine books tables in a group of their own');

        // a staff member without the permission
        $staff = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955555555', 'password' => 'password', 'role' => 'staff', 'lang' => 'bn', 'permissions' => ['pos']]);
        foreach ($keys as $key) {
            $this->table($key, [], $staff, false)->assertForbidden();
        }

        // a shop that was never given the feature
        $this->shop->features()->detach(\App\Models\Feature::where('key', 'accounting_ledger')->value('id'));
        Tenancy::clear();
        Tenancy::forgetShopCache();
        foreach ($keys as $key) {
            $this->table($key, [], null, false)->assertForbidden();
        }
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->assertSame([], $listed(), 'and offers none of them to a shop without the feature');
    }

    public function test_one_business_never_sees_another_businesses_books(): void
    {
        $this->boot();
        $this->runFlows();
        $mine = $this->trial();

        [$other, $otherOwner] = $this->createShopWithOwner(['cash_balance' => 777]);
        $this->grantFeature($other, 'accounting_ledger');
        $this->grantFeature($other, 'accounts');
        $this->grantFeature($other, 'expenses');
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($otherOwner, 'web')->post('/app/expenses', ['amount' => 555, 'method' => 'cash', 'memo' => 'theirs'])->assertSessionHasNoErrors();

        $theirs = $this->table('trial-balance', ['from' => self::FROM, 'to' => now()->toDateString()], $otherOwner);
        $this->assertEquals(777 - 555, $this->find($theirs['rows'], 'name', 'Cash in hand')['close_dr'], 'only their own cash');
        $this->assertNull(collect($theirs['rows'])->first(fn ($r) => $this->en($r['name'] ?? '') === 'Sales — dine-in & takeaway'), 'none of my sales');

        // and mine did not move
        $again = $this->trial();
        $this->assertEquals($mine['rows'], $again['rows']);
        $j = $this->table('journal-entries', ['from' => self::FROM, 'to' => now()->toDateString()]);
        $this->assertEmpty(array_filter($j['rows'], fn ($r) => str_contains($this->en($r['desc'] ?? ''), 'theirs')));
    }

    public function test_the_trial_balance_exports_to_csv(): void
    {
        $this->boot();
        $this->runFlows();
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($this->owner, 'web')->get('/app/tables/trial-balance?from='.self::FROM.'&to='.now()->toDateString().'&export=csv');
        $r->assertOk();
        $csv = $r->getContent();
        $this->assertStringContainsString('1010', $csv);
        $this->assertGreaterThan(10, substr_count($csv, "\n"));
    }

    public function test_a_very_long_range_is_held_to_two_years_and_a_garbage_date_never_breaks_the_page(): void
    {
        $this->boot();
        $this->runFlows();

        $wide = $this->table('trial-balance', ['from' => '1990-01-01', 'to' => now()->toDateString()]);
        $this->assertSame(now()->subDays(731)->toDateString(), $wide['state']['from'], 'two years back from the end date, and the screen says so');
        $this->assertSame(now()->toDateString(), $wide['state']['to']);

        $this->table('trial-balance', ['from' => 'not-a-date', 'to' => 'also-not']); // opens (200), on this month so far
        $this->table('general-ledger', ['to' => '31/31/2026']);

        // the default is this month so far
        $default = $this->table('cash-flow');
        $this->assertSame(now()->startOfMonth()->toDateString(), $default['state']['from']);
        $this->assertSame(now()->toDateString(), $default['state']['to']);
    }
}
