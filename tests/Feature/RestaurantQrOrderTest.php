<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Sale;
use App\Models\TableOrder;
use App\Models\TableOrderItem;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Customer self-ordering by QR: scan -> menu -> order lands on the table's open order -> kitchen sees it -> cashier bills cash.
 */
class RestaurantQrOrderTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private function restaurant(): array
    {
        [$shop, $owner] = $this->createShopWithOwner(['catalog_slug' => 'demo-resto']);
        foreach (['restaurant_tables', 'accounts'] as $f) {
            $this->grantFeature($shop, $f);
        }
        Tenancy::set($shop->id);
        $table = RestaurantTable::create(['shop_id' => $shop->id, 'name' => 'টেবিল ১', 'status' => 'free', 'qr_token' => 'tok1234abcd']);
        $biryani = Product::create(['shop_id' => $shop->id, 'name' => 'চিকেন বিরিয়ানি', 'cost' => 140, 'price' => 220, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => true]);
        $coke = Product::create(['shop_id' => $shop->id, 'name' => 'কোক', 'cost' => 25, 'price' => 40, 'stock' => 3, 'stock_mode' => Product::STOCK_MODE_TRACKED, 'show_in_catalog' => true]);
        $hidden = Product::create(['shop_id' => $shop->id, 'name' => 'Hidden', 'cost' => 1, 'price' => 2, 'stock' => 5, 'stock_mode' => Product::STOCK_MODE_TRACKED, 'show_in_catalog' => false]);
        Tenancy::clear();

        return [$shop, $owner, $table, $biryani, $coke, $hidden];
    }

    public function test_the_menu_page_lists_visible_dishes_and_tables_without_a_login(): void
    {
        [, , , $biryani, , $hidden] = $this->restaurant();

        $this->get('/menu/demo-resto?t=tok1234abcd')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Public/TableMenu')->where('selected', 'tok1234abcd')
            ->has('items', 2)->where('items.0.name', fn ($n) => $n !== 'Hidden')->has('tables', 1)
            ->missing('items.0.cost'));
        $this->get('/menu/no-such-shop')->assertNotFound();
    }

    public function test_a_customer_order_lands_on_the_tables_open_order_and_is_billed_in_cash(): void
    {
        [$shop, $owner, $table, $biryani, $coke] = $this->restaurant();

        $this->postJson('/menu/demo-resto/order', ['table_token' => 'tok1234abcd', 'name' => 'Rahim', 'note' => 'ঝাল কম',
            'items' => [['product_id' => $biryani->id, 'qty' => 2], ['product_id' => $coke->id, 'qty' => 1]]])
            ->assertOk()->assertJson(['ok' => true, 'table' => 'টেবিল ১', 'count' => 3]);

        $order = TableOrder::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->first();
        $this->assertSame('open', $order->status);
        $this->assertSame('occupied', $table->fresh()->status);
        $this->assertSame('Rahim', $order->customer_name);
        $this->assertSame('ঝাল কম', $order->kitchen_note);
        $this->assertEquals(2, TableOrderItem::withoutGlobalScopes()->where('table_order_id', $order->id)->where('source', 'qr')->count());
        $this->assertEquals(2.0, (float) Product::withoutGlobalScopes()->whereKey($coke->id)->value('stock'), 'tracked drink: 3 - 1 = 2');

        // a second round from the same table joins the SAME order
        $this->postJson('/menu/demo-resto/order', ['table_token' => 'tok1234abcd', 'items' => [['product_id' => $coke->id, 'qty' => 1]]])->assertOk();
        $this->assertSame(1, TableOrder::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->count());

        // the kitchen screen shows it at once, tagged as a QR order
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->actingAs($owner, 'web')->get('/app/kds')->assertOk()->assertInertia(fn ($p) => $p
            ->has('openOrders', 1)->where('openOrders.0.items.0.source', 'qr')->where('openOrders.0.kitchen_note', 'ঝাল কম'));

        // the cashier bills the same order in cash
        $cash0 = (float) $shop->fresh()->cash_balance;
        $this->actingAs($owner, 'web')->post("/app/restaurant/orders/{$order->id}/bill", ['payments' => [['method' => 'cash', 'amount' => 520]]])->assertSessionHasNoErrors();
        $sale = Sale::withoutGlobalScopes()->where('table_order_id', $order->id)->first();
        $this->assertNotNull($sale);
        $this->assertEquals(520.0, (float) $sale->total);
        $this->assertEquals($cash0 + 520, (float) $shop->fresh()->cash_balance);
        $this->assertSame('free', $table->fresh()->status);
    }

    public function test_refused_orders_change_nothing(): void
    {
        [, , $table, $biryani, $coke, $hidden] = $this->restaurant();
        $post = fn (array $b) => $this->postJson('/menu/demo-resto/order', $b);

        $post(['table_token' => 'nope', 'items' => [['product_id' => $biryani->id, 'qty' => 1]]])->assertStatus(422);
        $post(['table_token' => 'tok1234abcd', 'items' => [['product_id' => $hidden->id, 'qty' => 1]]])->assertStatus(422);
        $post(['table_token' => 'tok1234abcd', 'items' => [['product_id' => $coke->id, 'qty' => 5]]])->assertStatus(422); // only 3 left
        $post(['table_token' => 'tok1234abcd', 'items' => [['product_id' => $biryani->id, 'qty' => 99]]])->assertStatus(422);
        $post(['table_token' => 'tok1234abcd', 'items' => []])->assertStatus(422);

        $this->assertSame(0, TableOrder::withoutGlobalScopes()->count());
        $this->assertSame('free', $table->fresh()->status);
        $this->assertEquals(3.0, (float) Product::withoutGlobalScopes()->whereKey($coke->id)->value('stock'));
    }

    public function test_another_shops_table_token_or_dish_is_not_usable(): void
    {
        [, , , $biryani] = $this->restaurant();
        [$other] = $this->createShopWithOwner(['catalog_slug' => 'other-resto']);
        $this->grantFeature($other, 'restaurant_tables');
        Tenancy::set($other->id);
        $theirs = Product::create(['shop_id' => $other->id, 'name' => 'Theirs', 'cost' => 1, 'price' => 2, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => true]);
        Tenancy::clear();

        // this shop's table token on the other shop's URL, and the other shop's dish on this shop's table
        $this->postJson('/menu/other-resto/order', ['table_token' => 'tok1234abcd', 'items' => [['product_id' => $theirs->id, 'qty' => 1]]])->assertStatus(422);
        $this->postJson('/menu/demo-resto/order', ['table_token' => 'tok1234abcd', 'items' => [['product_id' => $theirs->id, 'qty' => 1]]])->assertStatus(422);
        $this->assertSame(0, TableOrder::withoutGlobalScopes()->count());
    }

    public function test_the_owner_gets_a_qr_sheet_with_a_token_for_every_table(): void
    {
        [$shop, $owner] = $this->restaurant();
        Tenancy::set($shop->id);
        RestaurantTable::create(['shop_id' => $shop->id, 'name' => 'টেবিল ২', 'status' => 'free']); // no token yet
        Tenancy::clear();
        Tenancy::forgetShopCache();

        $this->actingAs($owner, 'web')->get('/app/restaurant/qr')->assertOk()->assertInertia(fn ($p) => $p
            ->component('App/Restaurant/Qr')->has('tables', 2)->where('tables.1.url', fn ($u) => str_contains($u, '/menu/demo-resto?t=')));
        $this->assertSame(0, RestaurantTable::withoutGlobalScopes()->whereNull('qr_token')->count());
    }
}
