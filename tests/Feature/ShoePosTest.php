<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * New Valance (shoe_quick) — the sales side: the "amount paid" discount maths, the late-entered sale (sold_at), the shared-stock last-pair safety, the Bills
 * page and the exchange "recent bills" helper. The same payloads sent by a shop WITHOUT the switch must behave exactly as before (sold_at ignored, no
 * recent list, 403 on the new page).
 */
class ShoePosTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private function asUser(User $user)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user, 'web');
    }

    /** @return array{0: Shop, 1: Shop, 2: User, 3: User} head + counter, with the pool and the switch */
    private function pooledShoeShops(bool $switch = true): array
    {
        [$main, $mainOwner] = $this->createShopWithOwner();
        $this->grantFeature($main, 'shared_catalog');
        $this->grantFeature($main, 'shared_stock_pool');
        [$branch, $branchOwner] = $this->createShopWithOwner(['parent_shop_id' => $main->id]);
        if ($switch) {
            $this->grantFeature($main, 'shoe_quick');
            $this->grantFeature($branch, 'shoe_quick');
        }

        return [$main, $branch, $mainOwner, $branchOwner];
    }

    /** one shoe (MRP 2500, cost 1500) with a size-40 Black variant holding $stock pairs in every pooled copy; returns [main variant, branch product, branch variant] */
    private function shoeIn(Shop $main, Shop $branch, int $stock = 10): array
    {
        $p = Product::create(['shop_id' => $main->id, 'name' => 'Ladies Pump', 'cost' => 1500, 'price' => 2500, 'stock' => $stock]);
        $v = ProductVariant::create(['shop_id' => $main->id, 'product_id' => $p->id, 'size' => '40', 'color' => 'Black', 'stock' => $stock, 'price' => 2500]);
        $bp = Product::withoutGlobalScopes()->where('shop_id', $branch->id)->where('master_product_id', $p->id)->firstOrFail();
        $bv = ProductVariant::withoutGlobalScopes()->where('product_id', $bp->id)->firstOrFail();

        return [$v, $bp, $bv];
    }

    private function checkout(User $user, Product $p, ProductVariant $v, int $qty, float $discount, float $paid, array $extra = [])
    {
        return $this->asUser($user)->postJson('/app/pos/checkout', array_merge([
            'items' => [['product_id' => $p->id, 'product_variant_id' => $v->id, 'qty' => $qty, 'discount' => $discount]],
            'payments' => [['method' => 'cash', 'amount' => $paid]],
        ], $extra));
    }

    // ---------------------------------------------------------------- auto discount

    public function test_the_sold_amount_becomes_a_normal_line_discount_and_the_report_figures_follow(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops();
        [, $bp, $bv] = $this->shoeIn($main, $branch);

        // MRP 2500, customer pays 2300 per pair, 2 pairs -> the screen sends discount = (2500 - 2300) * 2 = 400
        $this->checkout($owner, $bp, $bv, 2, 400, 4600)->assertOk();

        $sale = Sale::where('shop_id', $branch->id)->latest('id')->firstOrFail();
        $item = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();
        $this->assertEquals(400, (float) $item->discount, 'the discount is saved on the line, like any other line discount');
        $this->assertEquals(2500, (float) $item->price, 'the line keeps the MRP as its price');
        $this->assertEquals(4600, (float) $sale->total);
        $this->assertEquals(4600 - 2 * 1500, (float) $sale->profit, 'profit = what was really paid - cost');

        Tenancy::set($branch->id);
        $stats = Reports::rangeStats(now()->toDateString(), now()->toDateString());
        $this->assertEquals(4600, (float) $stats['salesAmt']);
        $this->assertEquals(1, $stats['count']);
    }

    // ---------------------------------------------------------------- late entry

    public function test_a_late_sale_is_booked_on_the_chosen_day_reduces_shared_stock_now_and_shows_in_that_days_report(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops();
        [$mv, $bp, $bv] = $this->shoeIn($main, $branch);
        $cashBefore = (float) $branch->fresh()->cash_balance;
        $day = now()->subDays(2)->setTime(13, 0);

        $this->checkout($owner, $bp, $bv, 1, 200, 2300, ['sold_at' => $day->format('Y-m-d H:i')])->assertOk();

        $sale = Sale::where('shop_id', $branch->id)->latest('id')->firstOrFail();
        $this->assertSame($day->toDateString(), substr((string) $sale->date, 0, 10));
        $this->assertSame('13:00:00', substr((string) $sale->time, 0, 8));
        $this->assertEquals(9, (float) $mv->fresh()->stock, 'the shared pool drops now, in both counters');
        $this->assertEquals(9, (float) $bv->fresh()->stock);
        $this->assertEquals($cashBefore + 2300, (float) $branch->fresh()->cash_balance, 'the money is in the drawer today, so it is booked today');

        $log = ActivityLog::where('action', 'sale.late_entry')->where('subject_id', $sale->id)->first();
        $this->assertNotNull($log, 'the late entry is activity-logged');

        Tenancy::set($branch->id);
        $thatDay = Reports::rangeStats($day->toDateString(), $day->toDateString());
        $today = Reports::rangeStats(now()->toDateString(), now()->toDateString());
        $this->assertEquals(2300, (float) $thatDay['salesAmt']);
        $this->assertEquals(1, $thatDay['count']);
        $this->assertEquals(0, (float) $today['salesAmt'], 'it is not in today');
    }

    public function test_a_late_sale_cannot_be_in_the_future_and_a_cashier_cannot_go_back_more_than_35_days(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops();
        [, $bp, $bv] = $this->shoeIn($main, $branch);

        $this->checkout($owner, $bp, $bv, 1, 0, 2500, ['sold_at' => now()->addDay()->format('Y-m-d H:i')])->assertStatus(422);
        $this->assertSame(0, Sale::where('shop_id', $branch->id)->count());

        // the owner may enter an old one
        $this->checkout($owner, $bp, $bv, 1, 0, 2500, ['sold_at' => now()->subDays(60)->format('Y-m-d H:i')])->assertOk();

        // a cashier with the POS grant: 36 days back is refused, 10 days back is fine
        $cashier = User::create(['shop_id' => $branch->id, 'name' => 'Cashier', 'phone' => '01711'.random_int(100000, 999999), 'password' => 'password', 'role' => 'cashier', 'lang' => 'bn', 'permissions' => ['pos']]);
        $this->checkout($cashier, $bp, $bv, 1, 0, 2500, ['sold_at' => now()->subDays(36)->format('Y-m-d H:i')])->assertStatus(422);
        $this->checkout($cashier, $bp, $bv, 1, 0, 2500, ['sold_at' => now()->subDays(10)->format('Y-m-d H:i')])->assertOk();
    }

    public function test_a_shop_without_the_switch_ignores_sold_at_completely(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops(switch: false);
        [, $bp, $bv] = $this->shoeIn($main, $branch);

        $this->checkout($owner, $bp, $bv, 1, 0, 2500, ['sold_at' => now()->subDays(5)->format('Y-m-d H:i')])->assertOk();

        $sale = Sale::where('shop_id', $branch->id)->latest('id')->firstOrFail();
        $this->assertSame(now()->toDateString(), substr((string) $sale->date, 0, 10), 'booked today, exactly as before');
        $this->assertSame(0, ActivityLog::where('action', 'sale.late_entry')->count());
    }

    // ---------------------------------------------------------------- shared stock, last pair

    public function test_the_last_pair_of_a_pooled_article_cannot_be_sold_twice_even_from_a_stale_counter_row(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops();
        [$mv, $bp, $bv] = $this->shoeIn($main, $branch, 1);

        // the other counter just sold the last pair: the pool's own figure is 0, but THIS counter's row is a stale 1
        ProductVariant::withoutGlobalScopes()->whereKey($mv->id)->update(['stock' => 0]);
        ProductVariant::withoutGlobalScopes()->whereKey($bv->id)->update(['stock' => 1]);

        $this->checkout($owner, $bp, $bv, 1, 0, 2500)->assertStatus(422);
        $this->assertSame(0, Sale::where('shop_id', $branch->id)->count(), 'nothing was sold');
        $this->assertEquals(0, (float) $mv->fresh()->stock, 'and the pool did not go negative');
    }

    public function test_selling_the_last_pair_at_one_counter_empties_both_counters(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops();
        [$mv, $bp, $bv] = $this->shoeIn($main, $branch, 1);

        $this->checkout($owner, $bp, $bv, 1, 0, 2500)->assertOk();
        $this->assertEquals(0, (float) $mv->fresh()->stock);
        $this->assertEquals(0, (float) $bv->fresh()->stock);
        $this->checkout($owner, $bp, $bv, 1, 0, 2500)->assertStatus(422);
    }

    // ---------------------------------------------------------------- bills page

    public function test_the_bills_page_lists_this_counter_or_every_counter_and_flags_a_late_entry(): void
    {
        [$main, $branch, $mainOwner, $owner] = $this->pooledShoeShops();
        [, $bp, $bv] = $this->shoeIn($main, $branch, 20);
        $this->checkout($owner, $bp, $bv, 1, 100, 2400)->assertOk();
        $this->checkout($owner, $bp, $bv, 1, 0, 2500, ['sold_at' => now()->subDay()->format('Y-m-d H:i')])->assertOk();

        // a sale at a sibling counter of the same business
        $sibling = Shop::create(['name' => 'Counter 2', 'phone' => '018'.random_int(10000000, 99999999), 'parent_shop_id' => $main->id, 'plan' => 'trial', 'status' => 'active', 'sales_mode' => 'both', 'lang' => 'bn', 'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(), 'invoice_counter' => 5000, 'cash_balance' => 0, 'bank_balance' => 0, 'capital' => 0, 'vat_mode' => 'none', 'onboarded_at' => now()]);
        $this->grantFeature($sibling, 'shoe_quick');
        Sale::withoutGlobalScopes()->create(['shop_id' => $sibling->id, 'invoice_no' => 'INV-9001', 'date' => now()->toDateString(), 'time' => '10:00:00', 'subtotal' => 900, 'discount' => 0, 'total' => 900, 'profit' => 100, 'payment_mode' => 'cash', 'sale_type' => 'retail']);

        $this->asUser($owner)->get('/app/shoe/bills?range=7d')->assertOk()->assertInertia(function ($page) {
            $props = $page->toArray()['props'];
            $this->assertSame('App/Shoe/Bills', $page->toArray()['component']);
            $this->assertCount(2, $props['bills'], 'this counter only');
            $this->assertTrue((bool) $props['hasBranches']);
            $late = collect($props['bills'])->firstWhere('late', true);
            $this->assertNotNull($late, 'the late entry is flagged');
            $discounted = collect($props['bills'])->firstWhere('discount', 100.0);
            $this->assertNotNull($discounted);
            $this->assertEquals(1, $discounted['pairs']);
        });

        $this->asUser($owner)->get('/app/shoe/bills?range=7d&all=1')->assertOk()->assertInertia(function ($page) {
            $bills = collect($page->toArray()['props']['bills']);
            $this->assertCount(3, $bills, 'every counter of the business');
            $this->assertFalse($bills->firstWhere('invoice_no', 'INV-9001')['mine'], 'a sibling bill is shown but not opened here');
        });

        $this->asUser($owner)->get('/app/shoe/bills?range=7d&q=INV-9001&all=1')->assertOk()->assertInertia(
            fn ($page) => $this->assertCount(1, $page->toArray()['props']['bills'])
        );
    }

    public function test_the_bills_page_is_closed_to_a_shop_without_the_switch_and_never_shows_another_business(): void
    {
        [$plain, $plainOwner] = $this->createShopWithOwner();
        $this->asUser($plainOwner)->getJson('/app/shoe/bills')->assertStatus(403);

        [$main, $branch, , $owner] = $this->pooledShoeShops();
        [$other, $otherOwner] = $this->createShopWithOwner();
        $this->grantFeature($other, 'shoe_quick');
        Sale::withoutGlobalScopes()->create(['shop_id' => $other->id, 'invoice_no' => 'INV-OTHER', 'date' => now()->toDateString(), 'time' => '10:00:00', 'subtotal' => 1, 'discount' => 0, 'total' => 1, 'profit' => 0, 'payment_mode' => 'cash', 'sale_type' => 'retail']);

        $this->asUser($owner)->get('/app/shoe/bills?all=1&range=7d')->assertOk()->assertInertia(function ($page) {
            $this->assertNull(collect($page->toArray()['props']['bills'])->firstWhere('invoice_no', 'INV-OTHER'));
        });
    }

    // ---------------------------------------------------------------- exchange helpers

    public function test_the_exchange_recent_list_is_only_for_the_shoe_shop(): void
    {
        [$main, $branch, , $owner] = $this->pooledShoeShops();
        $this->grantFeature($branch, 'returns');
        [, $bp, $bv] = $this->shoeIn($main, $branch, 20);
        $this->checkout($owner, $bp, $bv, 1, 0, 2500)->assertOk();

        $res = $this->asUser($owner)->getJson('/app/returns/lookup?recent=1')->assertOk();
        $this->assertCount(1, $res->json('sales'));

        // no recent flag: the old empty answer
        $this->asUser($owner)->getJson('/app/returns/lookup')->assertOk()->assertJson(['sales' => []]);

        // a shop without the switch gets the old empty answer even with the flag
        [$plain, $plainOwner] = $this->createShopWithOwner();
        $this->grantFeature($plain, 'returns');
        $p = Product::create(['shop_id' => $plain->id, 'name' => 'Pen', 'cost' => 5, 'price' => 10, 'stock' => 5]);
        $this->asUser($plainOwner)->postJson('/app/pos/checkout', ['items' => [['product_id' => $p->id, 'qty' => 1]], 'payments' => [['method' => 'cash', 'amount' => 10]]])->assertOk();
        $this->asUser($plainOwner)->getJson('/app/returns/lookup?recent=1')->assertOk()->assertJson(['sales' => []]);
    }
}
