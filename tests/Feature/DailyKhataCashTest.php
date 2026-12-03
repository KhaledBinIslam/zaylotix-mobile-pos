<?php

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\User;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * The Daily Khata's cash side: what is in the till now, what was spent, what the owner or a partner took out. Its promises:
 * the cash figure is the app's real cash balance (so it is the very number the Accounts page and the cash ledger show), a withdrawal
 * is counted exactly once and only when it left the CASH drawer, it never touches profit, and none of it leaks to a shop or a user
 * that may not see it.
 */
class DailyKhataCashTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    /** the props the page receives, read from the real response */
    private function khata(string $query = ''): array
    {
        $props = [];
        $this->p3As()->get('/app/daily-khata'.$query)->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function cashNow(): float
    {
        return (float) DB::table('shops')->where('id', $this->shop->id)->value('cash_balance');
    }

    public function test_the_cash_figure_follows_every_cash_movement_and_is_the_number_the_accounts_page_and_the_ledger_show(): void
    {
        $this->p3Boot(['reports', 'expenses', 'partners']);
        $p = $this->p3Product('Shoe', 60, 100, 100);
        $today = now()->toDateString();

        $this->p3Sell([['product_id' => $p->id, 'qty' => 3]], [['method' => 'cash', 'amount' => 300]]);            // +300
        $this->p3As()->post('/app/expenses', ['amount' => 70, 'method' => 'cash', 'memo' => 'tea', 'date' => $today])->assertSessionHasNoErrors(); // -70
        $this->p3As()->post('/app/expenses', ['amount' => 40, 'method' => 'bank', 'memo' => 'net bill', 'date' => $today])->assertSessionHasNoErrors(); // bank: cash untouched
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'withdraw', 'amount' => 500, 'note' => 'home expenses'])->assertSessionHasNoErrors(); // -500
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'deposit', 'amount' => 1000])->assertSessionHasNoErrors();                          // +1000 (not a withdrawal)
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'cash_to_bank', 'amount' => 300])->assertSessionHasNoErrors();                      // -300 (moved, not taken)
        $partner = Partner::create(['shop_id' => $this->shop->id, 'name' => 'Rahim', 'ownership_percent' => 50, 'joined_date' => now()->toDateString()]);
        $this->p3As()->post("/app/accounts/partners/{$partner->id}/transactions", ['type' => 'withdrawal', 'amount' => 200, 'method' => 'cash'])->assertSessionHasNoErrors(); // -200
        $this->p3As()->post("/app/accounts/partners/{$partner->id}/transactions", ['type' => 'withdrawal', 'amount' => 150, 'method' => 'bank'])->assertSessionHasNoErrors(); // bank: not cash

        // 10000 + 300 - 70 - 500 + 1000 - 300 - 200 = 10230 — read raw, never through the code under test
        $this->assertEqualsWithDelta(10230.0, $this->cashNow(), 0.001);

        $props = $this->khata();
        $this->assertEqualsWithDelta($this->cashNow(), $props['cashBox']['cash'], 0.001, 'cash in hand on the khata = the real cash balance');
        $this->assertEqualsWithDelta((float) DB::table('shops')->where('id', $this->shop->id)->value('bank_balance'), $props['cashBox']['bank'], 0.001);

        // the same number on the two other screens that show it
        $this->p3As()->get('/app/accounts')->assertOk()->assertInertia(fn ($page) => $page->where('cash', fn ($v) => abs($v - $props['cashBox']['cash']) < 0.001));
        $this->p3As()->get('/app/accounts/ledger')->assertOk()->assertInertia(fn ($page) => $page->where('cash', fn ($v) => abs($v - $props['cashBox']['cash']) < 0.001));

        // taken out = the 500 withdrawal + the partner's 200 from cash. NOT the deposit, NOT the cash→bank move, NOT the bank-paid partner draw, NOT an expense.
        $this->assertEqualsWithDelta(700.0, $props['khata']['totals']['withdraw'], 0.001);
        $this->assertEqualsWithDelta(700.0, $props['khata']['rows'][0]['withdraw'], 0.001);
        $this->assertSame($today, $props['khata']['rows'][0]['date']);

        $who = collect($props['cashBox']['entries']);
        $this->assertCount(2, $who);
        $this->assertEqualsWithDelta(500.0, (float) $who->firstWhere('partner', false)['amount'], 0.001);
        $this->assertSame('home expenses', $who->firstWhere('partner', false)['note']);
        $this->assertSame('Owner', $who->firstWhere('partner', false)['by']);
        $this->assertSame('Rahim', $who->firstWhere('partner', true)['by']);

        // money taken out is the owner's own use, not a business expense: profit is exactly what Reports says, withdrawals or not
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $range = Reports::rangeStats($today, $today);
        $this->assertEqualsWithDelta(round($range['net'], 2), $props['khata']['totals']['net'], 0.001);
        // the expense figure is still the expense screens' own total — the cash one (70) and the bank one (40) together
        $this->assertEqualsWithDelta(110.0, $props['khata']['totals']['expense'], 0.001);
    }

    public function test_withdrawals_are_counted_on_their_own_day_and_only_inside_the_range(): void
    {
        $this->p3Boot(['reports']);
        $now = now();
        $row = fn (string $date, float $amount, string $type = 'withdraw') => DB::table('cash_transactions')->insert([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'type' => $type, 'amount' => $amount, 'date' => $date, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $row($now->copy()->subDays(2)->toDateString(), 120);
        $row($now->copy()->subDays(2)->toDateString(), 80);
        $row($now->toDateString(), 50);
        $row($now->copy()->subDays(20)->toDateString(), 999);      // outside the 7-day range
        $row($now->copy()->subDays(1)->toDateString(), 777, 'deposit'); // a deposit is not a withdrawal

        $props = $this->khata('?range=week');
        $byDate = collect($props['khata']['rows'])->pluck('withdraw', 'date');
        $this->assertEqualsWithDelta(200.0, $byDate[$now->copy()->subDays(2)->toDateString()], 0.001);
        $this->assertEqualsWithDelta(50.0, $byDate[$now->toDateString()], 0.001);
        $this->assertEqualsWithDelta(0.0, $byDate[$now->copy()->subDays(1)->toDateString()], 0.001);
        $this->assertEqualsWithDelta(250.0, $props['khata']['totals']['withdraw'], 0.001);
        $this->assertEqualsWithDelta(array_sum($byDate->all()), $props['khata']['totals']['withdraw'], 0.001, 'the rows add up to the total');
        $this->assertCount(3, $props['cashBox']['entries']);
        $this->assertSame($now->toDateString(), $props['cashBox']['entries'][0]['date'], 'newest first');
    }

    public function test_another_shops_cash_and_withdrawals_never_show(): void
    {
        $this->p3Boot(['reports']);
        [$other, $otherOwner] = $this->createShopWithOwner(['cash_balance' => 777777]);
        $this->grantFeature($other, 'accounts');
        $this->grantFeature($other, 'reports');
        $now = now();
        DB::table('cash_transactions')->insert(['shop_id' => $other->id, 'user_id' => $otherOwner->id, 'type' => 'withdraw', 'amount' => 4242, 'date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);

        $props = $this->khata();
        $this->assertEqualsWithDelta(10000.0, $props['cashBox']['cash'], 0.001);
        $this->assertEqualsWithDelta(0.0, $props['khata']['totals']['withdraw'], 0.001);
        $this->assertSame([], $props['cashBox']['entries']);

        // and asking for the other shop's branch id by hand shows nothing of it either
        $forged = $this->khata('?branch='.$other->id);
        $this->assertEqualsWithDelta(10000.0, $forged['cashBox']['cash'], 0.001);
    }

    public function test_only_someone_who_may_open_accounts_sees_the_cash_side(): void
    {
        $this->p3Boot(['reports']);
        $now = now();
        DB::table('cash_transactions')->insert(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'type' => 'withdraw', 'amount' => 321, 'date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);

        $reportsOnly = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955500001', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['reports'], 'lang' => 'bn']);
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($reportsOnly, 'web')->get('/app/daily-khata')->assertOk()->assertInertia(function ($page) {
            $props = $page->toArray()['props'];
            $this->assertNull($props['cashBox'], 'no cash figure without the accounts permission');
            $this->assertArrayNotHasKey('withdraw', $props['khata']['totals']);
            $this->assertArrayNotHasKey('withdraw', $props['khata']['rows'][0]);
        });

        $withAccounts = User::create(['shop_id' => $this->shop->id, 'name' => 'Accountant', 'phone' => '01955500002', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['reports', 'accounts'], 'lang' => 'bn']);
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($withAccounts, 'web')->get('/app/daily-khata')->assertOk()->assertInertia(function ($page) {
            $props = $page->toArray()['props'];
            $this->assertEqualsWithDelta(10000.0, $props['cashBox']['cash'], 0.001);
            $this->assertEqualsWithDelta(321.0, $props['khata']['totals']['withdraw'], 0.001);
            $this->assertFalse($props['cashBox']['can_expense'], 'the expense shortcut needs the expenses permission too');
        });
    }

    public function test_a_shop_without_the_accounts_feature_gets_the_khata_as_it_always_was(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['cash_balance' => 5000]);
        $this->grantFeature($shop, 'reports');

        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($owner, 'web')->get('/app/daily-khata')->assertOk()->assertInertia(function ($page) {
            $props = $page->toArray()['props'];
            $this->assertNull($props['cashBox']);
            $this->assertArrayNotHasKey('withdraw', $props['khata']['totals']);
        });
    }

    public function test_all_branches_together_sum_every_branchs_cash_and_name_the_branch_in_the_list(): void
    {
        $this->p3Boot(['reports']);
        [$branch] = $this->createShopWithOwner(['parent_shop_id' => $this->shop->id, 'name' => 'Branch Two', 'cash_balance' => 2500, 'bank_balance' => 100]);
        $now = now();
        DB::table('cash_transactions')->insert(['shop_id' => $branch->id, 'user_id' => $this->owner->id, 'type' => 'withdraw', 'amount' => 90, 'date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('cash_transactions')->insert(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'type' => 'withdraw', 'amount' => 10, 'date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);

        $props = $this->khata('?branch=all');
        $this->assertEqualsWithDelta(12500.0, $props['cashBox']['cash'], 0.001);
        $this->assertEqualsWithDelta(100.0, $props['cashBox']['bank'], 0.001);
        $this->assertEqualsWithDelta(100.0, $props['khata']['totals']['withdraw'], 0.001);
        $this->assertEqualsCanonicalizing(['Branch Two', $this->shop->name], array_column($props['cashBox']['entries'], 'branch'));

        // one branch alone
        $one = $this->khata('?branch='.$branch->id);
        $this->assertEqualsWithDelta(2500.0, $one['cashBox']['cash'], 0.001);
        $this->assertEqualsWithDelta(90.0, $one['khata']['totals']['withdraw'], 0.001);
    }

    /** the screen refreshes itself by asking for just these two props — they must be enough, and nothing else may be needed */
    public function test_a_live_refresh_of_just_the_khata_and_the_cash_box_carries_the_new_figures(): void
    {
        $this->p3Boot(['reports']);
        $this->p3As()->get('/app/daily-khata')->assertOk()->assertInertia(fn ($page) => $page
            ->where('cashBox.cash', fn ($v) => abs($v - 10000) < 0.001)
            ->reloadOnly(['khata', 'cashBox'], fn ($reload) => $reload->where('cashBox.cash', fn ($v) => abs($v - 10000) < 0.001)->has('khata.totals.withdraw')));

        // somebody on another device writes a withdrawal…
        $this->p3As()->post('/app/accounts/ledger', ['type' => 'withdraw', 'amount' => 250, 'note' => 'from the phone'])->assertSessionHasNoErrors();

        // …and the very next refresh has it, in the cash AND in the khata AND in the list
        $this->p3As()->get('/app/daily-khata')->assertOk()->assertInertia(fn ($page) => $page
            ->reloadOnly(['khata', 'cashBox'], fn ($reload) => $reload
                ->where('cashBox.cash', fn ($v) => abs($v - 9750) < 0.001)
                ->where('khata.totals.withdraw', fn ($v) => abs($v - 250) < 0.001)
                ->where('cashBox.entries.0.note', 'from the phone')));
    }
}
