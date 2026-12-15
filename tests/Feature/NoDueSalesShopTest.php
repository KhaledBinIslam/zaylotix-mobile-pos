<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** New Balance never sells on due: with --no-due the due ledger is gone and the server refuses a part-paid bill. Without it nothing changes. */
class NoDueSalesShopTest extends TestCase
{
    use RefreshDatabase;

    private function makeShop(string $phone, bool $noDue): array
    {
        $this->artisan('shop:setup-shoe-outlet', array_filter(['name' => 'Shop '.$phone, '--phone' => $phone, '--password' => 'secret123', '--no-due' => $noDue]))->assertSuccessful();
        $shop = Shop::withoutGlobalScopes()->where('phone', $phone)->firstOrFail();
        $owner = User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        Tenancy::set($shop->id);
        $product = Product::create(['name' => 'Sandal', 'price' => 1000, 'cost' => 600, 'stock' => 10]);
        Tenancy::clear();

        return [$shop, $owner, $product];
    }

    private function sell(User $owner, Product $product, array $payments)
    {
        Tenancy::clear();

        return $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payments' => $payments,
            'customer_phone' => '01711000111',
            'customer_name' => 'Rahim',
        ]);
    }

    public function test_a_no_due_shop_refuses_credit_and_part_payment_but_sells_when_paid_in_full(): void
    {
        [$shop, $owner, $product] = $this->makeShop('01711000001', true);
        $this->assertTrue($shop->fresh()->hasFeature('no_due_sales'));

        $this->sell($owner, $product, [])->assertStatus(422);
        $this->sell($owner, $product, [['method' => 'cash', 'amount' => 400]])->assertStatus(422);
        $this->assertSame(10, (int) $product->fresh()->stock, 'a refused bill takes nothing off the shelf');

        $this->sell($owner, $product, [['method' => 'cash', 'amount' => 400], ['method' => 'bkash', 'amount' => 600]])->assertOk();
        $this->assertSame(9, (int) $product->fresh()->stock);
        $this->assertSame(0.0, (float) Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->sum('due'));
    }

    public function test_the_due_ledger_page_is_closed_only_for_the_no_due_shop(): void
    {
        [, $owner] = $this->makeShop('01711000002', true);
        $this->actingAs($owner, 'web')->get('/app/customers')->assertRedirect(route('app.home'));
        $this->actingAs($owner, 'web')->get('/app/customer-list')->assertOk();

        [$shop, $other, $product] = $this->makeShop('01711000003', false);
        $this->assertFalse($shop->fresh()->hasFeature('no_due_sales'));
        Tenancy::clear();
        $this->actingAs($other, 'web')->get('/app/customers')->assertOk();
        $this->sell($other, $product, [['method' => 'cash', 'amount' => 400]])->assertOk();
        $this->assertSame(600.0, (float) Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->sum('due'));
    }

    public function test_the_switch_is_refused_while_somebody_still_owes(): void
    {
        [$shop] = $this->makeShop('01711000004', false);
        Tenancy::set($shop->id);
        Customer::create(['name' => 'Karim', 'phone' => '01711000999', 'due' => 250]);
        Tenancy::clear();

        $this->artisan('shop:setup-shoe-outlet', ['name' => $shop->name, '--phone' => $shop->phone, '--no-due' => true])->assertFailed();
        $this->assertFalse($shop->fresh()->hasFeature('no_due_sales'));
    }
}
