<?php

namespace Tests\Feature;

use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Daily khata: a table of days. Its one promise: the rows ALWAYS add up to the Reports page for the same range — with
 * returns, voided bills, expenses and damage in the mix — and nothing leaks between shops.
 */
class DailyKhataTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    public function test_the_rows_add_up_to_the_range_report_with_returns_voids_expenses_and_damage(): void
    {
        $this->p3Boot(['reports']);
        $p = $this->p3Product('Shoe', 60, 100, 100);

        $a = $this->p3Sell([['product_id' => $p->id, 'qty' => 3]], [['method' => 'cash', 'amount' => 300]]);
        $b = $this->p3Sell([['product_id' => $p->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $void = $this->p3Sell([['product_id' => $p->id, 'qty' => 5]], [['method' => 'cash', 'amount' => 500]]);
        $this->p3Void($void)->assertSessionHas('success');
        $this->p3Return($a, [['sale_item_id' => $this->p3ItemId($a), 'qty' => 1, 'condition' => 'resalable']])->assertOk();
        $this->p3As()->post('/app/expenses', ['amount' => 70, 'method' => 'cash', 'memo' => 'tea', 'date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/damages', ['product_id' => $p->id, 'qty' => 1, 'reason' => 'QA'])->assertSessionHasNoErrors();
        // an older day: move bill b back three days, so the table has more than one row
        DB::table('sales')->where('id', $b->id)->update(['date' => now()->subDays(3)->toDateString()]);

        $from = now()->subDays(5)->toDateString();
        $to = now()->toDateString();
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $khata = Reports::dailyKhata([$this->shop->id], $from, $to);
        $range = Reports::rangeStats($from, $to);

        $this->assertCount(6, $khata['rows'], 'one row per day, quiet days included');
        $this->assertSame($to, $khata['rows'][0]['date'], 'newest day first');
        $t = $khata['totals'];
        $this->assertEquals(round($range['salesAmt'], 2), $t['sales'], 'sales');
        $this->assertEquals(round($range['grossProfit'], 2), $t['gross_profit'], 'gross profit');
        $this->assertEquals(round($range['exp'], 2), $t['expense'], 'expense');
        $this->assertEquals(round($range['dmg'], 2), $t['damage'], 'damage');
        $this->assertEquals(round($range['net'], 2), $t['net'], 'net profit');
        $this->assertEquals($range['count'], $t['count'], 'bills (the voided one is not counted)');
        $this->assertEquals(round(array_sum(array_column($khata['rows'], 'net')), 2), $t['net'], 'rows add up to the total');
    }

    public function test_the_page_opens_for_the_owner_and_a_branch_never_sees_another_business(): void
    {
        $this->p3Boot(['reports']);
        $p = $this->p3Product('Shoe', 60, 100, 100);
        $this->p3Sell([['product_id' => $p->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 100]]);

        $this->p3As()->get('/app/daily-khata')->assertOk()
            ->assertInertia(fn ($page) => $page->component('App/DailyKhata/Index')->where('khata.totals.sales', 100)->where('khata.totals.count', 1));

        // a stranger shop with its own sale
        [$other, $otherOwner] = $this->createShopWithOwner();
        $this->grantFeature($other, 'reports');
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($otherOwner, 'web')->get('/app/daily-khata?branch='.$this->shop->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('khata.totals.sales', 0)->where('khata.totals.count', 0));
    }

    public function test_without_the_reports_feature_the_page_is_not_available(): void
    {
        [, $owner] = $this->createShopWithOwner();
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($owner, 'web')->get('/app/daily-khata')->assertStatus(403)->assertDontSee('totals');
    }
}
