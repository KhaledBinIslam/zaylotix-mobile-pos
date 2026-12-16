<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class Shop extends Model
{
    // Shop itself is NOT tenant-scoped (it *is* the tenant) — access control
    // happens via ShopPolicy (owner can only see their own; admin sees all).
    protected $fillable = [
        'parent_shop_id', 'brought_by_ambassador_id', 'is_warehouse', 'is_head_office', 'billing_follows_parent', 'business_type_id', 'name', 'name_en', 'label_header', 'phone', 'email', 'website', 'kitchen_whatsapp', 'payment_timing', 'kitchen_print_order', 'area', 'owner_name', 'support_contact_name', 'support_contact_phone', 'logo_path', 'receipt_footer', 'bin_no', 'trade_license_no', 'tin_no', 'memo_settings', 'label_settings', 'mobile_nav_items', 'offline_sync_mode', 'notify_owner_on_sale', 'sale_notification_email',
        'sales_mode', 'hardware_scanner_enabled', 'lang', 'plan', 'account_type', 'monthly_fee', 'staff_limit', 'status',
        'subscription_start', 'subscription_expiry',
        'cash_balance', 'bank_balance', 'capital',
        'vat_mode', 'vat_rate', 'turnover_rate', 'invoice_counter', 'rental_invoice_counter', 'service_charge_rate',
        'loyalty_earn_rate', 'loyalty_point_value', 'referral_bonus_points', 'return_window_days', 'void_time_limit_days', 'overhead_allocation_rule', 'dead_stock_days', 'catalog_slug', 'default_credit_limit', 'onboarded_at',
        'default_variant_sizes', 'default_variant_colors',
        'article_barcode_template', 'cost_code_digit_map', 'color_code_map', 'kids_shoe_size_groups', 'size_group_category_ids', 'size_group_category_codes',
        'sticker_barcode_template', 'barcode_include_size',
    ];

    protected $appends = ['logo_url', 'business_type_slug'];

    /** Every key a shop's memo_settings/label_settings JSON blob can hold, and what a brand-new (or still-null) shop sees today -- see memoSettings()/labelSettings(). */
    public const MEMO_SETTINGS_DEFAULTS = [
        'show_email' => false,
        'show_website' => false,
        'show_bin' => true, // preserves the pre-existing "show BIN automatically once set" behavior
        'show_trade_license' => false,
        'show_tin' => false,
        'show_cashier' => false,
        'show_customer_phone' => false,
        'show_payment_method' => false,
        'show_tendered_change' => false,
        'show_vat_inclusive_note' => false,
        'show_exchange_policy' => false,
        'exchange_policy_text' => null,
        'show_shop_qr' => false, // a scannable QR of the shop's own website/Facebook page (shops.website), separate from the per-sale rating QR below it
        'paper_width' => '58mm', // '58mm' | '80mm' | 'a4' -- preserves the pre-existing fixed 58mm print size
        'show_logo' => true, // preserves the pre-existing "show logo automatically once uploaded" behavior; Baby Park asked to print without theirs
        'show_frame' => false, // a solid border around the whole printed memo (Baby Park's "professional framed receipt" ask)
    ];

    public const LABEL_SETTINGS_DEFAULTS = [
        // SEAMAN Phase 7 — 'classic' is the pre-existing sticker, byte for
        // byte; 'detailed' adds website/name/brand/size lines (feature
        // 'label_templates' gates the picker AND the save)
        'template' => 'classic', // 'classic' | 'detailed'
        'size' => '38x25', // '38x25' | '50x25' | '40x30' | 'custom'
        'custom_width_mm' => null,
        'custom_height_mm' => null,
        // Phase 41 (docs/LABEL_PRINT_PLAN.md) — 'classic' keeps the exact
        // pre-Phase-41 print output; 'thermal' turns on the fixed-dot
        // barcode sizing + offsets tuned for a 38×25 roll on an XP-365B.
        'print_mode' => 'classic', // 'classic' | 'thermal'
        'label_gap_mm' => 2, // physical gap between labels on the roll (future TSPL path + calibration display)
        'offset_x_mm' => 0, // thermal mode only: shift printed content to correct head misalignment
        'offset_y_mm' => 0,
        'per_row' => 2, // preserves the pre-existing 2-per-row grid
        'show_shop_name' => true,
        'show_product_name' => true,
        'show_variant' => true,
        'price_mode' => 'both', // 'both' | 'single' | 'none' -- preserves the pre-existing default
        'show_barcode_number' => true,
        'price_style' => 'symbol', // 'symbol' (৳1299) | 'tk' (bigger "TK 1299") — opt-in per shop, default unchanged
    ];

    /** Merges saved overrides onto MEMO_SETTINGS_DEFAULTS -- a null/partial memo_settings (every shop before this feature shipped) resolves to exactly today's printed memo, nothing more. */
    public function memoSettings(): array
    {
        return array_merge(self::MEMO_SETTINGS_DEFAULTS, $this->memo_settings ?? []);
    }

    public function labelSettings(): array
    {
        $settings = array_merge(self::LABEL_SETTINGS_DEFAULTS, $this->label_settings ?? []);
        // feature shoe_label_big: no code text, article + size + colour as big as the shop name. The switch decides, not the saved value.
        if ($this->hasFeature('shoe_label_big')) {
            $settings['template'] = 'big';
            $settings['show_barcode_number'] = false;
        } elseif ($settings['template'] === 'big') {
            $settings['template'] = 'classic';
        }

        return $settings;
    }

    /**
     * The mobile bottom nav's two flexible slots (between the always-fixed
     * Home/Sell/More) — see docs/FIX_PLAN.md Phase 8. Null (every shop
     * before this feature, or one that's never customized it) resolves to
     * exactly this default, which is the exact pair every shop already saw
     * hardcoded before this existed — zero visual change until an owner
     * actually picks something else. AppLayout.vue is the one place that
     * decides which keys are valid choices and silently skips a saved key
     * that no longer resolves to anything (a feature since turned off).
     */
    public const MOBILE_NAV_DEFAULT = ['stock', 'due'];

    public function mobileNavItems(): array
    {
        return $this->mobile_nav_items ?? self::MOBILE_NAV_DEFAULT;
    }

    /**
     * The shop that owns this business's article settings — a branch
     * resolves through its parent, a main shop answers for itself.
     *
     * Barcode encoding and size-group pricing have to mean the same thing
     * in every branch of one business. CatalogSync copies a main shop's
     * articles into each branch and deliberately keeps the category codes
     * identical, "or the two shops' barcodes would silently diverge for
     * the same category" — a branch encoding a cost or a colour its own
     * way would then print a different barcode for the very shoe it was
     * handed. Khaled hit the visible half of this: he set the size groups
     * up on one shop and the second branch's user saw no group prices at
     * all.
     *
     * Same resolution as labelHeader(), so a shop with no parent is
     * completely unaffected.
     */
    public function articleSettingsShop(): self
    {
        return $this->parent_shop_id ? ($this->parentShop ?? $this) : $this;
    }

    /**
     * Invoice numbers used to be a plain counter column on each shop
     * (branch) row, so two sibling branches independently reach the same
     * count and print the same "INV-1007" twice — confusing in the
     * Return/Exchange lookup (reported live: two different sales, same
     * invoice number, hard to tell apart). Same resolution as
     * articleSettingsShop()/labelHeader(): a branch's counter lives on its
     * main/parent shop instead, so every sibling branch shares one running
     * sequence. A shop with no parent is completely unaffected.
     */
    public function invoiceCounterShop(): self
    {
        return $this->parent_shop_id ? ($this->parentShop ?? $this) : $this;
    }

    /**
     * Opt-in (see billing_follows_parent migration note) — unlike
     * invoiceCounterShop()/articleSettingsShop() above, which ALWAYS
     * resolve to the parent for any branch, independent per-branch billing
     * is itself a deliberate, pre-existing feature (some multi-branch
     * clients genuinely pay separately per shop). This only redirects to
     * the parent when a branch has explicitly been flagged as sharing one
     * combined subscription with it (e.g. Baby Park's 2 shops, billed as
     * one from 2026-11-20) — every other branch's isActive()/daysLeft()
     * keeps reading its own row, unchanged.
     */
    public function subscriptionShop(): self
    {
        return ($this->parent_shop_id && $this->billing_follows_parent) ? ($this->parentShop ?? $this) : $this;
    }

    /** docs/ARTICLE_SERIES_PLAN.md §3 — {MFR}-{CAT}-{SERIAL}-{COSTCODE}, e.g. "SMS-L-10001-NSXXZ". */
    public const ARTICLE_BARCODE_TEMPLATE_DEFAULT = '{MFR}-{CAT}-{SERIAL}-{COSTCODE}';

    public function articleBarcodeTemplate(): string
    {
        return $this->articleSettingsShop()->article_barcode_template ?: self::ARTICLE_BARCODE_TEMPLATE_DEFAULT;
    }

    /**
     * Digit (as a string key, '0'-'9') -> letter, for encoding/decoding a
     * cost into the barcode's {COSTCODE} segment. Confirmed from Khaled's
     * real import data (docs/ARTICLE_SERIES_PLAN.md) — 2/7/8/9
     * deliberately left unset until he provides them via settings; a cost
     * needing one of those digits just can't be fully encoded/decoded yet
     * (shown clearly, never guessed).
     */
    public const COST_CODE_DIGIT_MAP_DEFAULTS = [
        '0' => 'X', '1' => 'N', '3' => 'S', '4' => 'I', '5' => 'R', '6' => 'J',
    ];

    public function costCodeDigitMap(): array
    {
        // array_replace(), not array_merge() — the keys here are numeric
        // strings ('0'-'9'), which PHP silently casts to int array keys;
        // array_merge() renumbers integer keys sequentially (0,1,2,...)
        // instead of preserving them, which would corrupt the whole digit
        // map. array_replace() preserves keys, int or string, always.
        return array_replace(self::COST_CODE_DIGIT_MAP_DEFAULTS, $this->articleSettingsShop()->cost_code_digit_map ?? []);
    }

    /** Color name -> short code (e.g. "সিলভার" -> "SIL") for the variant barcode's color segment. A color with no entry here falls back to its own name, uppercased. */
    public function colorCodeMap(): array
    {
        return $this->articleSettingsShop()->color_code_map ?? [];
    }

    /**
     * docs/ARTICLE_SERIES_PLAN.md §4 — default size-group boundaries for
     * "বাচ্চাদের জুতা" (Kids' Shoes) pricing, used until the owner sets
     * their own via settings (Khaled: "owner tar shop theke customised
     * kore set korte pare"). Ranges are inclusive and must not overlap;
     * App\Support\SizeGroupPricing is the only place that reads this.
     */
    public const KIDS_SHOE_SIZE_GROUPS_DEFAULT = [
        ['label' => 'Small', 'min_size' => 21, 'max_size' => 28],
        ['label' => 'Medium', 'min_size' => 29, 'max_size' => 32],
        ['label' => 'Large', 'min_size' => 33, 'max_size' => 37],
    ];

    public function kidsShoeSizeGroups(): array
    {
        return $this->articleSettingsShop()->kids_shoe_size_groups ?? self::KIDS_SHOE_SIZE_GROUPS_DEFAULT;
    }

    /**
     * Which category CODES price by size group, business-wide.
     *
     * Codes, not ids, because every branch has its OWN product_categories
     * rows with their own ids (CatalogSync matches them by name and keeps
     * the code identical on purpose, "or the two shops' barcodes would
     * silently diverge for the same category"). A code therefore means the
     * same category in every branch and needs no translation; an id only
     * means something in the shop that stored it.
     *
     * Empty when nothing is picked, and isKidsCategory() then falls back
     * to matching names, exactly as it did before any of this existed.
     */
    public function sizeGroupCategoryCodes(): array
    {
        $codes = $this->articleSettingsShop()->size_group_category_codes ?? [];

        return array_values(array_unique(array_filter(
            array_map(fn ($code) => strtoupper(trim((string) $code)), $codes)
        )));
    }

    /**
     * docs/ARTICLE_SERIES_PLAN.md §9 — the printed sticker's barcode, kept
     * deliberately separate from article_barcode_template (that one still
     * builds Product.barcode exactly as before this feature). {ARTICLE} is
     * substituted as the already-built article barcode whole, so the
     * default resolves to "SMS-L-10001-NSXXZ-SIL" once {SIZE} is stripped
     * (see barcodeIncludeSize() below) — Khaled's own example.
     */
    public const STICKER_BARCODE_TEMPLATE_DEFAULT = '{ARTICLE}-{COLOR}-{SIZE}';

    public function stickerBarcodeTemplate(): string
    {
        return $this->articleSettingsShop()->sticker_barcode_template ?: self::STICKER_BARCODE_TEMPLATE_DEFAULT;
    }

    /** Off by default — {SIZE} resolves to empty (then cleaned up) until this is turned on, matching Khaled's "ডিফল্ট বন্ধ" instruction. */
    public function barcodeIncludeSize(): bool
    {
        return (bool) $this->articleSettingsShop()->barcode_include_size;
    }

    protected function casts(): array
    {
        return [
            'hardware_scanner_enabled' => 'boolean',
            'is_warehouse' => 'boolean',
            'is_head_office' => 'boolean',
            'billing_follows_parent' => 'boolean',
            'notify_owner_on_sale' => 'boolean',
            'memo_settings' => 'array',
            'label_settings' => 'array',
            'mobile_nav_items' => 'array',
            'cost_code_digit_map' => 'array',
            'color_code_map' => 'array',
            'kids_shoe_size_groups' => 'array',
            // _ids is the superseded column, kept only as a record of what
            // was picked before codes replaced it — see the
            // store_size_group_categories_by_code migration
            'size_group_category_ids' => 'array',
            'size_group_category_codes' => 'array',
            'barcode_include_size' => 'boolean',
            'subscription_start' => 'date:Y-m-d',
            'subscription_expiry' => 'date:Y-m-d',
            'cash_balance' => 'decimal:2',
            'bank_balance' => 'decimal:2',
            'capital' => 'decimal:2',
            'monthly_fee' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'turnover_rate' => 'decimal:2',
            'loyalty_earn_rate' => 'decimal:2',
            'loyalty_point_value' => 'decimal:2',
            'default_credit_limit' => 'decimal:2',
            'onboarded_at' => 'datetime',
        ];
    }

    public function businessType()
    {
        return $this->belongsTo(BusinessType::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    /** Null for a main shop (every shop today, unchanged) -- set for a branch, pointing at its business's main shop. */
    public function parentShop()
    {
        return $this->belongsTo(Shop::class, 'parent_shop_id');
    }

    /** Sibling branches of this (main) shop -- empty unless branches were created under it. */
    public function branches()
    {
        return $this->hasMany(Shop::class, 'parent_shop_id');
    }

    /**
     * The barcode-sticker header this shop prints -- label_header is a
     * business-level override (only ever set on a main shop), so a branch
     * always resolves through its parent: both Baby Park and Liberty print
     * the exact same header once it's set once, on Baby Park. Blank
     * anywhere in the chain falls back to THIS shop's own name, so an
     * unrelated shop that never touched this field keeps printing exactly
     * what it always has.
     */
    public function labelHeader(): string
    {
        $mainShop = $this->parent_shop_id ? ($this->parentShop ?? $this) : $this;

        return $mainShop->label_header ?: $this->name;
    }

    public function owner()
    {
        return $this->hasOne(User::class)->where('role', 'owner');
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function customers()
    {
        return $this->hasMany(Customer::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function subscriptionPayments()
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /** Credited with bringing this shop onto the platform (one-time bonus) — may differ from who's currently assigned (recurring %), see AmbassadorShopAssignment. */
    public function broughtByAmbassador()
    {
        return $this->belongsTo(Ambassador::class, 'brought_by_ambassador_id');
    }

    public function ambassadorAssignments()
    {
        return $this->hasMany(AmbassadorShopAssignment::class);
    }

    /** The ambassador currently responsible for this shop's recurring commission, if any. */
    public function currentAmbassador(): ?Ambassador
    {
        $assignment = $this->ambassadorAssignments()->whereNull('unassigned_at')->with('ambassador')->first();

        return $assignment?->ambassador;
    }

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'shop_features');
    }

    /**
     * The single source of truth for "can this shop use capability X" — used
     * both server-side (middleware, controllers) and to build the `features`
     * array shared to the frontend, so the same check governs API access and
     * UI visibility. Cached per-request since it's checked repeatedly.
     */
    public function hasFeature(string $key): bool
    {
        return $this->featureKeys()->contains($key);
    }

    /**
     * Should variant stock-in blend the new cost into a moving average on
     * the product/variant MIRROR? Part 1 decision: once `source_lines` is
     * on, each supplier's own cost is tracked precisely at the LINE level
     * (ProductSourceController blends WITHIN a line unconditionally,
     * independent of this), so cross-supplier blending on the mirror
     * would just be a second, less accurate "true cost" competing with
     * the first — the mirror instead overwrites to whichever line was
     * last touched. A shop with weighted_average_costing but not yet
     * source_lines keeps blending on the mirror exactly as before.
     */
    public function usesWeightedAverageCosting(): bool
    {
        return $this->hasFeature('weighted_average_costing') && ! $this->hasFeature('source_lines');
    }

    /**
     * `$this->features` (the magic relation PROPERTY) — not `$this->features()->pluck(...)`
     * (the relation query builder). Real bug found in a scale audit (see
     * docs/SCALING_GUIDE.md): the query-builder form runs a fresh
     * `shop_features` join every single call and never populates
     * `$this->relations['features']`, so the docblock's "cached
     * per-request" claim above was never actually true — every one of
     * this request's `hasFeature()` calls (6+ inside one checkout, 9+ on
     * the Reports page) re-queried from scratch. Property access lazy-
     * loads once and Eloquent caches it on the instance from then on.
     */
    public function featureKeys(): Collection
    {
        return $this->features->pluck('key');
    }

    /**
     * Security-audit fix: every place that hands this model straight to
     * Inertia::render() (HomeController, MoreController, BarcodeLabelController,
     * OnboardingController, HandleInertiaRequests' shared prop, the mobile
     * API's Api\HomeController/AuthController) was shipping cash_balance/
     * bank_balance/capital/monthly_fee to ANY logged-in shop user, even a
     * cashier the owner never granted the `accounts` permission to —
     * readable straight out of the page's own JSON via devtools/view-source,
     * even though the Accounts page itself was correctly blocked server-
     * side. AccountsController builds its own explicit response (its
     * `cash`/`bank`/`capital` keys), so this never touches that page.
     */
    public function toArrayForUser(?User $user): array
    {
        $data = $this->toArray();

        if (! $user || ! $user->hasPermission('accounts')) {
            unset($data['cash_balance'], $data['bank_balance'], $data['capital'], $data['monthly_fee']);
        }

        // resolved (defaults-merged) versions, not the raw possibly-null/
        // partial JSON column -- every consumer of the shared `shop` prop
        // (memo print, label print, the settings page itself) reads these
        // two keys and never needs to know about MEMO_SETTINGS_DEFAULTS/
        // LABEL_SETTINGS_DEFAULTS itself.
        $data['memo_settings'] = $this->memoSettings();
        $data['label_settings'] = $this->labelSettings();
        $data['mobile_nav_items'] = $this->mobileNavItems();
        // the RAW label_header column stays as-is above (the settings form needs
        // to see this shop's own unresolved value, not a filled-in fallback, or
        // saving the form unchanged would silently turn "inherits from main shop"
        // into "pinned to whatever it resolved to today"). This resolved key is
        // what a barcode label actually prints -- see labelHeader().
        $data['resolved_label_header'] = $this->labelHeader();

        // no owner-facing form ever edits subscription_expiry (admin-only
        // field), so unlike label_header above there's no "raw value a
        // settings form needs" to preserve — safe to replace outright with
        // the effective one, so a billing_follows_parent branch's own
        // expiry banner/countdown matches what isActive()/daysLeft() (and
        // CheckSubscriptionActive) actually enforce, not its own unused column.
        $data['subscription_expiry'] = $this->subscriptionShop()->subscription_expiry?->toDateString();

        return $data;
    }

    /**
     * Demo/trial/internal shops exist on the platform (showcasing it,
     * prospective signups, Khaled's own ops shops) but aren't real paying
     * customers — Dashboard/Analytics revenue and shop-count figures use
     * this scope so they only ever reflect the paid book of business.
     */
    public function scopePaidAccounts($query)
    {
        return $query->where('account_type', 'paid');
    }

    /**
     * Can this shop's people use the app? Only the admin's own on/off switch (status) decides. A subscription date that
     * has passed does NOT lock anyone out (owner's decision 2026-11-30): the owner is reminded every day instead
     * (zaylotix:payment-reminders) and the admin decides when to switch a shop off. See isSubscriptionExpired().
     */
    public function isActive(): bool
    {
        return $this->subscriptionShop()->status === 'active';
    }

    /** The billing date has passed (informational: reminders, admin list) — never a lock. */
    public function isSubscriptionExpired(): bool
    {
        $expiry = $this->subscriptionShop()->subscription_expiry;

        return $expiry !== null && $expiry->isPast();
    }

    public function daysLeft(): ?int
    {
        $shop = $this->subscriptionShop();

        if (! $shop->subscription_expiry) {
            return null;
        }

        return now()->startOfDay()->diffInDays($shop->subscription_expiry->startOfDay(), false);
    }

    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null);
    }

    /** Null until the owner first opens the catalog settings page (CatalogSettingController::index lazily assigns catalog_slug) — see docs/FIX_PLAN.md's "ডিজিটাল ক্যাটালগ" design note. */
    public function catalogUrl(): ?string
    {
        return $this->catalog_slug ? route('catalog.show', $this->catalog_slug) : null;
    }

    /**
     * Root-cause fix (recurring "POS won't add to cart" bug): this shop's
     * actual vertical (e.g. 'restaurant', 'clothing', 'grocery'), independent
     * of which *features* happen to be granted to it. Before this existed,
     * several places (server routing in PosController/RestaurantTableController,
     * and AppLayout.vue/Stock/Index.vue/Accounts/Index.vue/More.vue on the
     * frontend) used hasFeature('restaurant_tables') as a stand-in for "is
     * this a restaurant" — which breaks the moment a shop has that feature
     * granted without actually being a restaurant (e.g. the flagship demo
     * shop, seeded with every feature that exists to showcase the platform).
     * Every "which screen/flow" decision must check THIS, not a feature flag
     * — feature flags stay purely additive-capability, never identity.
     * Appended so it's always present on the shared `shop` Inertia prop.
     */
    protected function businessTypeSlug(): Attribute
    {
        return Attribute::get(fn () => $this->businessType?->slug);
    }

    /** See businessTypeSlug() docblock — the one check every restaurant-only routing decision (server or client) should use. */
    public function isRestaurant(): bool
    {
        return $this->business_type_slug === 'restaurant';
    }

    // Invoice numbers are assigned inside PosController::checkout using an
    // explicit lockForUpdate() select — not here — so concurrent checkouts
    // for the same shop can never be handed the same invoice number.

    /**
     * A head office that is itself a demo account AND shares one stock with its branches (a whole business kept for showing).
     * Its family is made of demo shops; every other business keeps the old rule, 'a demo shop never joins a pool'.
     */
    public function isDemoPoolHead(): bool
    {
        return $this->parent_shop_id === null && $this->account_type === 'demo' && $this->hasFeature('shared_stock_pool');
    }

    /** May this shop share catalogue / stock under that head office? A demo clone can never reach a real business (2026-11-22 incident). */
    public function mayPoolUnder(?Shop $head): bool
    {
        return ($this->account_type === 'demo') === (bool) $head?->isDemoPoolHead();
    }

    /** the operator for where('account_type', ?, 'demo') when listing a head office's pool members */
    public static function demoOperatorFor(?Shop $head): string
    {
        return $head?->isDemoPoolHead() ? '=' : '!=';
    }
}
