<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShoeRestockLog;
use App\Models\ShoeVoidedStock;
use App\Support\Shoe\OldStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ShoeReportFixture;
use Tests\TestCase;

/** New Valance (shoe_quick) — the 3-month old-stock void: who it touches, what counts as activity, that it is reversible, and that it never leaves its business. */
class ShoeOldStockTest extends TestCase
{
    use RefreshDatabase, ShoeReportFixture;

    private function stockOf(ProductVariant $cell): array
    {
        return DB::table('product_variants')->whereIn('id', $cell->stockPoolMemberIds())->pluck('stock')->map(fn ($s) => (int) $s)->all();
    }

    private function productStocks(ProductVariant $cell): array
    {
        $master = Product::withoutGlobalScopes()->find($cell->product_id);

        return Product::withoutGlobalScopes()->where(fn ($q) => $q->where('id', $master->id)->orWhere('master_product_id', $master->id))->orderBy('id')->pluck('stock')->map(fn ($s) => (int) $s)->all();
    }

    /** Runner: Black 40 (5, idle 4 months), Black 41 (3, sold on counter 2 a month ago), Brown 40 (2, stocked in 2 months ago) — plus Oxford Tan 42 (4, idle 80 days) */
    private function scene(): array
    {
        $this->nvBoot();
        $run = $this->nvArticle('Runner', 700, 1475, ['Black' => ['40' => 5, '41' => 3], 'Brown' => ['40' => 2]]);
        $ox = $this->nvArticle('Oxford', 900, 2000, ['Tan' => ['42' => 4]]);
        $old = now()->subMonthsNoOverflow(4)->toDateTimeString();
        foreach ($run as $v) {
            $this->nvAge($v, $old);
        }
        $this->nvAge($ox['Tan|42'], now()->subDays(80)->toDateTimeString());
        $this->nvSell($this->c2, $run['Black|41'], 1, 1475, now()->subMonth()->toDateString());
        DB::table('stock_intakes')->insert(['shop_id' => $this->main->id, 'product_id' => $run['Brown|40']->product_id, 'product_variant_id' => $run['Brown|40']->id, 'qty' => 2, 'unit_cost' => 700, 'total_cost' => 1400, 'source' => 'variant_stock_in', 'created_at' => now()->subMonths(2), 'updated_at' => now()->subMonths(2)]);

        return [$run, $ox];
    }

    public function test_only_the_cell_with_no_activity_for_three_months_is_due(): void
    {
        [$run, $ox] = $this->scene();
        $due = OldStock::due($this->main);
        $this->assertSame(['Runner|Black / 40'], $due->map(fn ($e) => $e['product_name'].'|'.$e['variant_label'])->all());
        $this->assertSame(5, $due->first()['stock']);

        // the warning list: Oxford falls due within the warning window, nothing else
        $w = OldStock::warnings($this->main);
        $this->assertSame(['Oxford'], $w->pluck('product_name')->all());
        $this->assertGreaterThan(0, $w->first()['days_left']);
        $this->assertLessThanOrEqual(OldStock::WARN_DAYS, $w->first()['days_left']);
    }

    public function test_every_kind_of_activity_counts_and_a_counters_activity_counts_for_the_whole_pool(): void
    {
        $this->nvBoot();
        $run = $this->nvArticle('Runner', 700, 1475, ['Black' => ['40' => 1, '41' => 1, '42' => 1, '43' => 1, '44' => 1]]);
        foreach ($run as $v) {
            $this->nvAge($v, now()->subMonthsNoOverflow(5)->toDateTimeString());
        }
        $recent = now()->subWeeks(3);
        // 40: a sale (on counter 1's copy)  41: a return/exchange row  42: a restock log entry  43: a stock-in  44: nothing
        [$s, $i] = $this->nvSell($this->c1, $run['Black|40'], 1, 1475, $recent->toDateString());
        $this->nvReturn($s, $this->nvSell($this->c1, $run['Black|41'], 1, 1475, now()->subMonths(5)->toDateString())[1], 1, 1475, $recent->toDateString(), 'exchange');
        ShoeRestockLog::create(['shop_id' => $this->main->id, 'product_id' => $run['Black|42']->product_id, 'user_id' => $this->owner->id, 'pattern' => ['Black' => ['42' => 2]], 'total_pairs' => 2, 'created_at' => $recent, 'updated_at' => $recent]);
        DB::table('stock_intakes')->insert(['shop_id' => $this->c2->id, 'product_id' => $this->nvCopy($run['Black|43'], $this->c2)->product_id, 'product_variant_id' => $this->nvCopy($run['Black|43'], $this->c2)->id, 'qty' => 1, 'unit_cost' => 700, 'total_cost' => 700, 'source' => 'variant_stock_in', 'created_at' => $recent, 'updated_at' => $recent]);

        $due = OldStock::due($this->main);
        $this->assertSame(['Black / 44'], $due->pluck('variant_label')->all(), 'only the cell with no activity of any kind is due');
    }

    public function test_the_void_zeroes_the_pool_keeps_the_article_and_is_logged_and_idempotent(): void
    {
        [$run] = $this->scene();
        $black40 = $run['Black|40'];
        $barcode = $black40->barcode;
        $before = $this->productStocks($black40); // [10-ish for the three pool shops]

        $done = OldStock::run($this->main);
        $this->assertCount(1, $done);

        $this->assertSame([0, 0, 0], $this->stockOf($black40), 'the pairs are gone from every counter at once');
        $this->assertSame(array_map(fn ($s) => $s - 5, $before), $this->productStocks($black40), 'the article figure follows');
        $row = ShoeVoidedStock::withoutGlobalScopes()->first();
        $this->assertSame(5, $row->qty);
        $this->assertSame($this->main->id, (int) $row->shop_id);
        $this->assertNull($row->voided_by);
        $this->assertSame($barcode, $row->barcode);
        $this->assertSame(700.0, $row->cost);
        $this->assertNotNull(ProductVariant::withoutGlobalScopes()->find($black40->id), 'the colour x size row is not deleted');
        $this->assertSame($barcode, ProductVariant::withoutGlobalScopes()->find($black40->id)->barcode, 'its barcode is untouched');
        $this->assertSame(1, ActivityLog::withoutGlobalScopes()->where('action', 'shoe.oldstock.void')->where('shop_id', $this->main->id)->count());

        // the other cells are untouched
        $this->assertSame([3, 3, 3], $this->stockOf($run['Black|41']), 'a cell with a recent sale keeps its stock');
        $this->assertSame([2, 2, 2], $this->stockOf($run['Brown|40']));

        // a second run finds nothing: it cannot void twice
        $this->assertCount(0, OldStock::run($this->main));
        $this->assertSame(1, ShoeVoidedStock::withoutGlobalScopes()->count());
    }

    public function test_restoring_puts_the_pairs_back_everywhere_and_is_not_voided_again(): void
    {
        [$run] = $this->scene();
        $before = $this->productStocks($run['Black|40']);
        OldStock::run($this->main);
        $row = ShoeVoidedStock::withoutGlobalScopes()->first();

        OldStock::restore($row, $this->owner->id);

        $this->assertSame([5, 5, 5], $this->stockOf($run['Black|40']));
        $this->assertSame($before, $this->productStocks($run['Black|40']));
        $this->assertNotNull($row->fresh()->restored_at);
        $this->assertSame(1, ActivityLog::withoutGlobalScopes()->where('action', 'shoe.oldstock.restore')->count());

        $this->assertCount(0, OldStock::run($this->main), 'an undone void is a fresh start, not voided again tomorrow');

        $this->expectException(\RuntimeException::class);
        OldStock::restore($row->fresh(), $this->owner->id);
    }

    public function test_a_shop_without_the_switch_is_never_touched_even_when_the_command_runs(): void
    {
        [$run] = $this->scene();
        [$plain, $plainOwner] = $this->createShopWithOwner(['name' => 'Ordinary']);
        $this->grantFeature($plain, 'product_variants');
        $p = Product::create(['shop_id' => $plain->id, 'name' => 'Old Boot', 'cost' => 1, 'price' => 2, 'stock' => 9]);
        $v = ProductVariant::create(['shop_id' => $plain->id, 'product_id' => $p->id, 'size' => '40', 'color' => 'Black', 'stock' => 9]);
        DB::table('product_variants')->where('id', $v->id)->update(['created_at' => now()->subYear()]);
        $snapshot = fn () => [DB::table('products')->where('shop_id', $plain->id)->get()->toArray(), DB::table('product_variants')->where('shop_id', $plain->id)->get()->toArray(), DB::table('activity_logs')->where('shop_id', $plain->id)->count(), DB::table('shoe_voided_stock')->where('shop_id', $plain->id)->count()];
        $before = $snapshot();

        $this->assertCount(0, OldStock::run($plain), 'the switch is the first gate');
        $this->artisan('shoe:void-old-stock')->assertSuccessful();

        $this->assertEquals($before, $snapshot());
        $this->assertSame(9, (int) DB::table('product_variants')->where('id', $v->id)->value('stock'));
        $this->assertSame(1, ShoeVoidedStock::withoutGlobalScopes()->count(), 'only New Valance\'s own old cell was voided');
        $this->assertSame($this->main->id, (int) ShoeVoidedStock::withoutGlobalScopes()->first()->shop_id);
    }

    public function test_one_business_with_the_switch_is_never_voided_by_anothers_run(): void
    {
        [$run] = $this->scene();
        // a second shoe business, equally old
        [$other, $otherOwner] = $this->createShopWithOwner(['name' => 'Second Shoe Shop']);
        foreach (['shoe_quick', 'product_variants'] as $f) {
            $this->grantFeature($other, $f);
        }
        $p = Product::create(['shop_id' => $other->id, 'name' => 'Their Boot', 'cost' => 1, 'price' => 2, 'stock' => 7]);
        $v = ProductVariant::create(['shop_id' => $other->id, 'product_id' => $p->id, 'size' => '40', 'color' => 'Black', 'stock' => 7]);
        DB::table('product_variants')->where('id', $v->id)->update(['created_at' => now()->subYear()]);

        $this->artisan('shoe:void-old-stock', ['--shop' => $this->main->id])->assertSuccessful();

        $this->assertSame(7, (int) DB::table('product_variants')->where('id', $v->id)->value('stock'), 'the other business was not in the run');
        $this->assertSame(0, (int) DB::table('product_variants')->where('id', $run['Black|40']->id)->value('stock'));

        // and a run for the other business does not reach New Valance's rows either
        $this->artisan('shoe:void-old-stock', ['--shop' => $other->id])->assertSuccessful();
        $this->assertSame(0, (int) DB::table('product_variants')->where('id', $v->id)->value('stock'));
        $this->assertSame(2, ShoeVoidedStock::withoutGlobalScopes()->count());
        $this->assertSame(1, ShoeVoidedStock::withoutGlobalScopes()->where('shop_id', $other->id)->count());
    }

    public function test_the_dry_run_changes_nothing_and_switching_the_feature_off_stops_the_void(): void
    {
        [$run] = $this->scene();
        $this->artisan('shoe:void-old-stock', ['--dry' => true])->expectsOutputToContain('would void 1')->assertSuccessful();
        $this->assertSame([5, 5, 5], $this->stockOf($run['Black|40']));
        $this->assertSame(0, ShoeVoidedStock::withoutGlobalScopes()->count());

        $this->main->features()->detach(\App\Models\Feature::where('key', 'shoe_quick')->value('id'));
        $this->main->unsetRelation('features');
        $this->assertCount(0, OldStock::run($this->main->fresh()));
        $this->assertSame([5, 5, 5], $this->stockOf($run['Black|40']));
    }

    public function test_opening_the_stock_page_runs_the_void_once_a_day_only(): void
    {
        [$run] = $this->scene();
        $this->nvAs($this->owner)->get('/app/shoe/stock')->assertOk();
        $this->assertSame([0, 0, 0], $this->stockOf($run['Black|40']), 'the lazy evaluation voided it');
        $this->assertNull(ShoeVoidedStock::withoutGlobalScopes()->first()->voided_by);

        // another cell becomes due later the same day: the daily lock holds, the page does not void it
        $late = $this->nvArticle('Late Arrival', 100, 200, ['Red' => ['40' => 2]]);
        $this->nvAge($late['Red|40'], now()->subMonths(6)->toDateTimeString());
        $this->nvAs($this->owner)->get('/app/shoe/stock')->assertOk();
        $this->assertSame([2, 2, 2], $this->stockOf($late['Red|40']));
        // …and the command (cron) is the other way in, with no lock of its own
        $this->artisan('shoe:void-old-stock')->assertSuccessful();
        $this->assertSame([0, 0, 0], $this->stockOf($late['Red|40']));
    }

    public function test_the_old_stock_page_lists_warnings_and_voids_and_hides_cost_without_accounts(): void
    {
        $this->scene();
        OldStock::run($this->main);

        $p = $this->nvAs($this->owner)->get('/app/shoe/old-stock')->assertOk()->original->getData()['page']['props'];
        $this->assertSame(['Oxford'], collect($p['warnings'])->pluck('name')->all());
        $this->assertSame(['Runner'], collect($p['voided'])->pluck('name')->all());
        $this->assertSame(5, $p['voided'][0]['pairs']);
        $this->assertTrue($p['canRestore']);
        $this->assertArrayHasKey('value', $p['voided'][0]);

        $clerk = $this->nvStaff($this->main, ['stock']);
        $c = $this->nvAs($clerk)->get('/app/shoe/old-stock')->assertOk()->original->getData()['page']['props'];
        $this->assertFalse($c['canRestore']);
        $this->assertArrayNotHasKey('value', $c['voided'][0]);
        $this->assertArrayNotHasKey('value', $c['warnings'][0]);
    }

    public function test_the_undo_over_http_needs_owner_or_stock_plus_accounts_and_never_crosses_businesses(): void
    {
        $this->scene();
        OldStock::run($this->main);
        $row = ShoeVoidedStock::withoutGlobalScopes()->first();

        $this->nvAs($this->nvStaff($this->main, ['stock']))->post("/app/shoe/old-stock/{$row->id}/restore")->assertForbidden();
        $this->assertNull($row->fresh()->restored_at);

        // another business's owner (also with the switch) gets a 404 for a row that is not theirs
        [$other, $otherOwner] = $this->createShopWithOwner(['name' => 'Second']);
        $this->grantFeature($other, 'shoe_quick');
        $this->nvAs($otherOwner)->post("/app/shoe/old-stock/{$row->id}/restore")->assertNotFound();
        $this->assertNull($row->fresh()->restored_at);

        $both = $this->nvStaff($this->main, ['stock', 'accounts']);
        $this->nvAs($both)->post("/app/shoe/old-stock/{$row->id}/restore")->assertRedirect();
        $this->assertNotNull($row->fresh()->restored_at);
        $this->assertSame($both->id, (int) $row->fresh()->restored_by);

        // already restored: a friendly error, no double add
        $this->nvAs($this->owner)->post("/app/shoe/old-stock/{$row->id}/restore")->assertSessionHas('error');
    }

    public function test_the_pages_are_closed_to_a_shop_without_the_switch(): void
    {
        [$plain, $plainOwner] = $this->createShopWithOwner();
        $this->nvAs($plainOwner)->get('/app/shoe/old-stock')->assertForbidden();
        $this->nvAs($plainOwner)->post('/app/shoe/old-stock/1/restore')->assertForbidden();
    }
}
