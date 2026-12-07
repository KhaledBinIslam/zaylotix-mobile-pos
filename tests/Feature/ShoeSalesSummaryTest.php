<?php

namespace Tests\Feature;

use App\Support\Reports;
use App\Support\Shoe\SalesSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ShoeReportFixture;
use Tests\TestCase;

/** New Valance (shoe_quick) — the sales summary page and its exports. Every split must add up to Reports::combinedRangeStats(). */
class ShoeSalesSummaryTest extends TestCase
{
    use RefreshDatabase, ShoeReportFixture;

    private function data($response): array
    {
        return $response->original->getData()['page']['props'];
    }

    private function stock(): array
    {
        $this->nvBoot();

        return [
            $this->nvArticle('Runner', 700, 1475, ['Black' => ['40' => 20, '41' => 20]]),
            $this->nvArticle('Oxford', 900, 2000, ['Tan' => ['42' => 20]]),
        ];
    }

    public function test_a_plain_range_matches_the_reports_screen_and_the_remainders_are_zero(): void
    {
        [$run, $ox] = $this->stock();
        $today = now()->toDateString();
        $this->nvSell($this->c1, $run['Black|40'], 2, 1475, $today);
        $this->nvSell($this->c2, $run['Black|41'], 1, 1475, $today, ['payment_mode' => 'bkash']);
        $this->nvSell($this->c1, $ox['Tan|42'], 3, 2000, now()->subDay()->toDateString());

        $d = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales?preset=week'))['data'];
        $ref = Reports::combinedRangeStats([$this->main->id, $this->c1->id, $this->c2->id], now()->subDays(6)->toDateString(), $today);

        $this->assertEquals($ref['salesAmt'], $d['totals']['net']);
        $this->assertEquals($ref['grossSales'], $d['totals']['gross']);
        $this->assertSame($ref['count'], $d['totals']['bills']);
        $this->assertEquals($ref['salesAmt'] - $ref['cogs'], $d['totals']['profit']);
        $this->assertSame(6, $d['totals']['pairs_sold']);
        $this->assertEquals(3 * 1475 + 6000, $d['totals']['net']);

        // article table: no bill-level adjustment, no return -> both reconciling rows are 0, the table's own total is the net
        $this->assertEquals(0, $d['reconcile']['bill_adjust']);
        $this->assertEquals(0, $d['reconcile']['returns']);
        $this->assertEquals($d['totals']['net'], $d['reconcile']['grand']);

        // counters and days add up to the headline
        $this->assertEquals($d['totals']['net'], round(array_sum(array_column($d['counters'], 'net')), 2));
        $this->assertEquals($d['totals']['net'], round(array_sum(array_column($d['days'], 'net')), 2));
        $this->assertEquals($d['totals']['profit'], round(array_sum(array_column($d['counters'], 'profit')), 2));
        $this->assertEquals($d['totals']['profit'], round(array_sum(array_column($d['days'], 'profit')), 2));
        $this->assertEquals($d['totals']['net'], round(array_sum(array_column($d['payments'], 'total')), 2));
        $this->assertCount(2, $d['days']);
        $this->assertSame(['Counter 1', 'Counter 2'], collect($d['counters'])->sortBy('name')->pluck('name')->values()->all());
    }

    public function test_the_home_cards_today_figures_equal_the_summary_pages_today_and_follow_the_branch(): void
    {
        [$run, $ox] = $this->stock();
        $today = now()->toDateString();
        $this->nvSell($this->c1, $run['Black|40'], 2, 1475, $today);
        $this->nvSell($this->c2, $run['Black|41'], 1, 1475, $today);
        $this->nvSell($this->c2, $ox['Tan|42'], 3, 2000, now()->subDay()->toDateString()); // yesterday: not on today's card

        // the same numbers as the summary page's "today" totals
        $summary = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales?preset=today'))['data']['totals'];
        $h = SalesSummary::headline([$this->main->id, $this->c1->id, $this->c2->id], $today, $today);
        $this->assertSame($summary['bills'], $h['bills']);
        $this->assertSame($summary['pairs_sold'], $h['pairs_sold']);
        $this->assertSame($summary['pairs_returned'], $h['pairs_returned']);
        $this->assertEquals($summary['net'], $h['net']);
        $this->assertSame(2, $h['bills']);
        $this->assertSame(3, $h['pairs_sold']);

        // what the home page hands to the card: the head office = the whole business, a counter (even for the owner) = that counter only
        $home = $this->data($this->nvAs($this->owner)->withSession(['active_branch_id' => $this->main->id])->get('/app/home'));
        $this->assertSame('all', $home['today']['scope']);
        $this->assertSame(2, $home['today']['bills']);
        $onC1 = $this->data($this->nvAs($this->owner)->withSession(['active_branch_id' => $this->c1->id])->get('/app/home'));
        $this->assertSame('this', $onC1['today']['scope']);
        $this->assertSame(1, $onC1['today']['bills']);
        $this->assertSame(2, $onC1['today']['pairs_sold']);

        // a cashier who may not open the sales summary gets no figures at all
        $noReports = $this->nvStaff($this->c1, ['pos']);
        $this->assertNull($this->data($this->nvAs($noReports)->get('/app/home'))['today']);
    }

    public function test_a_bill_discount_vat_and_a_return_are_shown_as_their_own_rows_and_still_add_up(): void
    {
        [$run] = $this->stock();
        $today = now()->toDateString();
        [$s1] = $this->nvSell($this->c1, $run['Black|40'], 4, 1475, $today, ['discount' => 100, 'vat' => 50], 25);
        [$s2, $i2] = $this->nvSell($this->c2, $run['Black|41'], 2, 1475, $today);
        $this->nvReturn($s2, $i2, 1, 1475, $today);

        $d = $this->data($this->nvAs($this->owner)->get("/app/shoe/sales?preset=today"))['data'];
        $ref = Reports::combinedRangeStats([$this->main->id, $this->c1->id, $this->c2->id], $today, $today);

        $this->assertEquals($ref['salesAmt'], $d['totals']['net']);
        $this->assertEquals($ref['salesAmt'], $d['reconcile']['grand'], 'the article table closes on the net sales');
        $this->assertEquals(-100 + 50, $d['reconcile']['bill_adjust'], 'bill discount -100 and VAT +50');
        $this->assertEquals(-1475, $d['reconcile']['returns']);
        $this->assertSame(1, $d['totals']['pairs_returned']);
        $this->assertEquals(round(array_sum(array_column($d['counters'], 'profit')), 2), $d['totals']['profit']);
        $this->assertEquals($ref['salesAmt'] - $ref['cogs'], $d['totals']['profit']);
        $this->assertEquals(100 + 25, $d['totals']['discount']);
    }

    public function test_voided_and_uncounted_bills_count_nowhere_and_a_late_bill_lands_on_its_own_day(): void
    {
        [$run] = $this->stock();
        $today = now()->toDateString();
        $lastWeek = now()->subDays(5)->toDateString();
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, $today);
        $this->nvSell($this->c1, $run['Black|40'], 5, 1475, $today, ['voided_at' => now()]);
        $this->nvSell($this->c1, $run['Black|40'], 7, 1475, $today, ['counted_in_reports' => false]);
        $this->nvSell($this->c2, $run['Black|41'], 2, 1475, $lastWeek); // a late-entered bill

        $d = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales?preset=week'))['data'];
        $this->assertSame(2, $d['totals']['bills']);
        $this->assertSame(3, $d['totals']['pairs_sold']);
        $this->assertEquals(3 * 1475, $d['totals']['net']);
        $this->assertEqualsCanonicalizing([$today, $lastWeek], array_column($d['days'], 'date'));

        $today_only = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales?preset=today'))['data'];
        $this->assertSame(1, $today_only['totals']['bills']);
    }

    public function test_a_custom_range_is_inclusive_and_swapped_when_backwards(): void
    {
        [$run] = $this->stock();
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, '2026-03-10');
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, '2026-03-12');
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, '2026-03-13');

        $d = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales?preset=custom&from=2026-03-12&to=2026-03-10'));
        $this->assertEquals(['from' => '2026-03-10', 'to' => '2026-03-12', 'preset' => 'custom'], $d['range']);
        $this->assertSame(2, $d['data']['totals']['bills']);
    }

    public function test_without_reports_or_accounts_there_is_no_cost_or_profit_anywhere(): void
    {
        [$run] = $this->stock();
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, now()->toDateString());
        $clerk = $this->nvStaff($this->c1, ['sales_history']);

        $r = $this->nvAs($clerk)->get('/app/shoe/sales')->assertOk();
        $p = $this->data($r);
        $this->assertFalse($p['withCost']);
        $json = json_encode($p['data']);
        $this->assertStringNotContainsString('profit', $json);
        $this->assertStringNotContainsString('cogs', $json);

        $csv = $this->nvAs($clerk)->get('/app/shoe/sales/export/csv')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('লাভ', $csv);
        $this->assertStringNotContainsString('পণ্যের খরচ', $csv);
        $this->assertStringStartsWith('%PDF', $this->nvAs($clerk)->get('/app/shoe/sales/export/pdf')->assertOk()->getContent());

        $owner = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales'));
        $this->assertTrue($owner['withCost']);
        $this->assertArrayHasKey('profit', $owner['data']['totals']);
    }

    public function test_a_counter_clerk_sees_only_their_counter_while_the_owner_can_pick(): void
    {
        [$run] = $this->stock();
        $today = now()->toDateString();
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, $today);
        $this->nvSell($this->c2, $run['Black|41'], 3, 1475, $today);

        $clerk = $this->nvStaff($this->c1, ['sales_history']);
        $p = $this->data($this->nvAs($clerk)->get('/app/shoe/sales?scope=all'));
        $this->assertFalse($p['canPickScope']);
        $this->assertSame(1, $p['data']['totals']['pairs_sold'], 'a counter login cannot widen to the whole business');

        $all = $this->data($this->nvAs($this->owner)->get('/app/shoe/sales'));
        $this->assertSame('all', $all['scope']);
        $this->assertSame(4, $all['data']['totals']['pairs_sold']);
        // the owner standing on the head office, narrowed to "this counter": the head office rings no bills of its own
        $this->assertSame(0, $this->data($this->nvAs($this->owner)->get('/app/shoe/sales?scope=this'))['data']['totals']['pairs_sold']);
    }

    public function test_another_business_never_leaks_in_and_a_user_without_the_grants_is_refused(): void
    {
        [$run] = $this->stock();
        $this->nvSell($this->c1, $run['Black|40'], 1, 1475, now()->toDateString());

        $nobody = $this->nvStaff($this->main, ['stock']);
        $this->nvAs($nobody)->get('/app/shoe/sales')->assertForbidden();
        $this->nvAs($nobody)->get('/app/shoe/sales/export/csv')->assertForbidden();

        [$other, $otherOwner] = $this->createShopWithOwner(['name' => 'Another']);
        foreach (['shoe_quick', 'reports'] as $f) {
            $this->grantFeature($other, $f);
        }
        $d = $this->data($this->nvAs($otherOwner)->get('/app/shoe/sales'))['data'];
        $this->assertSame(0, $d['totals']['bills']);
        $this->assertEquals(0, $d['totals']['net']);
        $this->assertStringNotContainsString('Runner', json_encode($d));

        [$plain, $plainOwner] = $this->createShopWithOwner();
        $this->grantFeature($plain, 'reports');
        $this->nvAs($plainOwner)->get('/app/shoe/sales')->assertForbidden();
    }

    public function test_the_csv_carries_the_same_numbers_as_the_page(): void
    {
        [$run] = $this->stock();
        $today = now()->toDateString();
        $this->nvSell($this->c1, $run['Black|40'], 2, 1475, $today);
        $csv = $this->nvAs($this->owner)->get("/app/shoe/sales/export/csv?preset=custom&from={$today}&to={$today}")->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('2950', $csv);
        $this->assertStringContainsString('Runner,2,2950', $csv);
    }

    public function test_the_range_helper_presets(): void
    {
        $now = \Carbon\Carbon::parse('2026-12-04 10:00');
        $this->assertSame(['preset' => 'today', 'from' => '2026-12-04', 'to' => '2026-12-04'], SalesSummary::range(null, null, null, $now));
        $this->assertSame('2026-12-03', SalesSummary::range('yesterday', null, null, $now)['from']);
        $this->assertSame('2026-11-28', SalesSummary::range('week', null, null, $now)['from']);
        $this->assertSame('2026-11-05', SalesSummary::range('month', null, null, $now)['from']);
        $this->assertSame('2026-12-04', SalesSummary::range('custom', 'garbage', 'rubbish', $now)['from'], 'unreadable dates fall back to today');
    }
}
