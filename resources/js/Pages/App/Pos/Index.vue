<script setup>
import { Head, router, usePage } from '@inertiajs/vue3';
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { cameraErrorKey } from '@/support/cameraError';
import { reportClientError } from '@/support/reportClientError';
import { scannerFormats, scannerOptions } from '@/support/scannerConfig';
import { loadScannerLibrary } from '@/support/scannerLibrary';
import { formatSize } from '@/support/sizeDisplay';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import ColorSizePicker from '@/Components/ColorSizePicker.vue';
import HowToHint from '@/Components/HowToHint.vue';
import ScanIcon from '@/Components/ScanIcon.vue';
import ReceiptMemo from '@/Components/ReceiptMemo.vue';
import { useToast } from '@/composables/useToast';
import { useI18n } from '@/composables/useI18n';
import { confirmAsync } from '@/composables/useConfirm';
import { useHardwareScanner } from '@/composables/useHardwareScanner';
import { useKeyboardShortcuts } from '@/composables/useKeyboardShortcuts';
import { useOfflineSync } from '@/composables/useOfflineSync';
import { useOfflineCatalog } from '@/composables/useOfflineCatalog';
import { usePollingReload } from '@/composables/usePollingReload';
import { applySoldLines } from '@/support/applySoldLines';
import { fetchWithSessionRetry } from '@/support/fetchWithSessionRetry';
import { isStaleAutoFill } from '@/support/customerAutoFill';
import { buildOfflineSaleSnapshot } from '@/support/offlineSaleSnapshot';
import { buildReceiptWhatsAppText, whatsAppUrlFor } from '@/support/receiptMessage';
import { useInvoiceWhatsapp } from '@/composables/useInvoiceWhatsapp';
import { variantPriceBounds, variantStockTotal, colorGroups } from '@/support/productDisplay';
import { normalizeSearch } from '@/support/searchNormalize';
import { strictArticleFilter } from '@/support/strictArticleSearch';
import { bestMatchTier, levenshtein } from '@/support/searchMatch';
import { usePermissions } from '@/composables/usePermissions';
import { scanBoxSize } from '@/support/scanBoxSize';
import { canBluetoothPrintMemo } from '@/support/bluetoothMemoPrint';
import { useMemoBluetooth } from '@/composables/useMemoBluetooth';
import MemoBluetoothNote from '@/Components/MemoBluetoothNote.vue';
import { clampSold, isAboveMrp, lateEntryPresets, quickSoldOptions, soldFromLineDiscount } from '@/support/shoeSoldAmount';

const props = defineProps({
    products: Array,
    categories: Array,
    // 'full' (every shop today) | 'search' — only a shop over
    // config('pos.full_catalog_limit') ever sees 'search', where `products`
    // arrives empty and the cashier searches instead (see
    // useOfflineCatalog.js and docs/FIX_PLAN.md's design note).
    catalogMode: { type: String, default: 'full' },
    productCount: { type: Number, default: 0 },
    salesMode: String, // 'scan' | 'manual' | 'both' — set by admin per shop
    heldCarts: { type: Array, default: () => [] },
    prefillQuotation: { type: Object, default: null },
    activeGatewayProviders: { type: Array, default: () => [] },
});

const page = usePage();
const shop = computed(() => page.props.shop);
const paperClass = computed(() => 'paper-' + (shop.value?.memo_settings?.paper_width || '58mm').replace('mm', ''));
// complimentary (free/staff-meal) sales give away real inventory for free —
// owner-only, same reasoning as void-sale being owner-only elsewhere
const isOwner = computed(() => page.props.auth?.user?.role === 'owner');
const features = computed(() => page.props.features || []);
// New Valance (shoe_quick) only — see support/shoeSoldAmount.js. For every other shop shoeQuick is false and each branch below is skipped.
const shoeQuick = computed(() => features.value.includes('shoe_quick'));
const lateMode = computed(() => shoeQuick.value && /[?&]late=1(&|$)/.test(page.url || ''));
const soldAt = ref(''); // 'YYYY-MM-DDTHH:mm' from the late-entry chips / picker
const latePresets = computed(() => lateEntryPresets());
const lateChips = computed(() => [
    ['yesterdayNoon', 'shoe.late.yesterdayNoon'],
    ['yesterdayEvening', 'shoe.late.yesterdayEvening'],
    ['twoDaysAgo', 'shoe.late.twoDaysAgo'],
    ['now', 'shoe.late.now'],
]);
const lateWhenLabel = computed(() => (soldAt.value ? soldAt.value.replace('T', '  ') : ''));
if (shoeQuick.value) import('../../../../css/newvalance-pos.css'); // the shoe shop's own rules (all scoped under .theme-newvalance) — never downloaded by any other shop
const platformLogoUrl = computed(() => page.props.platformLogoUrl);
const { hasPerm } = usePermissions();
const hasUnitConversion = computed(() => features.value.includes('unit_conversion'));
const hasSerialTracking = computed(() => features.value.includes('serial_tracking'));
const hasProductVariants = computed(() => features.value.includes('product_variants'));
const hasPrescriptionRecords = computed(() => features.value.includes('prescription_records'));
const hasBatchTracking = computed(() => features.value.includes('batch_tracking'));
const hasLowStockAlerts = computed(() => features.value.includes('low_stock_alerts'));
const hasPromotions = computed(() => features.value.includes('promotions'));
// Roxie: advance booking + a one-tap Hold on the cart bar — each is a feature switch, so every other shop's POS is untouched
const hasBooking = computed(() => features.value.includes('advance_booking'));
// a shop that never sells on due: no credit button, and a split must add up to the whole bill
const noDue = computed(() => features.value.includes('no_due_sales'));
const quickHold = computed(() => features.value.includes('quick_hold'));
const hasLoyaltyPoints = computed(() => features.value.includes('loyalty_points'));
const hasCreditLimit = computed(() => features.value.includes('credit_limit'));
const hasWholesalePricing = computed(() => features.value.includes('wholesale_pricing'));
const hasParties = computed(() => features.value.includes('parties'));
const hasGenericSubstitute = computed(() => features.value.includes('generic_substitute_suggestions'));

// Phase 3 feature 9 — "ধরন-ভিত্তিক সুবিধা" (pharmacy vertical, see
// docs/FIX_PLAN.md's design note). A cashier can already manually search
// by generic name (see the `filtered` computed above), but this
// surfaces an in-stock alternative automatically right on an out-of-
// stock product's own tile, with no extra typing.
function genericAlternative(p) {
    if (!p.generic_name) return null;
    return props.products.find((other) => other.id !== p.id
        && other.generic_name
        && other.generic_name.trim().toLowerCase() === p.generic_name.trim().toLowerCase()
        && Number(other.stock) > 0) || null;
}
const { toast } = useToast();
const { t } = useI18n();
const offlineSync = useOfflineSync();
const catalog = useOfflineCatalog();
const money = (n) => '৳' + Math.round(n).toLocaleString('en-IN');

const canScan = computed(() => props.salesMode === 'scan' || props.salesMode === 'both');

const q = ref('');
const searchInput = ref(null);
const cat = ref('all');

// --- SEAMAN Phase 2: category → sub-category. Flat shops: every category
// is top-level, children lists are empty, rendering/filtering identical. ---
const topCategories = computed(() => (props.categories || []).filter((c) => !c.parent_id));
const posChildrenOf = (id) => (props.categories || []).filter((c) => c.parent_id === id);
const posSubParentId = computed(() => {
    if (cat.value === 'all') return null;
    const selected = (props.categories || []).find((c) => c.id === cat.value);
    return selected ? (selected.parent_id || selected.id) : null;
});
const posSubChips = computed(() => (posSubParentId.value ? posChildrenOf(posSubParentId.value) : []));
/** The ids the current selection stands for: a parent speaks for its children too. */
const catFamilyIds = computed(() => {
    if (cat.value === 'all') return new Set();
    return new Set([cat.value, ...posChildrenOf(cat.value).map((c) => c.id)]);
});
const cart = ref([]); // [{product_id, product_unit_id, qty, discount}]

// Scale follow-up — only relevant when catalogMode === 'search' (see the
// `filtered` computed and defineProps above). `searchResults` drives
// RENDERING only (replaced on every new query) — but addToCart() and
// every cart-line lookup below (unitOf/variantOf/the held-cart restore,
// etc.) all resolve a product by id from `props.products`, same as the
// 'full' mode they were written for. So every search result (and every
// barcode-resolved product, see handleBarcode() below) gets merged into
// `props.products` too — an accumulating pool, never replaced — so a
// product added to the cart from an earlier search stays resolvable even
// after the cashier types a completely different query.
const searchResults = ref([]);
if (props.catalogMode === 'search') {
    catalog.startBackgroundSync(props.productCount);
    watch([q, cat], async () => {
        const results = await catalog.search(q.value, cat.value);
        searchResults.value = results;
        for (const p of results) {
            if (!props.products.some((existing) => existing.id === p.id)) props.products.push(p);
        }
    }, { immediate: true });
}
const cartOpen = ref(false);
const receiptOpen = ref(false);
const lastSale = ref(null);

const payMode = ref('cash');
// the tenders this shop offers: cash / bKash / Nagad, or — with the pay_bank_card switch — cash / bank / card / Nagad
const payMethods = computed(() => (features.value.includes('pay_bank_card') ? ['cash', 'bank', 'card', 'nagad'] : ['cash', 'bkash', 'nagad']));
const emptySplit = () => Object.fromEntries(payMethods.value.map((m) => [m, '']));
// switches of the shoe outlet: a plain selling screen, and a sold amount above the price
const cleanPos = computed(() => features.value.includes('shoe_clean_pos'));
const freePrice = computed(() => shoeQuick.value && features.value.includes('shoe_free_price'));
// New Valance: the counter's last payment method is remembered per user on this device (never credit or free)
const PAY_KEY = () => 'valance_paymode_u' + (page.props.auth?.user?.id ?? 0);
if (shoeQuick.value) {
    try { const m = localStorage.getItem(PAY_KEY()); if (payMethods.value.includes(m)) payMode.value = m; } catch { /* storage off: stays cash */ }
    watch(payMode, (m) => { if (payMethods.value.includes(m)) { try { localStorage.setItem(PAY_KEY(), m); } catch { /* not remembered */ } } });
}
const saleType = ref('retail'); // 'retail' | 'wholesale' — whole-cart toggle, see PosController::performCheckout
const splitMode = ref(false);
const splitAmounts = ref(emptySplit());
const discount = ref(0);
const couponCode = ref('');
const redeemPoints = ref('');
const quotationId = ref(null);
const customerPhone = ref('');
const customerName = ref('');
const customerLookup = ref(null); // { found, name, due } — result of the last phone lookup

// SEAMAN: "due te parties or kono person k sell korte caile select er
// option dia dao" — a Party (feature: parties) is a Customer row, same due/
// payments/credit-limit system, but commonly carries NO phone (see
// PartyController's own docblock) — the phone field above can never find
// one. A separate picker, by name/company, resolved and sent by id
// (customer_id in the checkout payload) instead of phone.
const sellToParty = ref(false);
const partyQuery = ref('');
const partyResults = ref([]);
const selectedParty = ref(null); // {id, name, phone, due, party_type, company_name}
let partySearchTimer = null;
watch(partyQuery, (val) => {
    clearTimeout(partySearchTimer);
    partySearchTimer = setTimeout(async () => {
        try {
            const res = await fetch(route('app.customers.search') + '?party_only=1&q=' + encodeURIComponent(val), { headers: { Accept: 'application/json' } });
            partyResults.value = (await res.json()).results || [];
        } catch (e) { partyResults.value = []; }
    }, 300);
}, { immediate: true });
function pickParty(p) {
    selectedParty.value = p;
    partyQuery.value = '';
    partyResults.value = [];
    showCustomerInfo.value = true;
}
function clearParty() {
    selectedParty.value = null;
}
// Billing-UX simplification: for the common walk-in cash sale, customer
// phone/name were sitting right below the cart, in the way before a
// cashier ever reached the payment method — even though both fields are
// (and remain) fully optional, having them always expanded made every
// checkout look like it needed more steps than it actually does. Collapsed
// by default; opens automatically if either field already has something in
// it (a resumed held cart, a prefilled quotation) so real data is never
// hidden behind a tap.
const showCustomerInfo = ref(false);
watch([customerPhone, customerName], ([phone, name]) => {
    if (phone.trim() || name.trim()) showCustomerInfo.value = true;
});
// a বাকি/credit sale is meaningless without someone to collect it from later
watch(payMode, (mode) => { if (mode === 'credit') showCustomerInfo.value = true; });
const submitting = ref(false);
const errorMsg = ref('');
// a failed bill must be impossible to miss: besides the card pinned in the cart footer, say it in a toast that stays
// long enough to read (the message often tells the cashier to check Sales History before billing again)
watch(errorMsg, (m) => { if (m) toast('❌ ' + m, 7000); });
const checkoutConfirmOpen = ref(false);
// One idempotency key per checkout attempt, reused across manual retries of
// the SAME cart (an ambiguous-failure resubmit must not look like a brand
// new sale to the server) — only cleared once this attempt actually
// concludes (success or queued offline), via resetCartAfterCheckout().
let pendingCheckoutUuid = null;
function checkoutUuid() {
    if (!pendingCheckoutUuid) {
        pendingCheckoutUuid = (typeof crypto !== 'undefined' && crypto.randomUUID) ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`;
    }
    return pendingCheckoutUuid;
}
const heldSheet = ref(false);
const prescriptionNote = ref('');
// true the instant a drug-control-flagged product is in the cart. There's
// still no digital way to verify a REAL prescription exists, but per
// Khaled's explicit request this is no longer purely passive (a field a
// cashier could just never notice) — checkout is actually blocked until
// they tick prescriptionConfirmed below, an explicit "yes I checked" gate.
const cartNeedsPrescription = computed(() => hasPrescriptionRecords.value && cart.value.some((l) => productOf(l.product_id)?.requires_prescription));
const prescriptionConfirmed = ref(false);

// A stale session/CSRF token at checkout (reported: leaving the billing
// sheet open for a few minutes, then tapping বিল করুন) can only be fixed by
// a real page reload — there's no XHR-only way to get a fresh token here.
// That reload used to just wipe the in-progress sale outright, forcing the
// whole cart to be rebuilt from scratch. Snapshot it to sessionStorage right
// before reloading, then silently restore it once the fresh page mounts.
const CART_RECOVERY_KEY = 'zaylotix_pos_cart_recovery';
function saveCartForRecovery() {
    try {
        sessionStorage.setItem(CART_RECOVERY_KEY, JSON.stringify({
            cart: cart.value, discount: discount.value, couponCode: couponCode.value,
            customerPhone: customerPhone.value, customerName: customerName.value, payMode: payMode.value,
            splitMode: splitMode.value, splitAmounts: splitAmounts.value,
            prescriptionNote: prescriptionNote.value, prescriptionConfirmed: prescriptionConfirmed.value,
        }));
    } catch { /* storage unavailable — the reload still proceeds, just without recovery */ }
}
onMounted(() => {
    let saved;
    try { saved = JSON.parse(sessionStorage.getItem(CART_RECOVERY_KEY)); } catch { saved = null; }
    if (!saved) return;
    sessionStorage.removeItem(CART_RECOVERY_KEY);
    // drop any line whose product no longer exists in this catalog (e.g.
    // deleted between the failed attempt and this reload) rather than
    // restoring a cart entry the rest of this screen can't safely render
    cart.value = (saved.cart || []).filter((l) => productOf(l.product_id));
    discount.value = saved.discount || 0;
    couponCode.value = saved.couponCode || '';
    customerPhone.value = saved.customerPhone || '';
    customerName.value = saved.customerName || '';
    payMode.value = (saved.payMode === 'credit' && noDue.value) ? 'cash' : (saved.payMode || 'cash');
    splitMode.value = saved.splitMode || false;
    splitAmounts.value = saved.splitAmounts || emptySplit();
    prescriptionNote.value = saved.prescriptionNote || '';
    prescriptionConfirmed.value = saved.prescriptionConfirmed || false;
    if (cart.value.length) { cartOpen.value = true; toast(t('pos.cartRestored')); }
});

// Keep a snapshot continuously, not just right before the CSRF-reload
// above — reported live: an Android hardware back press while any sheet
// (cart, weight-entry, held-cart, ...) was open silently emptied the whole
// cart even though the URL never changed and nothing visibly navigated.
// Root cause: Sheet.vue pushes one throwaway history entry so back closes
// just the sheet, but Inertia's OWN global popstate handler reacts to that
// same event too and always restores with `preserveState: false`, which
// remounts this component from scratch — wiping every plain ref. That
// remount runs the exact same onMounted() above, so as long as a fresh
// snapshot is already waiting in sessionStorage, the restore here recovers
// it exactly the same way it already does for the CSRF case, with no
// separate fix needed for the back-button path itself.
watch([cart, discount, couponCode, customerPhone, customerName, payMode, splitMode, splitAmounts, prescriptionNote, prescriptionConfirmed], saveCartForRecovery, { deep: true });

// Root cause (docs/FIX_PLAN.md's search-normalization fix): a raw
// .toLowerCase().includes() here is exactly why "ধনিয়া"/"সয়াসস" failed to
// match — see searchNormalize.js's own docblock for the Unicode byte-level
// proof. Each product's searchable fields are normalized ONCE here (not
// per keystroke) since props.products itself never changes mid-session;
// only normalizeSearch(q.value) below re-runs on every keystroke, kept
// deliberately synchronous/undebounced — ধাপ ৩ asks for this local-first
// path to feel instant, not to wait even ~100ms.
const normalizedCatalog = computed(() => props.products.map((p) => ({
    product: p,
    fields: [normalizeSearch(p.name), normalizeSearch(p.name_en || ''), normalizeSearch(p.generic_name || '')],
})));

// catalogMode === 'search': props.products is always empty (see
// defineProps above) — searchResults (kept live by the watcher above)
// already applied this exact same normalized match server-side (or via
// the offline fallback), so it's used as-is here.
// feature shoe_strict_search: an article that does not exist shows nothing at all, never a look-alike
const strictSearch = computed(() => features.value.includes('shoe_strict_search'));
const filtered = computed(() => {
    if (props.catalogMode === 'search') return strictSearch.value ? strictArticleFilter(searchResults.value, q.value) : searchResults.value;

    // a parent category includes its sub-categories ("Shoe" = every kind
    // of shoe — SEAMAN Phase 2); a flat shop's set is just {id}, so the
    // match is the same === it always was
    const inCategory = normalizedCatalog.value.filter(({ product: p }) => cat.value === 'all' || catFamilyIds.value.has(p.category_id));
    if (!q.value) return inCategory.map(({ product }) => product);
    if (strictSearch.value) return strictArticleFilter(inCategory.map(({ product }) => product), q.value);

    const normalizedQ = normalizeSearch(q.value);

    // generic-name search: if the exact brand a customer asks for is out
    // of stock, typing the active ingredient (e.g. "Paracetamol") still
    // surfaces every other brand that shares it — unchanged behavior,
    // just now through the shared normalized/ranked matcher.
    return inCategory
        .map(({ product, fields }) => ({ product, tier: bestMatchTier(normalizedQ, fields, { barcodeExact: (product.barcode || '') === q.value }) }))
        .filter((row) => row.tier !== null)
        .sort((a, b) => a.tier - b.tier)
        .map((row) => row.product);
});

// ধাপ ২.চ — when even the fuzzy/phonetic tiers in `filtered` above find
// nothing at all, this is a looser LAST-resort guess: whole-string
// Levenshtein distance to every product's name (not word-level, not
// tier-gated), capped so a genuinely unrelated query suggests nothing
// instead of a random "closest" product that isn't actually close.
const didYouMeanSuggestions = computed(() => {
    if (strictSearch.value || props.catalogMode === 'search' || filtered.value.length || !q.value.trim()) return [];

    const normalizedQ = normalizeSearch(q.value);
    const maxDistance = Math.max(3, Math.ceil(normalizedQ.length * 0.6));

    return normalizedCatalog.value
        .map(({ product, fields }) => ({ product, distance: Math.min(...fields.filter(Boolean).map((f) => levenshtein(normalizedQ, f))) }))
        .filter((row) => row.distance <= maxDistance)
        .sort((a, b) => a.distance - b.distance)
        .slice(0, 3)
        .map((row) => row.product);
});

// IME composition guard (ধাপ ২.ছ) — during active composition (some
// Android Bengali layouts/compose-style typing), `isComposing` is true for
// every intermediate keystroke; skipping those avoids filtering on a
// half-typed character and flashing a wrong/empty result mid-composition.
// The final compositionend fires its own event this also listens to, so
// the completed text is never missed.
function onSearchInput(e) {
    if (e.isComposing) return;
    q.value = e.target.value;
}

// Lazy-loading fallback for the list-virtualization request (see .pcard's
// content-visibility in app.css for the other half) — a shop with
// hundreds/thousands of products would otherwise mount every single
// matching card's DOM/Vue overhead up front on every keystroke/category
// tap, even the ones content-visibility would immediately hide. This caps
// what's actually IN the DOM at any time to a growing window instead:
// starts at RENDER_CHUNK cards, and grows by RENDER_CHUNK more each time
// the sentinel div at the bottom of the grid scrolls into view — the
// classic "infinite scroll" pattern, applied here purely for render-cost
// capping rather than pagination UX. Resets to the first chunk whenever
// the actual result set changes (a new search/category should start back
// at the top, not stay scrolled through whatever window size a PREVIOUS,
// unrelated search had grown to).
const RENDER_CHUNK = 60;
const renderLimit = ref(RENDER_CHUNK);
watch(filtered, () => { renderLimit.value = RENDER_CHUNK; });
const visibleProducts = computed(() => filtered.value.slice(0, renderLimit.value));
const loadMoreSentinel = ref(null);
let loadMoreObserver = null;
onMounted(() => {
    loadMoreObserver = new IntersectionObserver((entries) => {
        if (entries[0]?.isIntersecting && renderLimit.value < filtered.value.length) {
            renderLimit.value += RENDER_CHUNK;
        }
    }, { root: document.getElementById('view'), rootMargin: '600px' });
    if (loadMoreSentinel.value) loadMoreObserver.observe(loadMoreSentinel.value);
});
onBeforeUnmount(() => loadMoreObserver?.disconnect());

function qtyInCart(productId) {
    return cart.value.filter((l) => l.product_id === productId).reduce((s, l) => s + l.qty, 0);
}
/** Real issue Khaled found: highlighting the WHOLE card gold when any one size/color is in cart made it look like every row was "marked" — a variant product needs to show which specific row, not the whole card. */
function variantQtyInCart(variantId) {
    return cart.value.filter((l) => l.product_variant_id === variantId).reduce((s, l) => s + l.qty, 0);
}

// Real bug found while building dead-stock clearance (docs/FIX_PLAN.md):
// discount_price was settable on a product (Stock/Index.vue, barcode
// labels, exports) but this screen's own cart math never read it, so the
// cart/receipt total would have silently kept charging full price even
// after PosController::performCheckout() was fixed to honor it — the
// classic "server total != what the cashier saw on screen" drift. Only
// the base (no pack-unit) price is affected; a pack unit has its own
// independent price already.
// same discount_price fix as unitOf() below, for the product tile's own
// displayed price — without this the tile would keep showing the old
// full price even though tapping it now actually charges the markdown
function displayPrice(p) {
    return p.discount_price ?? p.price;
}

function unitOf(product, productUnitId) {
    const basePrice = product.discount_price ?? product.price;
    if (!productUnitId) return { label: product.unit?.name || '', price: basePrice, factor: 1 };
    const pu = product.product_units?.find((u) => u.id === productUnitId);
    return pu ? { label: pu.unit?.name, price: pu.price, factor: pu.factor } : { label: '', price: basePrice, factor: 1 };
}

function variantOf(product, productVariantId) {
    return productVariantId ? product.variants?.find((v) => v.id === productVariantId) : null;
}
function variantLabel(v) {
    return [v.size, v.color].filter(Boolean).join(', ');
}

/**
 * SkyBuy-style color picker (docs/ARTICLE_SERIES_PLAN.md §4, per Khaled's
 * reference screenshot) — a color chip row, then a size/price/qty table for
 * whichever color is selected. Purely a front-end picker; still funnels
 * into the exact same addToCart() above, so cart/checkout are untouched.
 */
const selectedColorByProduct = reactive({});
const qtyByVariant = reactive({});

function groupsFor(p) {
    return colorGroups(p);
}
function activeColorGroup(p) {
    const groups = groupsFor(p);
    const picked = selectedColorByProduct[p.id];
    return groups.find((g) => g.color === picked) || groups[0] || null;
}
function selectColor(p, color) {
    selectedColorByProduct[p.id] = color;
}
function qtyFor(v) {
    return qtyByVariant[v.id] ?? 1;
}
function stepQty(v, delta) {
    qtyByVariant[v.id] = Math.max(1, Math.min((qtyByVariant[v.id] ?? 1) + delta, v.stock || 1));
}
function addVariantWithQty(p, v) {
    addToCart(p.id, null, { productVariantId: v.id, qty: qtyFor(v) });
    qtyByVariant[v.id] = 1;
}

/** Scanning an ARTICLE-level barcode (ambiguous size/color) opens this instead of a dead-end "pick a variant" error. */
const scanVariantSheetOpen = ref(false);
const scanVariantProduct = ref(null);
const scanVariantOnlyColor = ref(null);
function openScanVariantPicker(product) {
    scanVariantProduct.value = product;
    scanVariantOnlyColor.value = null;
    scanVariantSheetOpen.value = true;
}
function onScanVariantPick(variantId, qty) {
    addToCart(scanVariantProduct.value.id, null, { productVariantId: variantId, qty });
    scanVariantSheetOpen.value = false;
    maybeAutoOpenCheckout();
}

/**
 * Khaled: every successful scan should land the cashier on checkout, not
 * just the first one — tried gating this to a single-item cart so a
 * multi-item sale wouldn't get interrupted, but in practice that just
 * left the camera running after item 2+ with no visible feedback, forcing
 * a manual back/close every time. So this now always closes the scanner
 * and opens checkout, for every scan-triggered add. Called only from
 * scan-triggered adds (never a tap on the product grid), since that's the
 * only flow this was asked for.
 *
 * Also closes the scanner: #scanwrap is a full-screen, opaque, higher
 * z-index overlay than the cart Sheet (70 vs 60), so leaving the camera
 * running on top would make the checkout sheet open invisibly behind it —
 * the cashier would see no change at all. Closing it here is what actually
 * surfaces checkout. Scanning the next item is the "📷 স্ক্যান করুন" button
 * inside the checkout sheet (re-opens the camera on top; this same
 * function closes it again and brings checkout back once that item's added).
 */
function maybeAutoOpenCheckout() {
    closeScanner();
    cartOpen.value = true;
}

/**
 * docs/ARTICLE_SERIES_PLAN.md §9 — a scanned COLOR-level barcode (tier 2):
 * exactly one in-stock size for that color adds straight to cart, same
 * spirit as an exact (tier 1) scan; more than one opens the picker
 * pre-filtered to just that color, never the full "every color" one.
 */
function openScanColorPicker(product, color, onFeedback) {
    const sizesInStock = (product.variants || []).filter((v) => v.color === color && Number(v.stock) > 0);
    if (sizesInStock.length === 1) {
        const v = sizesInStock[0];
        addToCart(product.id, null, { productVariantId: v.id });
        onFeedback?.('✅ ' + product.name + ' (' + variantLabel(v) + ')');
        maybeAutoOpenCheckout();
        return;
    }
    closeScanner();
    scanVariantProduct.value = product;
    scanVariantOnlyColor.value = color;
    scanVariantSheetOpen.value = true;
}

/** A cart line is either a base sale, a pack-unit line, or a variant line — never a mix, mirrors PosController::checkout. */
async function addToCart(productId, productUnitId = null, { silent, productVariantId = null, qty = 1, productSourceId = null } = {}) {
    if (!productId) return;
    const product = props.products.find((p) => p.id === productId);
    if (!product) return;

    if (productVariantId) {
        const variant = variantOf(product, productVariantId);
        if (!variant) return;
        const alreadyInCart = cart.value.reduce((s, l) => s + (l.product_variant_id === productVariantId ? l.qty : 0), 0);
        let oversold = false;
        if (variant.stock < alreadyInCart + qty) {
            // Baby Park/Seaman: "stock na thakleo sell korar bebosta" — owner,
            // or a cashier with the explicit 'oversell' permission; never for
            // a silent/scan-triggered add (no modal mid-scan), and the server
            // independently re-checks the permission regardless (see
            // CheckoutRequest/PosController::checkout's own comments)
            if (silent || !hasPerm('oversell') || !(await confirmAsync(t('pos.oversellConfirm')))) {
                if (!silent) toast('❌ ' + t('pos.notEnoughStock') + ' ' + product.name + ' (' + variantLabel(variant) + ')');
                return;
            }
            oversold = true;
        }

        // Part 1 (source_lines) — a specific scanned/picked lot is its OWN
        // cart line, never merged into a plain (no-lot) line of the same
        // variant: the server resolves/prices/depletes per lot, so two
        // different lots must stay two different checkout lines. A second
        // scan of the SAME lot still just bumps its own qty, as before.
        const line = cart.value.find((l) => l.product_variant_id === productVariantId && (l.product_source_id || null) === (productSourceId || null));
        if (line) { line.qty += qty; if (oversold) line.allow_oversell = true; }
        else cart.value.push({ product_id: productId, product_unit_id: null, product_variant_id: productVariantId, product_source_id: productSourceId, qty, discount: 0, imei: '', allow_oversell: oversold });

        if (!silent) toast((oversold ? t('pos.oversellSold') : '✅') + ' ' + product.name + ' (' + variantLabel(variant) + ') ' + (oversold ? '' : t('pos.added')));
        return;
    }

    const { label, factor } = unitOf(product, productUnitId);
    const alreadyInCartBase = cart.value.reduce((s, l) => s + (!l.product_variant_id && l.product_id === productId ? l.qty * unitOf(product, l.product_unit_id).factor : 0), 0);
    let oversoldBase = false;
    if (product.stock <= alreadyInCartBase + factor - 1) {
        if (silent || !hasPerm('oversell') || !(await confirmAsync(t('pos.oversellConfirm')))) {
            if (!silent) toast('❌ ' + t('pos.notEnoughStock') + ' ' + product.name);
            return;
        }
        oversoldBase = true;
    }

    const line = cart.value.find((l) => l.product_id === productId && l.product_unit_id === productUnitId && !l.product_variant_id);
    if (line) { line.qty++; if (oversoldBase) line.allow_oversell = true; }
    else cart.value.push({ product_id: productId, product_unit_id: productUnitId, product_variant_id: null, qty: 1, discount: 0, imei: '', allow_oversell: oversoldBase });

    if (!silent) toast((oversoldBase ? t('pos.oversellSold') : '✅') + ' ' + product.name + (label ? ` (${label})` : '') + (oversoldBase ? '' : ' ' + t('pos.added')));
}

function inc(line, d) {
    const per = shoeQuick.value ? perPieceDiscount(line) : 0;
    line.qty += d;
    if (shoeQuick.value && line.qty > 0) line.discount = Math.round(per * line.qty * 100) / 100; // shoe shop: the discount is per PAIR, so it follows the quantity
    if (line.qty <= 0) cart.value = cart.value.filter((l) => l !== line);
}
// reported: the only way to drop a line was decrementing it to zero one tap
// at a time — painful for a line with a large qty. One explicit "✕" button.
function removeLine(line) {
    cart.value = cart.value.filter((l) => l !== line);
}
// reported: a cart line's quantity could only be nudged one tap at a time
// (+/- buttons) — no way to type a number directly, painful for a large
// quantity like 50. Typing is only for non-weighed lines; a weighed line's
// own fractional entry already has a dedicated sheet (see openWeightEntry).
function setQty(line, value) {
    const n = Math.floor(Number(value)) || 0;
    if (n <= 0) { cart.value = cart.value.filter((l) => l !== line); return; }
    const per = shoeQuick.value ? perPieceDiscount(line) : 0;
    line.qty = n;
    if (shoeQuick.value) line.discount = Math.round(per * n * 100) / 100;
}

// --- weight/volume quick-entry — a loose product's base-unit line is a
// decimal kg/litre qty, so a plain ±1 stepper makes no sense; tapping the
// card (or its qty) instead opens this sheet to type/pick an exact weight ---
function isWeighedLine(l) {
    return !l.product_variant_id && !l.product_unit_id && !!productOf(l.product_id)?.sold_by_weight;
}
// small-unit label + how many of it make one base unit — kg/litre split
// into thousandths (g/ml), meter splits into hundredths (cm); every
// small-unit/big-unit conversion below goes through weightDivisor() so a
// new weight_unit only needs an entry here, not a hunt through every /1000.
function weightDivisor(p) {
    return p.weight_unit === 'meter' ? 100 : 1000;
}
function weightSmallUnit(p) {
    if (p.weight_unit === 'litre') return 'ml';
    if (p.weight_unit === 'meter') return 'cm';
    return 'g';
}
function weightBigUnit(p) {
    if (p.weight_unit === 'litre') return t('stock.unitLitre');
    if (p.weight_unit === 'meter') return t('stock.unitMeter');
    return t('stock.unitKg');
}
/** e.g. 0.25 kg → "250 g", 1.5 kg → "1.5 kg" — the small unit for anything under 1 base unit, otherwise the base unit, never both */
function formatWeightQty(p, qty) {
    const n = Number(qty);
    const divisor = weightDivisor(p);
    if (n < 1) return `${Math.round(n * divisor)} ${weightSmallUnit(p)}`;
    return `${Math.round(n * divisor) / divisor} ${weightBigUnit(p)}`;
}

// low-stock warning between "plenty" and "out" — a cashier restocking
// decisions benefit from seeing this before it actually runs out, not just
// a bare "out of stock" after the fact. Uses the product's own owner-set
// reorder_point when configured, same threshold Product::isLow() uses
// server-side otherwise (kept in sync deliberately, not re-derived oddly).
function stockLevel(p) {
    const stock = Number(p.stock);
    if (stock <= 0) return 'out';
    const threshold = Number(p.reorder_point) > 0 ? Number(p.reorder_point) : 6;
    return stock <= threshold ? 'low' : 'ok';
}

// same idea as stockLevel(), but per color/size — a shirt can look fine in
// total while one specific size is about to run out, which the product-level
// number alone would hide
function variantStockLevel(v) {
    const stock = Number(v.stock);
    if (stock <= 0) return 'out';
    const threshold = Number(v.reorder_point) > 0 ? Number(v.reorder_point) : 6;
    return stock <= threshold ? 'low' : 'ok';
}

// A variant product's card only ever showed its own base `price` — never a
// range, even when sizes/colors actually cost different amounts (see
// docs/FIX_PLAN.md's "price/stock missing during order/sale" fix, and
// support/productDisplay.js for the shared, unit-tested numeric logic).
// Mirrors the existing "only show a variant's own price when it differs"
// rule already used one level down, at the pill itself.
function variantPriceRange(p) {
    const { min, max } = variantPriceBounds(p);
    return min === max ? money(min) : `${money(min)}–${money(max)}`;
}

const weightSheet = ref(false);
const weightProduct = ref(null);
const weightEntryUnit = ref('g'); // small or big unit string, matches the product's weight_unit (see weightSmallUnit/weightBigUnit)
const weightValue = ref('');
// small-unit preset values — kg/litre present in grams/ml, meter in cm;
// weightPresets() picks the right list for the open product's weight_unit
const WEIGHT_PRESETS_G = [100, 250, 500, 1000, 2000];
const WEIGHT_PRESETS_CM = [25, 50, 100, 200, 500];
function weightPresets(p) {
    return p?.weight_unit === 'meter' ? WEIGHT_PRESETS_CM : WEIGHT_PRESETS_G;
}

function openWeightEntry(p) {
    if (p.stock <= 0) return;
    weightProduct.value = p;
    weightEntryUnit.value = weightSmallUnit(p);
    const existing = cart.value.find((l) => l.product_id === p.id && !l.product_variant_id && !l.product_unit_id);
    weightValue.value = existing ? String(Math.round(Number(existing.qty) * weightDivisor(p))) : '';
    weightSheet.value = true;
}
function pickWeightPreset(smallUnitValue) {
    weightEntryUnit.value = weightSmallUnit(weightProduct.value);
    weightValue.value = String(smallUnitValue);
}
function toggleWeightEntryUnit() {
    const p = weightProduct.value;
    const divisor = weightDivisor(p);
    const n = Number(weightValue.value) || 0;
    const isSmall = weightEntryUnit.value === weightSmallUnit(p);
    weightEntryUnit.value = isSmall ? p.weight_unit : weightSmallUnit(p);
    weightValue.value = n ? String(isSmall ? n / divisor : Math.round(n * divisor)) : '';
}
function confirmWeightEntry() {
    const p = weightProduct.value;
    const raw = Number(weightValue.value);
    if (!raw || raw <= 0) return;
    const qty = weightEntryUnit.value === weightSmallUnit(p) ? raw / weightDivisor(p) : raw;

    if (Number(p.stock) < qty) {
        toast('❌ ' + t('pos.notEnoughStock') + ' ' + p.name + ` (${t('stock.currentStock')} ${formatWeightQty(p, p.stock)})`);
        return;
    }

    const line = cart.value.find((l) => l.product_id === p.id && !l.product_variant_id && !l.product_unit_id);
    if (line) line.qty = qty;
    else cart.value.push({ product_id: p.id, product_unit_id: null, product_variant_id: null, qty, discount: 0, imei: '' });

    weightSheet.value = false;
    toast('✅ ' + p.name + ' ' + t('pos.added'));
}
function removeWeightLine() {
    const p = weightProduct.value;
    cart.value = cart.value.filter((l) => !(l.product_id === p.id && !l.product_variant_id && !l.product_unit_id));
    weightSheet.value = false;
}

const cartCount = computed(() => cart.value.reduce((s, l) => s + l.qty, 0));

function productOf(id) {
    return props.products.find((p) => p.id === id);
}

/** In-stock IMEIs for a product, minus whichever ones other cart lines have
    already picked — so two lines of the same model can never both point at
    the same physical unit before checkout even runs the server-side check. */
function availableImeis(l) {
    const p = productOf(l.product_id);
    const taken = new Set(cart.value.filter((line) => line !== l && line.product_id === l.product_id && line.imei).map((line) => line.imei));
    return (p?.serials || []).filter((s) => s.imei === l.imei || !taken.has(s.imei));
}

/** Warranty tracking already existed in the data model (ProductSerial.warranty_expiry) but was never
    surfaced anywhere in POS — a cashier had no way to tell a customer "this one still has 6 months left"
    at the counter. Shown once the typed/picked IMEI matches a tracked unit. */
function imeiWarranty(l) {
    if (!l.imei) return null;
    const p = productOf(l.product_id);
    const serial = (p?.serials || []).find((s) => s.imei === l.imei);
    // the model's `date` cast serializes to a full ISO datetime — only the
    // date part is meaningful here
    return serial?.warranty_expiry?.slice(0, 10) || null;
}

/** raw line total before this line's own discount is taken off — mirrors PosController::performCheckout's own price resolution exactly, including the wholesale-price-on-the-base-line-only rule, so what the cashier sees here always matches what the server actually charges */
function lineRaw(l) {
    const list = listRaw(l);
    // shoe_free_price: a sold amount typed above the price is what this line charges (the server applies the same rule)
    if (freePrice.value && Number(l.sell_price) * l.qty > list) return Number(l.sell_price) * l.qty;
    return list;
}
function listRaw(l) {
    const p = productOf(l.product_id);
    if (!p) return 0;
    if (l.product_variant_id) {
        const v = variantOf(p, l.product_variant_id);
        return (v ? Number(v.price ?? p.price) : p.price) * l.qty;
    }
    if (!l.product_unit_id && saleType.value === 'wholesale' && p.wholesale_price != null) {
        return Number(p.wholesale_price) * l.qty;
    }
    return unitOf(p, l.product_unit_id).price * l.qty;
}

/** what this line actually contributes to the bill, after its own discount */
function lineTotal(l) {
    return Math.max(0, lineRaw(l) - (l.discount || 0));
}

// Khaled live: "same product hole ekta te 50 tk discount dile 2 ta te 100
// auto count hobe" — l.discount itself stays exactly what it always was (the
// flat total taka off THIS line — checkout, billing preview, the gateway
// payload, every server-side rule stays byte-identical), but the box is now
// a PER-PIECE entry: typing 50 on a qty-2 line sets the real flat total to
// 100, and the box always re-displays 50 (derived by dividing back), so it
// never drifts or double-multiplies on a second edit. The same per-piece
// figure also spreads to any OTHER cart line of this same product (a
// different size/color/pack, each with its own qty) the instant it's typed,
// the common case for Seaman/Baby Park's multi-size sales. A product sold
// alone (the overwhelming majority of carts) has no sibling to spread to —
// zero behavior change there.
function perPieceDiscount(l) {
    return l.qty > 0 ? (Number(l.discount) || 0) / l.qty : (Number(l.discount) || 0);
}
function setPerPieceDiscount(l, value) {
    const perUnit = Number(value) || 0;
    l.discount = Math.round(perUnit * l.qty * 100) / 100;
    cart.value.forEach((other) => {
        if (other !== l && other.product_id === l.product_id) {
            other.discount = Math.round(perUnit * other.qty * 100) / 100;
        }
    });
}

// New Valance (shoe_quick): the cashier types what the customer actually paid per pair; the discount is MRP minus that, saved as the normal line discount.
function mrpPer(l) { return l.qty > 0 ? listRaw(l) / l.qty : 0; }
function abovePer(l) { return l.qty > 0 ? Math.round((lineRaw(l) - listRaw(l)) / l.qty * 100) / 100 : 0; }
function soldPer(l) { return abovePer(l) > 0 ? Number(l.sell_price) : soldFromLineDiscount(mrpPer(l), l.discount, l.qty); }
function setSellAbove(l, price) {
    // like the discount, one price for every size of the same article in this bill
    cart.value.forEach((other) => { if (other === l || other.product_id === l.product_id) other.sell_price = price; });
}
function stepSold(l, d) {
    if (freePrice.value) { setSold(l, soldPer(l) + d); return; }
    setPerPieceDiscount(l, mrpPer(l) - clampSold(mrpPer(l), soldPer(l) + d)); // ± buttons never go past the price, so they never need a confirmation
}
async function setSold(l, value, el = null) {
    const mrp = mrpPer(l);
    let sold = value === '' || value == null ? mrp : Number(value);
    if (!Number.isFinite(sold)) sold = mrp;
    if (freePrice.value) {
        sold = Math.min(99999999, Math.max(0, Math.round(sold * 100) / 100));
        if (isAboveMrp(mrp, sold)) {
            setSellAbove(l, sold);
            setPerPieceDiscount(l, 0);
            if (el) el.value = soldPer(l);
            return;
        }
        if (l.sell_price != null) setSellAbove(l, null);
    }
    if (isAboveMrp(mrp, sold)) {
        const ok = await confirmAsync(t('shoe.pos.aboveMrp', { mrp: money(mrp), sold: money(sold) }));
        if (ok) toast(t('shoe.pos.aboveMrpKept'));
        sold = ok ? mrp : soldPer(l); // yes -> sold at the price; no -> back to what it was
    }
    setPerPieceDiscount(l, mrp - clampSold(mrp, sold));
    if (el) el.value = soldPer(l); // show the value that was really kept
}

const subtotal = computed(() => cart.value.reduce((s, l) => s + lineTotal(l), 0));
// Reported bug: a coupon code's (or redeemed loyalty points') discount was
// never reflected here — only the manual overall discount was — so this
// displayed (and tendered) a higher total than the server's real, lower,
// post-coupon total, tripping checkout's own "payment exceeds total" guard.
// billingPreview (see refreshBillingPreview() below) asks the server for
// the real figures whenever a coupon/redeem is active, using the exact same
// pricing logic checkout() itself runs — so these can never drift from what
// checkout actually charges. Falls back to the plain client-only math
// (unchanged from before) whenever neither is active, so the common no-
// coupon sale needs no network round trip at all.
const billingPreview = ref(null);
const effectiveDiscount = computed(() => {
    if (payMode.value === 'complimentary') return subtotal.value;
    if (billingPreview.value) return billingPreview.value.discount;
    return discount.value || 0;
});
// Display-only breakdown for the checkout sheet: `subtotal` above is
// already net of each line's own discount (that's what the checkout math
// needs), so showing it next to "Discount: -৳0" whenever only per-line
// discounts were used — never touching the separate overall-discount
// field — made it look like nothing had been discounted at all, even
// with ৳10 of line discounts actually applied (reported with a
// screenshot). These two are for display only; `total` below is
// unchanged and still matches the server's math exactly.
const grossSubtotal = computed(() => cart.value.reduce((s, l) => s + lineRaw(l), 0));
const totalDiscount = computed(() => (grossSubtotal.value - subtotal.value) + effectiveDiscount.value);
// mirrors the server's own PosController::checkout() math exactly — service
// charge is additive on top of the discounted subtotal, unlike VAT (which is
// backed out of an already-inclusive price and shown separately, never added)
const serviceCharge = computed(() => {
    if (payMode.value !== 'complimentary' && billingPreview.value) return billingPreview.value.service_charge;
    const rate = shop.value?.service_charge_rate;
    if (rate === null || rate === undefined) return 0;
    return Math.round(Math.max(0, subtotal.value - effectiveDiscount.value) * Number(rate) / 100 * 100) / 100;
});
const total = computed(() => {
    if (payMode.value !== 'complimentary' && billingPreview.value) return billingPreview.value.total;
    return Math.max(0, subtotal.value - effectiveDiscount.value) + serviceCharge.value;
});

// Debounced server round-trip for the coupon/redeem-points case only (see
// effectiveDiscount's comment above) — reuses buildCheckoutPayload() so the
// preview always prices the EXACT same cart/discount/coupon/redeem state
// checkout() would.
function billingPreviewNeeded() {
    return cart.value.length > 0 && !!(couponCode.value.trim() || Number(redeemPoints.value) > 0);
}
let billingPreviewTimer = null;
async function refreshBillingPreview() {
    if (!billingPreviewNeeded()) { billingPreview.value = null; return; }
    try {
        const res = await fetch(route('app.pos.billingPreview'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify(buildCheckoutPayload()),
        });
        billingPreview.value = res.ok ? await res.json() : null;
    } catch (e) {
        // offline/unreachable — fall back to the plain client-only math
        // above rather than blocking; the real checkout (online or queued
        // offline) still re-validates for real at that point
        billingPreview.value = null;
    }
}
watch([cart, discount, couponCode, redeemPoints, customerPhone, payMode, saleType], () => {
    clearTimeout(billingPreviewTimer);
    if (!billingPreviewNeeded()) { billingPreview.value = null; return; }
    billingPreviewTimer = setTimeout(refreshBillingPreview, 400);
}, { deep: true });

// Reported gap: a combo BOGO ("buy 1 burger get 1 drink free") silently did
// nothing unless the cashier already knew to add the free item themselves
// — see PromotionEngine::suggestMissingBogoItems()'s own docblock for why
// this only ever suggests a DIFFERENT reward product, never "add more of
// what you're already buying". One-tap add, not continuous auto-insertion,
// so it can never fight a cashier who removes the suggested item on purpose.
const bogoSuggestions = ref([]);
let bogoSuggestionsTimer = null;
async function refreshBogoSuggestions() {
    if (!hasPromotions.value || !cart.value.length) { bogoSuggestions.value = []; return; }
    try {
        const res = await fetch(route('app.pos.bogoSuggestions'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify({ items: cart.value.map((l) => ({ product_id: l.product_id, product_unit_id: l.product_unit_id, product_variant_id: l.product_variant_id, qty: l.qty })) }),
        });
        bogoSuggestions.value = res.ok ? (await res.json()).suggestions || [] : [];
    } catch (e) {
        bogoSuggestions.value = [];
    }
}
watch(cart, () => {
    clearTimeout(bogoSuggestionsTimer);
    if (!hasPromotions.value || !cart.value.length) { bogoSuggestions.value = []; return; }
    bogoSuggestionsTimer = setTimeout(refreshBogoSuggestions, 400);
}, { deep: true });
function addBogoSuggestion(s) {
    for (let i = 0; i < s.missing_qty; i++) addToCart(s.product_id, null, { silent: true });
    toast('🎁 ' + s.product_emoji + ' ' + s.product_name + ' ' + t('pos.added'));
}

// Split mode: cashier types how much came in via each method; whatever's
// left of the total is shown live as due (server enforces the same math —
// this is just so the cashier sees it before tapping checkout).
const splitTendered = computed(() => payMethods.value.reduce((s, m) => s + (Number(splitAmounts.value[m]) || 0), 0));
const splitRemainder = computed(() => Math.max(0, Math.round((total.value - splitTendered.value) * 100) / 100));

// Prefill cash with the current total when entering split mode, and KEEP
// it tracking the total (e.g. the overall discount changing after the
// fact) as long as the cashier hasn't actually typed into that field
// themselves — reported: changing the discount after opening split mode
// left cash showing the pre-discount amount, since this used to be a
// one-time copy only applied at the moment split mode was toggled on.
// Clears on exit so a stale amount doesn't resurface next time it's
// toggled on.
const splitCashAutofilled = ref(false);
function toggleSplitMode() {
    splitMode.value = !splitMode.value;
    if (splitMode.value) {
        splitAmounts.value = { ...emptySplit(), cash: total.value || '' };
        splitCashAutofilled.value = true;
    } else {
        splitAmounts.value = emptySplit();
        splitCashAutofilled.value = false;
    }
}
watch(total, (newTotal) => {
    if (splitMode.value && splitCashAutofilled.value) {
        splitAmounts.value.cash = newTotal || '';
    }
});
function onSplitCashInput() {
    splitCashAutofilled.value = false;
}

// Advance booking (feature advance_booking): the advance is the ONLY tender, whatever is left of the bill stays on the customer's name.
const bookingMode = ref(false);
const bookingAdvance = ref('');
const bookingMethod = ref('cash');
const bookingDate = ref('');
const bookingBalance = computed(() => Math.max(0, Math.round((total.value - (Number(bookingAdvance.value) || 0)) * 100) / 100));
const bookingReady = computed(() => (Number(bookingAdvance.value) || 0) > 0 && bookingBalance.value > 0 && !!customerPhone.value.trim());
function cancelBooking() { bookingMode.value = false; bookingAdvance.value = ''; bookingDate.value = ''; }

function buildPayments() {
    if (bookingMode.value) {
        const adv = Math.min(Number(bookingAdvance.value) || 0, total.value);
        return adv > 0 ? [{ method: bookingMethod.value, amount: adv }] : [];
    }
    if (splitMode.value) {
        return payMethods.value
            .filter((m) => Number(splitAmounts.value[m]) > 0)
            .map((m) => ({ method: m, amount: Number(splitAmounts.value[m]) }));
    }
    if (payMode.value === 'credit' || payMode.value === 'complimentary') return [];
    // a discount that fully covers the subtotal legitimately zeroes the
    // total (e.g. a 100%-off promo, or a typo'd discount) — there's nothing
    // left to actually tender, so this must not send a {amount: 0} payment
    // line: the server rejects that (CheckoutRequest requires min:0.01),
    // surfacing as a raw, untranslated validation message instead of the
    // sale just completing the way a complimentary one does.
    if (total.value <= 0) return [];
    return [{ method: payMode.value, amount: total.value }];
}

// See docs/FIX_PLAN.md's pending-sales-sheet fix — the exact rule
// PosController::performCheckout() enforces (dueRemainder > 0 needs a
// customer), computed from the same buildPayments() tender sum rather
// than re-derived separately, so it can never drift from what the
// server will actually check. complimentary bypasses it exactly like
// buildPayments() already does (nothing is ever tendered OR owed on a
// free sale).
function dueNeedsCustomerPhone() {
    if (payMode.value === 'complimentary') return false;
    if (selectedParty.value) return false; // resolved by id, not phone — see its own comment
    const tendered = buildPayments().reduce((sum, p) => sum + p.amount, 0);
    const due = Math.max(0, Math.round((total.value - tendered) * 100) / 100);

    return due > 0 && !customerPhone.value.trim();
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

// Baby Park/Seaman: "product na thakleo product sell korar bebosta koro" —
// sell a one-off item that isn't in the catalog yet by typing its
// name/price here. Creates a REAL product (server-side,
// PosController::quickItem) with stock set to exactly the qty being sold,
// then drops straight into the normal addToCart()/checkout path.
const quickItemOpen = ref(false);
const quickItemForm = ref({ name: '', price: '', qty: 1 });
const quickItemSubmitting = ref(false);
function openQuickItem() {
    quickItemForm.value = { name: q.value || '', price: '', qty: 1 };
    quickItemOpen.value = true;
}
async function submitQuickItem() {
    const name = quickItemForm.value.name.trim();
    const price = Number(quickItemForm.value.price);
    const qty = Number(quickItemForm.value.qty) || 1;
    if (!name || !(price >= 0)) {
        toast('❌ ' + t('pos.quickItemName') + ' / ' + t('pos.quickItemPrice'));
        return;
    }
    quickItemSubmitting.value = true;
    try {
        const res = await fetchWithSessionRetry(route('app.pos.quickItem'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify({ name, price, qty }),
        });
        const data = await res.json();
        if (!res.ok) {
            toast('❌ ' + (data.message || Object.values(data.errors || {})[0]?.[0] || t('pos.checkoutError')));
            return;
        }
        props.products.push(data.product);
        addToCart(data.product.id);
        quickItemOpen.value = false;
    } catch (e) {
        toast('❌ ' + t('pos.checkoutError'));
    } finally {
        quickItemSubmitting.value = false;
    }
}

// Diagnostic-only snapshot of a cart line's product/variant/unit (never
// used for pricing/stock — the server always resolves those itself).
// Exists so a product that can't be resolved by id at sync time (the
// offline-sync "product not found" bug — see docs/FIX_PLAN.md) can still
// be NAMED in the error, and so the resolution UI (AppLayout.vue's failed
// queue sheet) has something to show the cashier besides a bare number.
function lineSnapshot(l) {
    const p = props.products.find((pp) => pp.id === l.product_id);
    const variant = p?.variants?.find((v) => v.id === l.product_variant_id);
    const unit = p?.productUnits?.find((u) => u.id === l.product_unit_id);
    return {
        product_name: p?.name || '',
        product_barcode: p?.barcode || '',
        variant_label: variant ? [variant.size, variant.color].filter(Boolean).join(' / ') : '',
        unit_label: unit?.unit?.name || '',
        // Display-only — the real price is always resolved server-side at
        // actual sync time (checkout never trusts a client-sent price).
        // This is just what the price LOOKED like when the cart was built,
        // so a stuck/failed bill's own resolution screen (AppLayout.vue)
        // can show the cashier what was actually being sold/charged,
        // instead of just a bare product name with no amounts at all.
        unit_price: unit?.price ?? variant?.price ?? p?.price ?? null,
    };
}

function buildCheckoutPayload() {
    return {
        // see checkoutUuid()'s own comment — stable across retries of this
        // same cart so the server can recognize a replay (see
        // PosController::performCheckout()) instead of double-selling.
        client_uuid: checkoutUuid(),
        // Which shop this cart was actually built under, captured now (not
        // read again at sync time, which could be a different shop's
        // session — see docs/FIX_PLAN.md's offline-sync fix).
        shop_id: shop.value?.id ?? null,
        shop_name: shop.value?.name ?? null,
        items: cart.value.map((l) => ({ product_id: l.product_id, product_unit_id: l.product_unit_id, product_variant_id: l.product_variant_id, product_source_id: l.product_source_id || null, qty: l.qty, discount: l.discount || 0, imei: l.imei || '', allow_oversell: l.allow_oversell || false, ...(freePrice.value && Number(l.sell_price) > 0 ? { sell_price: Number(l.sell_price) } : {}), ...lineSnapshot(l) })),
        discount: discount.value || 0,
        complimentary: payMode.value === 'complimentary',
        coupon_code: couponCode.value || '',
        redeem_points: redeemPoints.value || 0,
        quotation_id: quotationId.value,
        payments: buildPayments(),
        customer_id: selectedParty.value?.id || null,
        customer_phone: customerPhone.value,
        customer_name: selectedParty.value?.name || customerName.value,
        prescription_note: cartNeedsPrescription.value ? prescriptionNote.value : '',
        sale_type: saleType.value,
        ...(bookingMode.value ? { booking: true, booking_date: bookingDate.value || null } : {}),
        // shoe shop, missed-sale entry only: the day/time it really happened (the server books the sale on it)
        ...(lateMode.value && soldAt.value ? { sold_at: soldAt.value.replace('T', ' ') } : {}),
    };
}

function resetCartAfterCheckout() {
    pendingCheckoutUuid = null;
    cart.value = [];
    discount.value = 0;
    couponCode.value = '';
    redeemPoints.value = '';
    quotationId.value = null;
    customerPhone.value = '';
    customerName.value = '';
    lastAutoFilledName = null;
    customerLookup.value = null;
    nameSearchResults.value = [];
    sellToParty.value = false;
    selectedParty.value = null;
    partyQuery.value = '';
    partyResults.value = [];
    billingPreview.value = null;
    bogoSuggestions.value = [];
    showCustomerInfo.value = false;
    splitMode.value = false;
    splitAmounts.value = emptySplit();
    saleType.value = 'retail';
    prescriptionNote.value = '';
    prescriptionConfirmed.value = false;
    cancelBooking();
    cartOpen.value = false;
}

// The checkout endpoint returns JSON (not an Inertia response), so use fetch
// directly to get the sale/receipt payload back without a full page visit.
async function submitCheckout() {
    if (!cart.value.length || submitting.value) return;
    // active gate, not just an advisory field — see cartNeedsPrescription's
    // comment. The checkout button is already disabled for this same
    // reason (see the template), this is the defense-in-depth copy for any
    // other way submitCheckout() could fire (e.g. a keyboard Enter).
    if (cartNeedsPrescription.value && !prescriptionConfirmed.value) {
        errorMsg.value = t('pos.prescriptionConfirmRequired');
        return;
    }
    if (lateMode.value && !soldAt.value) { // shoe shop, missed-sale entry: the day must be chosen on purpose, never guessed
        errorMsg.value = t('shoe.late.when');
        return;
    }
    // Same "বাকি রাখতে হলে কাস্টমারের ফোন নম্বর দিন" rule PosController::
    // performCheckout() enforces server-side — checked here too so a
    // credit sale with real due and no phone never even reaches the
    // offline queue (see docs/FIX_PLAN.md's pending-sales-sheet fix): it
    // used to only fail at sync time, with no way to fix it from there.
    if (noDue.value && splitMode.value && splitRemainder.value > 0) {
        errorMsg.value = t('pos.payInFull') + ': ' + money(splitRemainder.value);
        return;
    }
    if (dueNeedsCustomerPhone()) {
        errorMsg.value = t('pos.splitNeedsPhone');
        return;
    }
    // Khaled: checkout fired on a single tap, so a stray tap completed a
    // real sale — one explicit yes/no (with the amount) before anything
    // is sent. A real logged bug on a live clothing demo shop (0 sales
    // ever going through, "বিল আসছে না" with no visible error) traced to
    // window.confirm() here: a native blocking dialog is known to get
    // silently auto-dismissed (returns false, exactly like tapping
    // Cancel, with nothing to show for it) inside some Android WebView/
    // PWA/"add to home screen" contexts — precisely the shop-floor setup
    // this app is used in. An in-app Sheet (checkoutConfirmOpen below)
    // can never be suppressed that way, and matches how every other
    // confirmation in this app already looks.
    // Sheet.vue's #sheet/#scrim ids aren't scoped per-instance, so two
    // Sheets open at once (this one + the cart) create duplicate DOM nodes
    // and the top one's clicks can land on the wrong element. Close the
    // cart first, same as every other Sheet-to-Sheet transition in this
    // file (e.g. resetCartAfterCheckout -> receiptOpen).
    cartOpen.value = false;
    checkoutConfirmOpen.value = true;
}

async function proceedCheckout() {
    checkoutConfirmOpen.value = false;
    submitting.value = true;
    errorMsg.value = '';
    const payload = buildCheckoutPayload();

    try {
        // fetchWithSessionRetry: one safe, automatic retry if this hits a
        // 401 (see its own docblock) before ever telling a cashier mid-sale
        // that they're logged out over what was really just one transient
        // hiccup on this host.
        const res = await fetchWithSessionRetry(route('app.pos.checkout'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify(payload),
        });

        // Root-caused live (a diagnostic that briefly sat here caught the
        // actual raw response — full app-shell HTML at HTTP 200, not JSON):
        // this fetch got silently redirected to a normal page load instead
        // of hitting checkout() at all. `res.redirected`/`res.url` changing
        // is exactly how that shows up client-side, and it means the
        // session/CSRF state was stale the moment this fired — the cart
        // was never charged, so this is always safe to say plainly and
        // send the cashier to log back in, rather than trying (and
        // failing) to parse a login page as a sale.
        if (res.redirected || res.url !== route('app.pos.checkout')) {
            errorMsg.value = t('pos.sessionExpired');
            saveCartForRecovery();
            cartOpen.value = true;
            setTimeout(() => window.location.reload(), 2500);
            return;
        }

        let data;
        try {
            data = await res.json();
        } catch (parseErr) {
            // genuinely unexpected shape from a 200 same-URL response —
            // rare enough (everything explainable is handled above) that
            // this stays the conservative "we can't tell if it went
            // through" message rather than a blind retry.
            errorMsg.value = t('pos.checkoutUnclear');
            cartOpen.value = true;
            return;
        }

        if (!res.ok) {
            // 419 means the CSRF token baked into this long-open tab's meta
            // tag went stale (the session got regenerated at some point
            // without a full page reload ever refreshing it) — the cart was
            // never charged, and retrying with the same stale token would
            // just fail the same way again, so reload to pick up a fresh
            // one before the cashier's next attempt. This used to be caught
            // upstream by the res.redirected check above (the server
            // silently redirected instead of returning this 419 at all,
            // see that comment) — now that the server answers correctly,
            // handle it here where the real status code makes it certain.
            if (res.status === 419) {
                errorMsg.value = t('pos.sessionExpired');
                saveCartForRecovery();
                cartOpen.value = true;
                setTimeout(() => window.location.reload(), 2500);
                return;
            }
            errorMsg.value = data.message || Object.values(data.errors || {})[0]?.[0] || t('pos.checkoutError');
            cartOpen.value = true;
            return;
        }

        lastSale.value = data.sale;
        // The server already took these units off inside the sale's own
        // transaction — show that NOW, before the reload below confirms
        // it, instead of leaving the tiles on the pre-sale number until
        // the next poll (which the open receipt sheet suppresses: the
        // "stock only drops after WhatsApp" report). Both lists, since
        // 'search' mode tiles read searchResults; shared refs are only
        // counted once (see applySoldLines).
        applySoldLines([...props.products, ...searchResults.value], payload.items);
        resetCartAfterCheckout();
        receiptOpen.value = true;
        router.reload({ only: ['products'] });
    } catch (e) {
        // A real connectivity failure (fetch itself throwing, or
        // navigator.onLine already false) never loses the sale — it's
        // queued locally and replayed automatically once the connection
        // returns (see useOfflineSync), same as a cashier's paper backup
        // notebook, but self-syncing instead of needing manual re-entry.
        if (!navigator.onLine || e instanceof TypeError) {
            // Real gap (docs/FIX_PLAN.md): print/WhatsApp were entirely
            // missing after an offline sale — the cart just reset with a
            // toast and nothing else offered. Built BEFORE
            // resetCartAfterCheckout() clears the cart/customer/payment
            // refs this reads indirectly through `payload`. Mirrors the
            // online success path below (lastSale + receiptOpen), minus
            // the router.reload() — there's nothing to reload from offline.
            lastSale.value = buildOfflineSaleSnapshot(payload);
            await offlineSync.queueSale(payload, { userId: page.props.auth?.user?.id, userName: page.props.auth?.user?.name });
            // same optimistic decrement as the online path — the sale is
            // real (queued, will replay), so the tiles must not keep
            // showing units that are already sold; the catalogue reload
            // happens later, once useOfflineSync's flush succeeds
            applySoldLines([...props.products, ...searchResults.value], payload.items);
            resetCartAfterCheckout();
            receiptOpen.value = true;
            toast(t('pos.savedOffline'));
        } else {
            // A genuine fetch()-level failure that isn't a dropped
            // connection (a non-JSON response is handled separately above,
            // right where it's read, so the diagnostic there can see the
            // actual body). Deliberately NOT auto-retried, unlike a plain
            // read/reload elsewhere in the app — checkout isn't idempotent,
            // so blindly resubmitting risks double-selling if the first
            // attempt actually reached the server.
            errorMsg.value = t('pos.checkoutUnclear');
        }
    } finally {
        submitting.value = false;
    }
}

// --- pay via gateway (bring-your-own-key bKash/Nagad/SSLCommerz) — only
// shown when the shop has at least one active connection; falls back to
// the manual cash/bkash/nagad/credit buttons above otherwise ---
const gatewaySubmitting = ref(false);
async function payViaGateway(provider) {
    if (!cart.value.length || gatewaySubmitting.value) return;
    gatewaySubmitting.value = true;
    errorMsg.value = '';

    try {
        const res = await fetchWithSessionRetry(route('app.gatewayCheckout.initiate', provider), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify({
                items: cart.value.map((l) => ({ product_id: l.product_id, product_unit_id: l.product_unit_id, product_variant_id: l.product_variant_id, product_source_id: l.product_source_id || null, qty: l.qty, discount: l.discount || 0, imei: l.imei || '' })),
                discount: discount.value || 0,
                coupon_code: couponCode.value || '',
                redeem_points: redeemPoints.value || 0,
                quotation_id: quotationId.value,
                customer_phone: customerPhone.value,
                customer_name: customerName.value,
                prescription_note: cartNeedsPrescription.value ? prescriptionNote.value : '',
            }),
        });
        const data = await res.json();
        if (!res.ok || !data.redirect_url) {
            errorMsg.value = data.message || t('pos.checkoutError');
            return;
        }
        window.location.href = data.redirect_url; // leaves the app — the customer completes payment on the gateway's own page
    } catch (e) {
        errorMsg.value = t('pos.networkError');
    } finally {
        gatewaySubmitting.value = false;
    }
}

// after the gateway redirects the browser back (GatewayWebhookController::callback),
// the URL carries ?gateway_reference=...&gateway_status=... — poll our own
// status endpoint until the async IPN/webhook has actually finalized the
// sale, since the browser redirect and that confirmation don't always land
// in a guaranteed order
const gatewayPolling = ref(false);
async function pollGatewayStatus(reference) {
    gatewayPolling.value = true;
    for (let attempt = 0; attempt < 15; attempt++) {
        try {
            const res = await fetch(route('app.gatewayCheckout.status', reference), { headers: { Accept: 'application/json' } });
            const data = await res.json();
            if (data.status === 'completed') {
                toast('✅ ' + t('pos.billComplete'));
                router.reload({ only: ['products'] });
                gatewayPolling.value = false;
                return;
            }
            if (data.status === 'failed') {
                toast('❌ ' + t('pos.checkoutError'));
                gatewayPolling.value = false;
                return;
            }
        } catch (e) { /* keep retrying */ }
        await new Promise((resolve) => setTimeout(resolve, 2000));
    }
    gatewayPolling.value = false;
}
onMounted(() => {
    const params = new URLSearchParams(window.location.search);
    const reference = params.get('gateway_reference');
    if (reference) {
        pollGatewayStatus(reference);
        window.history.replaceState({}, '', window.location.pathname); // drop the query params so a refresh doesn't re-poll
    }
});

/** Parks the current cart server-side (e.g. this customer stepped away to grab something else) and clears the screen for the next one. */
function holdCart() {
    if (!cart.value.length) return;
    router.post(route('app.heldCarts.store'), {
        cart: cart.value,
        discount: discount.value || 0,
        customer_phone: customerPhone.value,
        customer_name: customerName.value,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            cart.value = [];
            discount.value = 0;
            customerPhone.value = '';
            customerName.value = '';
            lastAutoFilledName = null;
            customerLookup.value = null;
            cartOpen.value = false;
        },
    });
}

/** Loads a previously-held cart back into the active one — a plain fetch (not an Inertia visit) since it needs the JSON payload back, mirrors submitCheckout's own pattern. */
async function resumeHeldCart(id) {
    const res = await fetch(route('app.heldCarts.resume', id), {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': csrfToken(), 'Accept': 'application/json' },
    });
    if (!res.ok) return;
    const data = await res.json();

    cart.value = data.cart || [];
    discount.value = data.discount || 0;
    lastAutoFilledName = null; // this name came from the held cart itself, never treat it as our own stale auto-fill
    customerPhone.value = data.customer_phone || '';
    customerName.value = data.customer_name || '';
    heldSheet.value = false;
    cartOpen.value = true;
    router.reload({ only: ['heldCarts'] });
}

async function deleteHeldCart(id) {
    if (!(await confirmAsync(t('pos.deleteHeldConfirm')))) return;
    router.delete(route('app.heldCarts.destroy', id), { preserveScroll: true });
}

// Vue's template compiler only resolves a fixed allowlist of globals
// (Math, Date, JSON, ...) inline in `@click="..."` expressions — `window`
// isn't on that list, so `@click="window.print()"` compiles to
// `_ctx.window.print()`, and since the component has no `window` property
// that throws "Cannot read properties of undefined" silently (Vue logs it
// to the console but the click otherwise does nothing visible) instead of
// ever opening the print dialog. A real method sidesteps this entirely —
// `window` inside plain script code is just the normal global, no compiler
// rewriting involved.
function printMemo() {
    window.print();
}

// Phase 44 — Bluetooth receipt print via the Zaylotix Printer helper app
// (same pipeline as barcode labels; continuous paper so no gap handling)
const showBluetoothMemo = canBluetoothPrintMemo();
// the receipt is drawn as soon as it is on screen, so the tap only has to share (see useMemoBluetooth)
const {
    ready: btMemoReady, printing: btMemoPrinting, failed: btMemoFailed, status: btMemoStatus,
    prepare: prepareMemoBt, reset: resetMemoBt, print: printMemoBluetooth,
} = useMemoBluetooth({
    getEl: () => document.querySelector('#printable-memo .receipt-memo'),
    getPaper: () => shop.value?.memo_settings?.paper_width,
    getBarcode: () => lastSale.value?.id ? 'INV-' + lastSale.value.id : null,
});
watch([receiptOpen, lastSale], ([open, sale]) => { if (open && sale && showBluetoothMemo) prepareMemoBt(); else resetMemoBt(); });

// invoice barcode + rating QR are rendered by ReceiptMemo.vue itself now

// Mirrors ReceiptMemo.vue's printed memo field-for-field (same
// memo_settings toggles) — see Sales/Show.vue's identical function for the
// full reasoning on why this got this much longer than the old
// shop-name/items/total-only version.
const invoiceWhatsapp = useInvoiceWhatsapp();
function sendMemoWA() {
    const s = lastSale.value;
    if (!s) return;
    // wa.me itself needs a live connection to open (it's a real web page,
    // not something the service worker can serve) — attempting it offline
    // would just silently fail/open a blank tab. The composed message
    // isn't lost though: it's rebuilt from `s` (and for a queued sale,
    // ultimately from the same payload sitting in the offline queue) on
    // whatever LATER tap of this same button actually succeeds — nothing
    // extra needs to be "saved" separately for that to work.
    if (!navigator.onLine) {
        toast(t('pos.whatsappNeedsInternet'));
        return;
    }
    if (invoiceWhatsapp.send(s)) return;
    window.open(whatsAppUrlFor(s, buildReceiptWhatsAppText(shop.value, s, t)), '_blank');
}

// as soon as a full-looking phone number is typed, check if this customer
// already exists so their name (and outstanding due) shows automatically —
// saves re-typing the name for a repeat customer and avoids duplicate records
let lookupTimer = null;
// tracks the exact string WE last auto-filled (never a cashier's own typed
// name) — reported bug: editing the phone to a different existing customer
// left the previous customer's auto-filled name sitting in the field, which
// then got sent to checkout and silently overwrote that DIFFERENT, unrelated
// customer's real name server-side (PosController::performCheckout's
// "update name if it differs" logic trusted whatever was posted). A
// hand-typed name is never touched by this — only our own stale auto-fill is.
let lastAutoFilledName = null;
watch(customerPhone, (val) => {
    clearTimeout(lookupTimer);
    customerLookup.value = null;
    redeemPoints.value = '';
    if (isStaleAutoFill(customerName.value, lastAutoFilledName)) {
        customerName.value = '';
        lastAutoFilledName = null;
    }
    const phone = (val || '').trim();
    if (phone.length < 6) return;

    lookupTimer = setTimeout(async () => {
        try {
            const res = await fetch(route('app.customers.lookup') + '?phone=' + encodeURIComponent(phone), {
                headers: { Accept: 'application/json' },
            });
            const data = await res.json();
            customerLookup.value = data;
            if (data.found && !customerName.value.trim()) {
                customerName.value = data.name;
                lastAutoFilledName = data.name;
            }
            // wholesale customer groups (see docs/FIX_PLAN.md's Phase 30
            // design note, Part B) — a preset, not a lock: attaching a
            // standing wholesale customer flips the toggle for convenience,
            // but the cashier can still click back to retail for this one
            // sale same as always.
            if (data.found && data.is_wholesale && hasWholesalePricing.value) {
                saleType.value = 'wholesale';
            }
        } catch (e) { /* not critical to checkout — silently skip */ }
    }, 400);
});

// reported: a repeat customer could only be found by exact phone number —
// no way to recognize them by name (e.g. cashier doesn't have the phone
// handy, or the customer shares a household line). Only searches while no
// phone has been typed/resolved yet, so it never fights the phone-driven
// lookup above once a customer's already been picked.
const nameSearchResults = ref([]);
let nameSearchTimer = null;
watch(customerName, (val) => {
    clearTimeout(nameSearchTimer);
    if (customerPhone.value.trim() || isStaleAutoFill(val, lastAutoFilledName)) {
        nameSearchResults.value = [];
        return;
    }
    const q = (val || '').trim();
    if (q.length < 2) { nameSearchResults.value = []; return; }

    nameSearchTimer = setTimeout(async () => {
        try {
            const res = await fetch(route('app.customers.search') + '?q=' + encodeURIComponent(q), {
                headers: { Accept: 'application/json' },
            });
            const data = await res.json();
            nameSearchResults.value = data.results || [];
        } catch (e) { /* not critical to checkout — silently skip */ }
    }, 400);
});
function pickCustomerFromSearch(c) {
    nameSearchResults.value = [];
    customerPhone.value = c.phone || '';
    customerName.value = c.name;
    customerLookup.value = { found: true, name: c.name, due: Number(c.due), loyalty_points: c.loyalty_points, credit_limit: c.credit_limit };
    if (c.is_wholesale && hasWholesalePricing.value) {
        saleType.value = 'wholesale';
    }
}

/* ---------------- barcode scanner ---------------- */
const scannerOpen = ref(false);
const scanHint = ref('');
let html5Qrcode = null;
let lastScanCode = '';
let lastScanAt = 0;

// Khaled: scanning a 2nd item right after the auto-opened checkout
// (the "📷 স্ক্যান করুন" button) would just hang mid-scan forever. Root
// cause: maybeAutoOpenCheckout() fires closeScanner() without awaiting it
// (it has a sale to add to the cart and a sheet to open, it can't block
// on the camera teardown), and if the cashier tapped "scan more" quickly,
// openScanner() ran concurrently and reassigned the shared `html5Qrcode`
// variable to a brand-new instance WHILE the old close was still
// mid-`await html5Qrcode.stop()`. The close's later `html5Qrcode.clear();
// html5Qrcode = null;` then ran against that new instance instead — tearing
// down a camera session that had just started, with nothing left watching
// it to restart. This queue forces every open/close to run one at a time,
// in the order requested, so a "scan more" tap always waits for the
// previous close to fully finish before starting its own camera session.
let scannerTask = Promise.resolve();
function queueScannerOp(fn) {
    scannerTask = scannerTask.then(fn, fn);
    return scannerTask;
}

async function openScanner() {
    if (!canScan.value) {
        toast('❌ ' + t('pos.scannerDisabled'));
        return;
    }
    return queueScannerOp(doOpenScanner);
}

async function doOpenScanner() {
    scannerOpen.value = true;
    scanHint.value = t('pos.scanHintDefault');

    try {
        const { Html5Qrcode, Html5QrcodeSupportedFormats } = await loadScannerLibrary();
        html5Qrcode = new Html5Qrcode('reader', {
            verbose: false,
            formatsToSupport: scannerFormats(Html5QrcodeSupportedFormats),
        });
        await html5Qrcode.start(
            { facingMode: 'environment' },
            scannerOptions(scanBoxSize),
            onScanSuccess,
            () => {},
        );
    } catch (e) {
        toast('❌ ' + t(cameraErrorKey(e)), 8000);
        reportClientError(new Error('camera scanner failed: ' + ((e && (e.name || e.message)) || e)));
        await doCloseScanner();
    }
}

async function closeScanner() {
    return queueScannerOp(doCloseScanner);
}

async function doCloseScanner() {
    scannerOpen.value = false;
    const instance = html5Qrcode;
    html5Qrcode = null;
    if (instance) {
        try {
            await instance.stop();
            instance.clear();
        } catch (e) { /* already stopped */ }
    }
}

/**
 * Shared by the camera scanner and the hardware (keyboard-wedge) scanner —
 * both ultimately just produce a decoded barcode string, the lookup/add-to-
 * cart logic is identical either way. `onFeedback` lets each caller show
 * the result its own way (the camera overlay's scanHint text vs a toast for
 * a hardware scan, which has no overlay to show a hint in).
 */
async function handleBarcode(decodedText, onFeedback) {
    const now = Date.now();
    if (decodedText === lastScanCode && now - lastScanAt < 1500) return; // debounce repeat frames
    lastScanCode = decodedText;
    lastScanAt = now;

    if (navigator.vibrate) navigator.vibrate(40);

    // a receipt's own barcode (printed on every memo) encodes "INV-{sale id}"
    // — distinct from a product barcode, so it can be told apart before ever
    // reaching the product lookup below; scanning an old receipt just reopens it
    const invMatch = decodedText.trim().match(/^INV-(\d+)$/);
    if (invMatch) {
        closeScanner();
        router.visit(route('app.sales.show', invMatch[1]));
        return;
    }

    const code = decodedText.trim();

    // docs/ARTICLE_SERIES_PLAN.md §10 — a short printed-symbol code
    // (ZV{variantId}/ZC{colorBarcodeId}), decoupled from the full
    // descriptive text still printed on the label below it. Checked first
    // since it's the normal format a label prints going forward.
    const zv = code.match(/^ZV(\d+)$/);
    if (zv) {
        const vid = Number(zv[1]);
        for (const p of props.products) {
            const v = p.variants?.find((variant) => variant.id === vid);
            if (v) {
                addToCart(p.id, null, { productVariantId: v.id });
                onFeedback('✅ ' + p.name + ' (' + variantLabel(v) + ')');
                maybeAutoOpenCheckout();
                return;
            }
        }
    }
    // Part 1 (source_lines) — a lot's own printed sticker: scanning it IS
    // the choice (no picker needed), straight to that exact supplier/
    // brand lot at its own price/stock, server-revalidated at checkout.
    const zl = code.match(/^ZL(\d+)$/);
    if (zl) {
        const sid = Number(zl[1]);
        for (const p of props.products) {
            const v = p.variants?.find((variant) => variant.sources?.some((s) => s.id === sid));
            if (v) {
                addToCart(p.id, null, { productVariantId: v.id, productSourceId: sid });
                onFeedback('✅ ' + p.name + ' (' + variantLabel(v) + ')');
                maybeAutoOpenCheckout();
                return;
            }
            if (p.sources?.some((s) => s.id === sid)) {
                addToCart(p.id);
                onFeedback('✅ ' + p.name);
                maybeAutoOpenCheckout();
                return;
            }
        }
    }
    const zc = code.match(/^ZC(\d+)$/);
    if (zc) {
        const cid = Number(zc[1]);
        for (const p of props.products) {
            const cb = p.color_barcodes?.find((c) => c.id === cid);
            if (cb) {
                openScanColorPicker(p, cb.color, onFeedback);
                return;
            }
        }
    }

    // a variant's own barcode (e.g. printed for "নীল শার্ট M" specifically) is
    // more specific than the product's own barcode — check it first so a
    // variant-labeled sticker always resolves to that exact color/size, never
    // an ambiguous "which one?" add of the bare product
    for (const p of props.products) {
        const v = p.variants?.find((variant) => variant.barcode === code);
        if (v) {
            addToCart(p.id, null, { productVariantId: v.id });
            onFeedback('✅ ' + p.name + ' (' + variantLabel(v) + ')');
            maybeAutoOpenCheckout();
            return;
        }
    }

    // tier 2 — docs/ARTICLE_SERIES_PLAN.md §9's color-level barcode
    for (const p of props.products) {
        const cb = p.color_barcodes?.find((c) => c.barcode === code);
        if (cb) {
            openScanColorPicker(p, cb.color, onFeedback);
            return;
        }
    }

    const product = props.products.find((p) => p.barcode === code);
    if (product) {
        // a weighed product's barcode can't carry a fixed qty — always
        // route it through the weight-entry sheet instead of assuming 1 unit
        if (product.sold_by_weight) { closeScanner(); openWeightEntry(product); return; }
        // a variant product can't be sold "in general" — this is the
        // ARTICLE's own barcode (e.g. the shorter one printed on a shelf
        // tag), not one specific size/color's. Khaled: scanning it should
        // open the picker, not dead-end on an error — same as a tap would.
        if (hasProductVariants.value && product.variants?.length) {
            closeScanner();
            openScanVariantPicker(product);
            return;
        }
        addToCart(product.id);
        onFeedback('✅ ' + product.name);
        maybeAutoOpenCheckout();
    } else {
        // Not in the locally loaded list (e.g. added by another device
        // since page load, or — in 'search' mode — just never loaded at
        // all since props.products is always empty there). resolveBarcode()
        // tries the server first, then (offline, or the server call
        // itself failed) the local offline cache — see
        // useOfflineCatalog.js; always resolves to this same
        // {found, product?, variant_id?} shape, never throws.
        try {
            const data = await catalog.resolveBarcode(code);
            if (data.found) {
                props.products.push(data.product);
                if (data.product.sold_by_weight) { closeScanner(); openWeightEntry(data.product); return; }
                if (data.variant_id) {
                    const v = data.product.variants?.find((variant) => variant.id === data.variant_id);
                    addToCart(data.product.id, null, { productVariantId: data.variant_id, productSourceId: data.source_id || null });
                    onFeedback('✅ ' + data.product.name + (v ? ' (' + variantLabel(v) + ')' : ''));
                    maybeAutoOpenCheckout();
                } else if (data.color) {
                    openScanColorPicker(data.product, data.color, onFeedback);
                } else if (hasProductVariants.value && data.product.variants?.length) {
                    closeScanner();
                    openScanVariantPicker(data.product);
                } else {
                    addToCart(data.product.id);
                    onFeedback('✅ ' + data.product.name);
                    maybeAutoOpenCheckout();
                }
            } else {
                onFeedback('❌ ' + t('pos.productNotFound') + ' ' + decodedText);
            }
        } catch (e) {
            onFeedback('❌ ' + t('pos.productNotFound') + ' ' + decodedText);
        }
    }
}

function onScanSuccess(decodedText) {
    // Confirms the camera actually read something, distinct from the lookup
    // result that follows right after — without this, "camera never decoded
    // anything" and "decoded fine but barcode not in the system" look
    // identical to a cashier (silence either way).
    scanHint.value = '✅ ' + t('pos.scannedCode') + ': ' + decodedText;
    handleBarcode(decodedText, (msg) => (scanHint.value = msg));
}

const manualScanInput = ref('');
function onManualScanEnter() {
    if (!manualScanInput.value.trim()) return;
    handleBarcode(manualScanInput.value, (msg) => (scanHint.value = msg));
    manualScanInput.value = '';
}

// --- hardware (USB/Bluetooth keyboard-wedge) scanner ---
const hardwareScannerEnabled = computed(() => shop.value?.hardware_scanner_enabled ?? true);
useHardwareScanner((code) => handleBarcode(code, (msg) => toast(msg)), hardwareScannerEnabled);

onBeforeUnmount(() => {
    if (html5Qrcode) {
        html5Qrcode.stop().catch(() => {});
    }
});

// This is a normal request/response app, not real-time — if a cashier on
// another phone sells the last piece of something, this screen won't know
// until it asks again. Quietly re-check stock every 15s (skipped while the
// cart/scanner is open so it can never yank the sheet out from under
// someone mid-checkout) so two people ringing up the same shop don't both
// oversell the same item between page loads.
// Converting an open quotation into a real sale — prefill the cart from
// its snapshot instead of duplicating any stock/money logic here; the
// actual conversion only ever happens through the normal checkout() call
// below (see PosController::checkout()'s `quotation_id` handling), so this
// is purely a convenience fill of the same cart a cashier would build by
// hand. The server itself caps each line's unit price at the quoted net
// price when quotation_id is present (see performCheckout()'s
// $quotedNetUnitByProduct) — never charges more than quoted, and still
// passes along the benefit if the live price has since dropped — so this
// prefill no longer needs to (and must not) inject its own compensating
// discount; doing both would double-discount the customer.
onMounted(() => {
    if (props.prefillQuotation) {
        const q = props.prefillQuotation;
        cart.value = q.items.map((l) => ({ product_id: l.product_id, product_unit_id: null, product_variant_id: null, qty: l.qty, discount: 0, imei: '' }));
        quotationId.value = q.id;
        customerPhone.value = q.customer_phone || '';
        customerName.value = q.customer_name || '';
        cartOpen.value = true;
        toast('📋 ' + t('quotation.prefilledToast', { no: q.quote_no }));
    }
});

const { pollReload, pollOnVisible } = usePollingReload();
let pollTimer = null;
function pollPosNow() {
    if (cartOpen.value || scannerOpen.value || receiptOpen.value || submitting.value) return;
    // A hidden tab has nobody looking at the stock it would refresh, and
    // this refetch is the shop's whole catalogue — 309 KB at Baby Park's
    // size, every tick, on every device left open. pollOnVisible below
    // re-polls the moment it comes back, so nothing goes stale in front
    // of anyone.
    if (document.visibilityState !== 'visible') return;
    pollReload({ only: ['products'], preserveScroll: true, preserveState: true });
}
// In 'search' mode there's no full `products` prop left to refresh — see
// defineProps above — so this stock-drift-across-terminals poll (its
// purpose: avoid an already-doomed add-to-cart on visibly stale stock)
// simply doesn't apply; checkout's own server-side lockForUpdate + stock
// recheck (unchanged by this) already prevents overselling regardless, so
// skipping the poll here only loses a UX nicety, not a correctness
// guarantee — see docs/FIX_PLAN.md's design note for the full reasoning.
if (props.catalogMode !== 'search') {
    onMounted(() => {
        // 30s, not 15s: the poll exists to avoid an add-to-cart that is
        // already doomed by another terminal's sale — a nicety, not a
        // correctness guarantee, since checkout re-reads and locks stock
        // server-side regardless (see the note above). Halving its rate
        // halves the catalogue traffic it costs.
        pollTimer = setInterval(pollPosNow, 30000);
    });
    pollOnVisible(pollPosNow);
    onBeforeUnmount(() => clearInterval(pollTimer));
}

// F-keys never collide with normal typing, so these work regardless of
// which field currently has focus — F2 to jump into product search, F9 to
// open checkout once something's in the cart, F4 to hold the cart for
// later, Escape to back out of whatever's open right now.
useKeyboardShortcuts({
    F2: () => searchInput.value?.focus(),
    F9: () => { if (cart.value.length) cartOpen.value = true; },
    F4: () => holdCart(),
    Escape: () => {
        if (scannerOpen.value) closeScanner();
        else if (cartOpen.value) cartOpen.value = false;
    },
});
</script>

<template>
    <Head :title="t('nav.sell')" />
    <AppLayout active="sell">
        <div class="pgttl">{{ t('pos.title') }}</div>
        <div class="pgsub">{{ t('pos.subtitleTap') }}{{ canScan ? t('pos.subtitleScan') : '' }}</div>
        <HowToHint screen-key="pos" />
        <div v-if="lateMode" class="vm-late" data-test="late-banner">
            <div class="vm-late-title">🕘 {{ t('shoe.late.banner') }}</div>
            <div class="vm-late-sub">{{ t('shoe.late.sub') }}</div>
            <div class="vm-sold-quick">
                <button v-for="[k, label] in lateChips" :key="k" type="button" :class="{ on: soldAt === latePresets[k] }" :data-test="'late-' + k" @click="soldAt = latePresets[k]">{{ t(label) }}</button>
            </div>
            <input v-model="soldAt" type="datetime-local" :max="latePresets.now" data-test="late-input" :aria-label="t('shoe.late.pick')">
            <div v-if="lateWhenLabel" class="vm-late-when" data-test="late-when">{{ t('shoe.late.when') }}: {{ lateWhenLabel }}</div>
            <div class="vm-note" style="margin-top:6px">{{ t('shoe.late.cashNote') }}</div>
            <a :href="route('app.pos')" class="vm-note" style="display:inline-block;margin-top:8px;text-decoration:underline">{{ t('shoe.late.exit') }}</a>
        </div>
        <div class="hidden lg:block" style="font-size:11.5px;color:var(--dim);margin-bottom:10px">{{ t('pos.shortcutsHint') }}</div>

        <div class="lg:flex lg:gap-6 lg:items-start">
            <!-- category rail — desktop only, the mobile tabbar below covers the same job on phone -->
            <aside v-if="!cleanPos" class="hidden xl:block lg:order-1 lg:w-52 lg:shrink-0 lg:sticky lg:top-6">
                <button class="rest-rail-btn" :class="{ on: cat === 'all' }" @click="cat = 'all'">{{ t('pos.allProducts') }}</button>
                <button v-for="c in topCategories" :key="c.id" class="rest-rail-btn" :class="{ on: cat === c.id }" @click="cat = c.id">{{ c.emoji }} {{ c.name }}</button>
                <template v-if="posSubChips.length">
                    <button v-for="s in posSubChips" :key="'s' + s.id" class="rest-rail-btn" style="padding-left:26px" :class="{ on: cat === s.id }" @click="cat = s.id">{{ s.emoji }} {{ s.name }}</button>
                </template>
            </aside>

            <!-- menu -->
            <div class="lg:order-2 lg:flex-1 lg:min-w-0">
                <div style="display:flex;gap:8px;margin-bottom:12px">
                    <input
                        ref="searchInput" :value="q" @input="onSearchInput" @compositionend="onSearchInput"
                        :placeholder="t('pos.searchPlaceholder')" style="flex:1"
                        autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false"
                    >
                    <button v-if="canScan" class="btn ghost" style="width:auto;padding:0 16px" :title="t('pos.scanTitle')" @click="openScanner"><ScanIcon /></button>
                    <button v-if="hasPerm('stock')" class="btn ghost" style="width:auto;padding:0 16px" :title="t('pos.quickItem')" @click="openQuickItem">✏️</button>
                    <button class="btn ghost lg:hidden" style="width:auto;padding:0 16px;position:relative" :title="t('pos.heldCarts')" @click="heldSheet = true">
                        📋
                        <span v-if="heldCarts.length" style="position:absolute;top:-4px;right:-4px;min-width:17px;height:17px;padding:0 4px;border-radius:9px;background:var(--rose);color:#fff;font-size:9.5px;font-weight:800;display:flex;align-items:center;justify-content:center">{{ heldCarts.length }}</span>
                    </button>
                    <button v-if="offlineSync.pendingCount.value || offlineSync.failedCount.value" class="btn ghost" style="width:auto;padding:0 16px;position:relative" :title="t('offline.pendingSalesTitle')" @click="offlineSync.pendingSheetOpen.value = true">
                        🔄
                        <span style="position:absolute;top:-4px;right:-4px;min-width:17px;height:17px;padding:0 4px;border-radius:9px;background:var(--rose);color:#fff;font-size:9.5px;font-weight:800;display:flex;align-items:center;justify-content:center">{{ offlineSync.pendingCount.value + offlineSync.failedCount.value }}</span>
                    </button>
                </div>
                <!-- large-catalog shop only — see defineProps' catalogMode;
                     lets a cashier know offline search won't fully work yet -->
                <div v-if="catalogMode === 'search' && !catalog.syncProgress.value.complete" style="font-size:11.5px;color:var(--dim);margin:-6px 0 10px">
                    🔄 {{ t('pos.catalogSyncing') }} ({{ catalog.syncProgress.value.done }}/{{ catalog.syncProgress.value.total }})
                </div>

                <div v-if="!cleanPos" class="tabbar xl:hidden">
                    <button :class="{ on: cat === 'all' }" @click="cat = 'all'">{{ t('pos.allProducts') }}</button>
                    <button v-for="c in topCategories" :key="c.id" :class="{ on: cat === c.id || posChildrenOf(c.id).some((s) => s.id === cat) }" @click="cat = c.id">{{ c.emoji }} {{ c.name }}</button>
                </div>
                <!-- SEAMAN Phase 2 — the selected category's kinds; a
                     cashier reaches any item in two taps. Renders nothing
                     for a category without children. -->
                <div v-if="posSubChips.length && !cleanPos" class="tabbar xl:hidden" style="margin-top:-8px">
                    <button :class="{ on: cat === posSubParentId }" @click="cat = posSubParentId">{{ t('cat.allOfParent') }}</button>
                    <button v-for="s in posSubChips" :key="s.id" :class="{ on: cat === s.id }" @click="cat = s.id">{{ s.emoji }} {{ s.name }}</button>
                </div>

                <div v-if="filtered.length" class="pgrid rest-grid" :class="{ 'jw-grid': features.includes('jewellery') }">
                    <div v-for="p in visibleProducts" :key="p.id" class="pcard" :class="{ incart: qtyInCart(p.id) && !(hasProductVariants && p.variants?.length), 'pcard-wide': hasProductVariants && p.variants?.length }">
                        <span v-if="p.sold_by_weight && qtyInCart(p.id)" class="qbadge">{{ formatWeightQty(p, qtyInCart(p.id)) }}</span>
                        <span v-else-if="qtyInCart(p.id)" class="qbadge">{{ qtyInCart(p.id) }}</span>
                        <!-- a weighed product always opens the weight-entry sheet — a plain tap-to-add-1 makes no sense for a loose kg/litre item -->
                        <button v-if="p.sold_by_weight" class="pcard-main" @click="openWeightEntry(p)">
                            <img v-if="p.photo_url" :src="p.photo_url" class="pimg" :alt="p.name">
                            <div v-else class="em">{{ p.emoji }}</div>
                            <div class="pn">{{ p.name }}</div>
                            <div class="pp">
                                <s v-if="p.discount_price != null" style="color:var(--dim);font-weight:500;margin-right:4px">{{ money(p.price) }}</s>{{ money(displayPrice(p)) }} <span style="color:var(--dim);font-weight:500">/ {{ weightBigUnit(p) }}</span>
                            </div>
                            <div class="ps">
                                <span v-if="stockLevel(p) === 'out'" style="color:var(--rose)">{{ t('pos.outOfStock') }}</span>
                                <span v-else-if="hasLowStockAlerts && stockLevel(p) === 'low'" style="color:var(--gold2);font-weight:700">⚠ {{ formatWeightQty(p, p.stock) }} {{ t('pos.lowStock') }}</span>
                                <span v-else>{{ formatWeightQty(p, p.stock) }} {{ t('stock.stock').toLowerCase() }}</span>
                            </div>
                        </button>
                        <!-- a product with variants can't be sold "in general" — the size/color pills below are the only way to add it -->
                        <button v-else-if="!(hasProductVariants && p.variants?.length)" class="pcard-main" @click="addToCart(p.id, null)">
                            <img v-if="p.photo_url" :src="p.photo_url" class="pimg" :alt="p.name">
                            <div v-else class="em">{{ p.emoji }}</div>
                            <div class="pn">{{ p.name }} <span v-if="p.requires_prescription" style="color:var(--rose)">℞</span></div>
                            <div v-if="p.generic_name" class="pgeneric">{{ p.generic_name }}</div>
                            <!-- rack/shelf location — already collected at stock-in and already
                                 shown on the Stock page, but never made it to the actual selling
                                 screen; a cashier hunting for a specific medicine on a shelf full
                                 of them is exactly what this is for -->
                            <div v-if="p.shelf_location" class="pgeneric">📍 {{ p.shelf_location }}</div>
                            <div class="pp">
                                <s v-if="p.discount_price != null" style="color:var(--dim);font-weight:500;margin-right:4px">{{ money(p.price) }}</s>{{ money(displayPrice(p)) }} <span style="color:var(--dim);font-weight:500">/ {{ p.unit?.name || t('pos.unit') }}</span>
                            </div>
                            <div class="ps">
                                <span v-if="stockLevel(p) === 'out'" style="color:var(--rose)">{{ t('pos.outOfStock') }}</span>
                                <span v-else-if="hasLowStockAlerts && stockLevel(p) === 'low'" style="color:var(--gold2);font-weight:700">⚠ {{ t('pos.inStock', { n: Math.round(Number(p.stock)), u: p.unit?.name || t('pos.unit') }) }} {{ t('pos.lowStock') }}</span>
                                <span v-else>{{ t('pos.inStock', { n: Math.round(Number(p.stock)), u: p.unit?.name || t('pos.unit') }) }}</span>
                            </div>
                            <!-- FEFO already picks the soonest-expiring batch automatically at
                                 checkout — this is purely visibility, same wording/color Stock/
                                 Index.vue already uses, so a cashier can warn a customer or reach
                                 for a different brand without leaving this screen -->
                            <div v-if="hasBatchTracking && p.nearest_batch?.expiry_date" class="ps" style="color:var(--rose);font-weight:600">⏳ {{ t('stock.expiresOn') }} {{ p.nearest_batch.expiry_date.slice(0, 10) }}</div>
                            <div v-if="hasGenericSubstitute && stockLevel(p) === 'out' && genericAlternative(p)" class="ps" style="color:var(--green);font-weight:600" @click.stop="addToCart(genericAlternative(p).id, null)">
                                ✅ {{ t('pos.genericSubstituteAvailable', { name: genericAlternative(p).name }) }}
                            </div>
                        </button>
                        <div v-else class="pcard-main" style="cursor:default">
                            <img v-if="p.photo_url" :src="p.photo_url" class="pimg" :alt="p.name">
                            <div v-else class="em">{{ p.emoji }}</div>
                            <div class="pn">{{ p.name }}</div>
                            <div class="pp">{{ variantPriceRange(p) }}</div>
                            <div class="ps">
                                <span v-if="variantStockTotal(p) <= 0" style="color:var(--rose)">{{ t('pos.outOfStock') }}</span>
                                <span v-else-if="hasLowStockAlerts && variantStockTotal(p) <= (Number(p.reorder_point) > 0 ? Number(p.reorder_point) : 6)" style="color:var(--gold2);font-weight:700">⚠ {{ t('pos.inStock', { n: Math.round(variantStockTotal(p)), u: p.unit?.name || t('pos.unit') }) }} {{ t('pos.lowStock') }}</span>
                                <span v-else>{{ t('pos.pickVariant') }}</span>
                            </div>
                        </div>
                        <!-- pack-size options (box/strip/...) shown directly here — tap to add that exact unit, no extra popup step -->
                        <div v-if="hasUnitConversion && p.product_units?.length" class="punits">
                            <button v-for="pu in p.product_units" :key="pu.id" class="upill" @click="addToCart(p.id, pu.id)">
                                {{ pu.unit?.name }} {{ money(pu.price) }}
                            </button>
                        </div>
                        <!-- SkyBuy-style color picker: a chip row (photo if one's set, else a plain swatch), then the selected color's sizes as a price/qty table -->
                        <div v-if="hasProductVariants && p.variants?.length" style="margin-top:8px" @click.stop>
                            <div v-if="groupsFor(p).length > 1 || groupsFor(p)[0]?.color" class="vchips" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                                <button
                                    v-for="g in groupsFor(p)" :key="g.color ?? '_'" type="button"
                                    class="upill" style="padding:4px;display:flex;align-items:center;gap:6px"
                                    :style="activeColorGroup(p)?.color === g.color ? 'border-color:var(--green);border-width:2px;background:var(--greenSoft);font-weight:700' : ''"
                                    @click="selectColor(p, g.color)"
                                >
                                    <img v-if="g.photoUrl" :src="g.photoUrl" style="width:26px;height:26px;border-radius:6px;object-fit:cover">
                                    <div v-else-if="!features.includes('shoe_quick')" style="width:26px;height:26px;border-radius:6px;background:var(--panel2)"></div>
                                    <span style="padding-right:4px">{{ g.color }}</span>
                                </button>
                            </div>
                            <!-- capped + internally scrollable: a 20-size pant used to balloon its
                                 card to ~2000px and wreck the whole grid's rhythm (Khaled's full-page
                                 screenshot); every row/button inside is untouched, it just scrolls -->
                            <div v-if="activeColorGroup(p)" class="vscroll">
                            <table style="width:100%;border-collapse:collapse;font-size:13px;margin-top:4px;padding-top:6px;border-top:1px solid var(--line)">
                                <tbody>
                                    <tr
                                        v-for="v in activeColorGroup(p).variants" :key="v.id"
                                        style="border-top:1px solid var(--line)"
                                        :style="variantQtyInCart(v.id) ? 'background:var(--goldSoft)' : ''"
                                    >
                                        <td style="padding:7px 4px;font-weight:600">
                                            {{ formatSize(v.size) }}
                                            <!-- exactly which row is "marked" and by how much — the whole-card gold
                                                 highlight used to make this ambiguous across many size/color rows -->
                                            <div v-if="variantQtyInCart(v.id)" style="font-size:10.5px;color:var(--gold2);font-weight:700">✓ {{ variantQtyInCart(v.id) }} {{ t('pos.added') }}</div>
                                        </td>
                                        <!-- a size-specific price override is worth flagging in full color/weight;
                                             the common case (same price as the card header, repeated on every row)
                                             is muted instead of shouting the same number five times down the card -->
                                        <td
                                            style="padding:7px 4px;text-align:right"
                                            :style="hasLowStockAlerts && variantStockLevel(v) === 'low' ? 'color:var(--gold2);font-weight:700' : (v.price != null && Number(v.price) !== Number(p.price) ? 'color:var(--green);font-weight:700' : 'color:var(--dim)')"
                                        >
                                            {{ v.price != null && Number(v.price) !== Number(p.price) ? money(v.price) : money(p.price) }}
                                        </td>
                                        <td style="padding:7px 4px">
                                            <span v-if="v.stock <= 0" style="color:var(--rose)">{{ t('pos.outOfStock') }}</span>
                                            <div v-else style="display:flex;align-items:center;gap:6px">
                                                <button type="button" class="btn ghost sm" style="padding:2px 8px" @click="stepQty(v, -1)">−</button>
                                                <span style="min-width:18px;text-align:center">{{ qtyFor(v) }}</span>
                                                <button type="button" class="btn ghost sm" style="padding:2px 8px" @click="stepQty(v, 1)">+</button>
                                            </div>
                                        </td>
                                        <td style="padding:7px 4px;text-align:right">
                                            <button v-if="v.stock > 0" type="button" class="btn sm" @click="addVariantWithQty(p, v)">{{ t('pos.add') }}</button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                            </div>
                        </div>
                    </div>
                </div>
                <div v-else class="empty">
                    <div class="big">🔍</div><span data-test="pos-not-found">{{ strictSearch && q.trim() ? t('pos.noArticle', { q: q.trim() }) : t('pos.notFound') }}</span>
                    <div v-if="didYouMeanSuggestions.length" style="margin-top:12px">
                        <div style="font-size:12px;color:var(--dim);margin-bottom:6px">{{ t('pos.didYouMean') }}</div>
                        <button v-for="s in didYouMeanSuggestions" :key="s.id" type="button" class="btn ghost sm" style="margin:0 4px 6px" @click="q = s.name">{{ s.emoji }} {{ s.name }}</button>
                    </div>
                    <button v-if="hasPerm('stock')" type="button" class="btn ghost sm" style="margin-top:6px" @click="router.visit(route('app.stock') + '?new_name=' + encodeURIComponent(q))">{{ t('pos.addNewProductShortcut') }}</button>
                    <button v-if="hasPerm('stock')" type="button" class="btn ghost sm" style="margin-top:6px" @click="openQuickItem">{{ t('pos.quickItem') }}</button>
                </div>
                <!-- invisible trigger for the lazy-loading fallback (see
                     loadMoreObserver above) — grows visibleProducts by
                     another chunk once this scrolls near the viewport,
                     never shown to the cashier -->
                <div ref="loadMoreSentinel" style="height:1px"></div>
            </div>

            <!-- order panel — desktop only, a live read view of the cart with the full editable Sheet one tap away for payment/discount/customer details -->
            <aside class="hidden lg:block lg:order-3 lg:w-80 lg:shrink-0 lg:sticky lg:top-6">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
                    <b style="font-size:15px">{{ t('pos.cartTitle') }}</b>
                    <button class="btn sm ghost" style="width:auto;padding:6px 12px;position:relative" @click="heldSheet = true">
                        📋 {{ t('pos.heldCarts') }}
                        <span v-if="heldCarts.length" style="position:absolute;top:-6px;right:-6px;min-width:17px;height:17px;padding:0 4px;border-radius:9px;background:var(--rose);color:#fff;font-size:9.5px;font-weight:800;display:flex;align-items:center;justify-content:center">{{ heldCarts.length }}</span>
                    </button>
                </div>
                <div class="card" style="padding:0;margin-bottom:14px">
                    <template v-if="cart.length">
                        <div style="display:grid;grid-template-columns:1fr auto auto auto;gap:8px;padding:8px 12px;font-size:10.5px;font-weight:700;color:var(--dim);text-transform:uppercase;letter-spacing:.03em;border-bottom:1px solid var(--line)">
                            <span>{{ t('pos.item') }}</span><span>{{ t('pos.qty') }}</span><span style="text-align:right">{{ t('pos.lineTotal') }}</span><span></span>
                        </div>
                        <div v-for="l in cart" :key="l.product_id + ':' + (l.product_unit_id || l.product_variant_id || 'base')" style="display:grid;grid-template-columns:1fr auto auto auto;gap:8px;align-items:center;padding:9px 12px;border-bottom:1px solid var(--line);font-size:12.5px">
                            <span style="min-width:0"><b style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ productOf(l.product_id)?.name }}</b></span>
                            <span v-if="isWeighedLine(l)" style="display:flex;align-items:center;gap:4px">
                                <button class="qbtn sm ghost" style="width:auto;padding:0 8px;font-size:11px" @click="openWeightEntry(productOf(l.product_id))">{{ formatWeightQty(productOf(l.product_id), l.qty) }} ✎</button>
                            </span>
                            <span v-else style="display:flex;align-items:center;gap:4px">
                                <button class="qbtn" style="width:22px;height:22px;font-size:13px" @click="inc(l, -1)">−</button>
                                <input type="number" inputmode="numeric" class="qn-input" style="font-size:12px" :value="l.qty" min="1" @change="setQty(l, $event.target.value)">
                                <button class="qbtn" style="width:22px;height:22px;font-size:13px" @click="inc(l, 1)">＋</button>
                            </span>
                            <b style="text-align:right">{{ money(lineTotal(l)) }}</b>
                            <button type="button" class="qbtn sm ghost" style="width:22px;height:22px;font-size:12px;color:var(--rose)" :title="t('common.delete')" @click="removeLine(l)">✕</button>
                        </div>
                    </template>
                    <div v-else class="empty" style="padding:24px 0"><div class="big">🛒</div>{{ t('pos.cartEmpty') }}</div>
                </div>
                <div v-for="s in bogoSuggestions" :key="s.promotion_id" class="card" style="margin-bottom:10px;display:flex;align-items:center;gap:8px;justify-content:space-between">
                    <span style="font-size:13px">🎁 {{ t('pos.bogoSuggestion', { emoji: s.product_emoji, name: s.product_name, qty: s.missing_qty }) }}</span>
                    <button class="btn sm" style="width:auto;padding:6px 12px" @click="addBogoSuggestion(s)">{{ t('pos.bogoAddFree') }}</button>
                </div>
                <div v-if="cart.length" class="card" style="margin-bottom:14px">
                    <div style="display:flex;justify-content:space-between;font-size:18px;font-weight:800"><span>{{ t('pos.subtotal') }}</span><b style="color:var(--gold)">{{ money(subtotal) }}</b></div>
                </div>
                <button class="btn" :disabled="!cart.length" @click="cartOpen = true">{{ t('pos.billButton') }}</button>
            </aside>
        </div>

        <!-- clearance for BOTH fixed layers (posbar ~58px + its bottom
             offset over the nav) — at 78px the last card's size rows and
             Add button could never scroll out from behind the bar, which
             on the client's iPhone read as "card kete jacche" -->
        <div style="height:150px" class="lg:hidden"></div>
        <div class="posbar lg:hidden">
            <button v-if="!cartCount && quickHold && heldCarts.length" type="button" class="btn ghost" style="width:100%" data-test="pos-held-bar" @click="heldSheet = true">📋 {{ t('pos.heldBar', { n: heldCarts.length }) }}</button>
            <div v-else-if="!cartCount" class="posbar-empty">{{ t('pos.cartEmptyHint') }}{{ canScan ? t('pos.orScan') : '' }}</div>
            <div v-else style="display:flex;gap:8px;align-items:stretch">
            <button v-if="quickHold" type="button" class="btn ghost" style="width:auto;flex:none;padding:0 16px;position:relative" data-test="pos-hold-quick" :disabled="submitting" @click="holdCart">
                ⏸ {{ t('pos.holdShort') }}
                <span v-if="heldCarts.length" style="position:absolute;top:-6px;right:-6px;min-width:17px;height:17px;padding:0 4px;border-radius:9px;background:var(--rose);color:#fff;font-size:9.5px;font-weight:800;display:flex;align-items:center;justify-content:center">{{ heldCarts.length }}</span>
            </button>
            <button class="btn" style="flex:1" @click="cartOpen = true">
                <span style="display:flex;align-items:center;gap:8px"><span class="cartcount">{{ cartCount }}</span> {{ t('pos.billButton') }}</span>
                <span style="margin-left:auto;font-weight:850">{{ money(subtotal) }}</span>
            </button>
            </div>
        </div>

        <!-- barcode scanner overlay -->
        <Teleport to="body">
            <div v-if="scannerOpen" id="scanwrap">
                <div class="scan-top">
                    <button class="scan-x" @click="closeScanner">✕</button>
                    <div style="color:#fff;font-weight:700">{{ t('pos.scanProductTitle') }}</div>
                </div>
                <div id="reader"></div>
                <div class="scan-frame"></div>
                <div class="scan-hint">{{ scanHint }}</div>
                <!-- camera can't always decode a long, densely-printed article barcode —
                     typing the code (e.g. read straight off the label's own printed text)
                     is the fallback, not just a convenience -->
                <div class="scan-manual" style="display:flex;gap:6px">
                    <input
                        v-model="manualScanInput" :placeholder="t('pos.scanBarcodeHint')"
                        style="flex:1;background:rgba(0,0,0,.55);color:#fff;border-color:rgba(255,255,255,.25)"
                        @keyup.enter="onManualScanEnter"
                    >
                    <button class="btn ghost" style="width:auto;padding:0 14px;background:rgba(0,0,0,.55);color:#fff;border-color:rgba(255,255,255,.25)" @click="onManualScanEnter">
                        {{ t('pos.add') }}
                    </button>
                </div>
                <div class="scan-manual">
                    <button class="btn ghost" style="background:rgba(0,0,0,.55);color:#fff;border-color:rgba(255,255,255,.25)" @click="closeScanner">
                        {{ t('pos.addFromList') }}
                    </button>
                </div>
            </div>
        </Teleport>

        <!-- cart / checkout sheet — wide on tablet/desktop (Khaled's explicit
             spec: a real side-by-side modal there, not the phone-shaped
             bottom drawer stretched wider), unchanged bottom sheet on mobile -->
        <Sheet v-model="cartOpen" wide>
            <div class="shttl" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <span>{{ t('pos.cartTitle') }} <span class="pill gold" style="vertical-align:middle">{{ t('pos.cartItemsCount', { n: cartCount }) }}</span></span>
                <!-- Khaled: scanning one item jumps straight here, but a sale
                     is often more than one item — this is how to keep
                     scanning without leaving checkout (the camera overlay
                     sits on top of this sheet, not instead of it; closing it
                     again just reveals this same sheet with the new item in it) -->
                <button v-if="canScan" type="button" class="btn ghost sm" style="width:auto;padding:5px 12px;margin-left:auto" @click="openScanner">
                    <ScanIcon /> {{ t('pos.scanMore') }}
                </button>
            </div>

            <div v-if="cart.length" class="checkout-cols">
            <div>
                <div style="margin:6px 0 8px">
                    <div v-for="l in cart" :key="l.product_id + ':' + (l.product_unit_id || l.product_variant_id || 'base')" style="border-bottom:1px solid var(--line);padding:11px 0">
                        <div class="cart-line" style="border:none;padding:0">
                            <div style="font-size:20px">{{ productOf(l.product_id)?.emoji }}</div>
                            <div class="nm">
                                <b>
                                    {{ productOf(l.product_id)?.name }}
                                    <span v-if="l.product_variant_id && variantOf(productOf(l.product_id), l.product_variant_id)" style="color:var(--mut);font-weight:500"> ({{ variantLabel(variantOf(productOf(l.product_id), l.product_variant_id)) }})</span>
                                    <span v-else-if="unitOf(productOf(l.product_id), l.product_unit_id).label" style="color:var(--mut);font-weight:500"> ({{ unitOf(productOf(l.product_id), l.product_unit_id).label }})</span>
                                </b>
                                <span>
                                    {{ money(lineRaw(l) / l.qty) }} × {{ isWeighedLine(l) ? formatWeightQty(productOf(l.product_id), l.qty) : l.qty }} = {{ money(lineTotal(l)) }}
                                    <span v-if="l.discount > 0" style="color:var(--rose)"> (−{{ money(l.discount) }} {{ t('pos.itemDiscountApplied') }})</span>
                                </span>
                                <!-- expiry follows the item all the way into the cart too, not just
                                     the product grid — same "⏳ Expires: ..." wording throughout -->
                                <span v-if="hasBatchTracking && productOf(l.product_id)?.nearest_batch?.expiry_date" style="color:var(--rose);font-weight:600">⏳ {{ t('stock.expiresOn') }} {{ productOf(l.product_id).nearest_batch.expiry_date.slice(0, 10) }}</span>
                            </div>
                            <template v-if="isWeighedLine(l)">
                                <button class="btn sm ghost" style="width:auto;padding:6px 12px" @click="openWeightEntry(productOf(l.product_id))">✎ {{ t('common.edit') }}</button>
                            </template>
                            <template v-else>
                                <button class="qbtn" @click="inc(l, -1)">−</button>
                                <input type="number" inputmode="numeric" class="qn-input" :value="l.qty" min="1" @change="setQty(l, $event.target.value)">
                                <button class="qbtn" @click="inc(l, 1)">＋</button>
                            </template>
                            <button type="button" class="qbtn ghost" style="width:30px;height:30px;color:var(--rose)" :title="t('common.delete')" @click="removeLine(l)">✕</button>
                        </div>
                        <div v-if="!shoeQuick" class="cart-line-discount">
                            <span>{{ t('pos.itemDiscountPerPiece') }}</span>
                            <input :value="perPieceDiscount(l)" type="number" inputmode="numeric" placeholder="0" min="0" @input="setPerPieceDiscount(l, $event.target.value)">
                        </div>
                        <div v-else class="vm-sold" :data-test="'sold-' + l.product_id + (l.product_variant_id ? '-' + l.product_variant_id : '')">
                            <div class="vm-sold-row">
                                <b>{{ t('shoe.pos.soldTitle') }}</b>
                                <button type="button" class="vm-sold-step" data-test="sold-minus" :aria-label="t('shoe.pos.minus')" @click="stepSold(l, -10)">−</button>
                                <input class="vm-sold-input" type="number" inputmode="numeric" :value="soldPer(l)" min="0" data-test="sold-input" @change="setSold(l, $event.target.value, $event.target)">
                                <button type="button" class="vm-sold-step" data-test="sold-plus" :aria-label="t('shoe.pos.plus')" @click="stepSold(l, 10)">＋</button>
                            </div>
                            <div class="vm-sold-quick">
                                <button v-for="o in quickSoldOptions(mrpPer(l))" :key="o" type="button" :class="{ on: o === soldPer(l) }" data-test="sold-quick" @click="setSold(l, o)">{{ o === mrpPer(l) ? t('shoe.pos.mrp') + ' ' + money(o) : money(o) }}</button>
                            </div>
                            <div class="vm-sold-off" data-test="sold-off">{{ abovePer(l) > 0 ? t('shoe.pos.soldAbove') + ' ' + money(abovePer(l)) + ' × ' + l.qty + ' = ' + money(abovePer(l) * l.qty) : perPieceDiscount(l) > 0 ? t('shoe.pos.discountGiven') + ' ' + money(perPieceDiscount(l)) + ' × ' + l.qty + ' = ' + money(l.discount) : t('shoe.pos.noDiscount') }}</div>
                        </div>
                        <div v-if="hasSerialTracking && !l.product_variant_id && !l.product_unit_id" class="cart-line-discount" style="align-items:flex-start">
                            <span style="padding-top:10px">{{ t('pos.imei') }}</span>
                            <div style="flex:1;max-width:220px">
                                <!-- datalist, not a plain <select> — a cashier can still scan/type an
                                     IMEI that isn't in the tracked list (units received without serial
                                     tracking on, or a typo'd stock entry) exactly like before; when
                                     units ARE tracked, the same field now also suggests them instead of
                                     requiring a 15-digit number typed from memory or the box -->
                                <input
                                    v-model="l.imei" :list="'imei-list-' + l.product_id + ':' + (l.product_unit_id || l.product_variant_id || 'base')"
                                    :placeholder="availableImeis(l).length ? t('pos.imeiPickPlaceholder') : t('pos.imeiOptional')"
                                >
                                <datalist :id="'imei-list-' + l.product_id + ':' + (l.product_unit_id || l.product_variant_id || 'base')">
                                    <option v-for="s in availableImeis(l)" :key="s.id" :value="s.imei" />
                                </datalist>
                                <div v-if="imeiWarranty(l)" style="font-size:11px;color:var(--green);margin-top:3px">🛡 {{ t('pos.imeiWarrantyUntil', { date: imeiWarranty(l) }) }}</div>
                                <div v-else-if="availableImeis(l).length" style="font-size:11px;color:var(--dim);margin-top:3px">{{ t('pos.imeiInStockCount', { n: availableImeis(l).length }) }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-for="s in bogoSuggestions" :key="s.promotion_id" class="card" style="margin-bottom:10px;display:flex;align-items:center;gap:8px;justify-content:space-between">
                    <span style="font-size:13px">🎁 {{ t('pos.bogoSuggestion', { emoji: s.product_emoji, name: s.product_name, qty: s.missing_qty }) }}</span>
                    <button class="btn sm" style="width:auto;padding:6px 12px" @click="addBogoSuggestion(s)">{{ t('pos.bogoAddFree') }}</button>
                </div>

                <!-- collapsed by default (see showCustomerInfo's docblock) — a fast
                     cash sale needs zero taps here; a shop that wants due/loyalty/
                     memo tracking is one tap away, same fields as always -->
                <button v-if="!showCustomerInfo" type="button" class="btn ghost sm" style="width:100%;margin-bottom:14px" @click="showCustomerInfo = true">
                    👤 {{ t('pos.addCustomerInfo') }}
                </button>
                <template v-else>
                <!-- SEAMAN: sell to a Party (feature: parties) — a party is
                     commonly phone-less, so it needs its own picker, not
                     this section's phone field below -->
                <div v-if="hasParties" class="seg" style="margin-bottom:10px">
                    <button type="button" :class="{ on: !sellToParty }" @click="sellToParty = false">{{ t('pos.customerTab') }}</button>
                    <button type="button" :class="{ on: sellToParty }" @click="sellToParty = true">{{ t('pos.partyTab') }}</button>
                </div>

                <template v-if="hasParties && sellToParty">
                    <div v-if="selectedParty" class="card" style="margin-bottom:10px;padding:10px">
                        <b>{{ selectedParty.name }}</b><span v-if="selectedParty.company_name"> — {{ selectedParty.company_name }}</span>
                        <div v-if="selectedParty.due > 0" style="color:var(--rose);font-size:12.5px;margin-top:2px">{{ t('pos.dueExists', { due: money(selectedParty.due) }) }}</div>
                        <button type="button" class="btn sm ghost" style="margin-top:8px" @click="clearParty">{{ t('common.change') }}</button>
                    </div>
                    <div v-else class="field" style="position:relative">
                        <label>{{ t('pos.partyPickLabel') }}</label>
                        <input v-model="partyQuery" :placeholder="t('pos.partyPickPlaceholder')" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false">
                        <div v-if="partyResults.length" style="position:absolute;z-index:5;left:0;right:0;top:100%;margin-top:4px;background:var(--card);border:1px solid var(--line);border-radius:var(--radius-sm);overflow:hidden;box-shadow:0 4px 14px rgba(0,0,0,.12);max-height:260px;overflow-y:auto">
                            <button
                                v-for="p in partyResults" :key="p.id" type="button"
                                style="display:block;width:100%;text-align:left;padding:9px 12px;font-size:13px;border-bottom:1px solid var(--line)"
                                @click="pickParty(p)"
                            >
                                <b>{{ p.name }}</b><span v-if="p.company_name" style="color:var(--mut)"> — {{ p.company_name }}</span>
                                <span v-if="p.due > 0" style="color:var(--rose)"> • {{ t('pos.dueExists', { due: money(p.due) }) }}</span>
                            </button>
                        </div>
                        <div v-else-if="partyQuery.length >= 2" style="font-size:12px;color:var(--dim);margin-top:4px">{{ t('pos.partyNoneFound') }}</div>
                    </div>
                </template>
                <template v-else>
                <div class="field">
                    <label>{{ t('pos.mobileLabel') }} <span style="color:var(--dim);font-weight:400">{{ t('pos.mobileHint') }}</span></label>
                    <input v-model="customerPhone" inputmode="tel" placeholder="01XXXXXXXXX">
                    <div v-if="customerLookup?.found" style="font-size:12px;color:var(--green);margin-top:5px;font-weight:600">
                        ✅ {{ t('pos.oldCustomer') }} {{ customerLookup.name }}<span v-if="customerLookup.due > 0"> {{ t('pos.dueExists', { due: money(customerLookup.due) }) }}</span>
                    </div>
                    <div v-if="hasCreditLimit && customerLookup?.found && customerLookup.credit_limit != null" style="font-size:12px;margin-top:5px;font-weight:600" :style="{ color: customerLookup.due >= customerLookup.credit_limit ? 'var(--rose)' : 'var(--mut)' }">
                        💳 {{ t('pos.creditLimitInfo', { limit: money(customerLookup.credit_limit), room: money(Math.max(0, customerLookup.credit_limit - customerLookup.due)) }) }}
                    </div>
                </div>

                <div v-if="hasLoyaltyPoints && customerLookup?.found && customerLookup.loyalty_points > 0" class="field">
                    <label>{{ t('pos.redeemPoints') }} <span style="color:var(--dim);font-weight:400">{{ t('pos.redeemPointsHint', { points: customerLookup.loyalty_points }) }}</span></label>
                    <input v-model.number="redeemPoints" type="number" inputmode="numeric" placeholder="0" min="0" :max="customerLookup.loyalty_points">
                </div>
                <div class="field" style="position:relative">
                    <label>{{ t('pos.customerName') }}</label>
                    <input v-model="customerName" :placeholder="t('pos.customerName')" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false">
                    <div v-if="nameSearchResults.length" style="position:absolute;z-index:5;left:0;right:0;top:100%;margin-top:4px;background:var(--card);border:1px solid var(--line);border-radius:var(--radius-sm);overflow:hidden;box-shadow:0 4px 14px rgba(0,0,0,.12)">
                        <button
                            v-for="c in nameSearchResults" :key="c.id" type="button"
                            style="display:block;width:100%;text-align:left;padding:9px 12px;font-size:13px;border-bottom:1px solid var(--line)"
                            @click="pickCustomerFromSearch(c)"
                        >
                            <b>{{ c.name }}</b>
                            <span style="color:var(--mut)"> {{ c.phone }}</span>
                            <span v-if="c.due > 0" style="color:var(--rose)"> • {{ t('pos.dueExists', { due: money(c.due) }) }}</span>
                        </button>
                    </div>
                </div>
                </template>
                </template>

                <div v-if="hasWholesalePricing" class="field">
                    <label>{{ t('pos.saleTypeLabel') }}</label>
                    <div class="seg">
                        <button :class="{ on: saleType === 'retail' }" @click="saleType = 'retail'">{{ t('pos.retail') }}</button>
                        <button :class="{ on: saleType === 'wholesale' }" @click="saleType = 'wholesale'">{{ t('pos.wholesale') }}</button>
                    </div>
                </div>

                <!-- Advance booking (feature advance_booking): replaces the payment block while it is on -->
                <div v-if="hasBooking && payMode !== 'complimentary' && !splitMode" class="field">
                    <button v-if="!bookingMode" type="button" class="btn ghost" data-test="pos-booking-toggle" @click="bookingMode = true; showCustomerInfo = true">📌 {{ t('pos.bookingToggle') }}</button>
                    <div v-else class="card" style="background:var(--goldSoft);border-color:var(--gold2)" data-test="pos-booking-panel">
                        <div style="font-size:13px;font-weight:700;margin-bottom:8px">📌 {{ t('pos.bookingToggle') }}</div>
                        <div style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('pos.bookingHint') }}</div>
                        <label style="font-size:12px">{{ t('pos.bookingAdvance') }}</label>
                        <input v-model.number="bookingAdvance" type="number" inputmode="numeric" min="0" placeholder="0" data-test="pos-booking-advance">
                        <div class="seg" style="margin-top:8px">
                            <button v-for="m in payMethods" :key="m" :class="{ on: bookingMethod === m }" @click="bookingMethod = m">{{ t('pay.' + m) }}</button>
                        </div>
                        <label style="font-size:12px;margin-top:10px;display:block">{{ t('pos.bookingDate') }}</label>
                        <input v-model="bookingDate" type="date" data-test="pos-booking-date">
                        <div style="margin-top:10px;font-size:14px;font-weight:800;color:var(--rose)" data-test="pos-booking-due">{{ t('pos.bookingDue') }}: {{ money(bookingBalance) }}</div>
                        <div v-if="!(Number(bookingAdvance) > 0)" style="font-size:12px;font-weight:600;margin-top:4px;color:var(--rose)">{{ t('pos.bookingNeedsAdvance') }}</div>
                        <div v-else-if="!customerPhone.trim()" style="font-size:12px;font-weight:600;margin-top:4px;color:var(--rose);cursor:pointer" @click="showCustomerInfo = true">{{ t('pos.bookingNeedsPhone') }}</div>
                        <button type="button" class="btn sm ghost" style="margin-top:10px" @click="cancelBooking">{{ t('pos.bookingOff') }}</button>
                    </div>
                </div>

                <div v-if="!bookingMode" class="field">
                    <div style="display:flex;justify-content:space-between;align-items:center">
                        <label style="margin-bottom:0">{{ t('pos.payment') }}</label>
                        <button type="button" style="border:none;background:none;color:var(--sky);font-size:12px;font-weight:700;padding:4px 0" @click="toggleSplitMode()">
                            {{ splitMode ? t('pos.splitOff') : t('pos.splitPayment') }}
                        </button>
                    </div>

                    <div v-if="!splitMode && payMode !== 'complimentary'" class="seg">
                        <button v-for="m in payMethods" :key="m" :class="{ on: payMode === m }" :data-test="'pay-' + m" @click="payMode = m">{{ t('pay.' + m) }}</button>
                        <button v-if="!noDue" :class="{ on: payMode === 'credit' }" @click="payMode = 'credit'">{{ t('pay.credit') }}</button>
                    </div>
                    <div v-if="!splitMode && isOwner && payMode !== 'complimentary'" style="margin-top:8px">
                        <button type="button" class="btn sm ghost" style="color:var(--gold2);border-color:var(--gold2)" @click="payMode = 'complimentary'">🎁 {{ t('pay.complimentary') }}</button>
                    </div>
                    <div v-if="payMode === 'complimentary'" class="card" style="margin-top:8px;background:var(--goldSoft);border-color:var(--gold2)">
                        <div style="font-size:13px;font-weight:700;color:var(--gold2)">🎁 {{ t('pay.complimentaryActiveHint') }}</div>
                        <button type="button" class="btn sm ghost" style="margin-top:8px" @click="payMode = 'cash'">{{ t('common.cancel') }}</button>
                    </div>

                    <!-- Real bug, confirmed live: this was a bare v-else (only
                         excluding complimentary), so it rendered whenever NOT
                         complimentary — including when splitMode was OFF. A
                         cashier could type a partial amount into this cash
                         box, see the "বাকি থাকবে" warning update live (it's
                         computed from splitAmounts regardless of splitMode),
                         and reasonably believe the system understood a
                         partial tender — but buildPayments() only reads
                         splitAmounts when splitMode is actually true; in
                         single-method mode it always sends the FULL total as
                         one payment of whichever method is selected,
                         silently ignoring whatever was typed here. Gating
                         this on splitMode too means these boxes (and the
                         live due/phone-needed hint) only ever appear when
                         they actually control what gets submitted. -->
                    <div v-else-if="splitMode" style="margin-top:6px">
                        <div :style="{ display: 'grid', gap: '8px', marginBottom: '6px', gridTemplateColumns: 'repeat(' + (payMethods.length > 3 ? 2 : 3) + ', minmax(0, 1fr))' }">
                            <div v-for="m in payMethods" :key="m">
                                <label style="font-size:12px">{{ t('pay.' + m) }}</label>
                                <input v-model.number="splitAmounts[m]" type="number" inputmode="numeric" placeholder="0" min="0" :data-test="'split-' + m" @input="m === 'cash' && onSplitCashInput()">
                            </div>
                        </div>
                        <div v-if="splitRemainder > 0 && noDue" style="font-size:13px;font-weight:700;color:var(--rose)" data-test="pos-pay-in-full">
                            {{ t('pos.payInFull') }}: {{ money(splitRemainder) }}
                        </div>
                        <div v-else-if="splitRemainder > 0" style="font-size:13px;font-weight:700;color:var(--rose)">
                            {{ t('pos.splitDue') }}: {{ money(splitRemainder) }}
                            <div v-if="!customerPhone.trim()" style="font-size:12px;font-weight:600;margin-top:2px;cursor:pointer" @click="showCustomerInfo = true">{{ t('pos.splitNeedsPhone') }}</div>
                        </div>
                    </div>

                    <!-- bring-your-own-key gateway — only appears once the shop owner has actually connected a provider (More.vue); manual cash/bkash/nagad/credit above always still works regardless -->
                    <div v-if="activeGatewayProviders.length && !splitMode" style="margin-top:10px">
                        <div style="font-size:11px;font-weight:700;color:var(--dim);text-transform:uppercase;margin-bottom:6px">{{ t('pos.payOnlineLabel') }}</div>
                        <div class="btnrow">
                            <button
                                v-for="p in activeGatewayProviders" :key="p" type="button" class="btn sm ghost" style="flex:1;text-transform:capitalize"
                                :disabled="gatewaySubmitting" @click="payViaGateway(p)"
                            >{{ gatewaySubmitting ? '...' : p }}</button>
                        </div>
                    </div>
                </div>

                <div class="field">
                    <label>{{ t('pos.overallDiscount') }}</label>
                    <input v-model.number="discount" type="number" inputmode="numeric" placeholder="0" min="0">
                </div>

                <div v-if="hasPromotions" class="field">
                    <label>{{ t('pos.couponCode') }} <span style="color:var(--dim);font-weight:400">{{ t('pos.couponCodeHint') }}</span></label>
                    <input v-model="couponCode" style="text-transform:uppercase" :placeholder="t('pos.couponCodePlaceholder')">
                </div>

                <div v-if="cartNeedsPrescription" class="card" style="margin-bottom:14px;background:var(--roseSoft);border-color:var(--rose)">
                    <label style="color:var(--rose);font-weight:700">℞ {{ t('pos.prescriptionCheckLabel') }}</label>
                    <textarea v-model="prescriptionNote" rows="2" :placeholder="t('pos.prescriptionNotePlaceholder')" style="margin-top:8px"></textarea>
                    <!-- explicit confirm, not just an advisory note — checkout is
                         actually blocked until this is ticked (see submitCheckout) -->
                    <label style="display:flex;align-items:center;gap:8px;margin-top:10px;font-size:13px;font-weight:700;color:var(--rose);cursor:pointer">
                        <input type="checkbox" v-model="prescriptionConfirmed">
                        {{ t('pos.prescriptionConfirmLabel') }}
                    </label>
                </div>

            </div>

                <!-- subtotal/total + checkout — pinned to the bottom on mobile as
                     the sheet scrolls past the fields to its left/above (still
                     .sticky-footer there); a plain static right-hand column on
                     tablet/desktop (.checkout-cols overrides position:static),
                     always visible either way without extra scrolling -->
                <div class="sticky-footer">
                    <!-- Stability audit (2026-11-28): this message used to sit at the END of the scrolling fields, and the
                         sheet re-opens scrolled to the top after a failed bill — so a cashier saw the cart and an active
                         "bill" button and no reason why nothing happened. In the pinned footer it is always in view. -->
                    <div v-if="errorMsg" role="alert" class="card" style="background:var(--roseSoft);color:var(--rose);margin-bottom:10px;font-size:13px">{{ errorMsg }}</div>
                    <div class="card" style="margin-bottom:10px">
                        <div style="display:flex;justify-content:space-between;padding:3px 0;color:var(--mut);font-size:13.5px"><span>{{ t('pos.subtotal') }}</span><b>{{ money(grossSubtotal) }}</b></div>
                        <div style="display:flex;justify-content:space-between;padding:3px 0;color:var(--mut);font-size:13.5px"><span>{{ t(shoeQuick ? 'shoe.pos.totalSaving' : 'pos.overallDiscount') }}</span><b data-test="total-saving">− {{ money(totalDiscount) }}</b></div>
                        <div v-if="serviceCharge > 0" style="display:flex;justify-content:space-between;padding:3px 0;color:var(--mut);font-size:13.5px"><span>{{ t('pos.serviceCharge') }}</span><b>+ {{ money(serviceCharge) }}</b></div>
                    </div>

                    <!-- grand total gets its own bold, full-width bar — the one
                         number a cashier absolutely must not misread before
                         collecting payment, so it shouldn't share visual weight
                         with the subtotal/discount breakdown above it -->
                    <div class="grand-total-bar">
                        <span>{{ t('pos.grandTotal') }}</span>
                        <b>{{ money(total) }}</b>
                    </div>

                    <button class="btn" :disabled="submitting || (cartNeedsPrescription && !prescriptionConfirmed) || (splitMode && splitRemainder > 0 && (noDue || !customerPhone.trim())) || (bookingMode && !bookingReady)" @click="submitCheckout">
                        {{ submitting ? t('pos.processing') : (bookingMode ? t('pos.bookingSave') : `${t('pos.checkoutButton')} ${money(total)}`) }}
                    </button>
                    <!-- Baby Park (quick_hold shops): "Scan more" lives at the very top of this sheet, out of thumb
                         reach once the cart grows — the cashier asked for the scanner at the bottom, next to Checkout -->
                    <div v-if="quickHold && canScan" style="display:flex;gap:10px;margin-top:10px">
                        <button class="btn ghost" style="flex:1" :disabled="submitting" data-test="pos-hold-bottom" @click="holdCart">
                            ⏸ {{ t('pos.holdCart') }}
                        </button>
                        <button class="btn ghost" style="flex:1" :disabled="submitting" data-test="pos-scan-bottom" @click="openScanner">
                            <ScanIcon /> {{ t('pos.scanMore') }}
                        </button>
                    </div>
                    <button v-else class="btn ghost" style="margin-top:10px" :disabled="submitting" @click="holdCart">
                        ⏸ {{ t('pos.holdCart') }}
                    </button>
                </div>
            </div>
            <div v-else class="empty"><div class="big">🛒</div>{{ t('pos.cartEmpty') }}</div>
        </Sheet>

        <!-- one explicit yes/no before a sale actually fires (Khaled: a
             stray tap used to complete a real sale) — an in-app Sheet, not
             window.confirm(), which a shop's Android "add to home screen"/
             WebView setup can silently auto-dismiss with no visible error -->
        <Sheet v-model="checkoutConfirmOpen" :title="t('pos.confirmCheckoutTitle')">
            <p style="font-size:15px;margin-bottom:18px">{{ t('pos.confirmCheckout', { total: money(total) }) }}</p>
            <button class="btn" :disabled="submitting" @click="proceedCheckout">{{ submitting ? t('pos.processing') : t('pos.confirmCheckoutYes') }}</button>
            <button class="btn ghost" style="margin-top:10px" :disabled="submitting" @click="checkoutConfirmOpen = false; cartOpen = true;">{{ t('common.cancel') }}</button>
        </Sheet>

        <!-- held carts picker -->
        <Sheet v-model="heldSheet" :title="t('pos.heldCarts')">
            <div v-for="h in heldCarts" :key="h.id" class="row" style="cursor:pointer" @click="resumeHeldCart(h.id)">
                <div class="ava">⏸</div>
                <div class="mid">
                    <b>{{ h.label || (quickHold && h.who) || t('pos.heldCartDefaultLabel', { id: h.id }) }}</b>
                    <span>{{ quickHold && h.pieces ? t('pos.heldPieces', { n: h.pieces }) + ' • ' : '' }}{{ h.created_at }}</span>
                </div>
                <button class="btn sm ghost" style="width:auto" @click.stop="deleteHeldCart(h.id)">{{ t('common.delete') }}</button>
            </div>
            <div v-if="!heldCarts.length" class="empty"><div class="big">📋</div>{{ t('pos.noHeldCarts') }}</div>
        </Sheet>

        <!-- scanning an article-level barcode (ambiguous size/color) opens this instead of a dead-end error -->
        <Sheet v-model="scanVariantSheetOpen" :title="scanVariantProduct?.name" :subtitle="t('pos.pickVariantHint')">
            <ColorSizePicker v-if="scanVariantProduct" :product="scanVariantProduct" :only-color="scanVariantOnlyColor" @pick="onScanVariantPick" />
        </Sheet>

        <!-- Baby Park/Seaman: sell a one-off item that isn't in the catalog yet -->
        <Sheet v-model="quickItemOpen" :title="t('pos.quickItem')">
            <div style="font-size:12.5px;color:var(--mut);margin-bottom:12px">{{ t('pos.quickItemHint') }}</div>
            <div class="field">
                <label>{{ t('pos.quickItemName') }}</label>
                <input v-model="quickItemForm.name" type="text">
            </div>
            <div class="field">
                <label>{{ t('pos.quickItemPrice') }}</label>
                <input v-model.number="quickItemForm.price" type="number" inputmode="decimal" min="0">
            </div>
            <div class="field">
                <label>{{ t('pos.qty') }}</label>
                <input v-model.number="quickItemForm.qty" type="number" inputmode="numeric" min="1">
            </div>
            <button class="btn" :disabled="quickItemSubmitting" style="margin-top:8px" @click="submitQuickItem">{{ t('pos.quickItemAdd') }}</button>
        </Sheet>

        <!-- weight/volume quick-entry — the only way a loose kg/litre product gets added to (or edited in) the cart -->
        <Sheet v-model="weightSheet" :title="weightProduct?.name">
            <div v-if="weightProduct" class="card" style="margin-bottom:14px;text-align:center">
                <div style="font-size:32px">{{ weightProduct.emoji }}</div>
                <div style="font-weight:700;margin-top:4px">{{ money(weightProduct.price) }} / {{ weightBigUnit(weightProduct) }}</div>
                <div style="color:var(--mut);font-size:12.5px;margin-top:2px">{{ t('stock.currentStock') }} {{ formatWeightQty(weightProduct, weightProduct.stock) }}</div>
            </div>

            <div class="field">
                <label>{{ t('pos.weightEntryLabel') }}</label>
                <div style="display:flex;gap:8px">
                    <input v-model="weightValue" type="number" inputmode="decimal" step="any" style="flex:1" autofocus>
                    <button class="btn sm ghost" style="width:auto;padding:0 16px" @click="toggleWeightEntryUnit">{{ weightEntryUnit }}</button>
                </div>
            </div>

            <div v-if="weightProduct" style="display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 16px">
                <button v-for="g in weightPresets(weightProduct)" :key="g" class="upill" @click="pickWeightPreset(g)">
                    {{ g < weightDivisor(weightProduct) ? `${g} ${weightSmallUnit(weightProduct)}` : `${g / weightDivisor(weightProduct)} ${weightBigUnit(weightProduct)}` }}
                </button>
            </div>

            <button class="btn" :disabled="!weightValue || Number(weightValue) <= 0" @click="confirmWeightEntry">{{ t('pos.addToCartButton') }}</button>
            <button v-if="weightProduct && cart.some((l) => l.product_id === weightProduct.id && !l.product_variant_id && !l.product_unit_id)" class="btn ghost" style="margin-top:10px;color:var(--rose);border-color:var(--rose)" @click="removeWeightLine">{{ t('common.delete') }}</button>
        </Sheet>

        <!-- receipt sheet — everything except #printable-memo is marked
             no-print, since printing this sheet must only ever produce the
             receipt itself, never the "sale complete" celebration chrome
             around it (see the @media print block below for why that needs
             explicit marking, not just hiding #app) -->
        <Sheet v-model="receiptOpen">
            <div class="no-print" style="text-align:center;margin-bottom:6px"><span style="font-size:34px">🎉</span></div>
            <div class="no-print shttl" style="text-align:center">{{ t('pos.billComplete') }}</div>
            <div v-if="lastSale" class="no-print shsub" style="text-align:center">{{ lastSale.invoice_no }} • {{ money(lastSale.total) }}</div>

            <div v-if="lastSale" id="printable-memo" :class="paperClass">
                <ReceiptMemo :shop="shop" :sale="lastSale" :platform-logo-url="platformLogoUrl" id-suffix="-pos" :show-saving="shoeQuick" />
            </div>

            <div class="no-print btnrow" style="margin-top:16px">
                <button v-if="features.includes('memo_whatsapp')" class="btn wa" style="flex:1" @click="sendMemoWA">📤 WhatsApp</button>
                <button v-if="features.includes('memo_print')" class="btn ghost" style="flex:1" @click="printMemo">{{ t('pos.print') }}</button>
                <button v-if="features.includes('memo_print') && showBluetoothMemo" class="btn ghost" style="flex:1" :disabled="btMemoPrinting || !btMemoReady" @click="printMemoBluetooth">📱 {{ btMemoPrinting || !btMemoReady ? t('bc.bluetoothPreparing') : (btMemoFailed ? '🔄 আবার চেষ্টা' : t('bc.bluetoothPrint')) }}</button>
            </div>
            <MemoBluetoothNote v-if="features.includes('memo_print') && showBluetoothMemo" :status="btMemoStatus" />
            <button class="no-print btn ghost" style="margin-top:10px" @click="receiptOpen = false">{{ t('pos.newSale') }}</button>
        </Sheet>
    </AppLayout>
</template>

<style>
/* 58mm is the width of the cheap thermal "POS58" receipt printers most
   small Bangladeshi shops actually own — narrower type/padding than the
   in-app preview so a full line of text still fits on the paper roll. */
@page thermal58 { size: 58mm auto; margin: 0; }
@page thermal80 { size: 80mm auto; margin: 0; }
@page a4memo { size: A4; margin: 10mm; }

@media print {
    /* the paper-* class lives directly on #printable-memo itself here
       (unlike Sales/Show.vue, where it's on an ancestor wrapper) */
    #printable-memo.paper-58 { page: thermal58; width: 58mm; }
    #printable-memo.paper-80 { page: thermal80; width: 80mm; }
    #printable-memo.paper-a4 { page: a4memo; width: 180mm; }
    #printable-memo .receipt-memo { width: auto !important; margin: 0 !important; border: none !important; }
    /* #printable-memo lives inside <Sheet>, which <Teleport>s to <body> —
       it's a sibling of #app (the whole rest of the app UI), not a child.
       Hiding #app removes it from the layout entirely, so there's nothing
       left to paginate except the receipt itself. (A `visibility: hidden`
       trick was here before — it doesn't remove hidden elements from the
       page's layout flow, so with a fixed 40mm-tall @page elsewhere in this
       app that produced dozens of near-blank pages; see BarcodeLabels/Index.vue.) */
    #app { display: none !important; }
    /* #sheet itself is a fixed-position, height-capped, scrollable modal
       box (it's a bottom sheet on screen) — #printable-memo lives inside
       it, so those constraints must be neutralized too, or the browser
       prints only whatever fit inside that 90vh scroll viewport instead of
       flowing the full receipt down the page. This is what actually let
       the "🎉 Sale Complete!" chrome show up in a printed/PDF-exported
       receipt: marking those elements no-print alone doesn't help if the
       box around them still clips/positions everything as a fixed overlay. */
    #sheet {
        position: static; max-height: none; overflow: visible;
        width: auto; max-width: none; padding: 0; border: 0; border-radius: 0;
        /* left:50% + this translateX is how #sheet centers itself as a
           fixed-position bottom sheet — position:static makes `left` inert,
           but the transform keeps applying regardless of position, shifting
           the whole (now full-width, static-flow) element half its own
           width off to the side. On a narrow 58mm print page that's enough
           to push the receipt entirely off the printable area — the actual
           cause of the blank printed page. */
        left: auto; transform: none;
    }
    #scrim { display: none !important; }
    #printable-memo {
        padding: 2mm 3mm;
        border-radius: 0; font-size: 11px;
    }
    #printable-memo h3 { font-size: 13px; }
}
</style>
