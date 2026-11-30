<?php

namespace Tests\Feature;

use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Covers the new customizable-memo/customizable-barcode-label feature: a
 * shop with no saved memo_settings/label_settings at all must render
 * exactly like it always did (Shop::MEMO_SETTINGS_DEFAULTS/
 * LABEL_SETTINGS_DEFAULTS mirror the pre-existing hardcoded behavior), and
 * every new toggle an owner never touched stays off.
 */
class ReceiptAndLabelSettingsTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_a_shop_with_no_saved_settings_resolves_to_the_pre_existing_defaults(): void
    {
        [$shop] = $this->createShopWithOwner();

        $memo = $shop->memoSettings();
        $label = $shop->labelSettings();

        $this->assertTrue($memo['show_bin']); // BIN already showed automatically once set -- must stay on
        $this->assertFalse($memo['show_email']); // brand new field -- must default off
        $this->assertFalse($memo['show_cashier']);
        $this->assertFalse($memo['show_shop_qr']); // brand new field -- must default off
        $this->assertSame('58mm', $memo['paper_width']); // the pre-existing fixed size

        $this->assertSame('38x25', $label['size']); // the pre-existing fixed size
        $this->assertSame(2, $label['per_row']); // the pre-existing 2-per-row grid
        $this->assertSame('both', $label['price_mode']); // the pre-existing default
        $this->assertTrue($label['show_barcode_number']);
    }

    public function test_the_shared_shop_prop_carries_the_resolved_not_raw_settings(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $resolved = $shop->toArrayForUser($owner);

        $this->assertIsArray($resolved['memo_settings']);
        $this->assertArrayHasKey('show_email', $resolved['memo_settings']);
        $this->assertIsArray($resolved['label_settings']);
        $this->assertArrayHasKey('size', $resolved['label_settings']);
    }

    public function test_owner_can_save_business_info_fields(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->patch('/app/settings/business-info', [
            'email' => 'shop@example.com', 'website' => 'facebook.com/shop',
            'trade_license_no' => 'TL-123', 'tin_no' => 'TIN-456', 'label_header' => 'Baby Park & Liberty',
        ])->assertRedirect();

        $shop->refresh();
        $this->assertSame('shop@example.com', $shop->email);
        $this->assertSame('facebook.com/shop', $shop->website);
        $this->assertSame('TL-123', $shop->trade_license_no);
        $this->assertSame('TIN-456', $shop->tin_no);
        $this->assertSame('Baby Park & Liberty', $shop->label_header);
    }

    public function test_label_header_falls_back_to_the_shops_own_name_when_unset(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['name' => 'Shoe World']);
        $shop->refresh();

        $this->assertSame('Shoe World', $shop->labelHeader());

        $resolved = $shop->toArrayForUser($owner);
        $this->assertSame('Shoe World', $resolved['resolved_label_header']);
        $this->assertNull($resolved['label_header']); // raw value stays null -- the settings form must not see a filled-in fallback
    }

    public function test_label_header_set_on_a_main_shop_is_used_on_its_own_labels(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['name' => 'Baby Park', 'label_header' => 'Baby Park & Liberty']);

        $this->assertSame('Baby Park & Liberty', $shop->labelHeader());
        $this->assertSame('Baby Park & Liberty', $shop->toArrayForUser($owner)['resolved_label_header']);
    }

    public function test_a_branch_resolves_its_label_header_through_its_main_shop(): void
    {
        [$main] = $this->createShopWithOwner(['name' => 'Baby Park', 'label_header' => 'Baby Park & Liberty']);
        [$branch, $branchOwner] = $this->createShopWithOwner(['name' => 'Liberty', 'parent_shop_id' => $main->id]);

        $this->assertSame('Baby Park & Liberty', $branch->labelHeader());
        $this->assertSame($main->labelHeader(), $branch->labelHeader()); // identical header printed from either shop
        $this->assertSame('Baby Park & Liberty', $branch->toArrayForUser($branchOwner)['resolved_label_header']);
    }

    public function test_a_branchs_own_label_header_column_is_never_actually_used(): void
    {
        [$main] = $this->createShopWithOwner(['name' => 'Baby Park', 'label_header' => 'Baby Park & Liberty']);
        [$branch] = $this->createShopWithOwner(['name' => 'Liberty', 'parent_shop_id' => $main->id, 'label_header' => 'Should Be Ignored']);

        $this->assertSame('Baby Park & Liberty', $branch->labelHeader());
    }

    public function test_an_unrelated_shop_is_unaffected_by_another_shops_label_header(): void
    {
        $this->createShopWithOwner(['name' => 'Baby Park', 'label_header' => 'Baby Park & Liberty']);
        [$other] = $this->createShopWithOwner(['name' => 'Some Other Shop']);

        $this->assertSame('Some Other Shop', $other->labelHeader());
    }

    public function test_owner_can_save_memo_settings_and_they_stick(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::MEMO_SETTINGS_DEFAULTS, [
            'show_cashier' => true, 'show_customer_phone' => true, 'paper_width' => '80mm',
        ]);

        $this->actingAs($owner, 'web')->patch('/app/settings/memo', $payload)->assertRedirect();

        $shop->refresh();
        $this->assertTrue($shop->memoSettings()['show_cashier']);
        $this->assertTrue($shop->memoSettings()['show_customer_phone']);
        $this->assertSame('80mm', $shop->memoSettings()['paper_width']);
        $this->assertTrue($shop->memoSettings()['show_bin']); // untouched defaults still present
    }

    public function test_logo_defaults_on_and_frame_defaults_off_preserving_old_memos(): void
    {
        [$shop] = $this->createShopWithOwner();

        $this->assertTrue($shop->memoSettings()['show_logo']); // logo already showed automatically once uploaded
        $this->assertFalse($shop->memoSettings()['show_frame']); // brand new field -- must default off
    }

    public function test_owner_can_hide_the_logo_and_turn_on_the_frame(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::MEMO_SETTINGS_DEFAULTS, [
            'show_logo' => false, 'show_frame' => true,
        ]);

        $this->actingAs($owner, 'web')->patch('/app/settings/memo', $payload)->assertRedirect();

        $shop->refresh();
        $this->assertFalse($shop->memoSettings()['show_logo']);
        $this->assertTrue($shop->memoSettings()['show_frame']);
    }

    public function test_an_old_cached_bundle_payload_without_the_new_keys_still_saves(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = Shop::MEMO_SETTINGS_DEFAULTS;
        unset($payload['show_logo'], $payload['show_frame']);

        $this->actingAs($owner, 'web')->patch('/app/settings/memo', $payload)->assertRedirect();

        $shop->refresh();
        $this->assertTrue($shop->memoSettings()['show_logo']); // defaults-merge fills them back in
        $this->assertFalse($shop->memoSettings()['show_frame']);
    }

    public function test_owner_can_enable_the_shop_qr_setting(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::MEMO_SETTINGS_DEFAULTS, ['show_shop_qr' => true]);

        $this->actingAs($owner, 'web')->patch('/app/settings/memo', $payload)->assertRedirect();

        $shop->refresh();
        $this->assertTrue($shop->memoSettings()['show_shop_qr']);
    }

    public function test_owner_can_save_label_settings(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::LABEL_SETTINGS_DEFAULTS, [
            'size' => '50x25', 'per_row' => 1, 'price_mode' => 'none',
        ]);

        $this->actingAs($owner, 'web')->patch('/app/settings/label', $payload)->assertRedirect();

        $shop->refresh();
        $this->assertSame('50x25', $shop->labelSettings()['size']);
        $this->assertSame(1, $shop->labelSettings()['per_row']);
        $this->assertSame('none', $shop->labelSettings()['price_mode']);
    }

    /** Phase 41 (docs/LABEL_PRINT_PLAN.md) — thermal-roll print mode settings. */
    public function test_owner_can_save_thermal_print_mode_with_offsets(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::LABEL_SETTINGS_DEFAULTS, [
            'print_mode' => 'thermal', 'label_gap_mm' => 2, 'offset_x_mm' => 1.5, 'offset_y_mm' => -0.5,
        ]);

        $this->actingAs($owner, 'web')->patch('/app/settings/label', $payload)->assertRedirect();

        $settings = $shop->fresh()->labelSettings();
        $this->assertSame('thermal', $settings['print_mode']);
        $this->assertEquals(1.5, $settings['offset_x_mm']);
        $this->assertEquals(-0.5, $settings['offset_y_mm']);
    }

    public function test_price_style_defaults_to_symbol_and_an_owner_can_switch_to_tk(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->assertSame('symbol', $shop->labelSettings()['price_style']);

        $this->actingAs($owner, 'web')->patch('/app/settings/label', array_merge(Shop::LABEL_SETTINGS_DEFAULTS, ['price_style' => 'tk']))->assertRedirect();
        $this->assertSame('tk', $shop->fresh()->labelSettings()['price_style']);

        $this->actingAs($owner, 'web')->patch('/app/settings/label', array_merge(Shop::LABEL_SETTINGS_DEFAULTS, ['price_style' => 'bogus']))->assertSessionHasErrors('price_style');
    }

    public function test_a_pre_phase_41_payload_without_the_thermal_keys_still_saves(): void
    {
        // a still-open tab on the old bundle posts the old payload shape —
        // the new keys are `sometimes`, and the defaults-merge fills them
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = ['size' => '50x25', 'custom_width_mm' => null, 'custom_height_mm' => null,
            'per_row' => 1, 'show_shop_name' => true, 'show_product_name' => true,
            'show_variant' => true, 'price_mode' => 'both', 'show_barcode_number' => true];

        $this->actingAs($owner, 'web')->patch('/app/settings/label', $payload)->assertRedirect();

        $settings = $shop->fresh()->labelSettings();
        $this->assertSame('50x25', $settings['size']);
        $this->assertSame('classic', $settings['print_mode']); // default fills in
    }

    public function test_an_out_of_range_offset_is_rejected(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::LABEL_SETTINGS_DEFAULTS, ['print_mode' => 'thermal', 'offset_x_mm' => 50]);

        $this->actingAs($owner, 'web')->patch('/app/settings/label', $payload)->assertSessionHasErrors('offset_x_mm');
        $this->assertSame('classic', $shop->fresh()->labelSettings()['print_mode']); // unchanged
    }

    public function test_an_untouched_shop_defaults_to_classic_print_mode(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        // the "existing shops' output unchanged" guarantee: no saved
        // label_settings at all resolves to classic + zero offsets
        $resolved = $shop->toArrayForUser($owner)['label_settings'];
        $this->assertSame('classic', $resolved['print_mode']);
        $this->assertSame(0, $resolved['offset_x_mm']);
        $this->assertSame(0, $resolved['offset_y_mm']);
        $this->assertSame(2, $resolved['label_gap_mm']);
    }

    public function test_label_settings_page_carries_the_longest_barcode_sample(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        \App\Models\Product::create(['shop_id' => $shop->id, 'name' => 'Shoe', 'cost' => 100, 'price' => 200, 'stock' => 5, 'barcode' => 'SMS-L-10001-NSXXZ']);

        $this->actingAs($owner, 'web')->get('/app/receipt-label-settings')
            ->assertInertia(fn ($page) => $page
                ->where('longestLabelBarcode.encoded', 'SMS-L-10001-NSXXZ')->etc());
    }

    public function test_custom_label_size_requires_both_dimensions(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $payload = array_merge(Shop::LABEL_SETTINGS_DEFAULTS, ['size' => 'custom', 'custom_width_mm' => null, 'custom_height_mm' => null]);

        $this->actingAs($owner, 'web')->patch('/app/settings/label', $payload)->assertSessionHasErrors('custom_width_mm');

        $this->assertSame('38x25', $shop->fresh()->labelSettings()['size']); // unchanged
    }

    public function test_a_cashier_without_the_settings_permission_cannot_change_memo_settings(): void
    {
        [$shop] = $this->createShopWithOwner();
        $cashier = \App\Models\User::create(['shop_id' => $shop->id, 'name' => 'Cashier', 'phone' => '01700000111', 'password' => 'password', 'role' => 'staff', 'permissions' => ['pos']]);

        $this->actingAs($cashier, 'web')->patch('/app/settings/memo', Shop::MEMO_SETTINGS_DEFAULTS)->assertForbidden();
    }

    public function test_creating_a_branch_copies_the_main_shops_memo_and_label_settings(): void
    {
        [$main, ] = $this->createShopWithOwner(['business_type_id' => \App\Models\BusinessType::create(['slug' => 'g2', 'label_bn' => 'x', 'label_en' => 'x', 'is_active' => true])->id]);
        $admin = \App\Models\Admin::create(['name' => 'Super', 'email' => 'branchsettings@test.com', 'password' => 'password', 'role' => 'super_admin']);

        $main->update([
            'email' => 'main@shop.com', 'bin_no' => 'BIN-999',
            'memo_settings' => array_merge(Shop::MEMO_SETTINGS_DEFAULTS, ['show_cashier' => true]),
            'label_settings' => array_merge(Shop::LABEL_SETTINGS_DEFAULTS, ['size' => '50x25']),
        ]);

        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/branches", [
            'name' => 'Branch A', 'phone' => '01799999999', 'plan' => 'monthly',
            'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(),
        ])->assertRedirect();

        $branch = Shop::withoutGlobalScopes()->where('parent_shop_id', $main->id)->first();
        $this->assertSame('main@shop.com', $branch->email);
        $this->assertSame('BIN-999', $branch->bin_no);
        $this->assertTrue($branch->memoSettings()['show_cashier']);
        $this->assertSame('50x25', $branch->labelSettings()['size']);
    }

    public function test_checkout_response_includes_the_cashier_for_the_just_billed_receipt(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $product = \App\Models\Product::create(['shop_id' => $shop->id, 'name' => 'Item', 'cost' => 10, 'price' => 20, 'stock' => 5]);

        $response = $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 20]],
        ]);

        $response->assertOk();
        $this->assertSame($owner->id, $response->json('sale.user.id'));
    }
}
