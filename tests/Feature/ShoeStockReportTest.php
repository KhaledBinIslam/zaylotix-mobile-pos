<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ShoeReportFixture;
use Tests\TestCase;

/** New Valance (shoe_quick) — the available-stock page and its exports. */
class ShoeStockReportTest extends TestCase
{
    use RefreshDatabase, ShoeReportFixture;

    private function seedStock(): array
    {
        $this->nvBoot();
        $run = $this->nvArticle('Runner', 700, 1475, ['Black' => ['40' => 5, '41' => 3], 'Brown' => ['40' => 2]]);
        $ox = $this->nvArticle('Oxford', 900, 2000, ['Tan' => ['42' => 4]]);

        return [$run, $ox];
    }

    private function props($response): array
    {
        return $response->original->getData()['page']['props'];
    }

    public function test_the_page_totals_match_the_tables_and_the_owner_sees_cost(): void
    {
        $this->seedStock();
        $r = $this->nvAs($this->owner)->get('/app/shoe/stock')->assertOk();
        $p = $this->props($r);

        $this->assertSame('App/Shoe/Stock', $r->original->getData()['page']['component']);
        $this->assertSame(14, $p['summary']['pairs']); // 5+3+2+4
        $this->assertSame(2, $p['summary']['articles']);
        $this->assertEquals(10 * 1475 + 4 * 2000, $p['summary']['retail_value']);
        $this->assertEquals(10 * 700 + 4 * 900, $p['summary']['cost_value']);
        $this->assertTrue($p['withCost']);
        $this->assertSame(2, $p['articles']['total']);
        $runner = collect($p['articles']['data'])->firstWhere('name', 'Runner');
        $this->assertSame(10, $runner['pairs']);
        $this->assertSame(['Black', 'Brown'], collect($runner['colors'])->pluck('color')->all());
        $this->assertSame(['40', '41'], collect($runner['colors'][0]['sizes'])->pluck('size')->all());
    }

    public function test_a_counter_can_look_at_the_shared_stock_but_is_not_offered_add_article(): void
    {
        $this->seedStock();
        $clerk = $this->nvStaff($this->c1, ['stock']);

        $onCounter = $this->props($this->nvAs($clerk)->get('/app/shoe/stock')->assertOk());
        $onHead = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock')->assertOk());
        $this->assertFalse($onCounter['canAdd']);
        $this->assertTrue($onHead['canAdd']);
        $this->assertSame($onHead['summary']['pairs'], $onCounter['summary']['pairs'], 'the counter sees the same pooled stock');
        $this->assertSame($onHead['summary']['articles'], $onCounter['summary']['articles']);
        $this->assertGreaterThan(0, $onCounter['summary']['pairs']);
    }

    public function test_a_user_without_the_accounts_grant_gets_no_cost_anywhere_in_the_page_or_the_exports(): void
    {
        $this->seedStock();
        $clerk = $this->nvStaff($this->main, ['stock']);

        $r = $this->nvAs($clerk)->get('/app/shoe/stock')->assertOk();
        // the page's own props (the shared shell props carry the shop row, which has unrelated *_cost* settings)
        $json = json_encode(array_intersect_key($this->props($r), array_flip(['filters', 'summary', 'articles', 'facets', 'withCost', 'oldStockWarning'])));
        $this->assertFalse($this->props($r)['withCost']);
        $this->assertStringNotContainsString('cost', $json, 'no cost key or value rides in the props');
        $this->assertArrayNotHasKey('cost_value', $this->props($r)['summary']);

        $csv = $this->nvAs($clerk)->get('/app/shoe/stock/export/csv')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('"ক্রয় মূল্য', $csv);
        $this->assertStringNotContainsString('700', $csv);

        $pdf = $this->nvAs($clerk)->get('/app/shoe/stock/export/pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_filters_narrow_the_list_and_the_totals_together(): void
    {
        $this->seedStock();

        $p = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock?color=Brown'));
        $this->assertSame(2, $p['summary']['pairs']);
        $this->assertSame(1, $p['summary']['articles']);

        $p = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock?size=40'));
        $this->assertSame(7, $p['summary']['pairs']); // Black 40 (5) + Brown 40 (2)

        $p = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock?q=oxf'));
        $this->assertSame(4, $p['summary']['pairs']);
        $this->assertSame(['Oxford'], collect($p['articles']['data'])->pluck('name')->all());
    }

    public function test_status_filter_and_negative_stock_is_not_an_asset(): void
    {
        [$run] = $this->seedStock();
        DB::table('product_variants')->whereIn('id', $run['Brown|40']->stockPoolMemberIds())->update(['stock' => -2]); // an oversell

        $all = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock'));
        $this->assertSame(12, $all['summary']['pairs'], 'the -2 is not counted as stock');
        $this->assertEquals(8 * 1475 + 4 * 2000, $all['summary']['retail_value']);

        $out = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock?status=out'));
        $this->assertSame(0, $out['summary']['pairs']);
        $this->assertSame(1, $out['summary']['articles']);

        $in = $this->props($this->nvAs($this->owner)->get('/app/shoe/stock?status=in'));
        $this->assertSame(12, $in['summary']['pairs']);
    }

    public function test_csv_export_has_one_row_per_colour_and_size_and_the_totals_agree(): void
    {
        $this->seedStock();
        $csv = $this->nvAs($this->owner)->get('/app/shoe/stock/export/csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(5, $lines); // header + Black 40, Black 41, Brown 40, Tan 42
        $this->assertStringContainsString('"ক্রয় মূল্য', $lines[0], 'the owner has the accounts grant, so the cost columns are there');
        $sum = 0;
        foreach (array_slice($lines, 1) as $l) {
            $sum += (int) str_getcsv($l)[5];
        }
        $this->assertSame(14, $sum);
    }

    public function test_a_csv_cell_that_looks_like_a_formula_is_defused(): void
    {
        $this->nvBoot();
        $this->nvArticle('=HYPERLINK("x")', 100, 200, ['Black' => ['40' => 1]]);
        $csv = $this->nvAs($this->owner)->get('/app/shoe/stock/export/csv')->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_the_stock_belongs_to_the_business_and_not_to_another_one(): void
    {
        $this->seedStock();
        [$otherShop, $otherOwner] = $this->createShopWithOwner(['name' => 'Someone Else']);
        foreach (['shoe_quick', 'product_variants', 'accounts'] as $f) {
            $this->grantFeature($otherShop, $f);
        }
        \App\Models\Product::create(['shop_id' => $otherShop->id, 'name' => 'Secret Boot', 'cost' => 1, 'price' => 2, 'stock' => 99]);

        $mine = json_encode($this->props($this->nvAs($this->owner)->get('/app/shoe/stock')));
        $this->assertStringNotContainsString('Secret Boot', $mine);
        $theirs = $this->props($this->nvAs($otherOwner)->get('/app/shoe/stock'));
        $this->assertSame(99, $theirs['summary']['pairs']);
        $this->assertStringNotContainsString('Runner', json_encode($theirs));
    }

    public function test_the_page_is_closed_without_the_stock_grant_and_without_the_switch(): void
    {
        $this->seedStock();
        $reportsOnly = $this->nvStaff($this->main, ['reports']);
        $this->nvAs($reportsOnly)->get('/app/shoe/stock')->assertForbidden();
        $this->nvAs($reportsOnly)->get('/app/shoe/stock/export/csv')->assertForbidden();

        [$plain, $plainOwner] = $this->createShopWithOwner();
        $this->nvAs($plainOwner)->get('/app/shoe/stock')->assertForbidden();
    }

    public function test_a_counter_login_sees_the_same_pooled_stock(): void
    {
        $this->seedStock();
        $clerk = $this->nvStaff($this->c1, ['stock']);
        $p = $this->props($this->nvAs($clerk)->get('/app/shoe/stock'));
        $this->assertSame(14, $p['summary']['pairs']);
    }
}
