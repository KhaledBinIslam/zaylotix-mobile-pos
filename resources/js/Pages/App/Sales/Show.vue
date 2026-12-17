<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import ReceiptMemo from '@/Components/ReceiptMemo.vue';
import Sheet from '@/Components/Sheet.vue';
import { useI18n } from '@/composables/useI18n';
import { useToast } from '@/composables/useToast';
import { usePermissions } from '@/composables/usePermissions';
import { buildVoidPreview } from '@/support/saleVoidPreview';
import { canBluetoothPrintMemo } from '@/support/bluetoothMemoPrint';
import { useMemoBluetooth } from '@/composables/useMemoBluetooth';
import MemoBluetoothNote from '@/Components/MemoBluetoothNote.vue';
import { buildReceiptWhatsAppText, whatsAppUrlFor } from '@/support/receiptMessage';
import { useInvoiceWhatsapp } from '@/composables/useInvoiceWhatsapp';

const props = defineProps({ sale: Object, collectedTotal: Number, hasReturn: Boolean, returned: Object, returns: { type: Array, default: () => [] } });

const conditionLabel = (c) => ({ resalable: t('returns.conditionGood'), damaged: t('returns.conditionDamaged'), lost: t('returns.conditionLost') }[c] || c);
const { toast } = useToast();
const { hasPerm } = usePermissions();

const page = usePage();
const shop = computed(() => page.props.shop);
const features = computed(() => page.props.features || []);
const platformLogoUrl = computed(() => page.props.platformLogoUrl);
const user = computed(() => page.props.auth?.user);
const isOwner = computed(() => user.value?.role === 'owner');
const { t } = useI18n();

const money = (n) => '৳' + Math.round(n).toLocaleString('en-IN');

const payModeLabel = computed(() => ({ cash: t('pay.cash'), bkash: t('pay.bkash'), nagad: t('pay.nagad'), bank: t('pay.bank'), card: t('pay.card'), credit: t('pay.credit'), split: t('pay.split'), trade_credit: t('pay.tradeCredit') }));

const dueRemainder = computed(() => {
    const tendered = (props.sale.payments || []).reduce((sum, p) => sum + Number(p.amount), 0);
    return Math.max(0, Number(props.sale.total) - tendered);
});

// Phase 39 — proper confirmation modal in place of the old browser
// prompt(): mandatory reason (dropdown + free text) and a summary of
// exactly what the void will reverse (display-only; the real reversal math
// stays 100% server-side in SaleReversal).
const voidSheet = ref(false);
const voidReasonChoice = ref('');
const voidReasonText = ref('');
const voidSubmitting = ref(false);
const voidPreview = computed(() => buildVoidPreview(props.sale, props.collectedTotal || 0, props.returned || {}));
const voidReasonOptions = computed(() => [
    t('sales.voidReasonWrongEntry'),
    t('sales.voidReasonCustomerCancelled'),
    t('sales.voidReasonDuplicate'),
    t('sales.voidReasonOther'),
]);
const composedVoidReason = computed(() => {
    const extra = voidReasonText.value.trim();
    if (voidReasonChoice.value === t('sales.voidReasonOther')) return extra;
    return extra ? `${voidReasonChoice.value} — ${extra}` : voidReasonChoice.value;
});
const voidReasonValid = computed(() => voidReasonChoice.value && composedVoidReason.value.length >= 5);

function submitVoid() {
    if (!voidReasonValid.value || voidSubmitting.value) return;
    voidSubmitting.value = true;
    router.delete(route('app.sales.destroy', props.sale.id), {
        data: { reason: composedVoidReason.value },
        // a refused void (already voided / has a return / past the time
        // limit) comes back as a flash.error redirect — AppLayout's toast
        // shows the reason; only a genuinely voided sale leaves this page
        onSuccess: (visitedPage) => {
            if (visitedPage.props.flash?.error) {
                voidSheet.value = false;
            } else {
                router.visit(route('app.sales'));
            }
        },
        onFinish: () => (voidSubmitting.value = false),
    });
}

// --- split this sale's leftover due into an installment schedule ---
const installmentSheet = ref(false);
const installmentForm = useForm({
    sale_id: props.sale.id,
    customer_id: props.sale.customer_id,
    booking: false,
    total_amount: dueRemainder.value,
    down_payment: 0,
    installment_count: 3,
    frequency: 'monthly',
    start_date: new Date().toISOString().slice(0, 10),
    late_fee_type: '',
    late_fee_amount: '',
});
function openInstallmentSheet() {
    installmentForm.total_amount = dueRemainder.value;
    installmentSheet.value = true;
}
function createInstallmentPlan() {
    installmentForm.post(route('app.installments.store'), {
        onSuccess: () => (installmentSheet.value = false),
    });
}

// Mirrors ReceiptMemo.vue's printed memo field-for-field (same
// memo_settings toggles) — previously this built its own much shorter
// text (shop name, items, total only), so a customer's WhatsApp copy and
// their printed copy showed different information.
// Used to duplicate buildReceiptWhatsAppText()'s logic by hand here —
// a real drift risk (this copy and the shared one could silently diverge).
// Now just calls the one shared builder, same as Pos/Index.vue and
// Clothing/Pos.vue already do, so there's exactly one place that decides
// what a memo's WhatsApp text looks like.
const invoiceWhatsapp = useInvoiceWhatsapp();
function sendMemoWA() {
    if (invoiceWhatsapp.send(props.sale)) return;
    const text = buildReceiptWhatsAppText(shop.value, props.sale);
    window.open(whatsAppUrlFor(props.sale, text), '_blank');
}

// only present when this sale came from billing a restaurant table order —
// the single print/WhatsApp buttons below quietly cover both the kitchen
// ticket and the customer memo for these, no separate action needed
const tableOrder = computed(() => props.sale.table_order);
// owner-configurable which copy comes off the printer first when both print
// together — see the migration's comment on shops.kitchen_print_order
const kotFirst = computed(() => (shop.value?.kitchen_print_order || 'kitchen_first') !== 'customer_first');
// page-break-after belongs on whichever copy prints first, not fixed to one element — the second/last copy must not carry a trailing page break
const kotRecapStyle = computed(() => ({ order: kotFirst.value ? 1 : 2, pageBreakAfter: kotFirst.value ? 'always' : 'auto' }));
const memoStyle = computed(() => (tableOrder.value ? { order: kotFirst.value ? 2 : 1, pageBreakAfter: kotFirst.value ? 'auto' : 'always' } : {}));
const kitchenWaNumber = computed(() => shop.value?.kitchen_whatsapp || '');
const paperClass = computed(() => 'paper-' + (shop.value?.memo_settings?.paper_width || '58mm').replace('mm', ''));
function sendKotWA() {
    const num = '88' + kitchenWaNumber.value.replace(/\D/g, '').replace(/^88/, '');
    const lines = props.sale.items.map((l) => `${l.product_name}  ×${l.qty}`).join('\n');
    const order = tableOrder.value;
    const sourceLine = order.order_source === 'delivery'
        ? `\n🛵 ${t('restaurant.sourceDelivery')} — ${order.delivery_platform || ''}`
        : order.order_source === 'takeaway' ? `\n🥡 ${t('restaurant.sourceTakeaway')}` : '';
    const noteLine = order.kitchen_note ? `\n📝 ${order.kitchen_note}` : '';
    const text = `*${t('restaurant.kotTitle')}*\n${'─'.repeat(16)}\n${order.table?.name || ''}${sourceLine}\n${'─'.repeat(16)}\n${lines}${noteLine}`;
    window.open('https://wa.me/' + num + '?text=' + encodeURIComponent(text), '_blank');
}

function printMemo() {
    window.print();
}

// Phase 44 — same share-to-printer-helper pipeline as barcode labels, but
// for the 80mm/58mm receipt roll (continuous paper, no gap handling needed)
const showBluetoothMemo = canBluetoothPrintMemo();
// the receipt is drawn as soon as it is on screen, so the tap only has to share (see useMemoBluetooth)
const {
    ready: btMemoReady, printing: btMemoPrinting, failed: btMemoFailed, status: btMemoStatus,
    prepare: prepareMemoBt, reset: resetMemoBt, print: printMemoBluetooth,
} = useMemoBluetooth({
    getEl: () => document.querySelector('#printable-memo .receipt-memo'),
    getPaper: () => shop.value?.memo_settings?.paper_width,
    getBarcode: () => props.sale?.id ? 'INV-' + props.sale.id : null,
});
onMounted(() => { if (showBluetoothMemo) prepareMemoBt(); });

// invoice barcode + rating QR are rendered by ReceiptMemo.vue itself now
onMounted(async () => {
    // ?autoprint=1 — see TableOrderController::bill()'s comment. An earlier
    // version of this actually called window.print() automatically here,
    // via a fixed setTimeout delay, but that produced a BLANK printed page
    // on real testing (reported live) instead of just "not printing" —
    // billing is a real server round trip landing on a brand-new page load,
    // not a direct click, and window.print() fired that way can capture
    // the page before the print stylesheet/layout has actually settled,
    // with no reliable way to know when it's "safe" from here. Rather than
    // keep guessing at a timing fix for something inherently unreliable,
    // this now just makes the ALREADY-WORKING manual print button
    // impossible to miss instead — a toast pointing at it, real user
    // click, same synchronous-on-click pattern every other working print
    // button in this app already uses (printKot, printMemo).
    if (new URLSearchParams(window.location.search).get('autoprint') === '1') {
        history.replaceState(null, '', window.location.pathname);
        justBilled.value = true;
        toast('✅ ' + t('sales.justBilledPrintHint'));
    }
});
const justBilled = ref(false);
</script>

<template>
    <Head :title="sale.invoice_no" />
    <AppLayout active="more">
        <div class="no-print pgttl">{{ sale.invoice_no }}</div>
        <div class="no-print pgsub">{{ sale.date }} • {{ sale.time }}{{ sale.user ? ' • ' + t('sales.seller') + ' ' + sale.user.name : '' }}</div>

        <div v-if="sale.voided_at" class="no-print card" style="margin-bottom:12px;background:var(--roseSoft);border-color:var(--rose)">
            <div style="font-weight:800;color:var(--rose)">🚫 {{ t('sales.voided') }}</div>
            <div style="font-size:13px;color:var(--mut);margin-top:4px">{{ t('sales.voidedBy') }}: {{ sale.voided_by_user?.name || '—' }}</div>
            <div style="font-size:13px;color:var(--mut)">{{ t('sales.voidReason') }}: {{ sale.voided_reason }}</div>
        </div>

        <!-- kitchen ticket + customer memo — only for a sale that came from billing a restaurant table order; printing this page prints both in one go. Which one physically comes off the printer first is owner-configurable (kotFirst, from shops.kitchen_print_order) — done via flex `order` rather than swapping DOM position, since print pagination follows visual/flex order for a single stacked column. -->
        <div class="print-order-wrap" :class="paperClass">
        <div v-if="tableOrder" id="printable-kot-recap" :style="kotRecapStyle">
            <h3>{{ t('restaurant.kotTitle') }}</h3>
            <div class="rc-sub">
                {{ t('restaurant.orderNo', { id: tableOrder.id }) }}<br>
                {{ tableOrder.table?.name }}
                <template v-if="tableOrder.order_source === 'delivery'"><br>🛵 {{ t('restaurant.sourceDelivery') }} — {{ tableOrder.delivery_platform }}</template>
                <template v-else-if="tableOrder.order_source === 'takeaway'"><br>🥡 {{ t('restaurant.sourceTakeaway') }}</template>
            </div>
            <div v-for="l in sale.items" :key="l.id" class="rc-l">
                <span>{{ l.product_name }}</span><b>×{{ l.qty }}</b>
            </div>
            <div v-if="tableOrder.kitchen_note" class="rc-note">📝 {{ tableOrder.kitchen_note }}</div>
        </div>

        <!-- no .receipt class here — ReceiptMemo.vue is fully self-styled
             now; the global .receipt/.rc-l/.rc-t/etc rules in app.css would
             otherwise collide with its own same-named sub-elements -->
        <div id="printable-memo" :style="memoStyle">
            <ReceiptMemo :shop="shop" :sale="sale" :platform-logo-url="platformLogoUrl" :show-saving="(page.props.features || []).includes('shoe_quick')" />
        </div>
        </div>

        <!-- shown right after billing (?autoprint=1) — a real click here is
             the reliable way to print (see the onMounted comment above);
             this + the toast are how that gets impossible to miss instead -->
        <div v-if="justBilled" class="no-print card" style="margin-top:16px;background:var(--goldSoft);border-color:var(--gold2);text-align:center;font-weight:700;color:var(--gold2)">
            ✅ {{ t('sales.justBilledPrintHint') }}
        </div>
        <div class="no-print btnrow" style="margin-top:16px">
            <button v-if="features.includes('memo_whatsapp')" class="btn wa" style="flex:1" @click="sendMemoWA">📤 WhatsApp</button>
            <button v-if="features.includes('memo_print')" :class="justBilled ? 'btn' : 'btn ghost'" style="flex:1" @click="printMemo">🖨 {{ t('pos.print') }}{{ tableOrder ? ' (' + t('restaurant.kotTitle') + ' + ' + t('sales.memoLabel') + ')' : '' }}</button>
            <button v-if="features.includes('memo_print') && showBluetoothMemo" class="btn ghost" style="flex:1" :disabled="btMemoPrinting || !btMemoReady" @click="printMemoBluetooth">📱 {{ btMemoPrinting || !btMemoReady ? t('bc.bluetoothPreparing') : (btMemoFailed ? '🔄 আবার চেষ্টা' : t('bc.bluetoothPrint')) }}</button>
        </div>
        <MemoBluetoothNote v-if="features.includes('memo_print') && showBluetoothMemo" :status="btMemoStatus" />
        <button v-if="tableOrder && kitchenWaNumber" class="no-print btn wa" style="margin-top:10px" @click="sendKotWA">📤 {{ t('restaurant.kotWa') }}</button>

        <div class="no-print card" style="margin-top:16px">
            <div style="display:flex;justify-content:space-between;padding:3px 0;color:var(--mut)"><span>{{ t('sales.paymentMethod') }}</span><b>{{ payModeLabel[sale.payment_mode] }}</b></div>
            <div v-if="sale.payments?.length" style="margin:4px 0 2px;padding-top:4px;border-top:1px dashed var(--line)">
                <div style="font-size:12px;color:var(--mut);margin-bottom:2px">{{ t('sales.paymentBreakdown') }}</div>
                <div v-for="p in sale.payments" :key="p.id" style="display:flex;justify-content:space-between;padding:2px 0;font-size:13px">
                    <span>{{ payModeLabel[p.method] }}</span><b>{{ money(p.amount) }}</b>
                </div>
                <div v-if="dueRemainder > 0" style="display:flex;justify-content:space-between;padding:2px 0;font-size:13px;color:var(--rose)">
                    <span>{{ t('sales.dueRemainder') }}</span><b>{{ money(dueRemainder) }}</b>
                </div>
            </div>
            <div style="display:flex;justify-content:space-between;padding:3px 0;color:var(--mut)"><span>{{ t('sales.subtotal') }}</span><b>{{ money(sale.subtotal) }}</b></div>
            <div style="display:flex;justify-content:space-between;padding:3px 0;color:var(--mut)"><span>{{ t('sales.profit') }}</span><b style="color:var(--green)">{{ money(sale.profit) }}</b></div>
        </div>

        <div v-if="sale.prescription_note" class="no-print card" style="margin-top:16px;border-color:var(--rose)">
            <div style="font-size:12px;color:var(--rose);font-weight:700;margin-bottom:4px">℞ {{ t('sales.prescriptionNoteLabel') }}</div>
            <div style="font-size:13px;white-space:pre-wrap">{{ sale.prescription_note }}</div>
        </div>

        <!-- Baby Park live: the invoice view never showed a return/exchange
             already made against it — only a button to start a new one.
             The data already existed (ReturnController::process()); this
             just reads it. -->
        <div v-if="returns.length" class="no-print card" style="margin-top:16px">
            <b style="font-size:13px">{{ t('sales.priorReturnsTitle') }}</b>
            <div v-for="r in returns" :key="r.id" style="padding:6px 0;border-top:1px dashed var(--line);font-size:12.5px">
                <div>{{ r.sale_item?.product_name }}<span v-if="r.sale_item?.variant_label"> ({{ r.sale_item.variant_label }})</span> — {{ r.qty }} {{ t('stock.pieces') }} • {{ conditionLabel(r.condition) }}</div>
                <div style="color:var(--mut)">{{ r.date }} • {{ money(r.refund) }}<template v-if="r.exchange_sale"> • {{ t('sales.exchangedFor') }} {{ r.exchange_sale.invoice_no }} ({{ money(r.exchange_sale.total) }})</template></div>
            </div>
        </div>

        <Link v-if="hasPerm('returns') && features.includes('returns') && !sale.voided_at" :href="route('app.returns.index', { sale_id: sale.id })" class="no-print btn ghost" style="margin-top:16px;display:block;text-align:center">
            ↩ {{ t('sales.returnExchangeButton') }}
        </Link>

        <Link v-if="sale.installment_plan" :href="route('app.installments.show', sale.installment_plan.id)" class="no-print btn ghost" style="margin-top:16px;display:block;text-align:center">
            📅 {{ t('installment.viewPlanButton') }}
        </Link>
        <button v-else-if="hasPerm('installments') && features.includes('installment_sales') && sale.customer_id && dueRemainder > 0 && !sale.voided_at" class="no-print btn ghost" style="margin-top:16px" @click="openInstallmentSheet">
            📅 {{ t('installment.splitButton') }}
        </button>

        <!-- hasPerm('sales_void') mirrors the server's perm:sales_void gate:
             always true for an owner, true for a cashier only when the owner
             granted the new sales_void permission (Phase 39) -->
        <button v-if="hasPerm('sales_void') && !sale.voided_at" class="no-print btn ghost" style="margin-top:16px;color:var(--rose);border-color:var(--rose)" @click="voidSheet = true">
            {{ t('sales.voidButton') }}
        </button>

        <Sheet v-model="voidSheet" :title="t('sales.voidSheetTitle')">
            <div class="card" style="margin-bottom:12px;background:var(--roseSoft);border-color:var(--rose)">
                <div style="font-size:13px;font-weight:700;margin-bottom:6px">{{ t('sales.voidSummaryTitle') }}</div>
                <div style="font-size:12.5px;margin-bottom:2px">📦 {{ t('sales.voidSummaryStock') }}:</div>
                <div v-for="(line, i) in voidPreview.items" :key="i" style="font-size:12.5px;display:flex;justify-content:space-between;padding:1px 0 1px 16px">
                    <span>{{ line.name }}{{ line.variantLabel ? ' (' + line.variantLabel + ')' : '' }}</span><b>+{{ line.qty }}</b>
                </div>
                <div v-if="voidPreview.cashBack > 0" style="font-size:12.5px;display:flex;justify-content:space-between;padding:2px 0"><span>💵 {{ t('sales.voidSummaryCash') }}</span><b>− {{ money(voidPreview.cashBack) }}</b></div>
                <div v-if="voidPreview.bankBack > 0" style="font-size:12.5px;display:flex;justify-content:space-between;padding:2px 0"><span>🏦 {{ t('sales.voidSummaryBank') }}</span><b>− {{ money(voidPreview.bankBack) }}</b></div>
                <div v-if="voidPreview.dueReduction > 0" style="font-size:12.5px;display:flex;justify-content:space-between;padding:2px 0"><span>📒 {{ t('sales.voidSummaryDue') }}</span><b>− {{ money(voidPreview.dueReduction) }}</b></div>
                <div v-if="voidPreview.advanceCredit > 0" style="font-size:12.5px;display:flex;justify-content:space-between;padding:2px 0"><span>💳 {{ t('sales.voidSummaryAdvance') }}</span><b>+ {{ money(voidPreview.advanceCredit) }}</b></div>
                <div v-if="voidPreview.pointsDelta !== 0" style="font-size:12.5px;display:flex;justify-content:space-between;padding:2px 0"><span>⭐ {{ t('sales.voidSummaryPoints') }}</span><b>{{ voidPreview.pointsDelta > 0 ? '+' : '' }}{{ voidPreview.pointsDelta }}</b></div>
            </div>

            <div class="field">
                <label>{{ t('sales.voidReasonLabel') }}</label>
                <select v-model="voidReasonChoice">
                    <option value="" disabled>{{ t('sales.voidReasonPlaceholder') }}</option>
                    <option v-for="opt in voidReasonOptions" :key="opt" :value="opt">{{ opt }}</option>
                </select>
            </div>
            <div class="field">
                <label>{{ t('sales.voidReasonTextLabel') }} <span v-if="voidReasonChoice !== t('sales.voidReasonOther')" style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                <textarea v-model="voidReasonText" rows="2"></textarea>
            </div>

            <div v-if="hasReturn" style="font-size:12.5px;color:var(--rose);font-weight:600;margin-bottom:10px">
                ⚠ {{ t('sales.voidBlockedReturn') }}
            </div>
            <div v-else-if="voidPreview.returnedRefund > 0" style="font-size:12.5px;color:var(--mut);font-weight:600;margin-bottom:10px">
                ℹ {{ t('sales.voidPartialReturnNote').replace('{amount}', money(voidPreview.returnedRefund)) }}
            </div>
            <button class="btn" style="background:var(--rose)" :disabled="hasReturn || !voidReasonValid || voidSubmitting" @click="submitVoid">
                {{ voidSubmitting ? '...' : t('sales.voidConfirmButton') }}
            </button>
            <button class="btn ghost" style="margin-top:10px" @click="voidSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>

        <Sheet v-model="installmentSheet" :title="installmentForm.booking ? t('installment.bookingTitle') : t('installment.splitButton')">
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;margin-bottom:14px;padding:10px;background:var(--goldSoft);border-radius:10px">
                <input type="checkbox" v-model="installmentForm.booking" @change="installmentForm.booking && (installmentForm.installment_count = 1)">
                {{ t('installment.bookingCheckbox') }}
            </label>
            <div v-if="installmentForm.booking" style="font-size:12px;color:var(--mut);margin-bottom:12px">{{ t('installment.bookingHint') }}</div>
            <div class="field">
                <label>{{ t('installment.totalAmount') }}</label>
                <input v-model.number="installmentForm.total_amount" type="number" step="0.01">
                <div v-if="installmentForm.errors.total_amount" style="color:var(--rose);font-size:12px;margin-top:6px">{{ installmentForm.errors.total_amount }}</div>
            </div>
            <div v-if="!installmentForm.booking" class="f2">
                <div class="field"><label>{{ t('installment.installmentCount') }}</label><input v-model.number="installmentForm.installment_count" type="number" min="1" max="60"></div>
                <div class="field">
                    <label>{{ t('installment.frequency') }}</label>
                    <select v-model="installmentForm.frequency">
                        <option value="monthly">{{ t('installment.monthly') }}</option>
                        <option value="weekly">{{ t('installment.weekly') }}</option>
                    </select>
                </div>
            </div>
            <div class="field"><label>{{ installmentForm.booking ? t('installment.pickupDueDate') : t('installment.startDate') }}</label><input v-model="installmentForm.start_date" type="date"></div>
            <div class="f2">
                <div class="field">
                    <label>{{ t('installment.lateFeeType') }} <span style="color:var(--dim);font-weight:400">{{ t('stock.optional') }}</span></label>
                    <select v-model="installmentForm.late_fee_type">
                        <option value="">{{ t('common.none') }}</option>
                        <option value="flat">{{ t('installment.lateFeeFlat') }}</option>
                        <option value="percent">{{ t('installment.lateFeePercent') }}</option>
                    </select>
                </div>
                <div v-if="installmentForm.late_fee_type" class="field"><label>{{ t('installment.lateFeeAmount') }}</label><input v-model.number="installmentForm.late_fee_amount" type="number" step="0.01"></div>
            </div>
            <button class="btn" :disabled="installmentForm.processing" @click="createInstallmentPlan">{{ installmentForm.processing ? '...' : t('installment.createButton') }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="installmentSheet = false">{{ t('common.cancel') }}</button>
        </Sheet>
    </AppLayout>
</template>

<style>
/* This page's receipt is a normal part of the page (not a modal like the
   POS one), so #printable-memo sits directly inside #app alongside its
   siblings above — those siblings are marked .no-print instead of hiding
   #app wholesale. (The old technique here was `body * { visibility:
   hidden }`, which hides elements visually but leaves them occupying their
   full layout space — every sibling still pushed the receipt around and
   padded the printed page with blank area. See BarcodeLabels/Index.vue and
   Pos/Index.vue for the two other places this exact mistake was made.) */
/* Named @page rules (Chromium-supported — every POS/kiosk browser this app
   targets is Chromium) so the actual paper size follows the shop's own
   memo_settings.paper_width choice instead of one fixed 58mm assumption. */
@page thermal58 { size: 58mm auto; margin: 0; }
@page thermal80 { size: 80mm auto; margin: 0; }
@page a4memo { size: A4; margin: 10mm; }

@media print {
    /* stacks both copies in a single column ordered by the `order` style
       set above (kotRecapStyle/memoStyle) — flex order affects print
       pagination the same way it affects visual layout, so this is how the
       owner's kitchen_print_order preference actually reorders which copy
       comes off the printer first, without duplicating markup */
    .print-order-wrap { display: flex; flex-direction: column; }

    /* strip the on-screen preview chrome (fixed 280px width, border, grey
       background — see ReceiptMemo.vue's own default style) so the printed
       copy fills the real paper width instead */
    #printable-memo .receipt-memo { width: auto !important; margin: 0 !important; border: none !important; }

    /* A thermal printer prints narrower than its roll (a Rongta "80mm" prints 72.1mm) and the browser hands over the PAGE the driver defines.
       A fixed 80mm/58mm memo, pushed right by the screen's 18px page padding, ran past that page and lost its right edge (prices cut off —
       seen on Liberty's Chrome preview). So: no screen padding around a thermal receipt, and the memo fills the page up to the roll's
       printable width instead of a fixed width. */
    #view:has(.paper-58), #view:has(.paper-80) { padding: 0 !important; }
    .paper-58 { page: thermal58; }
    .paper-58 #printable-memo, .paper-58 #printable-kot-recap { box-sizing: border-box; width: 100%; max-width: 58mm; }
    .paper-80 { page: thermal80; }
    .paper-80 #printable-memo, .paper-80 #printable-kot-recap { box-sizing: border-box; width: 100%; max-width: 72mm; }
    .paper-a4 { page: a4memo; }
    .paper-a4 #printable-memo, .paper-a4 #printable-kot-recap { width: 180mm; }

    #printable-memo { padding: 2mm 3mm; border-radius: 0; font-size: 11px; }
    #printable-memo h3 { font-size: 13px; }
    #printable-kot-recap {
        padding: 2mm 3mm; font-family: monospace; font-size: 12px;
    }
    #printable-kot-recap h3 { font-size: 14px; margin: 0 0 4px; text-align: center; }
    #printable-kot-recap .rc-sub { font-size: 10px; text-align: center; margin-bottom: 6px; }
    #printable-kot-recap .rc-l { display: flex; justify-content: space-between; padding: 2px 0; border-bottom: 1px dashed #999; }
    #printable-kot-recap .rc-note { margin-top: 6px; padding-top: 4px; border-top: 1px dashed #999; font-weight: bold; white-space: pre-wrap; }
}
#printable-kot-recap { display: none; }
@media print { #printable-kot-recap { display: block; } }
</style>
