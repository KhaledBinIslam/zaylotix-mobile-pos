<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';

const props = defineProps({ account: Object, branchName: String, rows: Array, total: Number, range: String, from: String, to: String });
const money = (n) => '৳' + Math.round(Math.abs(Number(n) || 0)).toLocaleString('en-IN');
const RANGES = [['today', 'আজ'], ['week', '৭ দিন'], ['month', 'এই মাস'], ['year', 'এই বছর']];
const ICON = { sale: '🛍️', due: '🤝', add: '⬇', take: '⬆', transfer: '⇄' };

function setRange(r) {
    router.get(route('app.paymentAccounts.show', props.account.id), { range: r }, { preserveScroll: true, preserveState: true });
}
const sheet = ref(false);
const form = useForm({ name: props.account.name, number: props.account.number || '', is_active: props.account.is_active });
function save() {
    form.put(route('app.paymentAccounts.update', props.account.id), { preserveScroll: true, onSuccess: () => (sheet.value = false) });
}
</script>

<template>
    <Head :title="account.name" />
    <AppLayout active="more">
        <Link :href="route('app.paymentAccounts.index', { range })" style="font-size:13px;color:var(--mut);text-decoration:none">← সব অ্যাকাউন্ট</Link>
        <div class="pgttl" style="margin-top:6px">{{ account.name }}</div>
        <div class="pgsub">{{ branchName }}<template v-if="account.number"> · {{ account.number }}</template></div>

        <div class="seg" style="margin-bottom:12px">
            <button v-for="[k, l] in RANGES" :key="k" :class="{ on: range === k }" @click="setRange(k)">{{ l }}</button>
        </div>

        <div class="card" style="margin-bottom:16px;display:flex;align-items:center;justify-content:space-between">
            <div>
                <div style="color:var(--mut);font-size:13px">এই সময়ে নিট ({{ from === to ? from : from + ' → ' + to }})</div>
                <div style="font-size:26px;font-weight:850" :style="{ color: total < 0 ? 'var(--rose)' : 'var(--green)' }">{{ total < 0 ? '−' : '' }}{{ money(total) }}</div>
            </div>
            <button class="btn sm ghost" style="width:auto;padding:8px 16px" @click="sheet = true">✎ বদলান</button>
        </div>

        <div v-for="(r, i) in rows" :key="i" class="row">
            <div class="ava" style="font-size:18px">{{ ICON[r.kind] || '💰' }}</div>
            <div class="mid"><b>{{ r.label }}</b><span>{{ r.date }}<template v-if="r.who"> · {{ r.who }}</template></span></div>
            <div class="end"><b :style="{ color: r.amount < 0 ? 'var(--rose)' : 'var(--green)' }">{{ r.amount < 0 ? '−' : '+' }}{{ money(r.amount) }}</b></div>
        </div>
        <div v-if="!rows.length" class="empty"><div class="big">🏦</div>এই সময়ে কোনো লেনদেন নেই।</div>

        <Sheet v-model="sheet" title="অ্যাকাউন্ট বদলান">
            <div class="field"><label>নাম</label><input v-model="form.name"></div>
            <div class="field"><label>নম্বর</label><input v-model="form.number"></div>
            <label style="display:flex;align-items:center;gap:8px;margin-bottom:14px"><input v-model="form.is_active" type="checkbox"> চালু আছে (বন্ধ করলে নতুন বিক্রিতে আর আসবে না)</label>
            <button class="btn" :disabled="form.processing" @click="save">{{ form.processing ? '...' : 'সেভ করুন' }}</button>
            <button class="btn ghost" style="margin-top:10px" @click="sheet = false">বাতিল</button>
        </Sheet>
    </AppLayout>
</template>
