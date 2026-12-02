<script setup>
import { Head, router } from '@inertiajs/vue3';
import { ref, watch, onMounted, onBeforeUnmount } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { usePollingReload } from '@/composables/usePollingReload';

const props = defineProps({ openOrders: Array, cookedOrders: Array });
const { t } = useI18n();

const tab = ref('open');
// the server sends ISO timestamps; a kitchen wants "8:22 PM"
const clock = (iso) => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }); };

function cook(item) {
    router.post(route('app.kds.cook', item.id), {}, { preserveScroll: true });
}
function cookAll(order) {
    router.post(route('app.kds.cookAll', order.id), {}, { preserveScroll: true });
}

// KOT ticket for the kitchen printer: built in a hidden frame (so it prints only the ticket, not the whole screen); marks the
// order's lines as sent so the cashier sees they were printed. Auto-print (opt-in, remembered on this device) prints every NEW
// order the moment it appears — for a kitchen printer set up to print without a dialog.
const autoPrint = ref(false);
try { autoPrint.value = localStorage.getItem('kds_auto_print') === '1'; } catch (e) { /* storage blocked */ }
function toggleAuto() {
    autoPrint.value = !autoPrint.value;
    try { localStorage.setItem('kds_auto_print', autoPrint.value ? '1' : '0'); } catch (e) { /* ignore */ }
}
function printKot(order) {
    const rows = order.items.map((i) => '<tr><td style="font-size:18px"><b>' + i.qty + '×</b></td><td style="font-size:18px">' + String(i.product_name).replace(/</g, '&lt;') + '</td></tr>').join('');
    const note = order.kitchen_note ? '<p><b>' + t('restaurant.kotNote') + ':</b> ' + String(order.kitchen_note).replace(/</g, '&lt;') + '</p>' : '';
    const html = '<html><body style="font-family:sans-serif;width:260px"><h3 style="margin:0">' + t('restaurant.kotTitle') + '</h3><div style="font-size:20px"><b>' + (order.table_name || t('restaurant.takeawayLabel')) + '</b></div><div>' + new Date().toLocaleString('en-GB') + '</div><hr><table>' + rows + '</table><hr>' + note + '</body></html>';
    const f = document.createElement('iframe');
    f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
    document.body.appendChild(f);
    f.contentDocument.open(); f.contentDocument.write(html); f.contentDocument.close();
    f.contentWindow.focus();
    f.contentWindow.print();
    setTimeout(() => f.remove(), 3000);
    router.post(route('app.restaurant.orders.kot', order.id), {}, { preserveScroll: true });
}
const printed = new Set();
watch(() => props.openOrders, (orders) => {
    for (const o of orders) {
        const fresh = o.items.some((i) => !i.kot_printed_at);
        if (autoPrint.value && fresh && !printed.has(o.id + ':' + o.items.length)) { printed.add(o.id + ':' + o.items.length); printKot(o); }
    }
});

const SOURCE_ICON = { delivery: '🛵', takeaway: '🥡' };

// same live-polling pattern as Tables.vue/Order.vue — a cook's screen must
// reflect what a cashier just sent to the kitchen without a manual refresh
const { pollReload, pollOnVisible } = usePollingReload();
let pollTimer = null;
function pollKdsNow() {
    pollReload({ only: ['openOrders', 'cookedOrders'], preserveScroll: true });
}
onMounted(() => {
    pollTimer = setInterval(pollKdsNow, 8000);
});
pollOnVisible(pollKdsNow);
onBeforeUnmount(() => clearInterval(pollTimer));
</script>

<template>
    <Head :title="t('kds.title')" />
    <AppLayout active="kds">
        <div class="pgttl">{{ t('kds.title') }}</div>
        <div class="pgsub">{{ t('kds.subtitle') }}</div>

        <label style="display:flex;gap:8px;align-items:center;margin-bottom:10px;font-size:13.5px"><input type="checkbox" :checked="autoPrint" @change="toggleAuto"> {{ t('kds.autoPrint') }}</label>
        <div class="seg" style="margin-bottom:14px">
            <button :class="{ on: tab === 'open' }" @click="tab = 'open'">{{ t('kds.tabOpen') }} <span v-if="openOrders.length" class="pill rose" style="margin-left:4px">{{ openOrders.length }}</span></button>
            <button :class="{ on: tab === 'cooked' }" @click="tab = 'cooked'">{{ t('kds.tabCooked') }}</button>
        </div>

        <template v-if="tab === 'open'">
            <div v-for="o in openOrders" :key="o.id" class="card ticket" style="margin-bottom:14px">
                <div class="ticket-head">
                    <b>{{ SOURCE_ICON[o.order_source] || '🍽' }} {{ o.table_name || t('restaurant.takeawayLabel') }}</b>
                    <span class="pill rose">{{ clock(o.opened_at) }}</span>
                </div>
                <div v-if="o.kitchen_note" style="color:var(--rose);margin:4px 0">📝 {{ o.kitchen_note }}</div>
                <div v-for="it in o.items" :key="it.id" class="ticket-row">
                    <span><b>{{ it.qty }}×</b> {{ it.product_name }} <span v-if="it.source === 'qr'" class="pill sky" style="margin-left:4px">📱 QR</span></span>
                    <button class="btn sm" style="width:auto;padding:6px 16px" @click="cook(it)">{{ t('kds.cookButton') }}</button>
                </div>
                <div style="display:flex;gap:8px;margin-top:10px">
                    <button class="btn sm ghost" style="flex:1" @click="printKot(o)">🖨 {{ t('kds.printKot') }}</button>
                    <button v-if="o.items.length > 1" class="btn sm ghost" style="flex:1" @click="cookAll(o)">{{ t('kds.cookAllButton') }}</button>
                </div>
            </div>
            <div v-if="!openOrders.length" class="empty"><div class="big">✅</div>{{ t('kds.allCooked') }}</div>
        </template>

        <template v-else>
            <div v-for="o in cookedOrders" :key="o.id" class="card ticket done" style="margin-bottom:14px">
                <div class="ticket-head"><b>{{ SOURCE_ICON[o.order_source] || '🍽' }} {{ o.table_name || t('restaurant.takeawayLabel') }}</b></div>
                <div v-for="it in o.items" :key="it.id" class="ticket-row" style="font-size:13.5px">
                    <span><b>{{ it.qty }}×</b> {{ it.product_name }}</span>
                    <span class="pill mint">✓ {{ clock(it.cooked_at) }}</span>
                </div>
            </div>
            <div v-if="!cookedOrders.length" class="empty"><div class="big">🍳</div>{{ t('kds.noneCookedYet') }}</div>
        </template>
    </AppLayout>
</template>
