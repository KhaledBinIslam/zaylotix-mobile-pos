<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** The admin's shop page of a head office lists its counters (a head office rings no sales itself); a shop without branches gets an empty list. */
class AdminShopBranchesPanelTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    public function test_the_head_office_page_lists_its_counters_and_a_plain_shop_gets_none(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'br-admin-'.uniqid().'@test.com', 'password' => 'password']);
        [$main] = $this->createShopWithOwner(['is_head_office' => true]);
        $mk = fn (string $n, string $phone) => Shop::create(['parent_shop_id' => $main->id, 'name' => $n, 'phone' => $phone, 'sales_mode' => 'both', 'lang' => 'bn', 'plan' => 'trial', 'status' => 'active', 'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(), 'invoice_counter' => 1000, 'onboarded_at' => now(), 'cash_balance' => 500]);
        $b1 = $mk('Counter One', 'PENDING-aaaa1111');
        $mk('Counter Two', 'PENDING-bbbb2222');

        $this->actingAs($admin, 'admin')->get("/admin/shops/{$main->id}")->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Shops/Show')->has('branches', 2)->where('branches.0.name', 'Counter One')->where('branches.0.id', $b1->id)->where('branches.0.cash', 500)->where('branches.0.sales', 0));

        [$plain] = $this->createShopWithOwner();
        $this->actingAs($admin, 'admin')->get("/admin/shops/{$plain->id}")->assertOk()->assertInertia(fn ($p) => $p->has('branches', 0));
    }
}
