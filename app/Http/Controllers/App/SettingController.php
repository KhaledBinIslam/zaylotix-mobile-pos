<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingController extends Controller
{
    /**
     * `rate` is optional and only applied to whichever field the current
     * mode uses — switching mode alone (no rate passed) never disturbs the
     * shop's previously-saved vat_rate/turnover_rate, so re-enabling VAT
     * later restores the rate they had before turning it off.
     */
    public function updateVat(Request $request)
    {
        $data = $request->validate([
            'vat_mode' => ['required', 'in:none,turnover,full'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $shop = Tenancy::shop();
        $update = ['vat_mode' => $data['vat_mode']];

        if (isset($data['rate'])) {
            if ($data['vat_mode'] === 'full') {
                $update['vat_rate'] = $data['rate'];
            } elseif ($data['vat_mode'] === 'turnover') {
                $update['turnover_rate'] = $data['rate'];
            }
        }

        $shop->update($update);

        return back()->with('success', 'VAT settings saved.');
    }

    /** Owner-configurable — see the migration's comment for why these two rates aren't hardcoded. */
    public function updateLoyalty(Request $request)
    {
        $data = $request->validate([
            'loyalty_earn_rate' => ['required', 'numeric', 'min:0'],
            'loyalty_point_value' => ['required', 'numeric', 'min:0'],
            // referral bonus rides the same settings card/call since it
            // pays out through this exact loyalty-points balance (see
            // docs/FIX_PLAN.md's "রেফারেল" design note) — nullable so a
            // shop without the customer_referrals feature granted never
            // needs to send it
            'referral_bonus_points' => ['nullable', 'integer', 'min:0'],
        ]);

        Tenancy::shop()->update($data);

        return back()->with('success', 'লয়্যালটি পয়েন্টের হার সংরক্ষণ করা হয়েছে।');
    }

    /** The number a table order's kitchen ticket gets sent to over WhatsApp — separate from the shop's own printed contact number (`phone`). */
    public function updateKitchenWhatsapp(Request $request)
    {
        $data = $request->validate([
            'kitchen_whatsapp' => ['nullable', 'string', 'max:20'],
        ]);

        Tenancy::shop()->update($data);

        return back()->with('success', 'কিচেনের WhatsApp নম্বর সংরক্ষণ করা হয়েছে।');
    }

    /**
     * Two more restaurant-workflow preferences — see the migration's
     * comment for what each one actually changes (both are UI-only, no
     * billing/printing action is ever blocked by these).
     */
    public function updateRestaurantPrefs(Request $request)
    {
        $data = $request->validate([
            'payment_timing' => ['required', 'in:pay_first,pay_later'],
            'kitchen_print_order' => ['required', 'in:kitchen_first,customer_first'],
        ]);

        Tenancy::shop()->update($data);

        return back()->with('success', 'সংরক্ষণ করা হয়েছে।');
    }

    /**
     * Language is a personal preference, not a shop-wide setting — an owner
     * switching to English shouldn't silently flip their cashier's app to
     * English too. `shops.lang` stays untouched here; it's only the
     * *default* a new cashier/owner starts with (see ShopProvisioner,
     * StaffController::store), never force-synced afterward.
     */
    public function updateLang(Request $request)
    {
        $data = $request->validate(['lang' => ['required', 'in:bn,en']]);

        auth('web')->user()->update(['lang' => $data['lang']]);

        return back();
    }

    /** Independent of the admin-controlled camera-scan (`sales_mode`) setting — a shop owner can turn hardware (USB/Bluetooth keyboard-wedge) scanner listening on/off for themselves at any time. */
    public function updateHardwareScanner(Request $request)
    {
        $data = $request->validate([
            'hardware_scanner_enabled' => ['required', 'boolean'],
        ]);

        Tenancy::shop()->update($data);

        return back()->with('success', 'সংরক্ষণ করা হয়েছে।');
    }

    /** A custom line printed at the bottom of every memo, replacing the default "ধন্যবাদ! আবার আসবেন 🙏" — see Sales/Show.vue's fallback. */
    public function updateReceiptFooter(Request $request)
    {
        $data = $request->validate([
            'receipt_footer' => ['nullable', 'string', 'max:255'],
        ]);

        Tenancy::shop()->update(['receipt_footer' => $data['receipt_footer'] ?: null]);

        return back()->with('success', 'মেমোর ফুটার সংরক্ষণ করা হয়েছে।');
    }

    /** VAT registration (BIN) number, printed on the receipt only when set — most small shops don't have one. */
    public function updateBinNo(Request $request)
    {
        $data = $request->validate([
            'bin_no' => ['nullable', 'string', 'max:50'],
        ]);

        Tenancy::shop()->update(['bin_no' => $data['bin_no'] ?: null]);

        return back()->with('success', 'BIN নম্বর সংরক্ষণ করা হয়েছে।');
    }

    /**
     * Additive on top of the bill (unlike VAT, which is backed out of an
     * already-inclusive price) — see PosController::checkout() and
     * TableOrderController::bill() for the actual computation. Null turns it
     * off entirely; most non-restaurant shops never set this.
     */
    public function updateServiceCharge(Request $request)
    {
        $data = $request->validate([
            'service_charge_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        Tenancy::shop()->update(['service_charge_rate' => $data['service_charge_rate']]);

        return back()->with('success', 'সার্ভিস চার্জ সংরক্ষণ করা হয়েছে।');
    }

    /** Page with checkbox toggles + a live preview for what the printed memo and barcode label show — see Shop::MEMO_SETTINGS_DEFAULTS/LABEL_SETTINGS_DEFAULTS. */
    public function receiptLabelEdit()
    {
        // Phase 41 (docs/LABEL_PRINT_PLAN.md) — the calibration test print
        // needs this shop's WORST CASE: the longest value the bars would
        // ever actually encode (a plain product's own barcode is encoded
        // directly; a variant/color label encodes the short ZV/ZC id).
        // Scanning the calibration page proves the hardest label works.
        $candidates = [];
        if ($p = \App\Models\Product::whereNotNull('barcode')->orderByRaw('LENGTH(barcode) DESC')->first(['barcode'])) {
            $candidates[] = ['encoded' => $p->barcode, 'text' => $p->barcode];
        }
        if ($v = \App\Models\ProductVariant::whereNotNull('barcode')->orderByDesc('id')->first(['id', 'barcode'])) {
            $candidates[] = ['encoded' => 'ZV'.$v->id, 'text' => $v->barcode];
        }
        if ($c = \App\Models\ProductColorBarcode::orderByDesc('id')->first(['id', 'barcode'])) {
            $candidates[] = ['encoded' => 'ZC'.$c->id, 'text' => $c->barcode];
        }
        usort($candidates, fn ($a, $b) => strlen($b['encoded']) <=> strlen($a['encoded']));

        // business-wide, read off the settings shop — a branch opening
        // this page must see (and edit) the one switch both branches obey
        $settingsShop = Tenancy::shop()->articleSettingsShop();

        return Inertia::render('App/Settings/ReceiptLabel', [
            'longestLabelBarcode' => $candidates[0] ?? null,
            'saleNotification' => [
                'notify_owner_on_sale' => (bool) $settingsShop->notify_owner_on_sale,
                'sale_notification_email' => $settingsShop->sale_notification_email,
            ],
        ]);
    }

    /**
     * Khaled: "sells holei j branch e hoq ... owner [ke] sathe sathe
     * notification and mail jai moto ... shop owner kon mail e mail jabe
     * mail add korte pare moto". Saved on the settings shop whichever
     * branch is saving, like every other business-wide setting.
     */
    public function updateSaleNotification(Request $request)
    {
        $data = $request->validate([
            'notify_owner_on_sale' => ['required', 'boolean'],
            'sale_notification_email' => ['nullable', 'email', 'max:255'],
        ]);

        Tenancy::shop()->articleSettingsShop()->update([
            'notify_owner_on_sale' => $data['notify_owner_on_sale'],
            'sale_notification_email' => $data['sale_notification_email'] ?: null,
        ]);

        return back()->with('success', 'বিক্রির নোটিফিকেশন সেটিংস সংরক্ষণ করা হয়েছে।');
    }

    /** Extra shop-identity fields a receipt can optionally print — none of these existed before, so every one is nullable and off by default (see memo_settings' show_* toggles). */
    public function updateBusinessInfo(Request $request)
    {
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
            'trade_license_no' => ['nullable', 'string', 'max:100'],
            'tin_no' => ['nullable', 'string', 'max:100'],
            'label_header' => ['nullable', 'string', 'max:255'],
        ]);

        Tenancy::shop()->update(array_map(fn ($v) => $v ?: null, $data));

        return back()->with('success', 'তথ্য সংরক্ষণ করা হয়েছে।');
    }

    /** Replaces the whole memo_settings blob — the frontend always sends every key (merged with Shop::MEMO_SETTINGS_DEFAULTS), never a partial patch, so there's nothing here to merge server-side. */
    public function updateMemoSettings(Request $request)
    {
        $data = $request->validate([
            'show_email' => ['required', 'boolean'],
            'show_website' => ['required', 'boolean'],
            'show_bin' => ['required', 'boolean'],
            'show_trade_license' => ['required', 'boolean'],
            'show_tin' => ['required', 'boolean'],
            'show_cashier' => ['required', 'boolean'],
            'show_customer_phone' => ['required', 'boolean'],
            'show_payment_method' => ['required', 'boolean'],
            'show_tendered_change' => ['required', 'boolean'],
            'show_vat_inclusive_note' => ['required', 'boolean'],
            'show_exchange_policy' => ['required', 'boolean'],
            'exchange_policy_text' => ['nullable', 'string', 'max:500'],
            'show_shop_qr' => ['required', 'boolean'],
            'paper_width' => ['required', 'in:58mm,80mm,a4'],
            // `sometimes`: an old cached bundle posting the pre-Phase-45
            // payload simply falls back to the defaults-merge, same pattern
            // as updateLabelSettings()'s Phase 41 keys.
            'show_logo' => ['sometimes', 'boolean'],
            'show_frame' => ['sometimes', 'boolean'],
        ]);

        Tenancy::shop()->update(['memo_settings' => $data]);

        return back()->with('success', 'মেমো সেটিংস সংরক্ষণ করা হয়েছে।');
    }

    /** Replaces the whole label_settings blob — see updateMemoSettings()'s comment, same "always full payload" contract. */
    public function updateLabelSettings(Request $request)
    {
        $data = $request->validate([
            'size' => ['required', 'in:38x25,50x25,40x30,custom'],
            'custom_width_mm' => ['nullable', 'numeric', 'min:10', 'max:100'],
            'custom_height_mm' => ['nullable', 'numeric', 'min:10', 'max:100'],
            'per_row' => ['required', 'integer', 'in:1,2'],
            'show_shop_name' => ['required', 'boolean'],
            'show_product_name' => ['required', 'boolean'],
            'show_variant' => ['required', 'boolean'],
            'price_mode' => ['required', 'in:both,single,none'],
            'show_barcode_number' => ['required', 'boolean'],
            // Phase 41 (docs/LABEL_PRINT_PLAN.md) — thermal-roll print mode.
            // `sometimes`, not `required`: a still-open tab running the
            // pre-Phase-41 bundle posts the old payload without these keys,
            // and labelSettings()'s defaults-merge fills them in anyway.
            'print_mode' => ['sometimes', 'in:classic,thermal'],
            'label_gap_mm' => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'offset_x_mm' => ['sometimes', 'numeric', 'min:-5', 'max:5'],
            'offset_y_mm' => ['sometimes', 'numeric', 'min:-5', 'max:5'],
            // SEAMAN Phase 7 — `sometimes` for the same old-bundle reason
            'template' => ['sometimes', 'in:classic,detailed,big'],
            'price_style' => ['sometimes', 'in:symbol,tk'],
        ]);

        // the detailed template is a paid-shop feature: without it the
        // value silently stays classic, so a hand-crafted POST can never
        // flip a label layout the shop was never shown
        if (($data['template'] ?? 'classic') === 'detailed' && ! Tenancy::shop()?->hasFeature('label_templates')) {
            $data['template'] = 'classic';
        }
        if (($data['template'] ?? 'classic') === 'big' && ! Tenancy::shop()?->hasFeature('shoe_label_big')) {
            $data['template'] = 'classic';
        }

        if ($data['size'] === 'custom' && (! $data['custom_width_mm'] || ! $data['custom_height_mm'])) {
            return back()->withErrors(['custom_width_mm' => 'Custom সাইজের জন্য width ও height দুটোই দিতে হবে।']);
        }

        Tenancy::shop()->update(['label_settings' => $data]);

        return back()->with('success', 'লেবেল সেটিংস সংরক্ষণ করা হয়েছে।');
    }

    /**
     * The mobile bottom nav's two flexible slots between the always-fixed
     * Home/Sell/More — see docs/FIX_PLAN.md Phase 8 and Shop::mobileNavItems().
     * Whitelist kept in sync with AppLayout.vue's own candidate list.
     */
    public function updateMobileNav(Request $request)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'max:2'],
            'items.*' => ['nullable', 'in:stock,due,sales,customerList,reports,quotations,purchaseHistory,suppliers,promotions,accounts,expenses,onlineOrders,channels,couriers,ads,onlineProfit'],
        ]);

        Tenancy::shop()->update(['mobile_nav_items' => array_values(array_filter($data['items']))]);

        return back()->with('success', 'বটম মেনু সংরক্ষণ করা হয়েছে।');
    }

    /**
     * 'auto' (default, unchanged existing behavior) vs 'review' — see
     * docs/FIX_PLAN.md Phase 12. Owner-only: this changes how every
     * cashier's offline sales on this shop behave, not a personal display
     * preference like language/theme.
     */
    public function updateOfflineSyncMode(Request $request)
    {
        abort_unless(Auth::guard('web')->user()?->role === 'owner', 403);

        $data = $request->validate([
            'mode' => ['required', 'in:auto,review'],
        ]);

        Tenancy::shop()->update(['offline_sync_mode' => $data['mode']]);

        return back()->with('success', 'অফলাইন সিঙ্ক মোড সংরক্ষণ করা হয়েছে।');
    }

    /** Shop-wide fallback a customer's own credit_limit override falls back to when unset — see docs/FIX_PLAN.md's "ক্রেডিট লিমিট" design note. Null (default) means no limit at all. */
    public function updateCreditLimit(Request $request)
    {
        $data = $request->validate([
            'default_credit_limit' => ['nullable', 'numeric', 'min:0'],
        ]);

        Tenancy::shop()->update(['default_credit_limit' => $data['default_credit_limit'] ?? null]);

        return back()->with('success', 'ক্রেডিট লিমিট সংরক্ষণ করা হয়েছে।');
    }

    /**
     * Saved comma-separated size/color defaults — Stock/Index.vue's variant
     * grid pre-fills gridSizesInput/gridColorsInput from these (only when
     * empty) instead of the owner retyping the same list every time. Null
     * (default) means the grid still opens empty, exactly as before this
     * existed.
     */
    public function updateVariantDefaults(Request $request)
    {
        $data = $request->validate([
            'default_variant_sizes' => ['nullable', 'string', 'max:500'],
            'default_variant_colors' => ['nullable', 'string', 'max:500'],
        ]);

        Tenancy::shop()->update([
            'default_variant_sizes' => $data['default_variant_sizes'] ?? null,
            'default_variant_colors' => $data['default_variant_colors'] ?? null,
        ]);

        return back()->with('success', 'ডিফল্ট সাইজ/রং তালিকা সংরক্ষণ করা হয়েছে।');
    }

    /**
     * Phase 39 — "বিল N দিনের বেশি পুরনো হলে ভয়েড করা যাবে না"। Null
     * (default, every existing shop) = no limit, behavior unchanged; mirrors
     * shops.return_window_days. Route is owner-only — this is void policy,
     * not a display preference.
     */
    public function updateVoidTimeLimit(Request $request)
    {
        $data = $request->validate([
            'void_time_limit_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        Tenancy::shop()->update(['void_time_limit_days' => $data['void_time_limit_days'] ?? null]);

        return back()->with('success', 'ভয়েডের সময়সীমা সংরক্ষণ করা হয়েছে।');
    }

    /** Shop logo, printed on POS receipts and barcode labels once uploaded. */
    public function updateLogo(Request $request)
    {
        $request->validate([
            'logo' => ['required', 'image', 'max:1024', 'mimes:jpg,jpeg,png,webp'],
        ]);

        $shop = Tenancy::shop();

        if ($shop->logo_path) {
            Storage::disk('public')->delete($shop->logo_path);
        }

        $path = $request->file('logo')->store('shop-logos', 'public');
        $shop->update(['logo_path' => $path]);

        return back()->with('success', 'লোগো আপলোড হয়েছে');
    }
}
