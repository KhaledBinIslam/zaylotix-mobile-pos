<?php

namespace Tests\Feature;

use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** feature payment_accounts: which account a payment landed in, per branch, owner-only, shops without the switch untouched. */
class PaymentAccountsTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function acct(Shop $shop, string $method, string $name, int $order = 0): PaymentAccount
    {
        return PaymentAccount::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'method' => $method, 'name' => $name, 'sort_order' => $order]);
    }

    private function inertiaHeaders(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())];
    }

    private function sell($owner, Product $p, array $payments)
    {
        return $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', ['items' => [['product_id' => $p->id, 'qty' => 1]], 'payments' => $payments]);
    }

    public function test_a_payment_lands_in_the_picked_account_or_the_default_one(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'payment_accounts');
        $b1 = $this->acct($shop, 'bkash', 'bKash personal', 0);
        $b2 = $this->acct($shop, 'bkash', 'bKash merchant', 1);
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 300, 'price' => 1000, 'stock' => 10]);

        $this->sell($owner, $p, [['method' => 'bkash', 'amount' => 1000, 'payment_account_id' => $b2->id]])->assertOk();
        $this->sell($owner, $p, [['method' => 'bkash', 'amount' => 1000]])->assertOk();

        $ids = \App\Models\SalePayment::withoutGlobalScopes()->orderBy('id')->pluck('payment_account_id')->all();
        $this->assertSame([$b2->id, $b1->id], $ids);
    }

    public function test_another_shops_account_id_is_never_accepted(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        [$other] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'payment_accounts');
        $mine = $this->acct($shop, 'bkash', 'mine');
        $theirs = $this->acct($other, 'bkash', 'theirs');
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 300, 'price' => 1000, 'stock' => 10]);

        $this->sell($owner, $p, [['method' => 'bkash', 'amount' => 1000, 'payment_account_id' => $theirs->id]])->assertOk();
        $this->assertSame($mine->id, \App\Models\SalePayment::withoutGlobalScopes()->first()->payment_account_id);
    }

    public function test_a_shop_without_the_switch_records_no_account(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->acct($shop, 'bkash', 'x');
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 300, 'price' => 1000, 'stock' => 10]);

        $this->sell($owner, $p, [['method' => 'bkash', 'amount' => 1000]])->assertOk();
        $this->assertNull(\App\Models\SalePayment::withoutGlobalScopes()->first()->payment_account_id);
        $this->actingAs($owner, 'web')->get('/app/payment-accounts')->assertStatus(403); // the feature middleware refuses
    }

    public function test_the_page_totals_what_each_account_received_and_a_staff_login_is_refused(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'payment_accounts');
        $cash = $this->acct($shop, 'cash', 'Cash', 0);
        $b1 = $this->acct($shop, 'bkash', 'bKash A', 1);
        $b2 = $this->acct($shop, 'bkash', 'bKash B', 2);
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 300, 'price' => 1000, 'stock' => 10]);

        $this->sell($owner, $p, [['method' => 'cash', 'amount' => 400], ['method' => 'bkash', 'amount' => 600, 'payment_account_id' => $b2->id]])->assertOk();
        $this->sell($owner, $p, [['method' => 'bkash', 'amount' => 1000]])->assertOk();

        $page = $this->actingAs($owner, 'web')->get('/app/payment-accounts', $this->inertiaHeaders())->json();
        $rows = collect($page['props']['branchRows'][0]['accounts'])->keyBy('name');
        $this->assertEquals(400, $rows['Cash']['net']);
        $this->assertEquals(1000, $rows['bKash A']['net']);
        $this->assertEquals(600, $rows['bKash B']['net']);
        $this->assertEquals(2000, $page['props']['totalReceived']);

        $staff = User::create(['shop_id' => $shop->id, 'name' => 'S', 'phone' => '01899990000', 'password' => 'password', 'role' => 'staff', 'lang' => 'bn', 'permissions' => ['pos']]);
        $this->actingAs($staff, 'web')->get('/app/payment-accounts')->assertStatus(403);
    }

    public function test_add_take_and_transfer_move_the_shop_balances_and_show_in_the_totals(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'payment_accounts');
        $cash = $this->acct($shop, 'cash', 'Cash', 0);
        $bk = $this->acct($shop, 'bkash', 'bKash', 1);
        $bank = $this->acct($shop, 'bank', 'City Bank', 2);
        $shop->update(['cash_balance' => 1000, 'bank_balance' => 500]);

        $this->actingAs($owner, 'web')->post(route('app.paymentAccounts.entry', $bk->id), ['kind' => 'add', 'amount' => 300])->assertRedirect();
        $this->assertEquals(800, (float) $shop->fresh()->bank_balance);
        $this->actingAs($owner, 'web')->post(route('app.paymentAccounts.entry', $cash->id), ['kind' => 'take', 'amount' => 200])->assertRedirect();
        $this->assertEquals(800, (float) $shop->fresh()->cash_balance);

        // wallet -> bank: same bucket, balances do not move; cash -> wallet: the two buckets move
        $this->actingAs($owner, 'web')->post(route('app.paymentAccounts.transfer'), ['from_id' => $bk->id, 'to_id' => $bank->id, 'amount' => 100])->assertRedirect();
        $this->assertEquals([800, 800], [(float) $shop->fresh()->cash_balance, (float) $shop->fresh()->bank_balance]);
        $this->actingAs($owner, 'web')->post(route('app.paymentAccounts.transfer'), ['from_id' => $cash->id, 'to_id' => $bk->id, 'amount' => 300])->assertRedirect();
        $this->assertEquals([500, 1100], [(float) $shop->fresh()->cash_balance, (float) $shop->fresh()->bank_balance]);

        $rows = collect($this->actingAs($owner, 'web')->get('/app/payment-accounts', $this->inertiaHeaders())->json('props.branchRows.0.accounts'))->keyBy('name');
        $this->assertEquals(-500, $rows['Cash']['net']);   // -200 take, -300 moved
        $this->assertEquals(500, $rows['bKash']['net']);   // +300 add, -100 to bank, +300 from cash
        $this->assertEquals(100, $rows['City Bank']['net']);
    }

    public function test_an_owner_cannot_touch_another_shops_account(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        [$other] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'payment_accounts');
        $theirs = $this->acct($other, 'cash', 'theirs');

        $this->actingAs($owner, 'web')->post(route('app.paymentAccounts.entry', $theirs->id), ['kind' => 'add', 'amount' => 50])->assertNotFound();
        $this->actingAs($owner, 'web')->get(route('app.paymentAccounts.show', $theirs->id))->assertNotFound();
    }
}
