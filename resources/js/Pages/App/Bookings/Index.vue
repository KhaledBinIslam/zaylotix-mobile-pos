<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import HowToHint from '@/Components/HowToHint.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';

/**
 * অগ্রিম বুকিং (feature: advance_booking) — every article a customer paid an advance on and has not collected yet.
 * One tap on a booking opens "collect the rest": the amount is already the whole balance, one tap on the button takes
 * the money, hands the booking over and lands on the invoice. The money itself moves through PaymentController.
 */
defineProps({ bookings: Object, tab: String, openCount: Number });
const { t } = useI18n();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const active = ref(null); // the booking whose "collect the rest" sheet is open
const sheet = ref(false);
const amount = ref('');
const method = ref('cash');
const busy = ref(false);
const err = ref('');

function open(b) {
    active.value = b;
    amount.value = b.balance;
    method.value = 'cash';
    err.value = '';
    sheet.value = true;
}

function collect() {
    if (busy.value || !active.value) return;
    busy.value = true;
    err.value = '';
    router.post(route('app.bookings.collect', active.value.id), { amount: Number(amount.value) || 0, method: method.value, client_uuid: crypto.randomUUID?.() }, {
        preserveScroll: true,
        onSuccess: () => { sheet.value = false; },
        onError: (e) => { err.value = Object.values(e)[0] || t('booking.error'); },
        onFinish: () => { busy.value = false; },
    });
}

function deliverWithDue() {
    if (busy.value || !active.value) return;
    busy.value = true;
    router.post(route('app.bookings.deliverWithDue', active.value.id), {}, {
        onSuccess: () => { sheet.value = false; },
        onFinish: () => { busy.value = false; },
    });
}
</script>

<template>
    <Head :title="t('booking.title')" />
    <AppLayout active="bookings">
        <div class="pgttl" data-test="bookings-page">📌 {{ t('booking.title') }}</div>
        <div class="pgsub">{{ t('booking.subtitle') }}</div>
        <HowToHint :text="t('booking.howTo')" />

        <div class="seg" style="margin-bottom:14px">
            <Link :href="route('app.bookings.index', { tab: 'open' })" :class="{ on: tab === 'open' }" data-test="bookings-tab-open">{{ t('booking.tabOpen') }}<template v-if="openCount"> ({{ openCount }})</template></Link>
            <Link :href="route('app.bookings.index', { tab: 'delivered' })" :class="{ on: tab === 'delivered' }" data-test="bookings-tab-delivered">{{ t('booking.tabDelivered') }}</Link>
        </div>

        <div v-for="b in bookings.data" :key="b.id" class="card" style="margin-bottom:12px" data-test="booking-card">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
                <div style="min-width:0">
                    <b style="font-size:15px">{{ b.customer.name }}</b>
                    <div v-if="b.customer.phone"><a :href="'tel:' + b.customer.phone" style="color:var(--sky);font-size:13px;font-weight:600">📞 {{ b.customer.phone }}</a></div>
                </div>
                <Link :href="route('app.sales.show', b.sale_id)" class="pill mut" style="flex:none;font-size:11px">{{ b.invoice_no }}</Link>
            </div>
            <div style="margin:8px 0;font-size:13px;color:var(--mut)">
                <div v-for="(line, i) in b.items" :key="i">• {{ line }}</div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;text-align:center;margin-bottom:8px">
                <div><div class="vm-note" style="font-size:11px;color:var(--dim)">{{ t('booking.total') }}</div><b>{{ money(b.total) }}</b></div>
                <div><div style="font-size:11px;color:var(--dim)">{{ t('booking.advance') }}</div><b>{{ money(b.paid) }}</b></div>
                <div><div style="font-size:11px;color:var(--dim)">{{ t('booking.balance') }}</div><b :style="b.balance > 0 ? 'color:var(--rose)' : ''" data-test="booking-balance">{{ money(b.balance) }}</b></div>
            </div>
            <div v-if="b.expected_date" style="font-size:12.5px;margin-bottom:8px" :style="b.overdue ? 'color:var(--rose);font-weight:700' : 'color:var(--mut)'">
                📅 {{ t('booking.expected') }}: {{ b.expected_date }}<template v-if="b.overdue"> — {{ t('booking.overdue') }}</template>
            </div>
            <button v-if="tab === 'open'" class="btn" data-test="booking-collect" @click="open(b)">💰 {{ t('booking.collectBtn') }}</button>
            <div v-else style="font-size:12.5px;color:var(--mut)">✅ {{ t('booking.deliveredAt', { at: b.delivered_at || '' }) }}</div>
        </div>
        <div v-if="!bookings.data.length" class="empty"><div class="big">📌</div>{{ tab === 'open' ? t('booking.noOpen') : t('booking.noDelivered') }}</div>
        <Pagination :links="bookings.links" />

        <Sheet v-model="sheet" :title="t('booking.collectTitle')">
            <template v-if="active">
                <div style="margin-bottom:10px"><b>{{ active.customer.name }}</b> · {{ active.invoice_no }}</div>
                <div class="card" style="margin-bottom:12px;display:flex;justify-content:space-between;font-size:16px"><span>{{ t('booking.balance') }}</span><b style="color:var(--rose)">{{ money(active.balance) }}</b></div>
                <div class="field">
                    <label>{{ t('booking.amount') }}</label>
                    <input v-model.number="amount" type="number" inputmode="numeric" min="0" :max="active.balance" data-test="booking-amount">
                </div>
                <div class="field">
                    <div class="seg">
                        <button :class="{ on: method === 'cash' }" @click="method = 'cash'">{{ t('pay.cash') }}</button>
                        <button :class="{ on: method === 'bkash' }" @click="method = 'bkash'">{{ t('pay.bkash') }}</button>
                        <button :class="{ on: method === 'nagad' }" @click="method = 'nagad'">{{ t('pay.nagad') }}</button>
                    </div>
                </div>
                <div v-if="err" role="alert" class="card" style="background:var(--roseSoft);color:var(--rose);margin-bottom:10px;font-size:13px">{{ err }}</div>
                <button class="btn" :disabled="busy" data-test="booking-confirm" @click="collect">
                    {{ busy ? t('pos.processing') : (Number(amount) >= active.balance ? t('booking.collectAndInvoice') : t('booking.collectPartial')) }}
                </button>
                <button class="btn ghost" style="margin-top:10px" :disabled="busy" data-test="booking-deliver-due" @click="deliverWithDue">{{ t('booking.deliverWithDue') }}</button>
            </template>
        </Sheet>
    </AppLayout>
</template>
