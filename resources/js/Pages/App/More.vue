<script setup>
import { Head, Link, useForm, router, usePage } from '@inertiajs/vue3';
import { ref, computed, onMounted } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import FeatureSearch from '@/Components/FeatureSearch.vue';
import { useI18n } from '@/composables/useI18n';
import { isInApp } from '@/composables/useInApp';
import { resolvedTheme, setTheme } from '@/composables/useTheme';
import { useToast } from '@/composables/useToast';
import { usePermissions } from '@/composables/usePermissions';
import { reportClientError } from '@/support/reportClientError';

const { toast } = useToast();

// Opened inside the Android app — hide Zaylotix's own subscription-renewal
// payment flow (Play policy: no in-app purchase flow that bypasses Play
// Billing, this collects payment manually via bKash/SSLCommerz directly to
// Zaylotix). The shop's OWN customer-facing gateway settings/checkout are
// unaffected — different thing entirely.
const inApp = isInApp();

const props = defineProps({ shop: Object, products: Array, suppliers: Array });

const page = usePage();
const features = computed(() => page.props.features || []);
const user = computed(() => page.props.auth?.user);
const { hasPerm, isOwner } = usePermissions();
// Deliberately the shop's actual business type, NOT just the
// restaurant_tables feature flag — see AppLayout.vue's isRestaurant for why
// the flag alone is wrong (it can be granted to a non-restaurant shop, e.g.
// the flagship demo, without making that shop an actual restaurant).
const isRestaurant = computed(() => props.shop?.business_type_slug === 'restaurant' && features.value.includes('restaurant_tables'));
const { t, lang } = useI18n();

// language is stored server-side per-user, plus mirrored to localStorage so
// the pre-login /login page (which has no user yet) still remembers it
function setLang(value) {
    localStorage.setItem('zaylotix_lang', value);
    router.patch(route('app.settings.lang'), { lang: value }, { preserveScroll: true });
}

// Owner-only (docs/FIX_PLAN.md Phase 12) — unlike theme/language, this
// changes how every cashier's offline sales behave shop-wide, so it's a
// real server-side shop setting, not a personal/local display preference.
function setSyncMode(value) {
    router.patch(route('app.settings.offlineSyncMode'), { mode: value }, { preserveScroll: true });
}

// Phase 39 — owner-only void age-limit policy ("বিল N দিনের বেশি পুরনো হলে
// ভয়েড নয়"); empty = no limit, the pre-existing behavior
const voidLimitInput = ref(props.shop?.void_time_limit_days ?? '');
function saveVoidLimit() {
    router.patch(route('app.settings.voidTimeLimit'), {
        void_time_limit_days: voidLimitInput.value === '' ? null : Number(voidLimitInput.value),
    }, { preserveScroll: true });
}

// theme is client-only (localStorage, see useTheme.js) — purely a display
// preference, not something that needs to sync across a shop's devices
const theme = ref(resolvedTheme());
function setThemeChoice(value) {
    setTheme(value);
    theme.value = value;
}

// --- work period (shift/cash-drawer) — entirely optional, see AppLayout.vue
// for the running-shift banner; this is just the opt-in entry point to
// start one, so a shop that never uses this feature never sees it nagged ---
const activeWorkPeriod = computed(() => page.props.activeWorkPeriod);

/*
 * The handful of screens this shop opens every day, pinned to the top.
 *
 * Each entry repeats the gate of the row it points at, so a shortcut can
 * never appear for someone who would be bounced by the real row — and
 * the real rows themselves are untouched further down the page.
 * Reordering this list is the whole of changing what sits on top.
 */
const quickLinks = computed(() => [
    {
        show: hasPerm('barcode_labels') && features.value.includes('barcode_printing'),
        icon: '🏷', label: t('nav.barcode'), href: route('app.barcodeLabels.index'),
    },
    {
        show: hasPerm('stock') && features.value.includes('article_series'),
        icon: '👟', label: t('more.articleCreateTitle'), href: route('app.articles.create'),
    },
    {
        // New Valance (shoe_quick) only: its own one-screen Add product / Restock page is the "new article" door
        // stock is bought in one place (the head office): a counter has no stock work, so the door is not shown there
        show: hasPerm('stock') && features.value.includes('shoe_quick') && !page.props.shop?.parent_shop_id,
        icon: '👟', label: t('more.articleCreateTitle'), href: route('app.shoe.add'),
    },
    {
        show: hasPerm('stock'),
        icon: '📦', label: t('nav.stock'), href: route('app.stock'),
    },
    {
        show: hasPerm('sales_history'),
        icon: '🧾', label: t('nav.salesHistory'), href: route('app.sales'),
    },
    {
        show: hasPerm('reports') && features.value.includes('reports'),
        icon: '📊', label: t('nav.reports'), href: route('app.reports'),
    },
    {
        show: hasPerm('accounts') && features.value.includes('accounts'),
        icon: '🧮', label: t('nav.accounts'), href: route('app.accounts'),
    },
].filter((q) => q.show));

// --- multi-branch: owner-triggered catalog re-sync (only from the main shop itself) ---
const branches = computed(() => page.props.branches);
const isMainShopWithBranches = computed(() => isOwner.value && branches.value && !props.shop?.parent_shop_id);
function syncBranchCatalog() {
    if (!confirm(t('branch.syncConfirm'))) return;
    router.post(route('app.branches.syncCatalog'), {}, { preserveScroll: true });
}

// --- subscription renewal via Zaylotix's own bKash/SSLCommerz account ---
// (Admin > Platform Payment Gateway) -- distinct from the shop's own
// payment-gateway settings above, which is for taking money FROM customers.
// A manual cash/bank payment to the admin is unaffected either way (that
// stays entirely admin-recorded, see Admin\SubscriptionController).
const renewalSheet = ref(false);
const renewalInfo = ref(null);
const renewalSubmitting = ref(false);
function openRenewalSheet() {
    renewalSheet.value = true;
    fetch(route('app.subscriptionRenewal.index'), { headers: { Accept: 'application/json' } })
        .then((r) => {
            if (!r.ok) throw new Error(`subscriptionRenewal.index responded ${r.status}`);
            return r.json();
        })
        .then((data) => { renewalInfo.value = data; })
        .catch((e) => {
            reportClientError(e, 'openRenewalSheet');
            toast('⚠ ' + t('more.renewalLoadFailed'));
        });
}
async function payRenewal(provider) {
    renewalSubmitting.value = true;
    try {
        const res = await fetch(route('app.subscriptionRenewal.initiate', provider), {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content },
        });
        const data = await res.json();
        if (data.redirect_url) {
            window.location.href = data.redirect_url;
        }
    } finally {
        renewalSubmitting.value = false;
    }
}
const renewalPolling = ref(false);
async function pollRenewalStatus(reference) {
    renewalPolling.value = true;
    for (let attempt = 0; attempt < 15; attempt++) {
        try {
            const res = await fetch(route('app.subscriptionRenewal.status', reference), { headers: { Accept: 'application/json' } });
            const data = await res.json();
            if (data.status === 'completed') {
                router.reload();
                renewalPolling.value = false;
                return;
            }
            if (data.status === 'failed') {
                renewalPolling.value = false;
                return;
            }
        } catch (e) { /* keep retrying */ }
        await new Promise((resolve) => setTimeout(resolve, 2000));
    }
    renewalPolling.value = false;
}
onMounted(() => {
    const params = new URLSearchParams(window.location.search);
    const reference = params.get('gateway_reference');
    if (reference) {
        renewalSheet.value = true;
        pollRenewalStatus(reference);
        window.history.replaceState({}, '', window.location.pathname);
    }
});
const workPeriodSheet = ref(false);
const workPeriodForm = useForm({ opening_cash: '' });
function submitOpenShift() {
    workPeriodForm.post(route('app.workPeriod.open'), { onSuccess: () => { workPeriodSheet.value = false; workPeriodForm.reset(); } });
}

// --- shop logo + receipt footer ---
const logoSheet = ref(false);
const logoForm = useForm({ logo: null });
function saveLogo() {
    logoForm.post(route('app.settings.logo'), { onSuccess: () => { logoSheet.value = false; logoForm.reset(); } });
}
const receiptFooterForm = useForm({ receipt_footer: props.shop?.receipt_footer || '' });
function saveReceiptFooter() {
    receiptFooterForm.patch(route('app.settings.receiptFooter'), { preserveScroll: true });
}
const binForm = useForm({ bin_no: props.shop?.bin_no || '' });
function saveBinNo() {
    binForm.patch(route('app.settings.binNo'), { preserveScroll: true });
}

// --- hardware barcode scanner (USB/Bluetooth keyboard-wedge) on/off ---
const hardwareScannerForm = useForm({ hardware_scanner_enabled: props.shop?.hardware_scanner_enabled ?? true });
function toggleHardwareScanner(value) {
    hardwareScannerForm.hardware_scanner_enabled = value;
    hardwareScannerForm.patch(route('app.settings.hardwareScanner'), { preserveScroll: true });
}

// --- mobile bottom nav's two flexible slots (see docs/FIX_PLAN.md Phase 8
// and AppLayout.vue's own mobileNavCandidates/mobileNavSlots — same
// whitelist, kept in sync with SettingController::updateMobileNav()) ---
const MOBILE_NAV_OPTIONS = [
    { key: 'stock', label: () => t('nav.stock') },
    { key: 'due', label: () => t('nav.due'), hidden: () => features.value.includes('no_due_sales') },
    { key: 'sales', label: () => t('nav.salesHistory') },
    { key: 'customerList', label: () => t('customerList.title') },
    { key: 'reports', label: () => t('nav.reports') },
    { key: 'quotations', label: () => t('nav.quotations') },
    { key: 'purchaseHistory', label: () => t('nav.purchaseHistory') },
    { key: 'suppliers', label: () => t('nav.suppliers') },
    { key: 'promotions', label: () => t('nav.promotions') },
    { key: 'accounts', label: () => t('nav.accounts') },
    { key: 'expenses', label: () => t('nav.expenses') },
    { key: 'onlineOrders', label: () => t('nav.onlineOrders') },
    { key: 'channels', label: () => t('nav.channels') },
    { key: 'couriers', label: () => t('nav.couriers') },
    { key: 'ads', label: () => t('nav.ads') },
    { key: 'onlineProfit', label: () => t('nav.onlineProfit') },
];
const mobileNavSheet = ref(false);
const mobileNavForm = useForm({ items: ['stock', 'due'] });
function openMobileNavSheet() {
    const current = props.shop?.mobile_nav_items || ['stock', 'due'];
    mobileNavForm.items = [current[0] || '', current[1] || ''];
    mobileNavSheet.value = true;
}
function saveMobileNav() {
    mobileNavForm.patch(route('app.settings.mobileNav'), { preserveScroll: true, onSuccess: () => (mobileNavSheet.value = false) });
}

// --- payment gateway (bring-your-own-key) — owner only, lazy-loaded only
// when this sheet is actually opened, never shipped to a cashier session ---
const gatewaySheet = ref(false);
const gatewayProviders = ref([]);
const gatewayConfigured = ref({});
const gatewayActiveTab = ref('sslcommerz');
const GATEWAY_FIELDS = {
    sslcommerz: [
        { key: 'store_id', label: 'Store ID' },
        { key: 'store_passwd', label: 'Store Password', secret: true },
        { key: 'sandbox', label: 'Sandbox mode', bool: true },
    ],
    bkash: [
        { key: 'app_key', label: 'App Key' },
        { key: 'app_secret', label: 'App Secret', secret: true },
        { key: 'username', label: 'Username' },
        { key: 'password', label: 'Password', secret: true },
        { key: 'sandbox', label: 'Sandbox mode', bool: true },
    ],
    nagad: [
        { key: 'merchant_id', label: 'Merchant ID' },
        { key: 'merchant_number', label: 'Merchant Number' },
        { key: 'public_key', label: "Nagad's Public Key (PEM)", secret: true, textarea: true },
        { key: 'private_key', label: 'Your Private Key (PEM)', secret: true, textarea: true },
        { key: 'sandbox', label: 'Sandbox mode', bool: true },
    ],
};
const gatewayForm = useForm({});
function openGatewaySheet() {
    gatewaySheet.value = true;
    fetch(route('app.paymentGateways.index'), { headers: { Accept: 'application/json' } })
        .then((r) => {
            if (!r.ok) throw new Error(`paymentGateways.index responded ${r.status}`);
            return r.json();
        })
        .then((data) => { gatewayProviders.value = data.providers; gatewayConfigured.value = data.configured; })
        .catch((e) => {
            reportClientError(e, 'openGatewaySheet');
            toast('⚠ ' + t('more.gatewayLoadFailed'));
        });
}
function selectGatewayTab(provider) {
    gatewayActiveTab.value = provider;
    const fields = GATEWAY_FIELDS[provider];
    const blank = {};
    fields.forEach((f) => (blank[f.key] = f.bool ? true : ''));
    gatewayForm.defaults(blank);
    gatewayForm.reset();
}
selectGatewayTab('sslcommerz');
function saveGateway() {
    gatewayForm.post(route('app.paymentGateways.store', gatewayActiveTab.value), {
        preserveScroll: true,
        onSuccess: () => openGatewaySheet(), // refresh the configured/masked summary
    });
}
function toggleGatewayActive(provider, isActive) {
    router.patch(route('app.paymentGateways.toggle', provider), { is_active: isActive }, {
        preserveScroll: true, onSuccess: () => openGatewaySheet(),
    });
}
function disconnectGateway(provider) {
    if (!confirm(`${provider} সংযোগ বিচ্ছিন্ন করবেন?`)) return;
    router.delete(route('app.paymentGateways.destroy', provider), {
        preserveScroll: true, onSuccess: () => openGatewaySheet(),
    });
}

// --- WhatsApp Business (bring-your-own Meta Cloud API key) — owner only,
// lazy-loaded the same way the payment gateway sheet above is. Only one
// possible connection (not a per-provider tab list like gateways), since
// there's only one WhatsApp Cloud API. ---
const waSheet = ref(false);
const waConfigured = ref(null);
const waForm = useForm({ phone_number_id: '', access_token: '', waba_id: '', invoice_template: '', invoice_language: 'en' });
const waTestForm = useForm({ phone: '' });
function openWaSheet() {
    waSheet.value = true;
    fetch(route('app.whatsappCredential.index'), { headers: { Accept: 'application/json' } })
        .then((r) => {
            if (!r.ok) throw new Error(`whatsappCredential.index responded ${r.status}`);
            return r.json();
        })
        .then((data) => { waConfigured.value = data.configured; })
        .catch((e) => {
            reportClientError(e, 'openWaSheet');
            toast('⚠ ' + t('more.whatsappLoadFailed'));
        });
}
function saveWa() {
    waForm.post(route('app.whatsappCredential.store'), {
        preserveScroll: true,
        onSuccess: () => { waForm.reset(); openWaSheet(); },
    });
}
function testWa() {
    waTestForm.post(route('app.whatsappCredential.test'), { preserveScroll: true });
}
function toggleWaActive(isActive) {
    router.patch(route('app.whatsappCredential.toggle'), { is_active: isActive }, {
        preserveScroll: true, onSuccess: () => openWaSheet(),
    });
}
function disconnectWa() {
    if (!confirm('WhatsApp Business সংযোগ বিচ্ছিন্ন করবেন?')) return;
    router.delete(route('app.whatsappCredential.destroy'), {
        preserveScroll: true, onSuccess: () => openWaSheet(),
    });
}

// --- purchase (stock-in from supplier) ---
const purchaseSheet = ref(false);
const purchaseAlsoStock = ref(false);
const purchaseForm = useForm({ supplier: '', supplier_id: '', memo: '', amount: '', method: 'cash', status: 'received', product_id: '', new_product_name: '', new_product_price: '', qty: '', cost: '', batch_no: '', expiry_date: '' });
function savePurchase() {
    if (!purchaseAlsoStock.value) { purchaseForm.product_id = ''; purchaseForm.new_product_name = ''; purchaseForm.new_product_price = ''; purchaseForm.qty = ''; purchaseForm.cost = ''; purchaseForm.batch_no = ''; purchaseForm.expiry_date = ''; }
    purchaseForm.post(route('app.purchases.store'), {
        onSuccess: () => { purchaseSheet.value = false; purchaseForm.reset(); purchaseAlsoStock.value = false; },
    });
}

const hasBatchTracking = computed(() => features.value.includes('batch_tracking'));
function batchesOf(productId) {
    return props.products.find((p) => p.id === productId)?.batches || [];
}
function batchLabel(b) {
    const expiry = b.expiry_date ? ` — ${b.expiry_date}` : '';
    const no = b.batch_no ? ` (${b.batch_no})` : '';
    return `${b.qty}× ${no}${expiry}`;
}

const hasVariants = computed(() => features.value.includes('product_variants'));
function variantsOf(productId) {
    return props.products.find((p) => p.id === productId)?.variants || [];
}
function variantLabel(v) {
    return [v.size, v.color].filter(Boolean).join(', ');
}

// --- damage ---
const damageSheet = ref(false);
const damageForm = useForm({ product_id: '', product_variant_id: '', product_batch_id: '', qty: '', reason: '' });
function saveDamage() {
    damageForm.post(route('app.damages.store'), { onSuccess: () => { damageSheet.value = false; damageForm.reset(); } });
}

// --- return ---
const returnSheet = ref(false);
const returnForm = useForm({ product_id: '', product_variant_id: '', product_batch_id: '', qty: '', refund: '', phone: '' });
function saveReturn() {
    returnForm.post(route('app.returns.store'), { onSuccess: () => { returnSheet.value = false; returnForm.reset(); } });
}

// --- supplier return (damaged/expired stock back to supplier) ---
// multi-line: several products/variants go back in one submission, each
// line with its own qty+amount; supplier/settlement/reason are shared
const supplierReturnSheet = ref(false);
const supplierReturnForm = useForm({ supplier_id: '', supplier: '', reason: '', settlement_method: 'payable', force: false, lines: [{ product_id: '', product_variant_id: '', qty: '', amount: '' }] });
function addSupplierReturnLine() {
    supplierReturnForm.lines.push({ product_id: '', product_variant_id: '', qty: '', amount: '' });
}
function removeSupplierReturnLine(i) {
    supplierReturnForm.lines.splice(i, 1);
}
function saveSupplierReturn() {
    supplierReturnForm.post(route('app.supplierReturns.store'), {
        onSuccess: () => { supplierReturnSheet.value = false; supplierReturnForm.reset(); supplierReturnForm.lines = [{ product_id: '', product_variant_id: '', qty: '', amount: '' }]; },
        onError: (errors) => {
            // negative-stock guard: the server refuses with a `force`
            // message until the owner explicitly confirms going below zero
            if (errors.force && window.confirm(errors.force)) {
                supplierReturnForm.force = true;
                supplierReturnForm.post(route('app.supplierReturns.store'), {
                    onSuccess: () => { supplierReturnSheet.value = false; supplierReturnForm.reset(); supplierReturnForm.lines = [{ product_id: '', product_variant_id: '', qty: '', amount: '' }]; },
                    onFinish: () => { supplierReturnForm.force = false; },
                });
            } else {
                supplierReturnForm.force = false;
            }
        },
    });
}

// --- stock count ---
const countSheet = ref(false);
const counts = ref({});
const countSubmitting = ref(false);
// a variant product is recounted one row per size/color (its own total is
// just the sum, same reasoning as Damage/Return) — flattened here instead
// of nesting a second v-for in the template, since each row needs its own
// stable key either way
const countRows = computed(() => props.products.flatMap((p) => {
    if (p.variants?.length) {
        return p.variants.map((v) => ({ key: `v-${v.id}`, product_id: p.id, product_variant_id: v.id, emoji: p.emoji, name: `${p.name} (${variantLabel(v)})`, stock: v.stock }));
    }
    return [{ key: `p-${p.id}`, product_id: p.id, product_variant_id: null, emoji: p.emoji, name: p.name, stock: p.stock }];
}));
function applyCount() {
    const payload = countRows.value
        .filter((row) => counts.value[row.key] !== '' && counts.value[row.key] !== null && counts.value[row.key] !== undefined)
        .map((row) => ({ product_id: row.product_id, product_variant_id: row.product_variant_id, counted: Number(counts.value[row.key]) }));

    if (!payload.length) return;

    countSubmitting.value = true;
    router.post(route('app.stockCount.store'), { counts: payload }, {
        onSuccess: () => { countSheet.value = false; counts.value = {}; },
        onFinish: () => (countSubmitting.value = false),
    });
}

// --- export ---
const exportSheet = ref(false);
function download(kind, fmt) {
    window.open(route('app.export', kind) + '?format=' + fmt, '_blank');
}
function downloadAll() {
    window.open(route('app.export.all'), '_blank');
}

function logout() {
    if (!confirm(t('common.logoutConfirm'))) return;
    router.post(route('app.logout'));
}

// the desktop sidebar links straight to a specific action here (e.g.
// ?open=cashier) instead of always landing on the plain "আরো" list —
// open that one sheet automatically so the click actually goes somewhere
onMounted(() => {
    const open = new URLSearchParams(window.location.search).get('open');
    if (!open) return;
    ({
        logo: () => (logoSheet.value = true),
        purchase: () => (purchaseSheet.value = true),
        damage: () => (damageSheet.value = true),
        return: () => (returnSheet.value = true),
        supplierReturn: () => (supplierReturnSheet.value = true),
        count: () => (countSheet.value = true),
        export: () => (exportSheet.value = true),
    }[open]?.());
});
</script>

<template>
    <Head :title="t('more.title')" />
    <AppLayout active="more">
        <div class="pgttl">{{ t('more.title') }}</div>
        <div class="pgsub">{{ shop?.name }}<template v-if="shop?.phone && !(features.includes('shoe_quick') && String(shop.phone).startsWith('PENDING-'))"> • {{ shop.phone }}</template></div>

        <FeatureSearch />

        <!--
            Khaled: "more e gia jeshb button beshi use hoi jemon barcode
            label soho j button eshb agee rakio". This page is long enough
            that the things a shoe shop touches every day sat several
            screens down.

            Pinned ABOVE the existing sections rather than reordered into
            them: every row below keeps its position, its permission gate
            and its feature gate exactly as it was, so nothing that works
            today can stop working. Each shortcut carries the same gate as
            the row it points at.
        -->
        <template v-if="quickLinks.length">
            <div class="sechead"><h2>{{ t('more.sectionQuick') }}</h2></div>
            <div class="quickgrid">
                <Link v-for="q in quickLinks" :key="q.href" :href="q.href" class="quickcard">
                    <div class="qi">{{ q.icon }}</div><b>{{ q.label }}</b>
                </Link>
            </div>
        </template>

        <template v-if="hasPerm('sales_history') || (hasPerm('barcode_labels') && features.includes('barcode_printing')) || (hasPerm('pos') && isRestaurant) || (hasPerm('promotions') && features.includes('promotions')) || (hasPerm('pos') && features.includes('quotations')) || hasPerm('pos') || isMainShopWithBranches || (isOwner && branches) || (hasPerm('service_billing') && features.includes('service_billing')) || (hasPerm('installments') && features.includes('installment_sales'))">
            <div class="sechead"><h2>{{ t('more.sectionSales') }}</h2></div>
            <Link v-if="hasPerm('pos') && isRestaurant" :href="route('app.restaurant.tables.index')" class="row">
                <div class="ava">🍽</div><div class="mid"><b>{{ t('nav.restaurant') }}</b><span>{{ t('restaurant.tablesSubtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('pos') && isRestaurant" :href="route('app.reservations.index')" class="row">
                <div class="ava">📅</div><div class="mid"><b>{{ t('nav.reservations') }}</b><span>{{ t('reservation.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('pos') && isRestaurant" :href="route('app.kds.index')" class="row">
                <div class="ava">🍳</div><div class="mid"><b>{{ t('nav.kds') }}</b><span>{{ t('kds.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('pos') && isRestaurant" :href="route('app.cds.index')" class="row">
                <div class="ava">🖥</div><div class="mid"><b>{{ t('nav.cds') }}</b><span>{{ t('cds.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <button v-if="hasPerm('pos') && !activeWorkPeriod" class="row" style="width:100%;text-align:left;border:none;background:none;cursor:pointer" @click="workPeriodSheet = true">
                <div class="ava">🕒</div><div class="mid"><b>{{ t('workPeriod.startPrompt') }}</b><span>{{ t('workPeriod.startPromptSub') }}</span></div><div class="end">›</div>
            </button>
            <Link v-if="isOwner" :href="route('app.workPeriod.index')" class="row">
                <div class="ava">📊</div><div class="mid"><b>{{ t('workPeriod.historyPrompt') }}</b><span>{{ t('workPeriod.historyPromptSub') }}</span></div><div class="end">›</div>
            </Link>
            <button v-if="isMainShopWithBranches" class="row" style="width:100%;text-align:left;border:none;background:none;cursor:pointer" @click="syncBranchCatalog">
                <div class="ava">🔄</div><div class="mid"><b>{{ t('branch.syncButton') }}</b><span>{{ t('branch.syncButtonSub') }}</span></div><div class="end">›</div>
            </button>
            <Link v-if="isOwner && branches" :href="route('app.stockTransfers.index')" class="row">
                <div class="ava">🚚</div><div class="mid"><b>{{ t('more.stockTransfer') }}</b><span>{{ t('more.stockTransferSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="isOwner && branches" :href="route('app.companyDashboard')" class="row">
                <div class="ava">🏢</div><div class="mid"><b>{{ t('nav.companyDashboard') }}</b><span>{{ t('more.companyDashboardSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="isOwner" :href="route('app.stockMovements')" class="row">
                <div class="ava">🔁</div><div class="mid"><b>{{ t('nav.stockMovements') }}</b><span>{{ t('more.stockMovementsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('service_billing') && features.includes('service_billing')" :href="route('app.serviceTickets.index')" class="row">
                <div class="ava">🛠</div><div class="mid"><b>{{ t('nav.serviceTickets') }}</b><span>{{ t('more.serviceTicketsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('installments') && features.includes('installment_sales')" :href="route('app.installments.index')" class="row">
                <div class="ava">📅</div><div class="mid"><b>{{ t('nav.installments') }}</b><span>{{ t('more.installmentsSub') }}</span></div><div class="end">›</div>
            </Link>
            <button v-if="isOwner && !inApp" class="row" style="width:100%;text-align:left;border:none;background:none;cursor:pointer" @click="openRenewalSheet">
                <div class="ava">💳</div><div class="mid"><b>{{ t('renewal.menuTitle') }}</b><span>{{ t('renewal.menuSub') }}</span></div><div class="end">›</div>
            </button>
            <Link v-if="hasPerm('sales_history')" :href="route('app.sales')" class="row">
                <div class="ava">🧾</div><div class="mid"><b>{{ t('nav.salesHistory') }}</b><span>{{ t('more.salesHistorySub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('barcode_labels') && features.includes('barcode_printing')" :href="route('app.barcodeLabels.index')" class="row">
                <div class="ava">🏷</div><div class="mid"><b>{{ t('nav.barcode') }}</b><span>{{ t('more.barcodeSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('settings')" :href="route('app.settings.receiptLabel')" class="row">
                <div class="ava">🧾</div><div class="mid"><b>{{ t('nav.receiptLabelSettings') }}</b><span>{{ t('more.receiptLabelSettingsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('promotions') && features.includes('promotions')" :href="route('app.promotions.index')" class="row">
                <div class="ava">🎁</div><div class="mid"><b>{{ t('nav.promotions') }}</b><span>{{ t('promotion.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('pos') && features.includes('quotations')" :href="route('app.quotations.index')" class="row">
                <div class="ava">📋</div><div class="mid"><b>{{ t('nav.quotations') }}</b><span>{{ t('quotation.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('online_business') && features.includes('online_business')" :href="route('app.onlineOrders.index')" class="row">
                <div class="ava">🌐</div><div class="mid"><b>{{ t('nav.onlineOrders') }}</b><span>{{ t('onlineOrder.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('online_business') && features.includes('online_business')" :href="route('app.channels.index')" class="row">
                <div class="ava">🌐</div><div class="mid"><b>{{ t('nav.channels') }}</b><span>{{ t('channel.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('online_business') && features.includes('online_business')" :href="route('app.couriers.index')" class="row">
                <div class="ava">🛵</div><div class="mid"><b>{{ t('nav.couriers') }}</b><span>{{ t('courier.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('online_business') && features.includes('online_business')" :href="route('app.ads.index')" class="row">
                <div class="ava">📢</div><div class="mid"><b>{{ t('nav.ads') }}</b><span>{{ t('ads.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('online_business') && features.includes('online_business')" :href="route('app.onlineProfit.index')" class="row">
                <div class="ava">📊</div><div class="mid"><b>{{ t('nav.onlineProfit') }}</b><span>{{ t('oprofit.subtitle') }}</span></div><div class="end">›</div>
            </Link>
        </template>

        <template v-if="hasPerm('customers')">
            <div class="sechead"><h2>{{ t('more.sectionCustomers') }}</h2></div>
            <Link v-if="!features.includes('no_due_sales')" :href="route('app.customers')" class="row">
                <div class="ava">🧾</div><div class="mid"><b>{{ t('nav.dueFull') }}</b><span>{{ t('more.dueLedgerSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link :href="route('app.customerList.index')" class="row">
                <div class="ava">👥</div><div class="mid"><b>{{ t('more.customerList') }}</b><span>{{ t('more.customerListSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="features.includes('parties')" :href="route('app.parties.index')" class="row">
                <div class="ava">🏢</div><div class="mid"><b>{{ t('party.title') }}</b><span>{{ t('party.subtitle') }}</span></div><div class="end">›</div>
            </Link>
        </template>

        <!-- moved up from below "দোকান" (Shop) — reported as one of the
             more frequently-reached-for sections, so it now sits right
             after Sales/Customers instead of past the settings-heavy
             Shop section, cutting down on scrolling to get here -->
        <template v-if="(hasPerm('accounts') && features.includes('accounts')) || (hasPerm('reports') && features.includes('reports')) || (hasPerm('expenses') && features.includes('expenses'))">
            <div class="sechead"><h2>{{ t('more.sectionAccounts') }}</h2></div>
            <Link v-if="hasPerm('accounts') && features.includes('accounts')" :href="route('app.accounts')" class="row">
                <div class="ava">💼</div><div class="mid"><b>{{ t('nav.accounts') }}</b><span>{{ t('more.accountsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('accounts') && features.includes('accounts')" :href="route('app.cashLedger.index')" class="row">
                <div class="ava">💵</div><div class="mid"><b>{{ t('nav.cashLedger') }}</b><span>{{ t('more.cashLedgerSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="isOwner && features.includes('payment_accounts')" :href="route('app.paymentAccounts.index')" class="row">
                <div class="ava">🏦</div><div class="mid"><b>পেমেন্ট অ্যাকাউন্ট</b><span>কোন শাখায় কোন অ্যাকাউন্টে কত টাকা জমা</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('accounts') && features.includes('accounts')" :href="route('app.loans.index')" class="row">
                <div class="ava">🤲</div><div class="mid"><b>{{ t('nav.loans') }}</b><span>{{ t('more.loansSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="isOwner && features.includes('partners')" :href="route('app.partners.index')" class="row">
                <div class="ava">🤝</div><div class="mid"><b>{{ t('nav.partners') }}</b><span>{{ t('more.partnersSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('reports') && features.includes('reports')" :href="route('app.reports')" class="row">
                <div class="ava">📊</div><div class="mid"><b>{{ t('more.reportsTitle') }}</b><span>{{ t('more.reportsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('expenses') && features.includes('expenses')" :href="route('app.expenses')" class="row">
                <div class="ava">💸</div><div class="mid"><b>{{ t('more.expensesTitle') }}</b><span>{{ t('more.expensesSub') }}</span></div><div class="end">›</div>
            </Link>
        </template>

        <div class="sechead"><h2>{{ t('more.sectionShop') }}</h2></div>
        <div class="row" style="cursor:default">
            <div class="ava">🌐</div>
            <div class="mid"><b>{{ t('more.language') }}</b><span>{{ t('more.languageSub') }}</span></div>
            <div class="end">
                <div class="seg" style="margin:0">
                    <button :class="{ on: lang === 'bn' }" @click="setLang('bn')">{{ t('more.langSwitch.bn') }}</button>
                    <button :class="{ on: lang === 'en' }" @click="setLang('en')">{{ t('more.langSwitch.en') }}</button>
                </div>
            </div>
        </div>
        <div class="row" style="cursor:default">
            <div class="ava">{{ theme === 'dark' ? '🌙' : '☀' }}</div>
            <div class="mid"><b>{{ t('more.theme') }}</b><span>{{ t('more.themeSub') }}</span></div>
            <div class="end">
                <div class="seg" style="margin:0">
                    <button :class="{ on: theme === 'light' }" @click="setThemeChoice('light')">{{ t('more.themeLight') }}</button>
                    <button :class="{ on: theme === 'dark' }" @click="setThemeChoice('dark')">{{ t('more.themeDark') }}</button>
                </div>
            </div>
        </div>
        <div v-if="isOwner" class="row" style="cursor:default">
            <div class="ava">{{ shop?.offline_sync_mode === 'review' ? '🔍' : '🔄' }}</div>
            <div class="mid"><b>{{ t('more.offlineSyncMode') }}</b><span>{{ shop?.offline_sync_mode === 'review' ? t('more.offlineSyncModeReviewSub') : t('more.offlineSyncModeAutoSub') }}</span></div>
            <div class="end">
                <div class="seg" style="margin:0">
                    <button :class="{ on: (shop?.offline_sync_mode || 'auto') === 'auto' }" @click="setSyncMode('auto')">{{ t('more.offlineSyncModeAuto') }}</button>
                    <button :class="{ on: shop?.offline_sync_mode === 'review' }" @click="setSyncMode('review')">{{ t('more.offlineSyncModeReview') }}</button>
                </div>
            </div>
        </div>
        <div v-if="isOwner" class="row" style="cursor:default">
            <div class="ava">🗑</div>
            <div class="mid"><b>{{ t('more.voidTimeLimit') }}</b><span>{{ t('more.voidTimeLimitSub') }}</span></div>
            <div class="end" style="display:flex;gap:6px;align-items:center">
                <input v-model="voidLimitInput" type="number" inputmode="numeric" min="1" max="365" :placeholder="t('more.voidTimeLimitOff')" style="width:72px;margin:0;padding:6px 8px;font-size:13px">
                <button class="btn sm" style="margin:0;width:auto;padding:6px 10px" @click="saveVoidLimit">{{ t('common.save') }}</button>
            </div>
        </div>
        <button v-if="hasPerm('settings')" class="row" style="width:100%;text-align:left" @click="logoSheet = true">
            <div class="ava">{{ shop?.logo_url ? '🖼' : '➕' }}</div>
            <div class="mid"><b>{{ t('more.shopLogo') }}</b><span>{{ t('more.shopLogoSub') }}</span></div><div class="end">›</div>
        </button>
        <button v-if="hasPerm('settings')" class="row lg:hidden" style="width:100%;text-align:left" @click="openMobileNavSheet">
            <div class="ava">📱</div>
            <div class="mid"><b>{{ t('more.mobileNav') }}</b><span>{{ t('more.mobileNavSub') }}</span></div><div class="end">›</div>
        </button>
        <button v-if="isOwner" class="row" style="width:100%;text-align:left" @click="openGatewaySheet">
            <div class="ava">💳</div>
            <div class="mid"><b>{{ t('more.paymentGateway') }}</b><span>{{ t('more.paymentGatewaySub') }}</span></div><div class="end">›</div>
        </button>
        <button v-if="isOwner" class="row" style="width:100%;text-align:left" @click="openWaSheet">
            <div class="ava">💬</div>
            <div class="mid"><b>{{ t('more.whatsappBusiness') }}</b><span>{{ t('more.whatsappBusinessSub') }}</span></div><div class="end">›</div>
        </button>
        <Link v-if="isOwner && features.includes('whatsapp_bulk')" :href="route('app.whatsappBulk.index')" class="row" style="width:100%;text-align:left">
            <div class="ava">📢</div>
            <div class="mid"><b>{{ t('more.whatsappBulk') }}</b><span>{{ t('more.whatsappBulkSub') }}</span></div><div class="end">›</div>
        </Link>
        <div v-if="hasPerm('settings')" class="row" style="cursor:default">
            <div class="ava">🔌</div>
            <div class="mid"><b>{{ t('more.hardwareScanner') }}</b><span>{{ t('more.hardwareScannerSub') }}</span></div>
            <div class="end">
                <div class="seg" style="margin:0">
                    <button :class="{ on: hardwareScannerForm.hardware_scanner_enabled }" @click="toggleHardwareScanner(true)">{{ t('more.on') }}</button>
                    <button :class="{ on: !hardwareScannerForm.hardware_scanner_enabled }" @click="toggleHardwareScanner(false)">{{ t('more.off') }}</button>
                </div>
            </div>
        </div>
        <Link v-if="isOwner && features.includes('cashier_management')" :href="route('app.staff.index')" class="row">
            <div class="ava">👤</div>
            <div class="mid"><b>{{ t('nav.cashier') }}</b><span>{{ t('more.cashierSub') }}</span></div><div class="end">›</div>
        </Link>
        <Link v-if="isOwner && features.includes('activity_log')" :href="route('app.activity')" class="row">
            <div class="ava">📋</div><div class="mid"><b>{{ t('nav.activity') }}</b><span>{{ t('activity.subtitle') }}</span></div><div class="end">›</div>
        </Link>
        <Link v-if="isOwner && features.includes('shop_backup')" :href="route('app.shopBackups.index')" class="row">
            <div class="ava">🗄</div><div class="mid"><b>{{ t('backup.title') }}</b><span>{{ t('backup.subtitle') }}</span></div><div class="end">›</div>
        </Link>
        <Link :href="route('app.help')" class="row">
            <div class="ava">❓</div><div class="mid"><b>{{ t('nav.help') }}</b><span>{{ t('more.helpSub') }}</span></div><div class="end">›</div>
        </Link>
        <Link v-if="isOwner && features.includes('hr_payroll')" :href="route('app.employees.index')" class="row">
            <div class="ava">👥</div><div class="mid"><b>{{ t('nav.employees') }}</b><span>{{ t('more.hrSub') }}</span></div><div class="end">›</div>
        </Link>
        <Link v-if="isOwner && features.includes('hr_payroll')" :href="route('app.attendance.index')" class="row">
            <div class="ava">📅</div><div class="mid"><b>{{ t('nav.attendance') }}</b><span>{{ t('att.subtitle') }}</span></div><div class="end">›</div>
        </Link>
        <Link v-if="isOwner && features.includes('hr_payroll')" :href="route('app.payroll.index')" class="row">
            <div class="ava">💰</div><div class="mid"><b>{{ t('nav.payroll') }}</b><span>{{ t('pay.subtitle') }}</span></div><div class="end">›</div>
        </Link>

        <template v-if="(hasPerm('stock_count') && features.includes('stock_count')) || (hasPerm('purchases') && features.includes('purchases')) || (hasPerm('purchases') && features.includes('suppliers')) || (hasPerm('stock') && features.includes('serial_tracking')) || (hasPerm('damages') && features.includes('damages')) || (hasPerm('returns') && features.includes('returns')) || (hasPerm('stock') && features.includes('ingredient_tracking')) || (hasPerm('stock') && features.includes('article_series'))">
            <div class="sechead"><h2>{{ t('more.sectionStock') }}</h2></div>
            <Link v-if="hasPerm('stock')" :href="route('app.units.index')" class="row">
                <div class="ava">📏</div><div class="mid"><b>{{ t('unit.title') }}</b><span>{{ t('unit.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <!--
                The article screens used to hang off the Stock page alone:
                Stock → নতুন আর্টিকেল → ⚙ সেটিংস, three taps deep with no
                entry here at all. Khaled went looking in More three
                separate times ("more eo gia kono option paini") before we
                worked out it was never there, so each one gets its own row.
            -->
            <Link v-if="hasPerm('stock') && features.includes('article_series')" :href="route('app.articles.create')" class="row">
                <div class="ava">👟</div><div class="mid"><b>{{ t('more.articleCreateTitle') }}</b><span>{{ t('more.articleCreateSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('shoe_quick') && !page.props.shop?.parent_shop_id" :href="route('app.shoe.add')" class="row" data-test="more-new-article">
                <div class="ava">👟</div><div class="mid"><b>{{ t('more.articleCreateTitle') }}</b><span>{{ t('more.articleCreateSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('article_series')" :href="route('app.articles.sizeGroupSettings.edit')" class="row">
                <div class="ava">📐</div><div class="mid"><b>{{ t('more.sizeGroupSettingsTitle') }}</b><span>{{ t('more.sizeGroupSettingsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('article_series')" :href="route('app.articles.colorCodeSettings.edit')" class="row">
                <div class="ava">🎨</div><div class="mid"><b>{{ t('more.colorCodeSettingsTitle') }}</b><span>{{ t('more.colorCodeSettingsSub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('article_series')" :href="route('app.articles.costCodeSettings.edit')" class="row">
                <div class="ava">🔐</div><div class="mid"><b>{{ t('more.costCodeSettingsTitle') }}</b><span>{{ t('more.costCodeSettingsSub') }}</span></div><div class="end">›</div>
            </Link>
            <button v-if="hasPerm('stock_count') && features.includes('stock_count')" class="row" style="width:100%;text-align:left" @click="countSheet = true">
                <div class="ava">🔢</div><div class="mid"><b>{{ t('more.stockCountTitle') }}</b><span>{{ t('more.stockCountSub') }}</span></div><div class="end">›</div>
            </button>
            <button v-if="hasPerm('purchases') && features.includes('purchases')" class="row" style="width:100%;text-align:left" @click="purchaseSheet = true">
                <div class="ava">🚚</div><div class="mid"><b>{{ t('more.purchaseTitle') }}</b><span>{{ t('more.purchaseSub') }}</span></div><div class="end">›</div>
            </button>
            <Link v-if="hasPerm('purchases') && features.includes('suppliers')" :href="route('app.suppliers')" class="row">
                <div class="ava">🏭</div><div class="mid"><b>{{ t('nav.suppliers') }}</b><span>{{ t('supplier.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('serial_tracking')" :href="route('app.serials.index')" class="row">
                <div class="ava">📱</div><div class="mid"><b>{{ t('nav.serials') }}</b><span>{{ t('serial.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <button v-if="hasPerm('damages') && features.includes('damages')" class="row" style="width:100%;text-align:left" @click="damageSheet = true">
                <div class="ava">🗑</div><div class="mid"><b>{{ t('more.damageTitle') }}</b><span>{{ t('more.damageSub') }}</span></div><div class="end">›</div>
            </button>
            <Link v-if="hasPerm('returns') && features.includes('returns')" :href="route('app.returns.index')" class="row">
                <div class="ava">🔁</div><div class="mid"><b>{{ t('more.returnInvoiceTitle') }}</b><span>{{ t('more.returnInvoiceSub') }}</span></div><div class="end">›</div>
            </Link>
            <button v-if="hasPerm('returns') && features.includes('returns')" class="row" style="width:100%;text-align:left" @click="returnSheet = true">
                <div class="ava">↩</div><div class="mid"><b>{{ t('more.returnTitle') }}</b><span>{{ t('more.returnSub') }}</span></div><div class="end">›</div>
            </button>
            <button v-if="hasPerm('purchases') && features.includes('suppliers')" class="row" style="width:100%;text-align:left" @click="supplierReturnSheet = true">
                <div class="ava">📦</div><div class="mid"><b>{{ t('more.supplierReturnTitle') }}</b><span>{{ t('more.supplierReturnSub') }}</span></div><div class="end">›</div>
            </button>
            <Link v-if="isOwner" :href="route('app.stockHistory.index')" class="row">
                <div class="ava">📜</div><div class="mid"><b>{{ t('more.stockHistoryTitle') }}</b><span>{{ t('more.stockHistorySub') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('ingredient_tracking')" :href="route('app.ingredients.index')" class="row">
                <div class="ava">🧂</div><div class="mid"><b>{{ t('nav.ingredients') }}</b><span>{{ t('ingredient.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('ingredient_tracking')" :href="route('app.preparations.index')" class="row">
                <div class="ava">🍳</div><div class="mid"><b>{{ t('nav.preparations') }}</b><span>{{ t('prep.subtitle') }}</span></div><div class="end">›</div>
            </Link>
            <Link v-if="hasPerm('stock') && features.includes('ingredient_tracking')" :href="route('app.estimator.index')" class="row">
                <div class="ava">🧮</div><div class="mid"><b>{{ t('nav.estimator') }}</b><span>{{ t('estimator.subtitle') }}</span></div><div class="end">›</div>
            </Link>
        </template>

        <template v-if="hasPerm('export') && features.includes('export')">
            <div class="sechead"><h2>{{ t('more.sectionExport') }}</h2></div>
            <button class="row" style="width:100%;text-align:left" @click="exportSheet = true">
                <div class="ava">📤</div><div class="mid"><b>{{ t('more.exportTitle') }}</b><span>{{ t('more.exportSub') }}</span></div><div class="end">›</div>
            </button>
        </template>

        <button class="btn ghost" style="margin-top:18px;color:var(--rose);border-color:var(--roseSoft)" @click="logout">🚪 {{ t('common.logout') }}</button>

        <div style="text-align:center;margin-top:24px;padding:16px 0 8px;border-top:1px solid var(--line)">
            <div style="font-size:12.5px;color:var(--mut)">A <a href="https://zaylotix.com/" target="_blank" rel="noopener" style="color:var(--purple);font-weight:800;text-decoration:none">Zaylotix →</a> product</div>
            <div v-if="shop?.support_contact_name" style="font-size:12.5px;color:var(--mut);margin-top:5px">{{ t('more.supportContact') }}: <span style="color:var(--green);font-weight:800">{{ shop.support_contact_name }}</span></div>
            <div v-if="shop?.support_contact_phone" style="font-size:12.5px;color:var(--mut);margin-top:5px">{{ t('common.contact') }}: <a :href="'tel:' + shop.support_contact_phone" style="color:var(--gold);font-weight:800;text-decoration:none">{{ shop.support_contact_phone }}</a></div>
            <!-- Phase 40 — which build this device is actually running (first
                 question when "আপডেট আসছে না"; compare against the server's
                 current hash, docs/CUSTOMIZATION_AUDIT.md ডিবাগ রেসিপি) -->
            <div v-if="page.props.assetVersion" style="font-size:11px;color:var(--dim);margin-top:5px">{{ t('more.appVersion') }}: {{ String(page.props.assetVersion).slice(0, 8) }}</div>
        </div>

        <!-- shop logo -->
        <Sheet v-model="logoSheet" :title="t('logo.sheetTitle')" :subtitle="t('logo.sheetSub')">
            <div v-if="shop?.logo_url" style="text-align:center;margin-bottom:14px">
                <img :src="shop.logo_url" style="max-width:140px;border-radius:12px;border:1px solid var(--line)">
            </div>
            <div class="field">
                <input type="file" accept="image/*" @change="logoForm.logo = $event.target.files[0]">
                <div v-if="logoForm.errors.logo" style="color:var(--rose);font-size:12px;margin-top:6px">{{ logoForm.errors.logo }}</div>
            </div>
            <button class="btn" :disabled="logoForm.processing || !logoForm.logo" @click="saveLogo">
                {{ logoForm.processing ? t('logo.uploading') : t('logo.upload') }}
            </button>

            <div class="hr"></div>
            <div class="field">
                <label>{{ t('logo.receiptFooterLabel') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                <input v-model="receiptFooterForm.receipt_footer" :placeholder="t('logo.receiptFooterPlaceholder')" maxlength="255">
                <div v-if="receiptFooterForm.errors.receipt_footer" style="color:var(--rose);font-size:12px;margin-top:6px">{{ receiptFooterForm.errors.receipt_footer }}</div>
            </div>
            <button class="btn sm ghost" style="width:100%" :disabled="receiptFooterForm.processing" @click="saveReceiptFooter">{{ receiptFooterForm.processing ? '...' : t('stock.save') }}</button>

            <div class="hr"></div>
            <div class="field">
                <label>{{ t('logo.binLabel') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                <input v-model="binForm.bin_no" :placeholder="t('logo.binPlaceholder')" maxlength="50">
                <div style="color:var(--dim);font-size:12px;margin-top:6px">{{ t('logo.binHint') }}</div>
                <div v-if="binForm.errors.bin_no" style="color:var(--rose);font-size:12px;margin-top:6px">{{ binForm.errors.bin_no }}</div>
            </div>
            <button class="btn sm ghost" style="width:100%" :disabled="binForm.processing" @click="saveBinNo">{{ binForm.processing ? '...' : t('stock.save') }}</button>

            <button class="btn ghost" style="margin-top:10px" @click="logoSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <Sheet v-model="mobileNavSheet" :title="t('more.mobileNav')" :subtitle="t('more.mobileNavSub')">
            <div class="field">
                <label>{{ t('more.mobileNavSlot', { n: 1 }) }}</label>
                <select v-model="mobileNavForm.items[0]">
                    <option value="">{{ t('common.none') }}</option>
                    <option v-for="o in MOBILE_NAV_OPTIONS.filter((x) => !x.hidden?.())" :key="o.key" :value="o.key">{{ o.label() }}</option>
                </select>
            </div>
            <div class="field">
                <label>{{ t('more.mobileNavSlot', { n: 2 }) }}</label>
                <select v-model="mobileNavForm.items[1]">
                    <option value="">{{ t('common.none') }}</option>
                    <option v-for="o in MOBILE_NAV_OPTIONS.filter((x) => !x.hidden?.())" :key="o.key" :value="o.key">{{ o.label() }}</option>
                </select>
            </div>
            <div v-if="mobileNavForm.errors.items" style="color:var(--rose);font-size:12px;margin-bottom:10px">{{ mobileNavForm.errors.items }}</div>
            <button class="btn" :disabled="mobileNavForm.processing" @click="saveMobileNav">{{ mobileNavForm.processing ? '...' : t('stock.save') }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="mobileNavSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- payment gateway (bring-your-own-key) -->
        <Sheet v-model="gatewaySheet" :title="t('more.paymentGateway')" :subtitle="t('more.paymentGatewaySub')">
            <div class="seg" style="margin-bottom:14px">
                <button v-for="p in ['sslcommerz', 'bkash', 'nagad']" :key="p" :class="{ on: gatewayActiveTab === p }" @click="selectGatewayTab(p)">{{ p }}</button>
            </div>

            <div v-if="gatewayConfigured[gatewayActiveTab]" class="card" style="margin-bottom:14px">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <div>
                        <b>✅ {{ t('more.gatewayConnected') }}</b>
                        <div style="color:var(--mut);font-size:12px;margin-top:2px">{{ gatewayConfigured[gatewayActiveTab].masked_summary }}</div>
                    </div>
                    <div class="seg" style="margin:0">
                        <button :class="{ on: gatewayConfigured[gatewayActiveTab].is_active }" @click="toggleGatewayActive(gatewayActiveTab, true)">{{ t('more.on') }}</button>
                        <button :class="{ on: !gatewayConfigured[gatewayActiveTab].is_active }" @click="toggleGatewayActive(gatewayActiveTab, false)">{{ t('more.off') }}</button>
                    </div>
                </div>
                <button class="btn sm ghost" style="width:100%;margin-top:10px;color:var(--rose);border-color:var(--rose)" @click="disconnectGateway(gatewayActiveTab)">{{ t('more.gatewayDisconnect') }}</button>
            </div>
            <div v-else style="font-size:12.5px;color:var(--dim);margin-bottom:12px">{{ t('more.gatewayNotConnectedHint') }}</div>

            <div v-for="f in GATEWAY_FIELDS[gatewayActiveTab]" :key="f.key" class="field">
                <label v-if="!f.bool">{{ f.label }}</label>
                <label v-if="f.bool" style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input v-model="gatewayForm[f.key]" type="checkbox">
                    {{ f.label }}
                </label>
                <textarea v-else-if="f.textarea" v-model="gatewayForm[f.key]" rows="4" style="font-family:monospace;font-size:11px"></textarea>
                <input v-else-if="!f.bool" v-model="gatewayForm[f.key]" :type="f.secret ? 'password' : 'text'">
                <div v-if="gatewayForm.errors[f.key]" style="color:var(--rose);font-size:12px;margin-top:6px">{{ gatewayForm.errors[f.key] }}</div>
            </div>
            <div style="font-size:11px;color:var(--dim);margin-bottom:12px">{{ t('more.gatewaySecretHint') }}</div>
            <button class="btn" :disabled="gatewayForm.processing" @click="saveGateway">{{ gatewayForm.processing ? '...' : t('stock.save') }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="gatewaySheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- WhatsApp Business (bring-your-own Meta Cloud API key) -->
        <Sheet v-model="waSheet" :title="t('more.whatsappBusiness')" :subtitle="t('more.whatsappBusinessSub')">
            <div v-if="waConfigured" class="card" style="margin-bottom:14px">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <div>
                        <b>✅ {{ t('more.gatewayConnected') }}</b>
                        <div style="color:var(--mut);font-size:12px;margin-top:2px">{{ waConfigured.masked_summary }}</div>
                    </div>
                    <div class="seg" style="margin:0">
                        <button :class="{ on: waConfigured.is_active }" @click="toggleWaActive(true)">{{ t('more.on') }}</button>
                        <button :class="{ on: !waConfigured.is_active }" @click="toggleWaActive(false)">{{ t('more.off') }}</button>
                    </div>
                </div>
                <div style="display:flex;gap:8px;margin-top:10px">
                    <input v-model="waTestForm.phone" inputmode="tel" :placeholder="t('more.whatsappTestPhonePlaceholder')" style="flex:1">
                    <button class="btn sm ghost" style="width:auto;padding:0 16px" :disabled="waTestForm.processing || !waTestForm.phone" @click="testWa">{{ t('more.whatsappTestSend') }}</button>
                </div>
                <div v-if="waTestForm.errors.phone" style="color:var(--rose);font-size:12px;margin-top:6px">{{ waTestForm.errors.phone }}</div>
                <button class="btn sm ghost" style="width:100%;margin-top:10px;color:var(--rose);border-color:var(--rose)" @click="disconnectWa">{{ t('more.gatewayDisconnect') }}</button>
            </div>
            <div v-else style="font-size:12.5px;color:var(--dim);margin-bottom:12px">{{ t('more.whatsappNotConnectedHint') }}</div>

            <div class="field">
                <label>Phone Number ID</label>
                <input v-model="waForm.phone_number_id">
                <div v-if="waForm.errors.phone_number_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ waForm.errors.phone_number_id }}</div>
            </div>
            <div class="field">
                <label>Access Token</label>
                <input v-model="waForm.access_token" type="password">
                <div v-if="waForm.errors.access_token" style="color:var(--rose);font-size:12px;margin-top:6px">{{ waForm.errors.access_token }}</div>
            </div>
            <div class="field">
                <label>WABA ID <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                <input v-model="waForm.waba_id">
            </div>
            <template v-if="features.includes('whatsapp_api_invoice')">
                <div class="field">
                    <label>{{ t('more.whatsappInvoiceTemplate') }}</label>
                    <input v-model="waForm.invoice_template" placeholder="invoice_memo">
                </div>
                <div class="field">
                    <label>{{ t('whatsappBulk.languageCodeLabel') }}</label>
                    <input v-model="waForm.invoice_language" placeholder="en">
                </div>
            </template>
            <div style="font-size:11px;color:var(--dim);margin-bottom:12px">{{ t('more.whatsappSecretHint') }}</div>
            <button class="btn" :disabled="waForm.processing" @click="saveWa">{{ waForm.processing ? '...' : t('stock.save') }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="waSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- purchase -->
        <Sheet v-model="purchaseSheet" :title="t('purchase.sheetTitle')">
            <div v-if="features.includes('suppliers') && suppliers?.length" class="field">
                <label>{{ t('supplier.title') }}</label>
                <select v-model="purchaseForm.supplier_id">
                    <option value="">{{ t('purchase.supplierFreeText') }}</option>
                    <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
            </div>
            <div class="field"><label>{{ t('purchase.supplier') }}</label><input v-model="purchaseForm.supplier"></div>
            <div class="field"><label>{{ t('purchase.memo') }}</label><input v-model="purchaseForm.memo" :placeholder="t('purchase.memoPlaceholder')"></div>
            <div class="f2">
                <div class="field">
                    <label>{{ t('purchase.amount') }}</label>
                    <input v-model="purchaseForm.amount" type="number">
                    <div v-if="purchaseForm.errors.amount" style="color:var(--rose);font-size:12px;margin-top:6px">{{ purchaseForm.errors.amount }}</div>
                </div>
                <div class="field"><label>{{ t('purchase.method') }}</label>
                    <select v-model="purchaseForm.method"><option value="cash">{{ t('pay.cash') }}</option><option value="bank">{{ t('purchase.methodBank') }}</option><option value="credit">{{ t('pay.credit') }}</option></select>
                </div>
            </div>

            <div class="field">
                <label>{{ t('purchase.statusLabel') }}</label>
                <div class="seg">
                    <button type="button" :class="{ on: purchaseForm.status === 'received' }" @click="purchaseForm.status = 'received'">{{ t('purchase.statusReceived') }}</button>
                    <button type="button" :class="{ on: purchaseForm.status === 'pending' }" @click="purchaseForm.status = 'pending'">{{ t('purchase.statusPending') }}</button>
                </div>
                <div style="color:var(--dim);font-size:12px;margin-top:6px">{{ purchaseForm.status === 'pending' ? t('purchase.statusPendingHint') : t('purchase.statusReceivedHint') }}</div>
            </div>

            <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;margin:10px 0">
                <input type="checkbox" v-model="purchaseAlsoStock">
                {{ t('purchase.alsoAddStock') }}
            </label>
            <template v-if="purchaseAlsoStock">
                <div class="field">
                    <label>{{ t('purchase.product') }}</label>
                    <select v-model="purchaseForm.product_id">
                        <option value="">{{ t('purchase.productFreeText') }}</option>
                        <option v-for="p in products" :key="p.id" :value="p.id">{{ p.emoji }} {{ p.name }} — {{ p.price }}৳ • {{ t('damage.stockLabel') }}: {{ p.stock }}</option>
                    </select>
                </div>
                <template v-if="!purchaseForm.product_id">
                    <div class="field">
                        <label>{{ t('purchase.newProductName') }}</label>
                        <input v-model="purchaseForm.new_product_name" :placeholder="t('purchase.newProductNamePlaceholder')">
                        <div v-if="purchaseForm.errors.new_product_name" style="color:var(--rose);font-size:12px;margin-top:6px">{{ purchaseForm.errors.new_product_name }}</div>
                    </div>
                    <div v-if="purchaseForm.new_product_name" class="field">
                        <label>{{ t('purchase.newProductPrice') }}</label>
                        <input v-model="purchaseForm.new_product_price" type="number">
                        <div v-if="purchaseForm.errors.new_product_price" style="color:var(--rose);font-size:12px;margin-top:6px">{{ purchaseForm.errors.new_product_price }}</div>
                    </div>
                </template>
                <div class="f2">
                    <div class="field">
                        <label>{{ t('purchase.qty') }}</label>
                        <input v-model="purchaseForm.qty" type="number">
                        <div v-if="purchaseForm.errors.qty" style="color:var(--rose);font-size:12px;margin-top:6px">{{ purchaseForm.errors.qty }}</div>
                    </div>
                    <div class="field">
                        <label>{{ t('purchase.unitCost') }} <span style="color:var(--dim);font-weight:400">{{ t('purchase.unitCostHint') }}</span></label>
                        <input v-model="purchaseForm.cost" type="number">
                    </div>
                </div>
                <div v-if="features.includes('batch_tracking')" class="f2">
                    <div class="field"><label>{{ t('stock.batchNo') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label><input v-model="purchaseForm.batch_no"></div>
                    <div class="field"><label>{{ t('stock.expiryDate') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label><input v-model="purchaseForm.expiry_date" type="date"></div>
                </div>
            </template>

            <button class="btn" :disabled="purchaseForm.processing" @click="savePurchase">
                {{ purchaseForm.processing ? '...' : t('purchase.save') }}
            </button>
            <button class="btn ghost" style="margin-top:10px" @click="purchaseSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- damage -->
        <Sheet v-model="damageSheet" :title="t('damage.sheetTitle')">
            <div class="field">
                <label>{{ t('damage.selectProduct') }}</label>
                <select v-model="damageForm.product_id" @change="damageForm.product_variant_id = ''">
                    <option :value="''">{{ t('damage.selectPlaceholder') }}</option>
                    <option v-for="p in products" :key="p.id" :value="p.id">{{ p.emoji }} {{ p.name }} — {{ t('damage.stockLabel') }}: {{ p.stock }}</option>
                </select>
                <div v-if="damageForm.errors.product_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ damageForm.errors.product_id }}</div>
            </div>
            <div v-if="hasVariants && variantsOf(damageForm.product_id).length" class="field">
                <label>{{ t('damage.variantLabel') }}</label>
                <select v-model="damageForm.product_variant_id">
                    <option :value="''">{{ t('damage.selectPlaceholder') }}</option>
                    <option v-for="v in variantsOf(damageForm.product_id)" :key="v.id" :value="v.id">{{ variantLabel(v) }} — {{ t('damage.stockLabel') }}: {{ v.stock }}</option>
                </select>
                <div v-if="damageForm.errors.product_variant_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ damageForm.errors.product_variant_id }}</div>
            </div>
            <div v-if="hasBatchTracking && batchesOf(damageForm.product_id).length" class="field">
                <label>{{ t('damage.batchLabel') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                <select v-model="damageForm.product_batch_id">
                    <option :value="''">{{ t('damage.batchAny') }}</option>
                    <option v-for="b in batchesOf(damageForm.product_id)" :key="b.id" :value="b.id">{{ batchLabel(b) }}</option>
                </select>
                <div v-if="damageForm.errors.product_batch_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ damageForm.errors.product_batch_id }}</div>
            </div>
            <div class="f2">
                <div class="field">
                    <label>{{ t('damage.qty') }}</label>
                    <input v-model="damageForm.qty" type="number">
                    <div v-if="damageForm.errors.qty" style="color:var(--rose);font-size:12px;margin-top:6px">{{ damageForm.errors.qty }}</div>
                </div>
                <div class="field"><label>{{ t('damage.reason') }}</label><input v-model="damageForm.reason" :placeholder="t('damage.reasonPlaceholder')"></div>
            </div>
            <button class="btn rose" :disabled="damageForm.processing" @click="saveDamage">
                {{ damageForm.processing ? '...' : t('damage.submit') }}
            </button>
            <button class="btn ghost" style="margin-top:10px" @click="damageSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- return -->
        <Sheet v-model="returnSheet" :title="t('return.sheetTitle')">
            <div class="field">
                <label>{{ t('damage.selectProduct') }}</label>
                <select v-model="returnForm.product_id" @change="returnForm.product_variant_id = ''">
                    <option :value="''">{{ t('damage.selectPlaceholder') }}</option>
                    <option v-for="p in products" :key="p.id" :value="p.id">{{ p.emoji }} {{ p.name }} — {{ p.price }}৳</option>
                </select>
                <div v-if="returnForm.errors.product_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ returnForm.errors.product_id }}</div>
            </div>
            <div v-if="hasVariants && variantsOf(returnForm.product_id).length" class="field">
                <label>{{ t('damage.variantLabel') }}</label>
                <select v-model="returnForm.product_variant_id">
                    <option :value="''">{{ t('damage.selectPlaceholder') }}</option>
                    <option v-for="v in variantsOf(returnForm.product_id)" :key="v.id" :value="v.id">{{ variantLabel(v) }} — {{ t('damage.stockLabel') }}: {{ v.stock }}</option>
                </select>
                <div v-if="returnForm.errors.product_variant_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ returnForm.errors.product_variant_id }}</div>
            </div>
            <div v-if="hasBatchTracking && batchesOf(returnForm.product_id).length" class="field">
                <label>{{ t('damage.batchLabel') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                <select v-model="returnForm.product_batch_id">
                    <option :value="''">{{ t('damage.batchAny') }}</option>
                    <option v-for="b in batchesOf(returnForm.product_id)" :key="b.id" :value="b.id">{{ batchLabel(b) }}</option>
                </select>
                <div v-if="returnForm.errors.product_batch_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ returnForm.errors.product_batch_id }}</div>
            </div>
            <div class="f2">
                <div class="field">
                    <label>{{ t('return.qty') }}</label>
                    <input v-model="returnForm.qty" type="number">
                    <div v-if="returnForm.errors.qty" style="color:var(--rose);font-size:12px;margin-top:6px">{{ returnForm.errors.qty }}</div>
                </div>
                <div class="field">
                    <label>{{ t('return.refund') }}</label>
                    <input v-model="returnForm.refund" type="number">
                    <div v-if="returnForm.errors.refund" style="color:var(--rose);font-size:12px;margin-top:6px">{{ returnForm.errors.refund }}</div>
                </div>
            </div>
            <div class="field"><label>{{ t('return.phone') }}</label><input v-model="returnForm.phone"></div>
            <button class="btn" :disabled="returnForm.processing" @click="saveReturn">
                {{ returnForm.processing ? '...' : t('return.submit') }}
            </button>
            <button class="btn ghost" style="margin-top:10px" @click="returnSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- supplier return -->
        <Sheet v-model="supplierReturnSheet" :title="t('supplierReturn.sheetTitle')">
            <div v-if="suppliers?.length" class="field">
                <label>{{ t('supplier.title') }}</label>
                <select v-model="supplierReturnForm.supplier_id">
                    <option value="">{{ t('purchase.supplierFreeText') }}</option>
                    <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
                <div v-if="supplierReturnForm.errors.supplier_id" style="color:var(--rose);font-size:12px;margin-top:6px">{{ supplierReturnForm.errors.supplier_id }}</div>
            </div>
            <div class="field"><label>{{ t('purchase.supplier') }}</label><input v-model="supplierReturnForm.supplier"></div>
            <div v-for="(line, i) in supplierReturnForm.lines" :key="i" style="border:1px solid var(--line);border-radius:12px;padding:10px;margin-bottom:10px">
                <div class="field">
                    <label>{{ t('damage.selectProduct') }}</label>
                    <select v-model="line.product_id" @change="line.product_variant_id = ''">
                        <option :value="''">{{ t('damage.selectPlaceholder') }}</option>
                        <option v-for="p in products" :key="p.id" :value="p.id">{{ p.emoji }} {{ p.name }} — {{ t('damage.stockLabel') }}: {{ p.stock }}</option>
                    </select>
                    <div v-if="supplierReturnForm.errors[`lines.${i}.product_id`]" style="color:var(--rose);font-size:12px;margin-top:6px">{{ supplierReturnForm.errors[`lines.${i}.product_id`] }}</div>
                </div>
                <div v-if="hasVariants && variantsOf(line.product_id).length" class="field">
                    <label>{{ t('damage.variantLabel') }}</label>
                    <select v-model="line.product_variant_id">
                        <option :value="''">{{ t('damage.selectPlaceholder') }}</option>
                        <option v-for="v in variantsOf(line.product_id)" :key="v.id" :value="v.id">{{ variantLabel(v) }} — {{ t('damage.stockLabel') }}: {{ v.stock }}</option>
                    </select>
                    <div v-if="supplierReturnForm.errors[`lines.${i}.product_variant_id`]" style="color:var(--rose);font-size:12px;margin-top:6px">{{ supplierReturnForm.errors[`lines.${i}.product_variant_id`] }}</div>
                </div>
                <div class="f2">
                    <div class="field">
                        <label>{{ t('return.qty') }}</label>
                        <input v-model="line.qty" type="number">
                        <div v-if="supplierReturnForm.errors[`lines.${i}.qty`]" style="color:var(--rose);font-size:12px;margin-top:6px">{{ supplierReturnForm.errors[`lines.${i}.qty`] }}</div>
                    </div>
                    <div class="field">
                        <label>{{ t('purchase.amount') }}</label>
                        <input v-model="line.amount" type="number">
                        <div v-if="supplierReturnForm.errors[`lines.${i}.amount`]" style="color:var(--rose);font-size:12px;margin-top:6px">{{ supplierReturnForm.errors[`lines.${i}.amount`] }}</div>
                    </div>
                </div>
                <button v-if="supplierReturnForm.lines.length > 1" type="button" class="btn ghost" style="margin-top:4px" @click="removeSupplierReturnLine(i)">{{ t('supplierReturn.removeLine') }}</button>
            </div>
            <button type="button" class="btn ghost" style="margin-bottom:10px" @click="addSupplierReturnLine">{{ t('supplierReturn.addLine') }}</button>
            <div class="field"><label>{{ t('damage.reason') }}</label><input v-model="supplierReturnForm.reason" :placeholder="t('damage.reasonPlaceholder')"></div>
            <div class="field">
                <label>{{ t('supplierReturn.settlementLabel') }}</label>
                <div class="seg">
                    <button type="button" :class="{ on: supplierReturnForm.settlement_method === 'payable' }" @click="supplierReturnForm.settlement_method = 'payable'">{{ t('supplierReturn.settlementPayable') }}</button>
                    <button type="button" :class="{ on: supplierReturnForm.settlement_method === 'cash' }" @click="supplierReturnForm.settlement_method = 'cash'">{{ t('pay.cash') }}</button>
                    <button type="button" :class="{ on: supplierReturnForm.settlement_method === 'bank' }" @click="supplierReturnForm.settlement_method = 'bank'">{{ t('purchase.methodBank') }}</button>
                </div>
                <div v-if="supplierReturnForm.errors.settlement_method" style="color:var(--rose);font-size:12px;margin-top:6px">{{ supplierReturnForm.errors.settlement_method }}</div>
            </div>
            <button class="btn rose" :disabled="supplierReturnForm.processing" @click="saveSupplierReturn">
                {{ supplierReturnForm.processing ? '...' : t('supplierReturn.submit') }}
            </button>
            <button class="btn ghost" style="margin-top:10px" @click="supplierReturnSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- stock count -->
        <Sheet v-model="countSheet" :title="t('count.sheetTitle')" :subtitle="t('count.sheetSub')">
            <div style="max-height:52vh;overflow-y:auto;margin:8px 0">
                <div v-for="row in countRows" :key="row.key" class="cart-line">
                    <div style="font-size:19px">{{ row.emoji }}</div>
                    <div class="nm"><b>{{ row.name }}</b><span>{{ t('count.systemLabel') }}: {{ row.stock }} {{ t('count.pieces') }}</span></div>
                    <input v-model="counts[row.key]" type="number" :placeholder="String(row.stock)" style="width:70px;padding:8px;text-align:center">
                </div>
            </div>
            <button class="btn" :disabled="countSubmitting" @click="applyCount">
                {{ countSubmitting ? '...' : t('count.submit') }}
            </button>
            <button class="btn ghost" style="margin-top:10px" @click="countSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- export -->
        <Sheet v-model="exportSheet" :title="t('export.sheetTitle')">
            <button class="btn" style="width:100%;margin-bottom:4px" @click="downloadAll">{{ t('export.downloadAll') }}</button>
            <div style="font-size:12px;color:var(--mut);margin-bottom:14px">{{ t('export.downloadAllSub') }}</div>
            <div v-for="[kind, labelKey, em] in [['sales','export.sales','🧾'],['stock','export.stock','📦'],['due','export.due','🧳'],['exp','export.exp','💸'],['damage','export.damage','🗑'],['return','export.return','↩'],['pl','export.pl','📊'],['supplier','export.supplier','🏭'],['purchase','export.purchase','🛒'],['customer_ledger','export.customerLedger','📒'],['supplier_ledger','export.supplierLedger','📕'],['payroll','export.payroll','👥'],['service_report','export.serviceReport','🛠']]" :key="kind" class="row" style="box-shadow:none">
                <div class="ava">{{ em }}</div>
                <div class="mid"><b>{{ t(labelKey) }}</b></div>
                <button class="btn sm" @click="download(kind, 'xlsx')">Excel</button>
                <button class="btn ghost sm" style="margin-left:6px" @click="download(kind, 'csv')">CSV</button>
                <button class="btn ghost sm" style="margin-left:6px" @click="download(kind, 'pdf')">PDF</button>
            </div>
            <button class="btn ghost" style="margin-top:12px" @click="exportSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <Sheet v-model="workPeriodSheet" :title="t('workPeriod.openTitle')">
            <div class="field">
                <label>{{ t('workPeriod.openingCash') }}</label>
                <input v-model="workPeriodForm.opening_cash" type="number" min="0" placeholder="0">
                <div v-if="workPeriodForm.errors.opening_cash" style="color:var(--rose);font-size:12px;margin-top:6px">{{ workPeriodForm.errors.opening_cash }}</div>
            </div>
            <button class="btn" :disabled="workPeriodForm.processing" @click="submitOpenShift">{{ workPeriodForm.processing ? '...' : t('workPeriod.startButton') }}</button>
        </Sheet>

        <Sheet v-if="!inApp" v-model="renewalSheet" :title="t('renewal.sheetTitle')">
            <template v-if="renewalPolling">
                <div class="empty" style="padding:20px 0"><div class="big">⏳</div>{{ t('renewal.checkingStatus') }}</div>
            </template>
            <template v-else-if="renewalInfo">
                <div class="card" style="margin-bottom:14px">
                    <div style="display:flex;justify-content:space-between;padding:3px 0;font-size:13.5px"><span>{{ t('renewal.currentPlan') }}</span><b style="text-transform:capitalize">{{ renewalInfo.plan }}</b></div>
                    <div style="display:flex;justify-content:space-between;padding:3px 0;font-size:13.5px"><span>{{ t('renewal.expiresOn') }}</span><b>{{ renewalInfo.subscription_expiry || '—' }}</b></div>
                    <div style="display:flex;justify-content:space-between;padding:3px 0;font-size:13.5px"><span>{{ t('renewal.monthlyFee') }}</span><b>৳{{ renewalInfo.monthly_fee }}</b></div>
                </div>
                <template v-if="renewalInfo.providers?.length">
                    <div style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('renewal.payHint') }}</div>
                    <button
                        v-for="p in renewalInfo.providers" :key="p" class="btn" style="margin-bottom:10px;text-transform:capitalize"
                        :disabled="renewalSubmitting" @click="payRenewal(p)"
                    >{{ renewalSubmitting ? '...' : `${t('renewal.payVia')} ${p}` }}</button>
                </template>
                <div v-else class="empty" style="padding:20px 0"><div class="big">💳</div>{{ t('renewal.notAvailableYet') }}</div>
            </template>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
/* The everyday shortcuts at the top of the page. Scoped, so it cannot
   reach any other screen's .row/.ava styling. */
.quickgrid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(104px, 1fr));
    gap: 8px;
    margin-bottom: 14px;
}
.quickcard {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 14px 8px;
    text-align: center;
    text-decoration: none;
    color: var(--fg);
    background: var(--panel);
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    min-height: 84px;
}
.quickcard b { font-size: 12px; line-height: 1.3; font-weight: 600; }
.quickcard .qi { font-size: 22px; line-height: 1; }
.quickcard:active { background: var(--panel2); }
</style>
