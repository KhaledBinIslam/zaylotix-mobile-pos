<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\BusinessType;
use App\Models\Shop;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

class AdminRbacAndImpersonationTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_a_support_admin_cannot_delete_a_shop(): void
    {
        $support = Admin::create(['name' => 'Support', 'email' => 'support@test.com', 'password' => 'password', 'role' => 'support']);
        [$shop] = $this->createShopWithOwner();

        $response = $this->actingAs($support, 'admin')->delete("/admin/shops/{$shop->id}", ['confirm_name' => $shop->name]);

        $response->assertStatus(403);
        $this->assertNotNull($shop->fresh());
    }

    public function test_a_super_admin_can_delete_a_shop(): void
    {
        $superAdmin = Admin::create(['name' => 'Super', 'email' => 'super@test.com', 'password' => 'password', 'role' => 'super_admin']);
        [$shop] = $this->createShopWithOwner();

        $response = $this->actingAs($superAdmin, 'admin')->delete("/admin/shops/{$shop->id}", ['confirm_name' => $shop->name]);

        $response->assertRedirect();
        $this->assertNull($shop->fresh());
        $this->assertDatabaseHas('admin_activity_logs', ['action' => 'shop.delete']);
    }

    public function test_a_support_admin_cannot_manage_business_types_or_other_admins(): void
    {
        $support = Admin::create(['name' => 'Support', 'email' => 'support2@test.com', 'password' => 'password', 'role' => 'support']);

        $this->actingAs($support, 'admin')->get('/admin/business-types')->assertStatus(403);
        $this->actingAs($support, 'admin')->get('/admin/admins')->assertStatus(403);
    }

    public function test_a_support_admin_can_view_analytics_and_system_health(): void
    {
        $support = Admin::create(['name' => 'Support', 'email' => 'support3@test.com', 'password' => 'password', 'role' => 'support']);

        $this->actingAs($support, 'admin')->get('/admin/analytics')->assertOk();
        $this->actingAs($support, 'admin')->get('/admin/system-health')->assertOk();
        $this->actingAs($support, 'admin')->get('/admin/activity-log')->assertOk();
    }

    public function test_the_last_super_admin_cannot_be_demoted(): void
    {
        $superAdmin = Admin::create(['name' => 'Super', 'email' => 'onlysuper@test.com', 'password' => 'password', 'role' => 'super_admin']);

        $response = $this->actingAs($superAdmin, 'admin')->put("/admin/admins/{$superAdmin->id}", [
            'name' => 'Super', 'email' => 'onlysuper@test.com', 'role' => 'support',
        ]);

        $response->assertSessionHasErrors('role');
        $this->assertSame('super_admin', $superAdmin->fresh()->role);
    }

    public function test_a_super_admin_cannot_delete_their_own_account(): void
    {
        $superAdmin = Admin::create(['name' => 'Super', 'email' => 'onlysuper2@test.com', 'password' => 'password', 'role' => 'super_admin']);

        $response = $this->actingAs($superAdmin, 'admin')->delete("/admin/admins/{$superAdmin->id}");

        $response->assertSessionHasErrors('admin');
        $this->assertNotNull($superAdmin->fresh());
    }

    public function test_a_super_admin_can_delete_a_different_super_admin_when_more_than_one_exists(): void
    {
        $actingSuperAdmin = Admin::create(['name' => 'Acting Super', 'email' => 'actingsuper@test.com', 'password' => 'password', 'role' => 'super_admin']);
        $otherSuperAdmin = Admin::create(['name' => 'Other Super', 'email' => 'othersuper@test.com', 'password' => 'password', 'role' => 'super_admin']);

        $response = $this->actingAs($actingSuperAdmin, 'admin')->delete("/admin/admins/{$otherSuperAdmin->id}");

        $response->assertRedirect();
        $this->assertNull($otherSuperAdmin->fresh());
    }

    public function test_impersonation_logs_in_as_the_shop_owner_and_is_audit_logged(): void
    {
        $admin = Admin::create(['name' => 'Support', 'email' => 'imp@test.com', 'password' => 'password', 'role' => 'support']);
        [$shop, $owner] = $this->createShopWithOwner();

        $response = $this->actingAs($admin, 'admin')->post("/admin/shops/{$shop->id}/impersonate");

        $response->assertRedirect(route('app.home'));
        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertAuthenticatedAs($admin, 'admin'); // admin guard session untouched
        $this->assertDatabaseHas('admin_activity_logs', ['action' => 'impersonate.start']);
    }

    /** New Valance: the counters have no login of their own, so "View as" on one used to say "no owner found" and nothing happened (2026-12-06) */
    public function test_view_as_on_a_counter_logs_in_as_the_head_office_owner_and_opens_that_counter(): void
    {
        $admin = Admin::create(['name' => 'Support', 'email' => 'imp4@test.com', 'password' => 'password', 'role' => 'support']);
        [$main, $owner] = $this->createShopWithOwner(['is_head_office' => true]);
        $mk = fn (string $n) => Shop::create(['parent_shop_id' => $main->id, 'name' => $n, 'phone' => '019'.random_int(10000000, 99999999), 'sales_mode' => 'both', 'lang' => 'bn', 'plan' => 'trial', 'status' => 'active', 'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(), 'invoice_counter' => 1000, 'onboarded_at' => now()]);
        $b1 = $mk('Branch 1');
        $b2 = $mk('Branch 2');

        $this->actingAs($admin, 'admin')->post("/admin/shops/{$b2->id}/impersonate")->assertRedirect(route('app.home'));
        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertSame($b2->id, Tenancy::id());
        // and its home page opens on that counter (New Valance's dashboard), not the head office
        $this->grantFeature($main, 'shoe_quick');
        $this->grantFeature($b2, 'shoe_quick');
        $this->get('/app/home')->assertOk()->assertInertia(fn ($page) => $page->component('App/Shoe/Dashboard')->where('branchName', 'Branch 2')->where('isCounter', true));

        // the next impersonation starts clean: view as Branch 1, then as the head office itself — no leftover counter
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$b1->id}/impersonate");
        $this->assertSame($b1->id, Tenancy::id());
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/impersonate");
        $this->assertSame($main->id, Tenancy::id());
    }

    public function test_view_as_on_a_shop_with_no_owner_and_no_head_office_still_reports_the_problem(): void
    {
        $admin = Admin::create(['name' => 'Support', 'email' => 'imp5@test.com', 'password' => 'password', 'role' => 'support']);
        [$shop, $owner] = $this->createShopWithOwner();
        $owner->delete();

        $this->actingAs($admin, 'admin')->post("/admin/shops/{$shop->id}/impersonate")->assertSessionHasErrors('shop');
        $this->assertGuest('web');
    }

    public function test_stopping_impersonation_logs_out_the_web_guard_and_keeps_the_admin_session(): void
    {
        $admin = Admin::create(['name' => 'Support', 'email' => 'imp2@test.com', 'password' => 'password', 'role' => 'support']);
        [$shop, $owner] = $this->createShopWithOwner();
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$shop->id}/impersonate");

        $response = $this->post('/admin/impersonate/stop');

        $response->assertRedirect(route('admin.shops.index'));
        $this->assertGuest('web');
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_impersonation_banner_prop_is_shared_while_impersonating(): void
    {
        $admin = Admin::create(['name' => 'Support Person', 'email' => 'imp3@test.com', 'password' => 'password', 'role' => 'support']);
        [$shop, $owner] = $this->createShopWithOwner();
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$shop->id}/impersonate");

        $response = $this->get('/app/home');

        $response->assertInertia(fn ($page) => $page->where('impersonating.adminName', 'Support Person'));
    }

    public function test_a_support_admin_cannot_reset_an_owners_login_credentials(): void
    {
        $support = Admin::create(['name' => 'Support', 'email' => 'cred1@test.com', 'password' => 'password', 'role' => 'support']);
        [$shop, $owner] = $this->createShopWithOwner();

        $response = $this->actingAs($support, 'admin')->patch("/admin/shops/{$shop->id}/owner-credentials", [
            'phone' => '01700000099',
        ]);

        $response->assertStatus(403);
        $this->assertNotSame('01700000099', $owner->fresh()->phone);
    }

    public function test_a_super_admin_can_reset_an_owners_phone_and_password(): void
    {
        $superAdmin = Admin::create(['name' => 'Super', 'email' => 'cred2@test.com', 'password' => 'password', 'role' => 'super_admin']);
        [$shop, $owner] = $this->createShopWithOwner();

        $response = $this->actingAs($superAdmin, 'admin')->patch("/admin/shops/{$shop->id}/owner-credentials", [
            'phone' => '01700000088',
            'password' => 'newsecret1',
        ]);

        $response->assertRedirect();
        $owner->refresh();
        $this->assertSame('01700000088', $owner->phone);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('newsecret1', $owner->password));
        $this->assertDatabaseHas('admin_activity_logs', ['action' => 'shop.ownerCredentials']);
    }

    public function test_leaving_the_password_blank_keeps_the_owners_existing_password(): void
    {
        $superAdmin = Admin::create(['name' => 'Super', 'email' => 'cred3@test.com', 'password' => 'password', 'role' => 'super_admin']);
        [$shop, $owner] = $this->createShopWithOwner();
        $originalHash = $owner->password;

        $this->actingAs($superAdmin, 'admin')->patch("/admin/shops/{$shop->id}/owner-credentials", [
            'phone' => $owner->phone,
        ])->assertRedirect();

        $this->assertSame($originalHash, $owner->fresh()->password);
    }

    public function test_owner_phone_must_be_unique_across_users(): void
    {
        $superAdmin = Admin::create(['name' => 'Super', 'email' => 'cred4@test.com', 'password' => 'password', 'role' => 'super_admin']);
        [, $otherOwner] = $this->createShopWithOwner([], ['phone' => '01711112222']);
        [$shop, $owner] = $this->createShopWithOwner();

        $response = $this->actingAs($superAdmin, 'admin')->patch("/admin/shops/{$shop->id}/owner-credentials", [
            'phone' => '01711112222',
        ]);

        $response->assertSessionHasErrors('phone');
        $this->assertNotSame('01711112222', $owner->fresh()->phone);
        $this->assertSame('01711112222', $otherOwner->fresh()->phone);
    }

    public function test_signup_business_types_endpoint_still_works_without_super_admin_gate(): void
    {
        // sanity check that the public self-serve signup page (which lists
        // business types) was NOT accidentally moved behind the admin guard
        BusinessType::create(['slug' => 'grocery', 'label_bn' => 'x', 'label_en' => 'x', 'is_active' => true]);

        $this->get('/signup')->assertOk();
    }
}
