<script setup>
import { Head, usePage } from '@inertiajs/vue3';
import { ref, computed, onMounted, nextTick } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import CameraScanner from '@/Components/CameraScanner.vue';
import ScanIcon from '@/Components/ScanIcon.vue';
import { useI18n } from '@/composables/useI18n';
import { useHardwareScanner } from '@/composables/useHardwareScanner';
import { useToast } from '@/composables/useToast';
import { fetchWithSessionRetry } from '@/support/fetchWithSessionRetry';
import { matchSaleReturnItem } from '@/support/rentalScan';

const props = defineProps({ returnWindowDays: Number, products: Array });
const { t } = useI18n();
const { toast } = useToast();
const page = usePage();
const isOwner = computed(() => page.props.auth?.user?.role === 'owner');
const features = computed(() => page.props.features || []);
const hasMemoWhatsapp = computed(() => features.value.includes('memo_whatsapp'));
const shop = computed(() => page.props.shop || {});
// New Valance (shoe_quick) only: the last bills as tappable rows and one-tap reason chips. Everything below that mentions shoeQuick is skipped for every other shop.
const shoeQuick = computed(() => features.value.includes('shoe_quick'));
const recentSales = ref([]);
const reasonChips = computed(() => ['shoe.exchange.reasonSize', 'shoe.exchange.reasonColour', 'shoe.exchange.reasonDefect', 'shoe.exchange.reasonMind'].map((k) => t(k)));
if (shoeQuick.value) {
    import('../../../../css/newvalance-pos.css');
    onMounted(async () => {
        try {
            const res = await fetch(route('app.returns.lookup') + '?recent=1', { headers: { Accept: 'application/json' } });
            recentSales.value = (await res.json()).sales || [];
        } catch { recentSales.value = []; }
    });
}

const money = (n) => '৳' + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });

// qty comes back either as a decimal-cast model string ("1.000") or a plain
// number depending on which endpoint produced it — always show it trimmed
// of insignificant trailing zeros (1, not 1.000; 0.5, not 0.500).
const qty = (n) => {
    const num = Number(n || 0);
    return Number.isInteger(num) ? String(num) : String(parseFloat(num.toFixed(3)));
};

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

// --- search ---
const q = ref('');
const searching = ref(false);
const results = ref([]);
// what the scanned/typed code itself resolved to (product + size), sales
// or not — a known sticker that was never sold reads differently from a
// code nobody recognises (ReturnController::lookup's `resolved`)
const resolved = ref(null);
const searchError = ref('');
/** The sold line in this bill that the scan pointed at (exact size first, else the article) — shown on the result row so "which invoice sold THIS" is answered at a glance. */
function matchedLine(sale) {
    if (!resolved.value) return null;
    const items = sale.items || [];
    return (resolved.value.variant_id && items.find((i) => i.product_variant_id === resolved.value.variant_id))
        || items.find((i) => i.product_id === resolved.value.product_id)
        || null;
}

async function search() {
    if (!q.value.trim()) return;
    searching.value = true;
    searchError.value = '';
    results.value = [];
    resolved.value = null;
    selectedSale.value = null;
    try {
        const res = await fetch(route('app.returns.lookup') + '?q=' + encodeURIComponent(q.value.trim()), {
            headers: { Accept: 'application/json' },
        });
        const data = await res.json();
        results.value = data.sales || [];
        resolved.value = data.resolved || null;
    } catch (e) {
        searchError.value = 'খুঁজতে সমস্যা হয়েছে, আবার চেষ্টা করুন।';
    } finally {
        searching.value = false;
    }
}

// --- selected sale + lines ---
const selectedSale = ref(null);
// a bill made at ANOTHER branch can be looked up but not processed here: it is taken back at the counter that sold it
const blocked = computed(() => selectedSale.value?.can_process_here === false);
const lineState = ref({}); // sale_item_id -> { qty, condition, checked }
const action = ref('refund'); // 'refund' | 'exchange'
const overrideWindow = ref(false);
const returnReason = ref(''); // free-text, one per return event — see docs/FIX_PLAN.md's Phase 34 design note

function selectSale(sale) {
    selectedSale.value = sale;
    action.value = 'refund';
    overrideWindow.value = false;
    returnReason.value = '';
    newItems.value = [];
    newItemsDiscount.value = 0;
    payments.value = [];
    resultSummary.value = null;
    const state = {};
    // a bill with exactly one returnable line: tick it for the cashier (the Confirm button stays off until a line is ticked)
    const returnable = sale.items.filter((i) => Number(i.returnable_qty) > 0);
    for (const item of sale.items) {
        const auto = returnable.length === 1 && returnable[0].id === item.id;
        state[item.id] = { qty: auto ? Math.min(1, Number(item.returnable_qty)) : 0, condition: 'resalable', checked: auto };
    }
    lineState.value = state;
}

const selectedLines = computed(() => {
    if (!selectedSale.value) return [];
    return selectedSale.value.items
        .filter((item) => lineState.value[item.id]?.checked && Number(lineState.value[item.id]?.qty) > 0)
        .map((item) => ({
            sale_item_id: item.id,
            qty: Number(lineState.value[item.id].qty),
            condition: lineState.value[item.id].condition,
            product_name: item.product_name,
            variant_label: item.variant_label,
            price: item.price,
        }));
});

// --- exchange: new items ---
const newItems = ref([]); // [{product_id, product_variant_id, qty, _name, _price}]
function addNewItemRow() {
    newItems.value.push({ product_id: '', product_variant_id: '', qty: 1 });
}
function removeNewItemRow(idx) {
    newItems.value.splice(idx, 1);
}
function productOf(id) {
    return props.products.find((p) => p.id === Number(id));
}
function variantPrice(row) {
    const p = productOf(row.product_id);
    if (!p) return 0;
    if (row.product_variant_id) {
        const v = p.variants.find((v) => v.id === Number(row.product_variant_id));
        return (v?.price ?? p.price) ?? 0;
    }
    return p.price ?? 0;
}
const newItemsTotal = computed(() => newItems.value.reduce((sum, row) => sum + variantPrice(row) * Number(row.qty || 0), 0));
const newItemsDiscount = ref(0);
const newItemsTotalAfterDiscount = computed(() => Math.max(0, newItemsTotal.value - Number(newItemsDiscount.value || 0)));

// --- exchange: scan to add a new item (camera + hardware), same barcode
// precedence as POS (a variant's own barcode is checked first) but looked
// up via returns.barcode, never pos.barcode — that endpoint ships full
// product cost, which this page deliberately never sends to the browser
// (see ReturnController::presentProductForPicker).
function addScannedItem(productId, variantId) {
    const existing = newItems.value.find((r) => Number(r.product_id) === productId && (variantId ? Number(r.product_variant_id) === variantId : !r.product_variant_id));
    if (existing) {
        existing.qty = Number(existing.qty || 0) + 1;
    } else {
        newItems.value.push({ product_id: productId, product_variant_id: variantId || '', qty: 1 });
    }
}

// --- scan to pick WHICH sold item is being returned (either action) —
// same continuous-scan, barcode-first pattern as Rentals' return screen
// (matchSaleReturnItem). Tried before falling through to "add a new
// exchange item" below, so one scanner button/handler serves both steps:
// a sold item's own barcode selects it for return; anything else (in
// exchange mode) is treated as a new item being given to the customer.
function applySaleReturnMatch(code) {
    if (!selectedSale.value) return null;
    const match = matchSaleReturnItem(selectedSale.value.items, code);
    if (match.status === 'not_found') return null;
    if (match.status === 'fully_returned') {
        return '❌ ' + match.item.product_name + ' — ইতিমধ্যে সম্পূর্ণ ফেরত নেওয়া হয়েছে';
    }
    const item = match.item;
    const line = lineState.value[item.id];
    line.checked = true;
    line.qty = Math.min(item.returnable_qty, Number(line.qty || 0) + 1);
    return '✅ ' + item.product_name + (item.variant_label ? ' (' + item.variant_label + ')' : '') + ' × ' + qty(line.qty);
}

let lastScanCode = '';
let lastScanAt = 0;
async function handleScan(decodedText, onFeedback) {
    const now = Date.now();
    if (decodedText === lastScanCode && now - lastScanAt < 1500) return;
    lastScanCode = decodedText;
    lastScanAt = now;
    if (navigator.vibrate) navigator.vibrate(40);
    const code = decodedText.trim();

    // Before any sale is picked, a scan IS the search — ReturnController::
    // lookup() already matches a sale by any item's barcode (this page's
    // own search placeholder already says "scan/type a barcode"), so just
    // run the same search this box's Enter key runs.
    if (!selectedSale.value) {
        q.value = code;
        onFeedback('🔎 ' + code);
        await search();
        // The results live BEHIND this scanner sheet, so leaving it open
        // read as "it beeps and then shows nothing" (Baby Park, 2026-11-24).
        // Close it and act on what the lookup found: one bill (whichever
        // branch rang it) opens straight into the return/exchange form,
        // several are listed to pick from, none shows the "never sold" state.
        await closeScanner();
        if (results.value.length === 1) {
            selectSale(results.value[0]);
            toast('✅ ' + (results.value[0].shop_name ? results.value[0].shop_name + ' • ' : '') + results.value[0].invoice_no);
        } else if (!results.value.length) {
            toast(resolved.value
                ? t('returns.scanNotSold', { name: resolved.value.product_name + (resolved.value.variant_label ? ' (' + resolved.value.variant_label + ')' : '') })
                : t('returns.noResults'));
        }
        return;
    }

    const returnMatch = applySaleReturnMatch(code);
    if (returnMatch) {
        onFeedback(returnMatch);
        return;
    }

    for (const p of props.products) {
        const v = p.variants?.find((variant) => variant.barcode === code);
        if (v && action.value === 'exchange') {
            addScannedItem(p.id, v.id);
            doneAdded('✅ ' + p.name + ' (' + v.label + ')');
            return;
        }
    }

    const product = props.products.find((p) => p.barcode === code);
    if (product && action.value === 'exchange') {
        if (product.variants?.length) {
            onFeedback('❌ ' + product.name + ' — সাইজ/রং বাছাই করুন');
            return;
        }
        addScannedItem(product.id, null);
        doneAdded('✅ ' + product.name);
        return;
    }

    // Didn't literally match a stored `barcode` column — most printed
    // labels actually encode a ZV/ZC/ZL short code (see BarcodeResolver)
    // that resolves to a product/variant id dynamically rather than being
    // a stored column value, so matchSaleReturnItem's plain string compare
    // above can never catch it. Resolve it the same way the exchange "new
    // item" picker already does, then match THIS sale's own items by id.
    try {
        const res = await fetch(route('app.returns.barcode', code), { headers: { Accept: 'application/json' } });
        const data = await res.json();
        if (data.found) {
            const item = selectedSale.value.items.find((i) => i.product_id === data.product.id
                && (data.variant_id ? i.product_variant_id === data.variant_id : !i.product_variant_id));
            if (item) {
                if (item.returnable_qty <= 0) {
                    onFeedback('❌ ' + item.product_name + ' — ইতিমধ্যে সম্পূর্ণ ফেরত নেওয়া হয়েছে');
                    return;
                }
                const line = lineState.value[item.id];
                line.checked = true;
                line.qty = Math.min(item.returnable_qty, Number(line.qty || 0) + 1);
                onFeedback('✅ ' + item.product_name + (item.variant_label ? ' (' + item.variant_label + ')' : '') + ' × ' + qty(line.qty));
                return;
            }
            if (action.value !== 'exchange') {
                onFeedback('❌ এই বিলে এই বারকোডের পণ্য পাওয়া যায়নি');
                return;
            }
            props.products.push(data.product);
            if (data.variant_id) {
                const v = data.product.variants?.find((variant) => variant.id === data.variant_id);
                addScannedItem(data.product.id, data.variant_id);
                doneAdded('✅ ' + data.product.name + (v ? ' (' + v.label + ')' : ''));
            } else if (data.product.variants?.length) {
                onFeedback('❌ ' + data.product.name + ' — সাইজ/রং বাছাই করুন');
            } else {
                addScannedItem(data.product.id, null);
                doneAdded('✅ ' + data.product.name);
            }
        } else {
            onFeedback('❌ পণ্য পাওয়া যায়নি: ' + decodedText);
        }
    } catch (e) {
        onFeedback('❌ পণ্য পাওয়া যায়নি: ' + decodedText);
    }
}

// hardware (USB/Bluetooth keyboard-wedge) scanner — always live on this
// page: before a sale is picked it searches (same as this page's own
// barcode-capable search box), after a sale is picked it's handleScan's
// return-item/new-item matching above.
useHardwareScanner((code) => handleScan(code, (msg) => toast(msg)), true);

// camera scanner — the shared CameraScanner overlay, NOT a <Sheet>: closing a
// Sheet runs history.back() (useSheetHistoryDepth), a real navigation that
// makes Inertia remount this whole page with preserveState:false — so the
// picked bill and the new items typed so far vanished the moment the camera
// closed and the screen "went back to the start" (Baby Park, 2026-11-24).
const scannerOpen = ref(false);
const cameraRef = ref(null);
async function openScanner() {
    scannerOpen.value = true;
    await nextTick();
    cameraRef.value?.open();
}
async function closeScanner() {
    if (cameraRef.value) await cameraRef.value.close();
    scannerOpen.value = false;
}
// a new exchange item went in: tell the cashier and go back to the form
// (another one is a single tap on 📷 away) instead of leaving the camera
// covering the screen with nothing visibly changed
function doneAdded(msg) {
    toast(msg);
    closeScanner();
}

// Sales/Show.vue's "ফেরত / এক্সচেঞ্জ" button lands here with ?sale_id=123 —
// jump straight to that sale instead of making the cashier re-type/re-scan
// the invoice they were already looking at.
onMounted(async () => {
    const saleId = new URLSearchParams(window.location.search).get('sale_id');
    if (!saleId) return;
    try {
        const res = await fetch(route('app.returns.lookup') + '?sale_id=' + encodeURIComponent(saleId), {
            headers: { Accept: 'application/json' },
        });
        const data = await res.json();
        if (data.sales?.[0]) selectSale(data.sales[0]);
    } catch (e) { /* non-critical — cashier can still search manually */ }
});

const estimatedRefund = computed(() => {
    // client-side estimate only, for display before submit — the server
    // recomputes this authoritatively from the locked sale/sale_item rows
    if (!selectedSale.value) return 0;
    const subtotal = Number(selectedSale.value.subtotal) || 0;
    const discount = Number(selectedSale.value.discount) || 0;
    return selectedLines.value.reduce((sum, line) => {
        const item = selectedSale.value.items.find((i) => i.id === line.sale_item_id);
        if (!item) return sum;
        const lineTotal = item.price * item.qty - item.discount;
        const allocated = subtotal > 0 ? discount * (lineTotal / subtotal) : 0;
        const netPaidForLine = Math.max(0, lineTotal - allocated);
        const perUnit = item.qty > 0 ? netPaidForLine / item.qty : 0;
        return sum + perUnit * line.qty;
    }, 0);
});

const netSettlement = computed(() => newItemsTotalAfterDiscount.value - estimatedRefund.value);

// --- payments (for an exchange price top-up) ---
const payments = ref([]);
function addPaymentRow() {
    payments.value.push({ method: 'cash', amount: 0 });
}

// --- submit ---
const submitting = ref(false);
const errorMsg = ref('');
const resultSummary = ref(null);

async function submit() {
    if (blocked.value) {
        errorMsg.value = selectedSale.value.blocked_message;
        return;
    }
    if (!selectedSale.value || !selectedLines.value.length) {
        errorMsg.value = 'অন্তত একটা আইটেম বাছাই করুন।';
        return;
    }
    submitting.value = true;
    errorMsg.value = '';

    const payload = {
        sale_id: selectedSale.value.id,
        action: action.value,
        lines: selectedLines.value.map((l) => ({ sale_item_id: l.sale_item_id, qty: l.qty, condition: l.condition })),
        override_window: overrideWindow.value,
        reason: returnReason.value.trim() || null,
    };
    if (action.value === 'exchange') {
        payload.new_items = newItems.value
            .filter((r) => r.product_id && Number(r.qty) > 0)
            .map((r) => ({ product_id: Number(r.product_id), product_variant_id: r.product_variant_id ? Number(r.product_variant_id) : null, qty: Number(r.qty) }));
        payload.new_items_discount = Number(newItemsDiscount.value || 0);
        payload.payments = payments.value.filter((p) => Number(p.amount) > 0).map((p) => ({ method: p.method, amount: Number(p.amount) }));
    }

    try {
        const res = await fetchWithSessionRetry(route('app.returns.process'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify(payload),
        });
        const data = await res.json();
        if (!res.ok) {
            errorMsg.value = data.message || Object.values(data.errors || {})[0]?.[0] || 'একটা সমস্যা হয়েছে।';
            return;
        }
        resultSummary.value = data;
        selectedSale.value = null;
        results.value = [];
        q.value = '';
    } catch (e) {
        errorMsg.value = 'নেটওয়ার্ক সমস্যা — আবার চেষ্টা করুন।';
    } finally {
        submitting.value = false;
    }
}

function printMemo() {
    window.print();
}

const conditionEmoji = (condition) => ({ resalable: '✅', damaged: '🗑', lost: '📭' })[condition] || '🗑';

function sendMemoWA() {
    const r = resultSummary.value;
    if (!r) return;
    const phone = r.sale.customer?.phone || '';
    const num = phone ? '88' + phone.replace(/\D/g, '').replace(/^88/, '') : '';
    // Khaled's explicit ask: the memo is always English, and shop name
    // always uses the shop's English name.
    const shopName = shop.value?.name_en || shop.value?.name || 'Zaylotix POS';

    let lines = `*${shopName}*\n${'─'.repeat(16)}\nOriginal Invoice: ${r.sale.invoice_no}\n${'─'.repeat(16)}\nReturned:\n`;
    lines += r.returns.map((ret) => `${conditionEmoji(ret.condition)} ${qty(ret.qty)} unit — ${money(ret.refund)}`).join('\n');
    lines += `\nTotal Refund: ${money(r.total_refund)}`;

    if (r.exchange_sale) {
        lines += `\n${'─'.repeat(16)}\nGiven:\n`;
        lines += (r.exchange_sale.items || []).map((it) => `🔄 ${it.product_name}${it.variant_label ? ' (' + it.variant_label + ')' : ''} — ${qty(it.qty)} × ${money(it.price)}`).join('\n');
        const net = Number(r.exchange_sale.net_settlement || 0);
        lines += `\nPrice Difference: ${net > 0 ? 'You paid ' + money(net) : net < 0 ? 'You received ' + money(Math.abs(net)) : 'No difference'}`;
    }

    lines += `\n\nThank you 🙏`;
    window.open('https://wa.me/' + num + '?text=' + encodeURIComponent(lines), '_blank');
}
</script>

<template>
    <Head :title="t('returns.pageTitle')" />
    <AppLayout active="returns">
        <div class="pgttl">{{ t('returns.pageTitle') }}</div>

        <div v-if="!resultSummary">
            <div class="field">
                <label>{{ t('returns.searchPlaceholder') }}</label>
                <div style="display:flex;gap:8px">
                    <input v-model="q" @keyup.enter="search" :placeholder="t('returns.searchPlaceholder')">
                    <button class="btn ghost" style="width:auto;padding:0 14px" @click="openScanner"><ScanIcon /></button>
                    <button class="btn" style="width:auto;padding:0 18px" :disabled="searching" @click="search">{{ t('returns.search') }}</button>
                </div>
            </div>

            <div v-if="searchError" style="color:var(--rose);font-size:13px">{{ searchError }}</div>

            <div v-if="shoeQuick && recentSales.length && !results.length && !selectedSale && !q" class="vm-recent" data-test="recent-bills">
                <b>{{ t('shoe.exchange.recent') }}</b>
                <div class="vm-note">{{ t('shoe.exchange.recentSub') }}</div>
                <button v-for="sale in recentSales" :key="sale.id" type="button" class="vm-recent-row" :data-test="'recent-' + sale.invoice_no" @click="selectSale(sale)">
                    <span><b>{{ sale.invoice_no }}</b> · {{ sale.shop_name || sale.origin_shop_name }}<br><small>{{ sale.date }} · {{ sale.customer?.name || 'ওয়াক-ইন' }}</small></span>
                    <b>{{ money(sale.total) }}</b>
                </button>
            </div>

            <div v-if="results.length && !selectedSale">
                <div v-for="sale in results" :key="sale.id" class="row" style="width:100%;text-align:left;cursor:pointer" @click="selectSale(sale)">
                    <div class="ava">🧾</div>
                    <div class="mid">
                        <b>{{ sale.invoice_no }}</b><span :style="sale.origin_shop_name ? 'color:var(--gold2)' : 'color:var(--mut)'"> 🏬 {{ sale.shop_name || sale.origin_shop_name }}</span>
                        <span>{{ sale.date }} • {{ sale.customer?.name || 'ওয়াক-ইন' }} • {{ money(sale.total) }}</span>
                        <!-- the scanned item's own line in this bill: size/colour, qty, price -->
                        <span v-if="matchedLine(sale)" style="color:var(--sky)">✅ {{ matchedLine(sale).product_name }}<template v-if="matchedLine(sale).variant_label"> ({{ matchedLine(sale).variant_label }})</template> × {{ matchedLine(sale).qty }} • {{ money(matchedLine(sale).price) }}</span>
                    </div>
                    <div class="end">
                        <span v-if="!sale.within_window" style="color:var(--rose);font-size:12px">সময় শেষ</span>
                        <span v-else>›</span>
                    </div>
                </div>
            </div>
            <!-- a real sticker that no branch ever sold is a clear answer, not a shrug -->
            <div v-else-if="q && !results.length && !searching && resolved" class="empty" style="color:var(--gold2)">
                <div class="big">🏷</div>{{ t('returns.scanNotSold', { name: resolved.product_name + (resolved.variant_label ? ' (' + resolved.variant_label + ')' : '') }) }}
            </div>
            <div v-else-if="q && !results.length && !searching" class="empty"><div class="big">🔎</div>{{ t('returns.noResults') }}</div>

            <div v-if="selectedSale" class="card" style="margin-top:16px">
                <div style="display:flex;justify-content:space-between;align-items:center">
                    <b>{{ selectedSale.invoice_no }}</b>
                    <button class="btn ghost" style="width:auto;padding:4px 12px;font-size:12px" @click="selectedSale = null">✕</button>
                </div>
                <div style="color:var(--mut);font-size:13px;margin-top:4px">{{ selectedSale.date }} • {{ money(selectedSale.total) }} • {{ selectedSale.customer?.name || 'ওয়াক-ইন' }}</div>
                <div v-if="selectedSale.origin_shop_name" class="card" style="background:var(--roseSoft);margin-top:8px;padding:10px 12px;color:var(--rose);font-weight:700">
                    🚫 {{ selectedSale.blocked_message || t('returns.crossBranchHint', { shop: selectedSale.origin_shop_name }) }}
                </div>

                <div v-if="!selectedSale.within_window" class="card" style="background:var(--roseSoft);margin-top:10px">
                    <div style="color:var(--rose);font-weight:700">{{ t('returns.windowExpired') }}</div>
                    <label v-if="isOwner" style="display:flex;gap:8px;align-items:center;margin-top:8px">
                        <input type="checkbox" v-model="overrideWindow"> {{ t('returns.ownerOverride') }}
                    </label>
                </div>

                <div style="margin-top:14px;display:flex;justify-content:space-between;align-items:center">
                    <div style="font-weight:700">{{ t('returns.items') }}</div>
                    <button class="btn ghost" style="width:auto;padding:4px 12px;font-size:13px" @click="openScanner"><ScanIcon /> স্ক্যান</button>
                </div>
                <div v-for="item in selectedSale.items" :key="item.id" class="row" style="width:100%;flex-wrap:wrap">
                    <div class="mid" style="flex:1 1 100%;min-width:0">
                        <b>{{ item.product_name }}</b><span v-if="item.variant_label">{{ item.variant_label }}</span>
                        <span>{{ money(item.price) }} × {{ qty(item.qty) }} • {{ t('returns.returnableQty') }}: {{ qty(item.returnable_qty) }}</span>
                    </div>
                    <template v-if="item.returnable_qty > 0 && lineState[item.id]">
                        <div style="display:flex;gap:8px;align-items:center;flex:1 1 100%">
                            <input type="checkbox" :disabled="blocked" v-model="lineState[item.id].checked" @change="lineState[item.id].checked ? (Number(lineState[item.id].qty) <= 0 && (lineState[item.id].qty = Math.min(1, item.returnable_qty))) : (lineState[item.id].qty = 0)">
                            <input type="number" :disabled="blocked" v-model="lineState[item.id].qty" @input="Number(lineState[item.id].qty) > 0 && (lineState[item.id].checked = true)" :max="item.returnable_qty" min="0" step="any" style="width:70px">
                            <select :disabled="blocked" v-model="lineState[item.id].condition" style="flex:1;min-width:0">
                                <option value="resalable">{{ t('returns.conditionGood') }}</option>
                                <option value="damaged">{{ t('returns.conditionDamaged') }}</option>
                                <option value="lost">{{ t('returns.conditionLost') }}</option>
                            </select>
                        </div>
                    </template>
                </div>

                <div style="margin-top:16px;display:flex;gap:10px">
                    <button class="btn" :class="{ ghost: action !== 'refund' }" style="flex:1" :disabled="blocked" @click="action = 'refund'">{{ t('returns.actionRefund') }}</button>
                    <button class="btn" :class="{ ghost: action !== 'exchange' }" style="flex:1" :disabled="blocked" @click="action = 'exchange'">{{ t('returns.actionExchange') }}</button>
                </div>

                <div v-if="action === 'exchange'" style="margin-top:14px">
                    <div style="font-weight:700">{{ t('returns.newItemsTitle') }}</div>
                    <div v-for="(row, idx) in newItems" :key="idx" class="f2" style="margin-top:8px;align-items:end">
                        <div class="field">
                            <label>পণ্য</label>
                            <select v-model="row.product_id">
                                <option value="">—</option>
                                <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                        </div>
                        <div class="field" v-if="productOf(row.product_id)?.variants?.length">
                            <label>সাইজ/রং</label>
                            <select v-model="row.product_variant_id">
                                <option value="">—</option>
                                <option v-for="v in productOf(row.product_id).variants" :key="v.id" :value="v.id">{{ v.label }} ({{ v.stock }})</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>পরিমাণ</label>
                            <div style="display:flex;gap:6px">
                                <input type="number" v-model="row.qty" min="1" step="1" style="width:70px">
                                <button class="btn ghost" style="width:auto;padding:0 10px" @click="removeNewItemRow(idx)">✕</button>
                            </div>
                        </div>
                    </div>
                    <div style="display:flex;gap:8px;margin-top:8px">
                        <button class="btn ghost" style="flex:1" @click="addNewItemRow">{{ t('returns.addNewItem') }}</button>
                        <button class="btn ghost" style="width:auto;padding:0 16px" @click="openScanner"><ScanIcon /> নতুন পণ্য স্ক্যান</button>
                    </div>

                    <div class="field" style="margin-top:10px">
                        <label>নতুন আইটেমে ডিসকাউন্ট <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                        <input type="number" v-model="newItemsDiscount" min="0" :max="newItemsTotal" step="any">
                    </div>

                    <div class="card" style="margin-top:12px;background:var(--surface2)">
                        <div>আগে এই বিলে দেওয়া হয়েছিল: {{ money(selectedSale.tendered) }}</div>
                        <div>নতুন আইটেমের মূল্য: {{ money(newItemsTotal) }}</div>
                        <div v-if="Number(newItemsDiscount) > 0">ডিসকাউন্ট: − {{ money(newItemsDiscount) }}</div>
                        <div v-if="Number(newItemsDiscount) > 0" style="font-weight:700">ডিসকাউন্টের পর নতুন আইটেমের মূল্য: {{ money(newItemsTotalAfterDiscount) }}</div>
                        <div>আনুমানিক রিফান্ড ক্রেডিট (ফেরত দেওয়া আইটেমের জন্য): {{ money(estimatedRefund) }}</div>
                        <div style="font-weight:700;margin-top:4px">{{ netSettlement > 0 ? 'কাস্টমারের থেকে আরও নিতে হবে' : netSettlement < 0 ? 'কাস্টমারকে ফেরত দিতে হবে' : 'আর কিছু দিতে/নিতে হবে না' }}{{ netSettlement !== 0 ? ': ' + money(Math.abs(netSettlement)) : '' }}</div>
                    </div>

                    <div v-if="netSettlement > 0" style="margin-top:10px">
                        <div style="font-weight:700">{{ t('returns.collectPayment') }}</div>
                        <div v-for="(p, idx) in payments" :key="idx" class="f2" style="margin-top:6px">
                            <select v-model="p.method"><option value="cash">ক্যাশ</option><template v-if="features.includes('pay_bank_card')"><option value="bank">ব্যাংক</option><option value="card">কার্ড</option></template><option v-else value="bkash">বিকাশ</option><option value="nagad">নগদ</option></select>
                            <input type="number" v-model="p.amount" min="0" step="any">
                        </div>
                        <button class="btn ghost" style="margin-top:6px" @click="addPaymentRow">+ পেমেন্ট যোগ করুন</button>
                    </div>
                </div>

                <div v-if="action === 'refund'" class="card" style="margin-top:12px;background:var(--surface2)">
                    <div style="font-weight:700">{{ t('returns.totalRefund') }}: {{ money(estimatedRefund) }}</div>
                </div>

                <div class="field" style="margin-top:14px">
                    <label>{{ t('returns.reasonLabel') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                    <div v-if="shoeQuick" class="vm-reasons" data-test="reason-chips">
                        <button v-for="r in reasonChips" :key="r" type="button" class="vm-chip" :class="{ on: returnReason === r }" @click="returnReason = r">{{ r }}</button>
                    </div>
                    <input v-model="returnReason" :placeholder="t('returns.reasonPlaceholder')">
                </div>

                <div v-if="errorMsg" style="color:var(--rose);margin-top:10px">{{ errorMsg }}</div>

                <div v-if="!selectedLines.length && !blocked" style="color:var(--dim);margin-top:10px">{{ t('returns.tickFirst') }}</div>

                <button class="btn" style="margin-top:16px" :disabled="submitting || !selectedLines.length || blocked" @click="submit">
                    {{ submitting ? '...' : t('returns.submit') }}
                </button>
            </div>
        </div>

        <div v-else class="card" id="returnMemo">
            <!-- Khaled's explicit ask: the memo (this is what actually
                 prints) is always English, regardless of the shop's own
                 UI language — plain English literals here, not t(). -->
            <div style="text-align:center;font-weight:800;font-size:18px">Return Successful</div>
            <div style="margin-top:10px">Original Invoice: <b>{{ resultSummary.sale.invoice_no }}</b></div>
            <div style="margin-top:6px;font-weight:700">Returned:</div>
            <div v-for="r in resultSummary.returns" :key="r.id">
                {{ conditionEmoji(r.condition) }} {{ qty(r.qty) }} unit — {{ money(r.refund) }}
            </div>
            <div style="margin-top:8px;font-weight:700">Total Refund: {{ money(resultSummary.total_refund) }}
                <span v-if="resultSummary.refund_due_portion > 0" style="color:var(--mut);font-size:12px">Applied to due balance</span>
            </div>
            <template v-if="resultSummary.exchange_sale">
                <div style="margin-top:8px;font-weight:700">Given:</div>
                <div v-for="(it, idx) in resultSummary.exchange_sale.items" :key="idx">
                    🔄 {{ it.product_name }}{{ it.variant_label ? ' ('+it.variant_label+')' : '' }} — {{ qty(it.qty) }} × {{ money(it.price) }}
                </div>
                <div v-if="resultSummary.exchange_sale.discount > 0" style="margin-top:4px">Discount given: {{ money(resultSummary.exchange_sale.discount) }}</div>
                <div style="margin-top:4px">New Invoice: <b>{{ resultSummary.exchange_sale.invoice_no }}</b> — {{ money(resultSummary.exchange_sale.total) }}</div>
                <div style="margin-top:4px;font-weight:700">
                    Price Difference:
                    {{ resultSummary.exchange_sale.net_settlement > 0
                        ? 'Customer paid ' + money(resultSummary.exchange_sale.net_settlement)
                        : resultSummary.exchange_sale.net_settlement < 0
                            ? 'Customer received ' + money(Math.abs(resultSummary.exchange_sale.net_settlement))
                            : 'No difference' }}
                </div>
            </template>
            <div v-if="resultSummary.points_deducted" style="margin-top:6px;color:var(--mut);font-size:13px">Loyalty points deducted: {{ resultSummary.points_deducted }}</div>

            <div class="no-print" style="margin-top:16px;display:flex;gap:10px">
                <button class="btn" @click="printMemo">{{ t('returns.print') }}</button>
                <button v-if="hasMemoWhatsapp" class="btn wa" @click="sendMemoWA">📤 WhatsApp</button>
                <button class="btn ghost" @click="resultSummary = null">{{ t('common.close') || 'বন্ধ' }}</button>
            </div>
        </div>

        <CameraScanner v-if="scannerOpen" ref="cameraRef" @scan="handleScan" @close="scannerOpen = false" @error="toast('❌ ক্যামেরা পাওয়া যায়নি')" />
    </AppLayout>
</template>
