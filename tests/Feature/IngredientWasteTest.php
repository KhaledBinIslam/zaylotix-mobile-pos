<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\IngredientWaste;
use App\Models\User;
use App\Support\Reports;
use App\Support\ShopSqlDump;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Ingredient wastage (owner decision 2026-12-02): throwing an ingredient away lowers its stock and the loss reduces net profit —
 * in the Reports page, the Daily Khata, the Profit & Loss table, the Accounts page — and a restaurant's raw-material stock is part of
 * what the business owns on the Accounts page and the Partners page, the way other restaurant systems carry it.
 */
class IngredientWasteTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private function chicken(float $stock = 10, float $cost = 120): Ingredient
    {
        Tenancy::set($this->shop->id);
        $i = Ingredient::create(['shop_id' => $this->shop->id, 'name' => 'Chicken', 'unit' => 'kg', 'stock' => $stock, 'cost' => $cost]);
        Tenancy::clear();

        return $i;
    }

    private function waste(Ingredient $i, array $body)
    {
        return $this->p3As()->post("/app/ingredients/{$i->id}/waste", $body);
    }

    private function table(string $key, array $query = []): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($this->owner, 'web')->get('/app/tables/'.$key.($query ? '?'.http_build_query($query) : ''));
        $r->assertOk();

        return $r->original->getData()['page']['props'];
    }

    private function line(array $rows, string $en): array
    {
        $found = collect($rows)->first(fn ($x) => (is_array($x['line'] ?? null) ? ($x['line']['en'] ?? null) : ($x['line'] ?? null)) === $en);
        $this->assertNotNull($found, "no line '{$en}'");

        return $found;
    }

    public function test_writing_off_an_ingredient_lowers_the_stock_and_records_the_loss_at_that_days_cost(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking']);
        $i = $this->chicken(10, 120);

        $this->waste($i, ['qty' => 1.5, 'reason' => 'spoiled', 'note' => 'fridge was off'])->assertSessionHasNoErrors();
        $this->assertEquals(8.5, (float) DB::table('ingredients')->where('id', $i->id)->value('stock'));
        $row = DB::table('ingredient_wastes')->first();
        $this->assertSame('Chicken', $row->ingredient_name);
        $this->assertSame('kg', $row->unit);
        $this->assertSame('spoiled', $row->reason);
        $this->assertEquals(1.5, (float) $row->qty);
        $this->assertEquals(120, (float) $row->unit_cost);
        $this->assertEquals(180, (float) $row->loss);
        $this->assertSame(now()->toDateString(), substr($row->date, 0, 10));
        $this->assertSame($this->owner->id, (int) $row->user_id);

        // the price moves; the first write-off keeps the cost it had, the next one uses the new cost
        DB::table('ingredients')->where('id', $i->id)->update(['cost' => 130]);
        $this->waste($i, ['qty' => 1, 'reason' => 'expired'])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([180.0, 130.0], DB::table('ingredient_wastes')->pluck('loss')->map(fn ($v) => (float) $v)->all());
        $this->assertEquals(7.5, (float) DB::table('ingredients')->where('id', $i->id)->value('stock'));

        // and it is on the activity log
        $this->assertSame(2, DB::table('activity_logs')->where('action', 'ingredient.waste')->count());
    }

    public function test_more_than_the_shelf_holds_or_a_bad_request_is_refused_and_nothing_changes(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking']);
        $i = $this->chicken(2, 120);

        $this->waste($i, ['qty' => 5, 'reason' => 'spoiled'])->assertSessionHasErrors('qty');
        $this->waste($i, ['qty' => 0, 'reason' => 'spoiled'])->assertSessionHasErrors('qty');
        $this->waste($i, ['qty' => -1, 'reason' => 'spoiled'])->assertSessionHasErrors('qty');
        $this->waste($i, ['qty' => 1, 'reason' => 'because'])->assertSessionHasErrors('reason');
        $this->waste($i, ['qty' => 1])->assertSessionHasErrors('reason');

        $this->assertEquals(2, (float) DB::table('ingredients')->where('id', $i->id)->value('stock'), 'the shelf is untouched');
        $this->assertSame(0, DB::table('ingredient_wastes')->count());
        // exactly what is on the shelf is fine (a whole shelf thrown away)
        $this->waste($i, ['qty' => 2, 'reason' => 'expired'])->assertSessionHasNoErrors();
        $this->assertEquals(0, (float) DB::table('ingredients')->where('id', $i->id)->value('stock'));
    }

    public function test_it_needs_the_stock_permission_and_only_reaches_this_shops_ingredients(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking']);
        $i = $this->chicken(10, 120);

        Tenancy::set($this->shop->id);
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01955555561', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos'], 'lang' => 'bn']);
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($cashier, 'web')->post("/app/ingredients/{$i->id}/waste", ['qty' => 1, 'reason' => 'spoiled'])->assertStatus(403);
        $this->assertEquals(10, (float) DB::table('ingredients')->where('id', $i->id)->value('stock'));

        $cashier = User::withoutGlobalScopes()->whereKey($cashier->id)->first();
        $cashier->forceFill(['permissions' => ['stock']])->save();
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($cashier, 'web')->post("/app/ingredients/{$i->id}/waste", ['qty' => 1, 'reason' => 'spoiled'])->assertSessionHasNoErrors();

        // another shop's ingredient does not exist for this one
        [$other] = $this->createShopWithOwner();
        Tenancy::set($other->id);
        $theirs = Ingredient::create(['shop_id' => $other->id, 'name' => 'Theirs', 'unit' => 'kg', 'stock' => 5, 'cost' => 10]);
        Tenancy::clear();
        $this->waste($theirs, ['qty' => 1, 'reason' => 'spoiled'])->assertNotFound();
        $this->assertEquals(5, (float) DB::table('ingredients')->where('id', $theirs->id)->value('stock'));

        // no ingredient_tracking feature, no route
        $this->shop->features()->detach(\App\Models\Feature::where('key', 'ingredient_tracking')->value('id'));
        $this->waste($i, ['qty' => 1, 'reason' => 'spoiled'])->assertStatus(403);
    }

    public function test_the_loss_reduces_net_profit_in_the_reports_the_khata_the_profit_and_loss_and_the_accounts_page(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking', 'expenses', 'damages']);
        $burger = $this->p3Product('Burger', 60, 100, 100);
        $this->p3Sell([['product_id' => $burger->id, 'qty' => 5]], [['method' => 'cash', 'amount' => 500]]);
        $this->p3As()->post('/app/expenses', ['amount' => 70, 'method' => 'cash', 'memo' => 'tea'])->assertSessionHasNoErrors();
        $this->p3As()->post('/app/damages', ['product_id' => $burger->id, 'qty' => 1, 'reason' => 'dropped'])->assertSessionHasNoErrors();

        $from = now()->subDays(2)->toDateString();
        $to = now()->toDateString();
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $before = Reports::rangeStats($from, $to);
        Tenancy::clear();
        $this->assertEquals(0, $before['wasteIngredients']);

        $i = $this->chicken(10, 120);
        $this->waste($i, ['qty' => 2.5, 'reason' => 'spoiled'])->assertSessionHasNoErrors(); // loss 300

        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $after = Reports::rangeStats($from, $to);
        $combined = Reports::combinedRangeStats([$this->shop->id], $from, $to);
        $khata = Reports::dailyKhata([$this->shop->id], $from, $to);
        Tenancy::clear();

        // net profit is lower by exactly what was thrown away, and nothing else moved
        $this->assertEquals(300, $after['wasteIngredients']);
        $this->assertEquals($before['dmg'] + 300, $after['dmg']);
        $this->assertEquals($before['net'] - 300, $after['net']);
        $this->assertEquals($before['grossProfit'], $after['grossProfit']);
        $this->assertEquals($before['exp'], $after['exp']);
        $this->assertEquals($after['net'], $combined['net']);
        $this->assertEquals(300, $combined['wasteIngredients']);
        // the Daily Khata still adds up to the report, with the wastage in
        $this->assertEquals(round($after['net'], 2), $khata['totals']['net']);
        $this->assertEquals(round($after['dmg'], 2), $khata['totals']['damage']);

        // the Profit & Loss table shows it as its own line and the same net profit
        $pl = $this->table('profit-loss', ['from' => $from, 'to' => $to])['rows'];
        $this->assertEquals(300, $this->line($pl, 'Ingredient wastage')['amount']);
        $this->assertEquals(60, $this->line($pl, 'Damaged / expired products')['amount']);
        $this->assertEquals(360, $this->line($pl, 'Damage & wastage')['amount']);
        $this->assertEquals(round($after['net'], 2), $this->line($pl, 'Net profit')['amount']);

        // and the Accounts page's damage total
        $accounts = $this->p3As()->get('/app/accounts')->assertOk()->original->getData()['page']['props'];
        $this->assertEquals(360, $accounts['totalDamage']);
    }

    public function test_the_wastage_table_lists_it_with_filters_and_the_stock_table_shows_wasted_quantity(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking']);
        $chicken = $this->chicken(10, 120);
        Tenancy::set($this->shop->id);
        $oil = Ingredient::create(['shop_id' => $this->shop->id, 'name' => 'Oil', 'unit' => 'litre', 'stock' => 20, 'cost' => 150]);
        Tenancy::clear();
        $this->waste($chicken, ['qty' => 1, 'reason' => 'spoiled'])->assertSessionHasNoErrors();
        $this->waste($chicken, ['qty' => 0.5, 'reason' => 'expired', 'note' => 'past date'])->assertSessionHasNoErrors();
        $this->waste($oil, ['qty' => 2, 'reason' => 'spilled'])->assertSessionHasNoErrors();

        $t = $this->table('ingredient-waste');
        $this->assertCount(3, $t['rows']);
        $this->assertEquals(120 + 60 + 300, $t['summary']['loss']);
        $this->assertSame(['red', 'amber', 'blue'], collect($t['rows'])->sortBy('_id')->pluck('reason.badge')->values()->all());
        $this->assertCount(2, $this->table('ingredient-waste', ['q' => 'Chicken'])['rows']);
        $this->assertCount(1, $this->table('ingredient-waste', ['filters' => ['reason' => 'spilled']])['rows']);
        $this->assertSame([300.0, 120.0, 60.0], array_column($this->table('ingredient-waste', ['sort' => 'loss', 'dir' => 'desc'])['rows'], 'loss'));
        $this->assertSame('past date', collect($t['rows'])->firstWhere('qty', 0.5)['note']);

        // the ingredient stock table carries the period's wasted quantity and loss next to what was bought and used
        $stock = collect($this->table('ingredients')['rows'])->keyBy('name');
        $this->assertEquals(1.5, $stock['Chicken']['wasted']);
        $this->assertEquals(180, $stock['Chicken']['waste_loss']);
        $this->assertEquals(2, $stock['Oil']['wasted']);
        $this->assertEquals(8.5, $stock['Chicken']['stock']);

        // the wastage section of the Reports page lists ingredients beside damaged products
        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $report = Reports::wastageReport(now()->subDay()->toDateString(), now()->toDateString());
        Tenancy::clear();
        $names = $report->pluck('product_name')->all();
        $this->assertContains('Chicken (উপাদান)', $names);
        $this->assertContains('Oil (উপাদান)', $names);
        $this->assertEquals(300, $report->first()['loss'], 'biggest loss first');
    }

    public function test_the_history_survives_deleting_the_ingredient_and_goes_into_the_shops_backup(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking']);
        $i = $this->chicken(10, 120);
        $this->waste($i, ['qty' => 1, 'reason' => 'spoiled'])->assertSessionHasNoErrors();

        $this->p3As()->delete("/app/ingredients/{$i->id}")->assertRedirect();
        $this->assertSame(0, DB::table('ingredients')->where('id', $i->id)->count());
        $row = DB::table('ingredient_wastes')->first();
        $this->assertNotNull($row, 'the write-off is still there');
        $this->assertNull($row->ingredient_id);
        $this->assertSame('Chicken', $row->ingredient_name);
        $this->assertEquals(120, (float) $row->loss);
        $this->assertCount(1, $this->table('ingredient-waste')['rows']);

        // the portable SQL backup of the shop carries it too (the list of tables is not auto-discovered)
        $this->assertStringContainsString('INSERT INTO `ingredient_wastes`', ShopSqlDump::generate($this->shop->fresh()));
    }

    public function test_the_accounts_and_partners_pages_count_a_restaurants_ingredient_stock_as_something_it_owns(): void
    {
        $this->p3Boot(['reports', 'ingredient_tracking', 'partners'], ['cash_balance' => 10000, 'capital' => 10000]);
        $this->chicken(10, 120);          // 1,200
        Tenancy::set($this->shop->id);
        Ingredient::create(['shop_id' => $this->shop->id, 'name' => 'Overdrawn oil', 'unit' => 'litre', 'stock' => -3, 'cost' => 150]); // not a negative asset
        Tenancy::clear();

        $accounts = $this->p3As()->get('/app/accounts')->assertOk()->original->getData()['page']['props'];
        $this->assertEquals(1200, $accounts['ingredientStock']);
        $this->assertEquals(10000 + 1200, $accounts['assets']);
        $this->assertEquals(11200, $accounts['netWorth']);
        $this->assertEquals(1200, $accounts['retained'], 'what the business is worth beyond the capital put in');

        $this->p3As()->post('/app/accounts/partners', ['name' => 'Rahim', 'ownership_percent' => 25]);
        $partners = $this->p3As()->get('/app/accounts/partners')->assertOk()->original->getData()['page']['props'];
        $this->assertEquals(1200, $partners['retainedProfit'], 'the partners page uses the same formula as the Accounts page');
        $this->assertEquals(300, $partners['partners'][0]['profit_share']);

        // a shop with no ingredients is exactly as before
        [$plain, $plainOwner] = $this->createShopWithOwner(['cash_balance' => 500, 'capital' => 0]);
        $this->grantFeature($plain, 'accounts');
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $p = $this->actingAs($plainOwner, 'web')->get('/app/accounts')->assertOk()->original->getData()['page']['props'];
        $this->assertEquals(0, $p['ingredientStock']);
        $this->assertEquals(500, $p['assets']);
    }

    public function test_the_model_knows_its_reasons_in_plain_words(): void
    {
        foreach (IngredientWaste::REASONS as $r) {
            $this->assertNotSame($r, IngredientWaste::reasonLabel($r), "{$r} has a plain-words label");
        }
    }
}
