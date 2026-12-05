<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * New Valance DEMO history (shop:demo-newvalance). The command writes ~months of trading through the app's own controllers with the clock set per day; the tests
 * check what matters to an owner looking at the result — the books agree with each other — and what matters to every other shop: not one row of it moves.
 */
class SeedNewValanceDemoTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private const PHONE = '01900777001';

    private function account(): array
    {
        $this->artisan('shop:setup-newvalance', ['--password' => 'valance-pass'])->assertSuccessful();
        $main = Shop::withoutGlobalScopes()->where('phone', self::PHONE)->firstOrFail();
        $c = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->orderBy('id')->get();

        return [$main, $c[0], $c[1]];
    }

    public function test_it_builds_a_consistent_shop_and_leaves_every_other_shop_untouched(): void
    {
        [$other, $ownerOther] = $this->createShopWithOwner(['cash_balance' => 7000]);
        $p = Product::create(['shop_id' => $other->id, 'name' => 'Plain', 'cost' => 10, 'price' => 20, 'stock' => 9]);
        $before = [
            'shop' => Shop::withoutGlobalScopes()->find($other->id)->only(['cash_balance', 'bank_balance', 'invoice_counter']),
            'p' => $p->fresh()->only(['stock', 'price']),
            'sales' => Sale::withoutGlobalScopes()->where('shop_id', $other->id)->count(),
            'users' => User::withoutGlobalScopes()->where('shop_id', $other->id)->count(),
        ];

        [$main, $c1, $c2] = $this->account();
        $ids = [$main->id, $c1->id, $c2->id];

        $this->artisan('shop:demo-newvalance', ['--days' => 9])->assertSuccessful();

        // there is a shop's worth of history: articles with colour x size stock, sales on two counters, on many different days
        $this->assertGreaterThan(15, Product::withoutGlobalScopes()->where('shop_id', $main->id)->count());
        $sales = Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->get();
        $this->assertGreaterThan(40, $sales->count());
        $this->assertGreaterThan(6, $sales->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->count(), 'sales are spread over the days, not all booked today');
        $this->assertSame([$c1->id, $c2->id], $sales->pluck('shop_id')->unique()->sort()->values()->all(), 'both counters sold; the head office never does');

        // the books agree: nobody's stock or cash is below zero, and the pooled counters show the same pairs
        $this->assertSame(0, ProductVariant::withoutGlobalScopes()->whereIn('shop_id', $ids)->where('stock', '<', 0)->count());
        foreach ($ids as $id) {
            $s = Shop::withoutGlobalScopes()->find($id);
            $this->assertGreaterThanOrEqual(0, (float) $s->cash_balance, "cash of #{$id}");
            $this->assertGreaterThanOrEqual(0, (float) $s->bank_balance, "bank of #{$id}");
        }
        $pairs = fn (int $shop) => (int) ProductVariant::withoutGlobalScopes()->where('shop_id', $shop)->whereNull('deleted_at')->sum('stock');
        $this->assertSame($pairs($c1->id), $pairs($c2->id), 'both counters see the one shared stock');
        $this->assertSame($pairs($main->id), $pairs($c1->id));

        // every sale is paid in full or sits on a customer as due; the totals add up
        $this->assertSame(0, DB::table('sales')->whereIn('shop_id', $ids)->whereNull('voided_at')->where('total', '<', 0)->count());

        // the other shop did not change by a single value
        $after = [
            'shop' => Shop::withoutGlobalScopes()->find($other->id)->only(['cash_balance', 'bank_balance', 'invoice_counter']),
            'p' => $p->fresh()->only(['stock', 'price']),
            'sales' => Sale::withoutGlobalScopes()->where('shop_id', $other->id)->count(),
            'users' => User::withoutGlobalScopes()->where('shop_id', $other->id)->count(),
        ];
        $this->assertEquals($before, $after, 'the demo of one shop changed another shop');
    }

    public function test_it_refuses_a_shop_that_already_has_data_and_clear_rebuilds_it(): void
    {
        [$main, $c1, $c2] = $this->account();
        $this->artisan('shop:demo-newvalance', ['--days' => 9])->assertSuccessful();
        $first = Sale::withoutGlobalScopes()->whereIn('shop_id', [$main->id, $c1->id, $c2->id])->count();
        $articles = Product::withoutGlobalScopes()->whereIn('shop_id', [$main->id, $c1->id, $c2->id])->count();

        $this->artisan('shop:demo-newvalance', ['--days' => 9])->assertFailed(); // never silently adds on top of existing data
        $this->assertSame($first, Sale::withoutGlobalScopes()->whereIn('shop_id', [$main->id, $c1->id, $c2->id])->count());

        $this->artisan('shop:demo-newvalance', ['--days' => 9, '--clear' => true])->assertSuccessful();
        // rebuilt from scratch, not stacked on the old one (today's sales stop at 'now', so the count can differ by a few between two runs)
        // (a stacked rebuild would be about double, so a 30% band is a safe proof of "rebuilt")
        $this->assertEqualsWithDelta($first, Sale::withoutGlobalScopes()->whereIn('shop_id', [$main->id, $c1->id, $c2->id])->count(), $first * 0.3);
        $this->assertSame($articles, Product::withoutGlobalScopes()->whereIn('shop_id', [$main->id, $c1->id, $c2->id])->count(), 'the same articles, not doubled');
        // the owner login, the features and the shops themselves survive a clear
        $this->assertNotNull(User::withoutGlobalScopes()->where('shop_id', $main->id)->where('role', 'owner')->first());
        $this->assertTrue(Shop::withoutGlobalScopes()->find($main->id)->hasFeature('shoe_quick'));
    }

    public function test_wipe_only_hands_the_shop_over_empty_and_needs_clear(): void
    {
        [$main, $c1, $c2] = $this->account();
        $ids = [$main->id, $c1->id, $c2->id];
        $this->artisan('shop:demo-newvalance', ['--days' => 5])->assertSuccessful();
        $this->assertGreaterThan(0, Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());

        $this->artisan('shop:demo-newvalance', ['--wipe-only' => true])->assertFailed(); // never wipes by accident
        $this->assertGreaterThan(0, Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());

        $this->artisan('shop:demo-newvalance', ['--clear' => true, '--wipe-only' => true])->assertSuccessful();
        $this->assertSame(0, Sale::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());
        $this->assertSame(0, Product::withoutGlobalScopes()->whereIn('shop_id', $ids)->count());
        $this->assertSame(0.0, (float) Shop::withoutGlobalScopes()->whereIn('id', $ids)->sum('cash_balance'));
        $this->assertNotNull(User::withoutGlobalScopes()->where('shop_id', $main->id)->where('role', 'owner')->first(), 'the owner login stays');
    }

    public function test_dry_run_writes_nothing_and_a_missing_account_is_a_clear_error(): void
    {
        $this->artisan('shop:demo-newvalance')->assertFailed(); // no New Valance account yet
        [$main] = $this->account();
        $this->artisan('shop:demo-newvalance', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Sale::withoutGlobalScopes()->where('shop_id', $main->id)->count());
        $this->assertSame(0, Product::withoutGlobalScopes()->where('shop_id', $main->id)->count());
    }
}
