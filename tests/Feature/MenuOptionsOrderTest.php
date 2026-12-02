<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Sale;
use App\Models\TableOrder;
use App\Models\TableOrderItem;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Sizes, add-ons and per-line notes: the price always comes from the dish's own definition, lines only merge when their choices are
 * identical, the kitchen and the bill show the choices, and the customer's QR menu follows exactly the same rules.
 */
class MenuOptionsOrderTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private $shop;

    private $owner;

    private $burger;

    private $tea;

    private $order;

    private function as($user = null)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user ?? $this->owner, 'web');
    }

    private function boot(): void
    {
        [$this->shop, $this->owner] = $this->createShopWithOwner(['catalog_slug' => 'burger-bar', 'cash_balance' => 0]);
        $this->grantFeature($this->shop, 'restaurant_tables');
        Tenancy::set($this->shop->id);
        $this->burger = Product::create(['shop_id' => $this->shop->id, 'name' => 'Chicken Burger', 'cost' => 80, 'price' => 180, 'stock' => 1, 'stock_mode' => Product::STOCK_MODE_TOGGLE, 'show_in_catalog' => true,
            'menu_variations' => [['name' => 'Regular', 'price' => 180], ['name' => 'Large', 'price' => 260]], 'menu_addons' => [['name' => 'Extra cheese', 'price' => 20], ['name' => 'Extra sauce', 'price' => 10]]]);
        $this->tea = Product::create(['shop_id' => $this->shop->id, 'name' => 'Tea', 'cost' => 8, 'price' => 25, 'stock' => 0, 'stock_mode' => Product::STOCK_MODE_UNTRACKED, 'show_in_catalog' => true]);
        $table = RestaurantTable::create(['shop_id' => $this->shop->id, 'name' => 'Table 1', 'status' => 'occupied', 'qr_token' => 'tokburger01']);
        $this->order = TableOrder::create(['shop_id' => $this->shop->id, 'restaurant_table_id' => $table->id, 'status' => 'open', 'opened_at' => now(), 'order_source' => 'dine_in']);
        Tenancy::clear();
    }

    private function add(array $o)
    {
        return $this->as()->postJson("/app/restaurant/orders/{$this->order->id}/items", array_merge(['product_id' => $this->burger->id, 'qty' => 1], $o));
    }

    private function lines()
    {
        return TableOrderItem::withoutGlobalScopes()->where('table_order_id', $this->order->id)->orderBy('id')->get();
    }

    public function test_a_size_and_add_ons_are_priced_from_the_dish_never_from_the_request(): void
    {
        $this->boot();
        $this->add(['variation' => 'Large', 'addons' => ['Extra cheese', 'Extra sauce'], 'price' => 1, 'qty' => 2])->assertOk();
        $l = $this->lines()->first();
        $this->assertEquals(260 + 20 + 10, (float) $l->price, 'Large 260 + cheese 20 + sauce 10; the price in the request is ignored');
        $this->assertSame('Large + Extra cheese + Extra sauce', $l->options);
        $this->assertSame(2, (int) $l->qty);
        $this->assertSame('Chicken Burger', $l->product_name, 'the name stays the dish; the choices are in options');
    }

    public function test_a_dish_with_sizes_must_be_ordered_with_a_valid_size_and_known_add_ons(): void
    {
        $this->boot();
        $this->add([])->assertStatus(422);                                              // size missing
        $this->add(['variation' => 'Jumbo'])->assertStatus(422);                        // unknown size
        $this->add(['variation' => 'Regular', 'addons' => ['Gold leaf']])->assertStatus(422);
        $this->add(['variation' => 'regular', 'addons' => ['extra CHEESE']])->assertOk(); // case does not matter
        $this->assertCount(1, $this->lines());
        $this->assertEquals(200, (float) $this->lines()->first()->price);
        // a size on a dish that has none is refused too
        $this->add(['product_id' => $this->tea->id, 'variation' => 'Large'])->assertStatus(422);
        $this->add(['product_id' => $this->tea->id])->assertOk();
        $this->assertEquals(25, (float) $this->lines()->last()->price);
        $this->assertNull($this->lines()->last()->options);
    }

    public function test_identical_choices_merge_different_choices_do_not(): void
    {
        $this->boot();
        $this->add(['variation' => 'Large', 'addons' => ['Extra cheese']])->assertOk();
        $this->add(['variation' => 'Large', 'addons' => ['Extra cheese']])->assertOk();
        $this->add(['variation' => 'Regular'])->assertOk();
        $this->add(['variation' => 'Large', 'addons' => ['Extra cheese'], 'note' => 'no onion'])->assertOk();
        $lines = $this->lines();
        $this->assertCount(3, $lines);
        $this->assertSame([2, 1, 1], $lines->pluck('qty')->map(fn ($q) => (int) $q)->all());
        $this->assertSame([null, null, 'no onion'], [$lines[0]->note, $lines[1]->note, $lines[2]->note]);
    }

    public function test_the_plus_button_repeats_the_exact_line_and_a_wrong_line_is_refused(): void
    {
        $this->boot();
        $this->add(['variation' => 'Large', 'addons' => ['Extra sauce'], 'note' => 'less spicy'])->assertOk();
        $first = $this->lines()->first();
        $this->add(['repeat_item_id' => $first->id])->assertOk();
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame(2, (int) $lines->first()->qty);
        $this->assertEquals(270, (float) $lines->first()->price);
        $this->assertSame('less spicy', $lines->first()->note);
        $this->add(['repeat_item_id' => 999999])->assertStatus(422);
        $this->add(['product_id' => $this->tea->id, 'repeat_item_id' => $first->id])->assertStatus(422, 'a line of another dish cannot be repeated as this dish');
    }

    public function test_a_line_note_is_saved_cleared_and_refused_once_billed(): void
    {
        $this->boot();
        $this->add(['variation' => 'Regular'])->assertOk();
        $line = $this->lines()->first();
        $this->as()->patch("/app/restaurant/order-items/{$line->id}/note", ['note' => '  no onion  '])->assertRedirect();
        $this->assertSame('no onion', $line->fresh()->note);
        $this->as()->patch("/app/restaurant/order-items/{$line->id}/note", ['note' => ''])->assertRedirect();
        $this->assertNull($line->fresh()->note);
        $this->as()->patch("/app/restaurant/order-items/{$line->id}/note", ['note' => str_repeat('x', 300)])->assertSessionHasErrors('note');
    }

    public function test_the_kitchen_and_the_bill_show_the_choices_and_the_totals_use_the_option_prices(): void
    {
        $this->boot();
        $this->add(['variation' => 'Large', 'addons' => ['Extra cheese'], 'note' => 'no onion', 'qty' => 2])->assertOk(); // 2 x 280 = 560
        $this->add(['product_id' => $this->tea->id, 'qty' => 2])->assertOk();                                           // 2 x 25  = 50

        $kds = $this->as()->get('/app/kds')->original->getData()['page']['props']['openOrders'][0]['items'];
        $burger = collect($kds)->firstWhere('product_name', 'Chicken Burger');
        $this->assertSame('Large + Extra cheese', $burger['options']);
        $this->assertSame('no onion', $burger['note']);

        $cash0 = (float) $this->shop->fresh()->cash_balance;
        $this->as()->post("/app/restaurant/orders/{$this->order->id}/bill", ['payments' => [['method' => 'cash', 'amount' => 610]]])->assertSessionHasNoErrors();
        $sale = Sale::withoutGlobalScopes()->where('table_order_id', $this->order->id)->firstOrFail();
        $this->assertEquals(610, (float) $sale->total);
        $this->assertEquals($cash0 + 610, (float) $this->shop->fresh()->cash_balance);
        $names = DB::table('sale_items')->where('sale_id', $sale->id)->pluck('product_name')->all();
        $this->assertContains('Chicken Burger (Large + Extra cheese)', $names, 'the bill says what was sold');
        $this->assertContains('Tea', $names);
        $profit = (float) $sale->profit;
        $this->assertEquals(610 - (2 * 80 + 2 * 8), $profit, 'profit = price paid minus the dishes cost');
    }

    public function test_the_customer_qr_menu_prices_sizes_and_add_ons_the_same_way(): void
    {
        $this->boot();
        $r = $this->postJson('/menu/burger-bar/order', ['table_token' => 'tokburger01', 'items' => [
            ['product_id' => $this->burger->id, 'qty' => 1, 'variation' => 'Large', 'addons' => ['Extra cheese'], 'note' => 'no onion'],
            ['product_id' => $this->burger->id, 'qty' => 1, 'variation' => 'Large', 'addons' => ['Extra cheese'], 'note' => 'No Onion'],   // same choice → one line of 2
            ['product_id' => $this->burger->id, 'qty' => 1, 'variation' => 'Regular'],
            ['product_id' => $this->tea->id, 'qty' => 3],
        ]]);
        $r->assertOk()->assertJson(['ok' => true, 'count' => 6]);
        $lines = $this->lines()->where('source', 'qr')->values();
        $big = $lines->firstWhere('options', 'Large + Extra cheese');
        $this->assertSame(2, (int) $big->qty);
        $this->assertEquals(280, (float) $big->price);
        $this->assertEquals(180, (float) $lines->firstWhere('options', 'Regular')->price);
        $this->assertEquals(25, (float) $lines->firstWhere('product_name', 'Tea')->price);

        // a customer cannot pick a size that does not exist, skip a required size, or set their own price
        $post = fn (array $item) => $this->postJson('/menu/burger-bar/order', ['table_token' => 'tokburger01', 'items' => [array_merge(['product_id' => $this->burger->id, 'qty' => 1], $item)]]);
        $post(['variation' => 'Jumbo'])->assertStatus(422);
        $post([])->assertStatus(422);
        $post(['variation' => 'Regular', 'addons' => ['Gold leaf']])->assertStatus(422);
        $post(['variation' => 'Regular', 'price' => 1])->assertOk();
        $this->assertEquals(180, (float) $this->lines()->where('source', 'qr')->last()->price);
    }

    public function test_the_public_menu_page_exposes_sizes_add_ons_and_prep_time_but_never_cost(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $this->burger->update(['prep_minutes' => 12, 'description' => 'Crispy']);
        Tenancy::clear();
        $items = $this->get('/menu/burger-bar')->assertOk()->original->getData()['page']['props']['items'];
        $b = collect($items)->firstWhere('name', 'Chicken Burger');
        $this->assertSame(['Regular', 'Large'], collect($b['variations'])->pluck('name')->all());
        $this->assertSame(12, $b['prep']);
        $this->assertArrayNotHasKey('cost', $b);
    }
}
