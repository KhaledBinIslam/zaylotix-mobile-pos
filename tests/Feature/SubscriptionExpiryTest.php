<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

class SubscriptionExpiryTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_command_no_longer_deactivates_shops_past_their_expiry_date(): void
    {
        [$expiredShop] = $this->createShopWithOwner(['subscription_expiry' => now()->subDay()->toDateString()]);
        [$activeShop] = $this->createShopWithOwner(['subscription_expiry' => now()->addDay()->toDateString()]);

        $this->artisan('zaylotix:expire-subscriptions')->assertExitCode(0);

        $this->assertSame('active', $expiredShop->fresh()->status, 'a passed date never locks a shop (owner decision 2026-11-30)');
        $this->assertTrue($expiredShop->fresh()->isSubscriptionExpired());
        $this->assertSame('active', $activeShop->fresh()->status);
    }

    public function test_expired_shop_user_can_still_log_in_and_work(): void
    {
        [, $owner] = $this->createShopWithOwner([
            'subscription_expiry' => now()->subDay()->toDateString(),
        ], [
            'phone' => '01900000010',
        ]);
        $owner->forceFill(['password' => bcrypt('secret123')])->save();

        // subscription is expired but status hasn't been flipped by the scheduler yet —
        // login must still check isActive() directly, not just the status column
        $response = $this->post('/login', ['login' => '01900000010', 'password' => 'secret123']);

        $response->assertSessionHasNoErrors();
        $this->assertAuthenticated('web');
    }

    public function test_a_shop_the_admin_switched_off_still_cannot_log_in(): void
    {
        [, $owner] = $this->createShopWithOwner(['status' => 'inactive', 'subscription_expiry' => now()->addMonth()->toDateString()], ['phone' => '01900000011']);
        $owner->forceFill(['password' => bcrypt('secret123')])->save();

        $this->post('/login', ['login' => '01900000011', 'password' => 'secret123'])->assertSessionHasErrors('login');
        $this->assertGuest('web');
    }

    public function test_an_overdue_owner_is_reminded_every_day_instead_of_locked(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['subscription_expiry' => now()->subDays(3)->toDateString()]);

        $this->artisan('zaylotix:payment-reminders')->assertExitCode(0);

        $n = $owner->notifications()->latest()->first();
        $this->assertNotNull($n);
        $this->assertSame(-3, $n->data['days_left']);
        $this->assertSame('active', $shop->fresh()->status);
    }

    public function test_deactivated_shop_user_session_is_terminated_on_next_request(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->get('/app/home')->assertOk();

        $shop->update(['status' => 'inactive']);

        $response = $this->actingAs($owner, 'web')->get('/app/home');

        $response->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    /**
     * Root-cause regression guard for a live production bug: a raw-fetch
     * screen (POS checkout, Restaurant addItem/bill, etc.) sends
     * Accept: application/json and handles its own JSON error shape.
     * Before this, a deactivated shop always got redirect()->route('login')
     * regardless of that header — fetch() silently followed it into the
     * login page's full HTML, which the caller then failed to parse as
     * JSON, surfacing as a confusing "not valid JSON" error instead of a
     * clear "you're logged out" one. This must come back as a real 401
     * JSON response for any request that says it wants JSON.
     */
    public function test_json_request_gets_a_401_instead_of_a_redirect_when_shop_is_inactive(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $shop->update(['status' => 'inactive']);

        $response = $this->actingAs($owner, 'web')->getJson('/app/home');

        $response->assertStatus(401);
        $this->assertGuest('web');
    }

    /**
     * Root-cause regression guard: this app has ~6 screens (Order/Pos/Stock/
     * Tables/Kds/Cds — see usePollingReload.js) that quietly poll every
     * 8-15s for another device's changes. Unlike EnsureShopUser's harmless
     * redirect, THIS middleware actually calls logout()+session()->invalidate()
     * — a background poll hitting a transient false negative (e.g. a
     * momentary failed Shop::find under load, not a real subscription
     * change) would have destroyed a live, paying shop's session outright,
     * not just misrouted one request. A poll must get the same 401 a real
     * inactive shop gets, but WITHOUT the session actually being touched —
     * an explicit navigation/action enforces it for real within moments of
     * any genuine lapse anyway.
     */
    public function test_a_background_poll_gets_a_401_but_does_not_actually_destroy_the_session(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $shop->update(['status' => 'inactive']);

        $response = $this->actingAs($owner, 'web')->get('/app/home', ['X-Inertia-Poll' => 'true']);

        $response->assertStatus(401);
        // the point of the fix: still authenticated afterward — a poll never
        // gets to invalidate a real session over a transient/soft failure
        $this->assertAuthenticated('web');
    }

    /** An explicit, non-poll navigation for a genuinely inactive shop must keep enforcing exactly as before — this fix only ever softens the background-poll path, never the real one. */
    public function test_a_plain_navigation_still_fully_logs_out_when_shop_is_inactive(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $shop->update(['status' => 'inactive']);

        $response = $this->actingAs($owner, 'web')->get('/app/home');

        $response->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    /**
     * Likely real cause of a live report (2026-10-21): an admin
     * impersonating a demo/inactive shop for support or a sales demo was
     * getting bounced to login by this exact check — correct for a real
     * paying customer's own session, counterproductive for an admin who
     * deliberately chose to look at this shop regardless of its billing
     * status. An impersonated session must now bypass this check entirely.
     */
    public function test_an_impersonating_admins_session_bypasses_the_subscription_check(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['status' => 'inactive']);

        $response = $this->actingAs($owner, 'web')
            ->withSession(['impersonating_admin_id' => 1])
            ->get('/app/home');

        $response->assertOk();
        $this->assertAuthenticated('web');
    }

    public function test_an_impersonating_admins_session_can_reach_pos_on_an_inactive_shop(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['status' => 'inactive']);

        $response = $this->actingAs($owner, 'web')
            ->withSession(['impersonating_admin_id' => 1])
            ->get(route('app.pos'));

        $response->assertOk();
    }
}
