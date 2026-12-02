<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Receivables, payables, supplier payments and the daily cash closing: tables over the app's own saved records. They agree with the
 * Balance Sheet / Accounts page, and every row comes from a real flow (a due sale, a supplier payment, a shift opened and closed).
 */
class AccountingLedgerTablesTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private function table(string $key, array $query = [], $user = null): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($user ?? $this->owner, 'web')->get('/app/tables/'.$key.($query ? '?'.http_build_query($query) : ''));
        $r->assertOk();

        return $r->original->getData()['page']['props'];
    }

    private function line(array $rows, string $en): array
    {
        $found = collect($rows)->first(fn ($x) => (is_array($x['line'] ?? null) ? ($x['line']['en'] ?? null) : ($x['line'] ?? null)) === $en);
        $this->assertNotNull($found, "no line '{$en}'");

        return $found;
    }

    public function test_receivables_list_only_customers_who_owe_biggest_first_and_equal_the_balance_sheet(): void
    {
        $this->p3Boot(['reports', 'due']);
        $karim = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Karim', 'phone' => '01711111111', 'due' => 1200, 'total_spent' => 5000]);
        $rahim = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Rahim', 'phone' => '01722222222', 'due' => 300]);
        Customer::create(['shop_id' => $this->shop->id, 'name' => 'Settled', 'phone' => '01733333333', 'due' => 0]);
        $gone = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Deleted', 'phone' => '01744444444', 'due' => 999]);
        $gone->delete(); // a soft-deleted customer is not a receivable
        DB::table('payments')->insert(['shop_id' => $this->shop->id, 'customer_id' => $karim->id, 'amount' => 200, 'method' => 'cash', 'date' => '2026-11-20', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payments')->insert(['shop_id' => $this->shop->id, 'customer_id' => $karim->id, 'amount' => 100, 'method' => 'cash', 'date' => '2026-11-28', 'created_at' => now(), 'updated_at' => now()]);
        // a later payment that was voided: the original row is stamped voided and a negative compensating row is written — neither is a payment he made
        $voided = DB::table('payments')->insertGetId(['shop_id' => $this->shop->id, 'customer_id' => $karim->id, 'amount' => 500, 'method' => 'cash', 'date' => '2026-11-30', 'voided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payments')->insert(['shop_id' => $this->shop->id, 'customer_id' => $karim->id, 'amount' => -500, 'method' => 'cash', 'date' => '2026-12-01', 'void_of_payment_id' => $voided, 'created_at' => now(), 'updated_at' => now()]);

        $t = $this->table('receivables');
        $this->assertSame(['Karim', 'Rahim'], array_column($t['rows'], 'name'));
        $this->assertEquals(1500, $t['summary']['due']);
        $this->assertSame('2026-11-28', $t['rows'][0]['last_payment'], 'the latest of his payments');
        $this->assertNull($t['rows'][1]['last_payment']);
        $this->assertSame(['Rahim'], array_column($this->table('receivables', ['q' => '0172222'])['rows'], 'name'));
        $this->assertSame(['Rahim', 'Karim'], array_column($this->table('receivables', ['sort' => 'due', 'dir' => 'asc'])['rows'], 'name'));

        // the total is the Balance Sheet's "owed by customers"
        $this->assertEquals($t['summary']['due'], $this->line($this->table('balance-sheet')['rows'], 'Owed by customers')['amount']);
    }

    public function test_receivables_cover_the_whole_business_and_never_another_business(): void
    {
        $this->p3Boot(['reports', 'due']);
        [$branch] = $this->createShopWithOwner(['parent_shop_id' => $this->shop->id]);
        Customer::create(['shop_id' => $branch->id, 'name' => 'Branch customer', 'phone' => '01755555555', 'due' => 70]);
        [$stranger] = $this->createShopWithOwner();
        Customer::create(['shop_id' => $stranger->id, 'name' => 'Stranger', 'phone' => '01766666666', 'due' => 8888]);

        $names = array_column($this->table('receivables')['rows'], 'name');
        $this->assertSame(['Branch customer'], $names, 'a customer of any branch is the whole business\'s customer; another business\'s is nobody\'s here');
    }

    public function test_payables_list_suppliers_we_owe_with_what_was_bought_and_last_paid(): void
    {
        $this->p3Boot(['reports']);
        $poultry = $this->p3Supplier('Poultry House', 800);
        $veg = $this->p3Supplier('Veg Mart', 150);
        $this->p3Supplier('Settled Co', 0);
        DB::table('purchases')->insert([
            ['shop_id' => $this->shop->id, 'supplier' => 'Poultry House', 'supplier_id' => $poultry->id, 'amount' => 1500, 'method' => 'cash', 'status' => 'received', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()],
            ['shop_id' => $this->shop->id, 'supplier' => 'Poultry House', 'supplier_id' => $poultry->id, 'amount' => 800, 'method' => 'credit', 'status' => 'received', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()],
            ['shop_id' => $this->shop->id, 'supplier' => 'Poultry House', 'supplier_id' => $poultry->id, 'amount' => 5000, 'method' => 'credit', 'status' => 'pending', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('supplier_payments')->insert(['shop_id' => $this->shop->id, 'supplier_id' => $poultry->id, 'amount' => 500, 'payable_before' => 1300, 'payable_after' => 800, 'method' => 'cash', 'date' => '2026-11-25', 'created_at' => now(), 'updated_at' => now()]);

        $t = $this->table('payables');
        $this->assertSame(['Poultry House', 'Veg Mart'], array_column($t['rows'], 'name'));
        $this->assertEquals(950, $t['summary']['payable']);
        $this->assertEquals(2300, $t['rows'][0]['bought'], 'only goods actually received count — the pending order does not');
        $this->assertSame('2026-11-25', $t['rows'][0]['last_payment']);
        $this->assertEquals(500, $t['rows'][0]['last_paid']);
        $this->assertNull($t['rows'][1]['last_payment']);
        $this->assertEquals(950, $this->line($this->table('balance-sheet')['rows'], 'Owed to suppliers')['amount']);
        $this->assertNotNull($veg);
    }

    public function test_supplier_payments_show_what_the_payment_screen_recorded(): void
    {
        $this->p3Boot(['reports']);
        $poultry = $this->p3Supplier('Poultry House', 1000);
        $veg = $this->p3Supplier('Veg Mart', 400);
        $this->p3As()->post("/app/suppliers/{$poultry->id}/payments", ['amount' => 300, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->p3As()->post("/app/suppliers/{$poultry->id}/payments", ['amount' => 200, 'method' => 'bkash'])->assertSessionHasNoErrors();
        $this->p3As()->post("/app/suppliers/{$veg->id}/payments", ['amount' => 100, 'method' => 'cash'])->assertSessionHasNoErrors();

        $t = $this->table('supplier-payments');
        $this->assertCount(3, $t['rows']);
        $this->assertEquals(600, $t['summary']['amount']);
        $bkash = collect($t['rows'])->firstWhere('amount', 200.0);
        $this->assertSame('Poultry House', $bkash['supplier']);
        $this->assertEquals(700, $bkash['before'], 'the balance before this payment (after the first one)');
        $this->assertEquals(500, $bkash['after']);
        $this->assertSame('blue', $bkash['method']['badge']);

        $this->assertCount(2, $this->table('supplier-payments', ['filters' => ['supplier' => (string) $poultry->id]])['rows']);
        $this->assertCount(1, $this->table('supplier-payments', ['filters' => ['method' => 'bank']])['rows'], 'the mobile-banking payment');
        $this->assertCount(2, $this->table('supplier-payments', ['filters' => ['method' => 'cash']])['rows']);
        $this->assertSame([300.0, 200.0, 100.0], array_column($this->table('supplier-payments', ['sort' => 'amount', 'dir' => 'desc'])['rows'], 'amount'));
        $this->assertSame(['Veg Mart'], array_unique(array_column($this->table('supplier-payments', ['q' => 'Veg'])['rows'], 'supplier')));

        // the payables table now shows what is left
        $this->assertEquals(800, $this->table('payables')['summary']['payable'], 'Poultry 1000 − 300 − 200 = 500, Veg 400 − 100 = 300');
    }

    public function test_cash_closing_lists_every_shift_with_what_should_be_in_the_drawer_and_the_difference(): void
    {
        $this->p3Boot(['reports']);
        $p = $this->p3Product('Burger', 60, 100, 100);

        // shift 1: opens with 1,000, sells 300 in cash, the cashier counts 1,300 — matches
        $this->p3As()->post('/app/work-period/open', ['opening_cash' => 1000])->assertSessionHasNoErrors();
        $this->p3Sell([['product_id' => $p->id, 'qty' => 3]], [['method' => 'cash', 'amount' => 300]]);
        $id1 = (int) DB::table('work_periods')->max('id');
        $this->p3As()->post("/app/work-period/{$id1}/close", ['closing_cash' => 1300])->assertSessionHasNoErrors();

        // shift 2: opens with 1,300, sells 200, counts only 1,450 — short by 50
        $this->p3As()->post('/app/work-period/open', ['opening_cash' => 1300])->assertSessionHasNoErrors();
        $this->p3Sell([['product_id' => $p->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $id2 = (int) DB::table('work_periods')->max('id');
        $this->p3As()->post("/app/work-period/{$id2}/close", ['closing_cash' => 1450])->assertSessionHasNoErrors();

        // shift 3 is still open
        $this->p3As()->post('/app/work-period/open', ['opening_cash' => 1450])->assertSessionHasNoErrors();

        $t = $this->table('cash-closing');
        $this->assertCount(3, $t['rows']);
        $byId = collect($t['rows'])->keyBy('_id');

        $one = $byId[$id1];
        $this->assertEquals(1000, $one['opening']);
        $this->assertEquals(300, $one['moved'], 'the app\'s cash record moved by the 300 sale');
        $this->assertEquals(1300, $one['expected']);
        $this->assertEquals(1300, $one['counted']);
        $this->assertEquals(0, $one['variance']);
        $this->assertSame('green', $one['result']['badge']);

        $two = $byId[$id2];
        $this->assertEquals(200, $two['moved']);
        $this->assertEquals(1500, $two['expected']);
        $this->assertEquals(1450, $two['counted']);
        $this->assertEquals(-50, $two['variance']);
        $this->assertSame('red', $two['result']['badge']);

        $open = collect($t['rows'])->first(fn ($r) => $r['result']['badge'] === 'blue');
        $this->assertNotNull($open, 'the shift still running');
        $this->assertNull($open['counted']);

        $this->assertEquals(-50, $t['summary']['variance']);
        $this->assertCount(1, $this->table('cash-closing', ['filters' => ['result' => 'short']])['rows']);
        $this->assertCount(1, $this->table('cash-closing', ['filters' => ['result' => 'matched']])['rows']);
        $this->assertCount(1, $this->table('cash-closing', ['filters' => ['result' => 'open']])['rows']);
        $this->assertCount(0, $this->table('cash-closing', ['filters' => ['result' => 'over']])['rows']);

        // what the owner sees on the shifts screen is the same shortage
        $this->assertEquals(-50, (float) DB::table('work_periods')->where('id', $id2)->value('variance'));

        // owner only
        Tenancy::set($this->shop->id);
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955555552', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos', 'reports'], 'lang' => 'bn']);
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($cashier, 'web')->get('/app/tables/cash-closing')->assertStatus(403);
    }

    public function test_the_cash_ledger_lists_the_manual_entries_the_cash_screen_recorded(): void
    {
        $this->p3Boot(['reports']);
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'deposit', 'amount' => 5000, 'note' => 'owner capital'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'withdraw', 'amount' => 1000, 'note' => 'owner draw'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'cash_to_bank', 'amount' => 2000, 'from_label' => 'Drawer', 'to_label' => 'City Bank'])->assertSessionHasNoErrors();

        $t = $this->table('cash-ledger');
        $this->assertCount(3, $t['rows']);
        $this->assertEquals(8000, $t['summary']['amount']);
        $this->assertSame(['green', 'red', 'blue'], collect($t['rows'])->sortBy('_id')->pluck('type.badge')->values()->all());
        $transfer = collect($t['rows'])->firstWhere('amount', 2000.0);
        $this->assertSame('Drawer', $transfer['from']);
        $this->assertSame('City Bank', $transfer['to']);

        $this->assertCount(1, $this->table('cash-ledger', ['filters' => ['type' => 'withdraw']])['rows']);
        $this->assertSame(['owner capital'], array_column($this->table('cash-ledger', ['q' => 'capital'])['rows'], 'note'));
        $this->assertSame([5000.0, 2000.0, 1000.0], array_column($this->table('cash-ledger', ['sort' => 'amount', 'dir' => 'desc'])['rows'], 'amount'));

        // and the recorded balances moved exactly as those entries say (10,000 + 5,000 − 1,000 − 2,000 in the drawer, 2,000 in the bank)
        $this->assertEquals(12000, (float) DB::table('shops')->where('id', $this->shop->id)->value('cash_balance'));
        $this->assertEquals(2000, (float) DB::table('shops')->where('id', $this->shop->id)->value('bank_balance'));
    }

    public function test_the_new_tables_export_and_never_show_another_shops_rows(): void
    {
        $this->p3Boot(['reports', 'due']);
        $this->p3Supplier('Mine', 100);
        [$other, $otherOwner] = $this->createShopWithOwner();
        foreach (['reports', 'suppliers', 'purchases'] as $f) {
            $this->grantFeature($other, $f);
        }
        Tenancy::set($other->id);
        Supplier::create(['shop_id' => $other->id, 'name' => 'Theirs', 'payable' => 9999]);
        DB::table('supplier_payments')->insert(['shop_id' => $other->id, 'supplier_id' => Supplier::withoutGlobalScopes()->where('name', 'Theirs')->value('id'), 'amount' => 77, 'method' => 'cash', 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        Tenancy::clear();

        $this->assertSame(['Mine'], array_column($this->table('payables')['rows'], 'name'));
        $this->assertSame([], $this->table('supplier-payments')['rows']);
        foreach (['receivables', 'payables', 'supplier-payments', 'cash-closing'] as $k) {
            Tenancy::clear();
            Tenancy::forgetShopCache();
            $this->actingAs($this->owner, 'web')->get('/app/tables/'.$k.'?export=csv')->assertOk();
            $this->actingAs($this->owner, 'web')->get('/app/tables/'.$k.'?export=xlsx')->assertOk();
        }
        $this->assertSame(['Theirs'], array_column($this->table('payables', [], $otherOwner)['rows'], 'name'));
    }
}
