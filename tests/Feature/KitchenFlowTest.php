<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** Kitchen steps New -> Accepted -> Preparing -> Ready, kitchen sections, and the single "order ready" notification for the cashier. */
class KitchenFlowTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private $shop;

    private $owner;

    private int $order;

    private array $lines = [];

    private function as($user)
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $this->actingAs($user, 'web');
    }

    private function boot(): void
    {
        [$this->shop, $this->owner] = $this->createShopWithOwner();
        $this->grantFeature($this->shop, 'restaurant_tables');
        $sid = $this->shop->id;
        $table = DB::table('restaurant_tables')->insertGetId(['shop_id' => $sid, 'name' => 'Table 4', 'status' => 'occupied', 'created_at' => now(), 'updated_at' => now()]);
        $this->order = DB::table('table_orders')->insertGetId(['shop_id' => $sid, 'restaurant_table_id' => $table, 'status' => 'open', 'opened_at' => now(), 'order_source' => 'dine_in', 'created_at' => now(), 'updated_at' => now()]);
        $biryani = DB::table('products')->insertGetId(['shop_id' => $sid, 'name' => 'Biryani', 'cost' => 100, 'price' => 220, 'stock' => 0, 'stock_mode' => 'untracked', 'kitchen_section' => 'kitchen', 'created_at' => now(), 'updated_at' => now()]);
        $lassi = DB::table('products')->insertGetId(['shop_id' => $sid, 'name' => 'Lassi', 'cost' => 30, 'price' => 90, 'stock' => 0, 'stock_mode' => 'untracked', 'kitchen_section' => 'bar', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$biryani, 'Biryani'], [$lassi, 'Lassi']] as [$pid, $name]) {
            $this->lines[$name] = DB::table('table_order_items')->insertGetId(['shop_id' => $sid, 'table_order_id' => $this->order, 'product_id' => $pid, 'product_name' => $name, 'source' => 'staff', 'qty' => 1, 'price' => 100, 'discount' => 0, 'cost' => 50, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function kds()
    {
        return $this->as($this->owner)->get('/app/kds')->assertOk()->original->getData()['page']['props'];
    }

    private function lineStatus(string $name): string
    {
        $row = collect($this->kds()['openOrders'])->flatMap(fn ($o) => $o['items'])->firstWhere('product_name', $name);

        return $row['status'] ?? 'ready/gone';
    }

    public function test_a_dish_moves_through_accept_preparing_and_ready(): void
    {
        $this->boot();
        $this->assertSame('new', $this->lineStatus('Biryani'));

        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Biryani']}/accept")->assertRedirect();
        $this->assertSame('accepted', $this->lineStatus('Biryani'));
        $this->assertSame('new', $this->lineStatus('Lassi'), 'other dishes are untouched');

        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Biryani']}/preparing")->assertRedirect();
        $this->assertSame('preparing', $this->lineStatus('Biryani'));

        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Biryani']}/cook")->assertRedirect();
        $row = DB::table('table_order_items')->find($this->lines['Biryani']);
        $this->assertNotNull($row->accepted_at);
        $this->assertNotNull($row->preparing_at);
        $this->assertNotNull($row->cooked_at);
        $this->assertSame('ready/gone', $this->lineStatus('Biryani'), 'a ready dish leaves the open tab');
    }

    public function test_ready_straight_from_new_fills_in_the_steps_it_skipped(): void
    {
        $this->boot();
        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Lassi']}/cook")->assertRedirect();
        $row = DB::table('table_order_items')->find($this->lines['Lassi']);
        $this->assertNotNull($row->accepted_at);
        $this->assertNotNull($row->preparing_at);
        $this->assertNotNull($row->cooked_at);
    }

    public function test_the_cashier_gets_exactly_one_notification_when_the_last_dish_is_ready(): void
    {
        $this->boot();
        Tenancy::set($this->shop->id);
        $cashier = User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '01933333333', 'password' => 'secret123', 'role' => 'staff', 'permissions' => ['pos'], 'lang' => 'bn']);
        $cook = User::create(['shop_id' => $this->shop->id, 'name' => 'Chef', 'phone' => '01944444444', 'password' => 'secret123', 'role' => 'staff', 'permissions' => [], 'lang' => 'bn']);
        Tenancy::clear();
        $count = fn ($u) => DB::table('notifications')->where('notifiable_id', $u->id)->where('type', \App\Notifications\KitchenOrderReady::class)->count();

        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Biryani']}/cook");
        $this->assertSame(0, $count($cashier), 'one dish is still cooking — nothing yet');

        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Lassi']}/cook");
        $this->assertSame(1, $count($cashier), 'the whole order is ready');
        $this->assertSame(1, $count($this->owner));
        $this->assertSame(0, $count($cook), 'a user without the POS permission is not told');
        $msg = DB::table('notifications')->where('notifiable_id', $cashier->id)->value('data');
        $this->assertStringContainsString('Table 4', $msg);

        // pressing Ready again, or "all ready" on a finished order, must not notify a second time
        $this->as($this->owner)->post("/app/kds/items/{$this->lines['Lassi']}/cook");
        $this->as($this->owner)->post("/app/kds/orders/{$this->order}/step/ready");
        $this->assertSame(1, $count($cashier));
    }

    public function test_step_all_moves_every_open_line_of_the_order_and_notifies_once(): void
    {
        $this->boot();
        $this->as($this->owner)->post("/app/kds/orders/{$this->order}/step/accept")->assertRedirect();
        $this->assertSame(['accepted', 'accepted'], collect($this->kds()['openOrders'][0]['items'])->pluck('status')->all());
        $this->as($this->owner)->post("/app/kds/orders/{$this->order}/step/preparing");
        $this->assertSame(['preparing', 'preparing'], collect($this->kds()['openOrders'][0]['items'])->pluck('status')->all());
        $this->as($this->owner)->post("/app/kds/orders/{$this->order}/step/ready");
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->owner->id)->count());
        $this->assertCount(0, $this->kds()['openOrders'], 'everything is ready, nothing left on the board');
        $this->as($this->owner)->post("/app/kds/orders/{$this->order}/step/bogus")->assertNotFound();
    }

    public function test_dishes_know_their_station_and_the_screen_lists_the_stations_in_use(): void
    {
        $this->boot();
        $p = $this->kds();
        $items = collect($p['openOrders'])->flatMap(fn ($o) => $o['items']);
        $this->assertSame('kitchen', $items->firstWhere('product_name', 'Biryani')['section']);
        $this->assertSame('bar', $items->firstWhere('product_name', 'Lassi')['section']);
        $this->assertEqualsCanonicalizing(['kitchen', 'bar'], collect($p['sections'])->all());
    }

    public function test_another_shops_kitchen_cannot_be_driven(): void
    {
        $this->boot();
        [$other, $otherOwner] = $this->createShopWithOwner();
        $this->grantFeature($other, 'restaurant_tables');
        $this->as($otherOwner)->post("/app/kds/items/{$this->lines['Biryani']}/cook")->assertStatus(404);
        $this->assertNull(DB::table('table_order_items')->find($this->lines['Biryani'])->cooked_at);
    }
}
