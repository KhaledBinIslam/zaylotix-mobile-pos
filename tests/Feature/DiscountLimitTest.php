<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * feature discount_limit: the owner sets the most each staff login may
 * discount on one bill; the server refuses a bigger one. Shops without the
 * switch behave exactly as before.
 */
class DiscountLimitTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function staff($shop, ?float $limit): User
    {
        return User::create([
            'shop_id' => $shop->id, 'name' => 'Salesman', 'phone' => '018'.random_int(10000000, 99999999), 'password' => 'password',
            'role' => 'staff', 'lang' => 'bn', 'permissions' => ['pos'], 'max_discount_percent' => $limit,
        ]);
    }

    private function sell(User $user, Product $p, array $extra, float $pay)
    {
        return $this->actingAs($user, 'web')->postJson('/app/pos/checkout', array_merge([
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'payments' => [['method' => 'cash', 'amount' => $pay]],
        ], $extra));
    }

    public function test_a_salesman_cannot_discount_past_the_limit_but_can_up_to_it(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'discount_limit');
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 500, 'price' => 1000, 'stock' => 10]);
        $s = $this->staff($shop, 10);

        $this->sell($s, $p, ['discount' => 150], 850)->assertStatus(422); // 15% > 10%
        $this->assertSame(0, Sale::count());

        $this->sell($s, $p, ['discount' => 100], 900)->assertOk(); // exactly 10%
        $this->assertEquals(900.0, (float) Sale::first()->total);
    }

    public function test_a_line_discount_counts_the_same_as_an_overall_one(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'discount_limit');
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 500, 'price' => 1000, 'stock' => 10]);
        $s = $this->staff($shop, 10);

        $this->actingAs($s, 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $p->id, 'qty' => 1, 'discount' => 120]],
            'payments' => [['method' => 'cash', 'amount' => 880]],
        ])->assertStatus(422);

        // line 60 + overall 50 = 11% together: still refused
        $this->actingAs($s, 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $p->id, 'qty' => 1, 'discount' => 60]],
            'discount' => 50,
            'payments' => [['method' => 'cash', 'amount' => 890]],
        ])->assertStatus(422);
        $this->assertSame(0, Sale::count());
    }

    public function test_a_staff_login_with_no_limit_set_can_give_no_discount_but_can_still_sell_at_full_price(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'discount_limit');
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 500, 'price' => 1000, 'stock' => 10]);
        $s = $this->staff($shop, null);

        $this->sell($s, $p, ['discount' => 10], 990)->assertStatus(422);
        $this->sell($s, $p, [], 1000)->assertOk();
    }

    public function test_the_owner_is_never_limited(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'discount_limit');
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 500, 'price' => 1000, 'stock' => 10]);

        $this->sell($owner, $p, ['discount' => 400], 600)->assertOk();
        $this->assertEquals(600.0, (float) Sale::first()->total);
    }

    public function test_a_shop_without_the_switch_is_not_limited_at_all(): void
    {
        [$shop] = $this->createShopWithOwner();
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 500, 'price' => 1000, 'stock' => 10]);
        $s = $this->staff($shop, 0);

        $this->sell($s, $p, ['discount' => 300], 700)->assertOk();
        $this->assertEquals(700.0, (float) Sale::first()->total);
    }

    public function test_the_owner_sets_the_limit_from_the_staff_page_only_when_the_switch_is_on(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'discount_limit');
        $this->grantFeature($shop, 'cashier_management');

        $this->actingAs($owner, 'web')->post(route('app.staff.store'), [
            'name' => 'Rina', 'phone' => '01811110000', 'password' => 'abcd1234', 'permissions' => ['pos'], 'max_discount_percent' => 12.5,
        ])->assertRedirect();
        $rina = User::where('phone', '01811110000')->first();
        $this->assertEquals(12.5, (float) $rina->max_discount_percent);

        // a name-only edit that doesn't send the field leaves the limit alone
        $this->actingAs($owner, 'web')->put(route('app.staff.update', $rina->id), [
            'name' => 'Rina B', 'phone' => '01811110000',
        ])->assertRedirect();
        $this->assertEquals(12.5, (float) $rina->fresh()->max_discount_percent);

        $this->actingAs($owner, 'web')->put(route('app.staff.update', $rina->id), [
            'name' => 'Rina B', 'phone' => '01811110000', 'max_discount_percent' => 5,
        ])->assertRedirect();
        $this->assertEquals(5.0, (float) $rina->fresh()->max_discount_percent);

        $this->actingAs($owner, 'web')->put(route('app.staff.update', $rina->id), [
            'name' => 'Rina B', 'phone' => '01811110000', 'max_discount_percent' => 150,
        ])->assertSessionHasErrors('max_discount_percent');
    }
}
