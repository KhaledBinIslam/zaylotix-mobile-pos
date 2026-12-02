<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { usePollingReload } from '@/composables/usePollingReload';

const props = defineProps({ openOrders: Array, cookedOrders: Array, sections: { type: Array, default: () => [] } });
const { t } = useI18n();

const tab = ref('open');
const section = ref('all'); // kitchen / bar / bakery — each station looks at its own tickets
// the server sends ISO timestamps; a kitchen wants "8:22 PM"
const clock = (iso) => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }); };

// ---- a dish moves New -> Accepted -> Preparing -> Ready (served is the waiter's tap on the order screen)
const NEXT = { new: 'accept', accepted: 'preparing', preparing: 'cook' };
const NEXT_LABEL = { new: 'kds.accept', accepted: 'kds.startPrep', preparing: 'kds.markReady' };
const STATUS_CLASS = { new: 'rose', accepted: 'sky', preparing: 'gold', ready: 'mint' };
function step(item) {
    const route_ = NEXT[item.status];
    if (!route_) return;
    router.post(route(`app.kds.${route_}`, item.id), {}, { preserveScroll: true });
}
function stepAll(order, what) {
    router.post(route('app.kds.step', [order.id, what]), {}, { preserveScroll: true });
}

// only the tickets (and, on a ticket, only the dishes) of the chosen section
const visibleOrders = computed(() => props.openOrders
    .map((o) => ({ ...o, items: section.value === 'all' ? o.items : o.items.filter((i) => i.section === section.value) }))
    .filter((o) => o.items.length));
const visibleCooked = computed(() => props.cookedOrders
    .map((o) => ({ ...o, items: section.value === 'all' ? o.items : o.items.filter((i) => i.section === section.value) }))
    .filter((o) => o.items.length));
const sectionChips = computed(() => (props.sections.length > 1 ? ['all', ...props.sections] : []));
const SECTION_ICON = { kitchen: '🍳', bar: '🍹', bakery: '🥐' };

// KOT ticket for the kitchen printer: built in a hidden frame (so it prints only the ticket, not the whole screen); marks the
// order's lines as sent so the cashier sees they were printed. Auto-print (opt-in, remembered on this device) prints every NEW
// order the moment it appears — for a kitchen printer set up to print without a dialog.
const autoPrint = ref(false);
try { autoPrint.value = localStorage.getItem('kds_auto_print') === '1'; } catch (e) { /* storage blocked */ }
function toggleAuto() {
    autoPrint.value = !autoPrint.value;
    try { localStorage.setItem('kds_auto_print', autoPrint.value ? '1' : '0'); } catch (e) { /* ignore */ }
}
const esc = (s) => String(s ?? '').replace(/</g, '&lt;');
function printKot(order) {
    const rows = order.items.map((i) => '<tr><td style="font-size:18px;vertical-align:top"><b>' + i.qty + '×</b></td><td style="font-size:18px">' + esc(i.product_name)
        + (i.options ? '<div style="font-size:14px">' + esc(i.options) + '</div>' : '') + (i.note ? '<div style="font-size:14px">📝 ' + esc(i.note) + '</div>' : '') + '</td></tr>').join('');
    const note = order.kitchen_note ? '<p><b>' + t('restaurant.kotNote') + ':</b> ' + esc(order.kitchen_note) + '</p>' : '';
    const html = '<html><body style="font-family:sans-serif;width:260px"><h3 style="margin:0">' + t('restaurant.kotTitle') + ' #' + order.id + '</h3><div style="font-size:20px"><b>' + esc(order.table_name || t('restaurant.takeawayLabel')) + '</b></div><div>' + new Date().toLocaleString('en-GB') + '</div><hr><table>' + rows + '</table><hr>' + note + '</body></html>';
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
        <div v-if="sectionChips.length" class="seg" style="margin-bottom:10px">
            <button v-for="s in sectionChips" :key="s" :class="{ on: section === s }" @click="section = s">{{ s === 'all' ? t('kds.sectionAll') : (SECTION_ICON[s] + ' ' + t('kds.section.' + s)) }}</button>
        </div>
        <div class="seg" style="margin-bottom:14px">
            <button :class="{ on: tab === 'open' }" @click="tab = 'open'">{{ t('kds.tabOpen') }} <span v-if="visibleOrders.length" class="pill rose" style="margin-left:4px">{{ visibleOrders.length }}</span></button>
            <button :class="{ on: tab === 'cooked' }" @click="tab = 'cooked'">{{ t('kds.tabCooked') }}</button>
        </div>

        <template v-if="tab === 'open'">
            <div v-for="o in visibleOrders" :key="o.id" class="card ticket" style="margin-bottom:14px">
                <div class="ticket-head">
                    <b>{{ SOURCE_ICON[o.order_source] || '🍽' }} {{ o.table_name || t('restaurant.takeawayLabel') }} <small style="color:var(--mut)">#{{ o.id }}</small></b>
                    <span class="pill rose">{{ clock(o.opened_at) }}</span>
                </div>
                <div v-if="o.kitchen_note" style="color:var(--rose);margin:4px 0">📝 {{ o.kitchen_note }}</div>
                <div v-for="it in o.items" :key="it.id" class="ticket-row">
                    <span>
                        <b>{{ it.qty }}×</b> {{ it.product_name }}
                        <span v-if="it.source === 'qr'" class="pill sky" style="margin-left:4px">📱 QR</span>
                        <span class="pill" :class="STATUS_CLASS[it.status]" style="margin-left:4px">{{ t('kds.status.' + it.status) }}</span>
                        <span v-if="it.options" style="display:block;font-size:12.5px;color:var(--mut)">{{ it.options }}</span>
                        <span v-if="it.note" style="display:block;font-size:12.5px;color:var(--rose)">📝 {{ it.note }}</span>
                    </span>
                    <button class="btn sm" style="width:auto;padding:6px 14px" @click="step(it)">{{ t(NEXT_LABEL[it.status]) }}</button>
                </div>
                <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap">
                    <button class="btn sm ghost" style="flex:1" @click="printKot(o)">🖨 {{ t('kds.printKot') }}</button>
                    <button v-if="o.items.length > 1" class="btn sm ghost" style="flex:1" @click="stepAll(o, 'accept')">{{ t('kds.acceptAll') }}</button>
                    <button v-if="o.items.length > 1" class="btn sm ghost" style="flex:1" @click="stepAll(o, 'preparing')">{{ t('kds.prepAll') }}</button>
                    <button v-if="o.items.length > 1" class="btn sm ghost" style="flex:1" @click="stepAll(o, 'ready')">{{ t('kds.cookAllButton') }}</button>
                </div>
            </div>
            <div v-if="!visibleOrders.length" class="empty"><div class="big">✅</div>{{ t('kds.allCooked') }}</div>
        </template>

        <template v-else>
            <div v-for="o in visibleCooked" :key="o.id" class="card ticket done" style="margin-bottom:14px">
                <div class="ticket-head"><b>{{ SOURCE_ICON[o.order_source] || '🍽' }} {{ o.table_name || t('restaurant.takeawayLabel') }}</b></div>
                <div v-for="it in o.items" :key="it.id" class="ticket-row" style="font-size:13.5px">
                    <span><b>{{ it.qty }}×</b> {{ it.product_name }}</span>
                    <span class="pill mint">{{ it.served ? '🍽 ' + t('kds.status.served') : '✓ ' + clock(it.cooked_at) }}</span>
                </div>
            </div>
            <div v-if="!visibleCooked.length" class="empty"><div class="big">🍳</div>{{ t('kds.noneCookedYet') }}</div>
        </template>
    </AppLayout>
</template>
