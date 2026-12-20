<script setup>
import { computed, onMounted, watch, nextTick } from 'vue';

/**
 * The actual printed/WhatsApp-matching memo markup — used both by
 * Sales/Show.vue (the real, live memo) and Settings/ReceiptLabel.vue (a
 * live preview with sample data), so the two can never visually drift
 * apart. All visibility is driven by shop.memo_settings (already merged
 * with Shop::MEMO_SETTINGS_DEFAULTS server-side — see Shop::toArrayForUser()).
 */
const props = defineProps({
    shop: { type: Object, required: true },
    sale: { type: Object, required: true },
    platformLogoUrl: { type: String, default: null },
    idSuffix: { type: String, default: '' }, // keeps DOM ids unique when more than one instance renders at once (e.g. the settings preview)
    showBarcodeAndQr: { type: Boolean, default: true },
    // New Valance (shoe_quick) only: adds a "Total saving" line (all line discounts + the bill discount). Off by default, so every other shop's memo is unchanged.
    showSaving: { type: Boolean, default: false },
});

// Khaled's explicit ask: the printed/shared memo is ALWAYS English,
// regardless of the shop's own UI language (shop.lang) — a customer-
// facing receipt, unlike the rest of the app, which stays per-shop i18n.
// So this component deliberately does NOT use useI18n()'s t() for any
// memo content — every label here is a literal English string.
const money = (n) => '৳' + Math.round(n).toLocaleString('en-IN');

const settings = computed(() => props.shop?.memo_settings || {});
const totalSaving = computed(() => (props.sale.items || []).reduce((n, l) => n + (Number(l.discount) || 0), 0) + (Number(props.sale.discount) || 0));
const tableOrder = computed(() => props.sale.tableOrder || props.sale.table_order);
const shopDisplayName = computed(() => props.shop?.name_en || props.shop?.name || 'Zaylotix POS');
// a counter with no number of its own carries a "PENDING-xxxx" placeholder in shops.phone: never print that on a customer's receipt
const realPhone = computed(() => (props.shop?.phone && !String(props.shop.phone).startsWith('PENDING-') ? props.shop.phone : ''));

const dueRemainder = computed(() => {
    const tendered = (props.sale.payments || []).reduce((sum, p) => sum + Number(p.amount), 0);
    return Math.max(0, Number(props.sale.total) - tendered);
});
const tenderedTotal = computed(() => (props.sale.payments || []).reduce((sum, p) => sum + Number(p.amount), 0));
const changeReturned = computed(() => Math.max(0, tenderedTotal.value - Number(props.sale.total)));

const PAYMENT_LABELS = { cash: 'Cash', bkash: 'bKash', nagad: 'Nagad', bank: 'Bank', card: 'Card', credit: 'Credit', split: 'Split' };
const paymentMethodLabel = computed(() => PAYMENT_LABELS[props.sale.payment_mode] || props.sale.payment_mode);
const ORDER_SOURCE_LABELS = { delivery: 'Delivery', takeaway: 'Takeaway', dine_in: 'Dine-in' };

const barcodeId = computed(() => 'memo-barcode-svg' + props.idSuffix);
const shopQrId = computed(() => 'memo-shop-qr' + props.idSuffix);

// Khaled: a client wanted their shop's own Facebook page as a scannable QR
// on the printed memo — reuses shops.website (already the exact field the
// "ওয়েবসাইট / Facebook পেজ" settings field writes to, typed without a
// protocol, e.g. "facebook.com/babypark"), so no new shop field was needed.
const shopQrUrl = computed(() => {
    const site = props.shop?.website?.trim();
    if (!site) return null;
    return /^https?:\/\//i.test(site) ? site : 'https://' + site;
});

async function renderCodes() {
    if (!props.showBarcodeAndQr) return;
    await nextTick();
    const { default: JsBarcode } = await import('jsbarcode');
    const el = document.getElementById(barcodeId.value);
    if (el && props.sale.id) {
        try {
            JsBarcode(el, 'INV-' + props.sale.id, { format: 'CODE128', width: 1.3, height: 30, fontSize: 9, margin: 2 });
        } catch (e) { /* non-numeric sample id in preview mode — harmless */ }
    }
    // Only the shop's OWN website / Facebook QR, and only when the owner switched it on. The customer-rating QR
    // that used to sit above it was removed from every receipt (Khaled, 2026-11-26) — a shop that wants a QR
    // puts its own page there; nothing is added to the bill on its behalf.
    if (settings.value.show_shop_qr && shopQrUrl.value) {
        const QRCode = (await import('qrcode')).default;
        const shopQrEl = document.getElementById(shopQrId.value);
        if (shopQrEl) {
            try { await QRCode.toCanvas(shopQrEl, shopQrUrl.value, { width: 90, margin: 1 }); } catch (e) { /* non-critical */ }
        }
    }
}
onMounted(renderCodes);
watch(() => [props.sale.id, props.sale.invoice_no, settings.value.show_shop_qr, props.shop?.website], renderCodes);
</script>

<template>
    <div class="receipt-memo" :class="['paper-' + (settings.paper_width || '58mm').replace('mm', ''), { 'rm-framed': settings.show_frame }]">
        <img v-if="shop?.logo_url && settings.show_logo !== false" :src="shop.logo_url" class="rm-logo">
        <h3>{{ shopDisplayName }}</h3>
        <div class="rc-sub">
            <template v-if="realPhone">📞 {{ realPhone }}</template><template v-if="shop?.area"><template v-if="realPhone"> • </template>{{ shop.area }}</template>
            <template v-if="settings.show_email && shop?.email"><br>✉ {{ shop.email }}</template>
            <template v-if="settings.show_website && shop?.website"><br>🌐 {{ shop.website }}</template>
            <template v-if="settings.show_bin && shop?.bin_no && sale.vat > 0"><br>BIN: {{ shop.bin_no }}</template>
            <template v-if="settings.show_trade_license && shop?.trade_license_no"><br>Trade License: {{ shop.trade_license_no }}</template>
            <template v-if="settings.show_tin && shop?.tin_no"><br>TIN: {{ shop.tin_no }}</template>
            <br>Memo — {{ sale.invoice_no }} • {{ sale.date }} {{ sale.time }}
            <template v-if="sale.isOfflinePending"><br><span class="rm-offline-pending">⏳ Offline bill — final number after sync</span></template>
            <template v-if="settings.show_cashier && sale.user?.name"><br>Served by: {{ sale.user.name }}</template>
            <template v-if="tableOrder">
                <br>Order #{{ tableOrder.id }} • {{ ORDER_SOURCE_LABELS[tableOrder.order_source] || 'Dine-in' }}{{ tableOrder.table?.name ? ' — ' + tableOrder.table.name : '' }}
                <template v-if="tableOrder.waiter_name"> • {{ tableOrder.waiter_name }}</template>
            </template>
        </div>
        <div class="rm-customer">
            Customer: {{ sale.customer?.name || 'Walk-in customer' }}<template v-if="settings.show_customer_phone && sale.customer?.phone"> • {{ sale.customer.phone }}</template>
        </div>
        <div v-for="l in sale.items" :key="l.id" class="rc-l">
            <span>
                {{ l.product_name }}{{ (l.unit_label || l.variant_label) ? ' (' + (l.unit_label || l.variant_label) + ')' : '' }} ×{{ l.qty }}
                <template v-if="l.discount > 0"><br><span class="rm-item-discount">Discount −{{ money(l.discount) }}</span></template>
            </span>
            <b>{{ money(l.price * l.qty - (l.discount || 0)) }}</b>
        </div>
        <div class="rm-subtotal"><span>Subtotal</span><span>{{ money(sale.subtotal) }}</span></div>
        <div v-if="sale.discount > 0" class="rc-l"><span>Discount{{ sale.coupon_code ? ` (${sale.coupon_code})` : '' }}</span><b>− {{ money(sale.discount) }}</b></div>
        <div v-if="showSaving && totalSaving > 0" class="rc-l"><span>Total saving</span><b>{{ money(totalSaving) }}</b></div>
        <div v-if="sale.service_charge > 0" class="rc-l"><span>Service Charge</span><b>+ {{ money(sale.service_charge) }}</b></div>
        <div v-if="sale.vat > 0" class="rc-l"><span>VAT<template v-if="settings.show_vat_inclusive_note"> (included in price)</template></span><b>{{ money(sale.vat) }}</b></div>
        <div class="rc-t"><span>Total</span><span>{{ money(sale.total) }}</span></div>
        <div v-if="settings.show_payment_method" class="rm-meta-line"><span>Payment Method</span><b>{{ paymentMethodLabel }}</b></div>
        <div v-if="settings.show_tendered_change && tenderedTotal > 0" class="rm-meta-line"><span>Tendered</span><b>{{ money(tenderedTotal) }}</b></div>
        <div v-if="settings.show_tendered_change && changeReturned > 0" class="rm-meta-line"><span>Change</span><b>{{ money(changeReturned) }}</b></div>
        <div v-if="sale.points_redeemed || sale.points_earned" class="rm-points">
            <span v-if="sale.points_redeemed">{{ sale.points_redeemed }} points redeemed </span>
            <span v-if="sale.points_earned">{{ sale.points_earned }} points earned</span>
        </div>
        <div v-if="dueRemainder > 0" class="rm-due">Due balance — {{ money(dueRemainder) }}</div>
        <div class="rc-f">{{ shop?.receipt_footer || 'Thank you! Please come again' }}</div>
        <div v-if="settings.show_exchange_policy && settings.exchange_policy_text" class="rm-exchange">{{ settings.exchange_policy_text }}</div>
        <template v-if="showBarcodeAndQr">
            <div class="rm-barcode-wrap"><svg :id="barcodeId"></svg></div>
            <div v-if="settings.show_shop_qr && shopQrUrl" class="rm-qr-wrap">
                <canvas :id="shopQrId"></canvas>
                <div class="rm-qr-hint">{{ shop?.website }}</div>
            </div>
        </template>
        <!-- Khaled: every shop's memo carries this by default — the platform
             credit is the wordmark line itself now, with the logo (when the
             admin has set one) sitting above it rather than replacing it -->
        <div class="rc-brand">
            <img v-if="platformLogoUrl" :src="platformLogoUrl" alt="Zaylotix">
            <div>Powered by Zaylotix · visit zaylotix.com</div>
        </div>
    </div>
</template>

<style>
.receipt-memo { font-size: 11px; }
.receipt-memo h3 { font-size: 13px; margin: 0 0 4px; text-align: center; }
.rm-logo { max-width: 120px; display: block; margin: 0 auto 8px; }
.receipt-memo .rc-sub { font-size: 10px; text-align: center; margin-bottom: 6px; color: #555; }
.rm-customer { font-size: 11px; color: #666; margin-bottom: 6px; }
.receipt-memo .rc-l { display: flex; justify-content: space-between; padding: 2px 0; }
.receipt-memo .rc-l span:first-child { word-break: break-word; padding-right: 6px; }
.rm-item-discount { color: #c0392b; font-size: 10.5px; }
.rm-subtotal { display: flex; justify-content: space-between; padding: 2px 0; font-size: 10.5px; color: #555; border-top: 1px dashed #999; margin-top: 4px; padding-top: 4px; }
.receipt-memo .rc-t { display: flex; justify-content: space-between; font-weight: 800; font-size: 13px; border-top: 1px dashed #000; margin-top: 4px; padding-top: 4px; }
.rm-meta-line { display: flex; justify-content: space-between; padding: 1px 0; font-size: 10.5px; color: #555; }
.rm-points { text-align: center; color: #555; margin-top: 6px; font-size: 10.5px; }
.rm-due { text-align: center; color: #c0392b; font-weight: 700; margin-top: 8px; font-size: 12px; }
.rm-offline-pending { color: #c0392b; font-weight: 700; }
.receipt-memo .rc-f { text-align: center; color: #555; margin-top: 8px; font-size: 10.5px; white-space: pre-wrap; }
.rm-exchange { text-align: center; color: #555; margin-top: 4px; font-size: 9.5px; white-space: pre-wrap; }
.rm-barcode-wrap { display: flex; justify-content: center; margin-top: 8px; }
.rm-qr-wrap { display: flex; flex-direction: column; align-items: center; margin-top: 6px; gap: 2px; }
.rm-qr-hint { font-size: 9px; color: #666; }
.receipt-memo .rc-brand { text-align: center; font-size: 9px; color: #999; margin-top: 10px; }
.receipt-memo .rc-brand img { height: 14px; vertical-align: middle; opacity: .7; }

/* on-screen (settings preview) sizing — the @media print block in
   Sales/Show.vue takes over width/padding for the real printed page */
.receipt-memo { width: 280px; margin: 0 auto; padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 4px; }

/* Phase 45 — optional solid frame around the whole memo (Baby Park's
   "professional framed receipt" ask). A real printed border, so it must
   survive both the @media print path (which strips the preview border
   above via `border: none !important`) and the Bluetooth capture — hence
   its own class with !important of its own, only when the toggle is on. */
.receipt-memo.rm-framed { border: 2px solid #000 !important; border-radius: 0; padding: 12px 10px !important; }

/* Thermal rolls (58/80mm) are one-colour: the printer turns every grey into a
   scatter of dots, so the memo's grey text (#555/#666/#999, 9-10px) printed
   faint and "jhapsha" (Liberty Bali: "receipt print hole valo kore dhorteche
   na"). On a thermal roll only, print every line solid black, one weight
   heavier, and give the shop logo hard black-and-white contrast instead of a
   dithered grey. Screen, the Bluetooth capture and A4 prints are untouched.
   The paper-* class sits on #printable-memo itself or on a wrapper, so the
   selector takes either. */
@media print {
    .paper-58 .receipt-memo, .paper-80 .receipt-memo, .receipt-memo.paper-58, .receipt-memo.paper-80 { font-weight: 600; }
    .paper-58 .receipt-memo *, .paper-80 .receipt-memo * { color: #000 !important; opacity: 1 !important; text-shadow: none !important; }
    .paper-58 .receipt-memo h3, .paper-80 .receipt-memo h3, .paper-58 .receipt-memo .rc-t, .paper-80 .receipt-memo .rc-t, .paper-58 .receipt-memo .rm-due, .paper-80 .receipt-memo .rm-due { font-weight: 800; }
    .paper-58 .receipt-memo .rm-logo, .paper-80 .receipt-memo .rm-logo { filter: grayscale(1) contrast(4) brightness(1.05); }
    .paper-58 .receipt-memo .rc-brand img, .paper-80 .receipt-memo .rc-brand img { filter: grayscale(1) contrast(4); }
    .paper-58 .receipt-memo .rm-item-discount, .paper-80 .receipt-memo .rm-item-discount { font-weight: 700; }
}
</style>
