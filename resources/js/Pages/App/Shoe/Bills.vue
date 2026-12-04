<script setup>
import '../../../../css/newvalance-pos.css';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';
import { useShoeQuick } from '@/composables/useShoeQuick';

/**
 * New Valance (shoe_quick) — "Generate bill / receipt". Past bills of this counter (or every counter), searched by invoice number / phone / name, with date
 * presets; a tap opens the normal sale page (receipt + print + share already live there); the big button starts a late entry (POS in ?late=1 mode).
 * Read-only: nothing on this page writes.
 */
const props = defineProps({
    bills: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({ q: '', range: 'today', date: '', all: false }) },
    hasBranches: { type: Boolean, default: false },
    canLate: { type: Boolean, default: false },
});
const { t } = useI18n();
useShoeQuick();

const q = ref(props.filters.q || '');
const range = ref(props.filters.range || 'today');
const date = ref(props.filters.date || '');
const all = ref(!!props.filters.all);

function go() {
    router.get(route('app.shoe.bills'), {
        q: q.value || undefined,
        range: range.value,
        date: range.value === 'date' ? date.value : undefined,
        all: all.value ? 1 : undefined,
    }, { preserveState: true, preserveScroll: true, replace: true });
}
let timer = null;
watch(q, () => { clearTimeout(timer); timer = setTimeout(go, 350); });
function setRange(r) { range.value = r; go(); }
function setAll(v) { all.value = v; go(); }

const money = (n) => '৳' + Number(n || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
const presets = [
    ['today', 'shoe.common.today'],
    ['yesterday', 'shoe.common.yesterday'],
    ['7d', 'shoe.common.week'],
];
</script>

<template>
    <Head :title="t('shoe.bills.title')" />
    <AppLayout active="home">
        <div class="vm-wrap" data-test="shoe-bills">
            <div class="vm-title">{{ t('shoe.bills.title') }}</div>
            <HowToHint :text="t('shoe.bills.sub')" />

            <Link v-if="canLate" :href="route('app.pos', { late: 1 })" class="vm-bigbtn" data-test="bills-late">＋ {{ t('shoe.bills.newLate') }}</Link>

            <input v-model="q" type="search" class="vm-search" style="margin-top:12px" :placeholder="t('shoe.bills.search')" inputmode="search" data-test="bills-search">

            <div class="vm-chips" style="margin-top:10px">
                <button v-for="[key, label] in presets" :key="key" type="button" class="vm-chip" :class="{ on: range === key }" :data-test="'range-' + key" @click="setRange(key)">{{ t(label) }}</button>
                <button type="button" class="vm-chip" :class="{ on: range === 'date' }" data-test="range-date" @click="setRange('date')">{{ t('shoe.bills.pickDate') }}</button>
            </div>
            <input v-if="range === 'date'" v-model="date" type="date" class="vm-search" style="margin-top:8px" data-test="bills-date" @change="go">

            <div v-if="hasBranches" class="vm-chips" style="margin-top:10px">
                <button type="button" class="vm-chip" :class="{ on: !all }" data-test="scope-mine" @click="setAll(false)">{{ t('shoe.bills.thisCounter') }}</button>
                <button type="button" class="vm-chip" :class="{ on: all }" data-test="scope-all" @click="setAll(true)">{{ t('shoe.bills.allCounters') }}</button>
            </div>

            <div class="vm-bills">
                <template v-for="b in bills" :key="b.id">
                    <component :is="b.mine ? Link : 'div'" v-bind="b.mine ? { href: route('app.sales.show', b.id) } : {}" class="vm-bill" :class="{ voided: b.voided }" :data-test="'bill-' + b.invoice_no">
                        <b>
                            {{ b.invoice_no }}
                            <span v-if="b.late" class="vm-tag">{{ t('shoe.bills.late') }}</span>
                            <span v-if="b.voided" class="vm-tag">{{ t('shoe.bills.voided') }}</span>
                        </b>
                        <span class="amt">{{ money(b.total) }}</span>
                        <span class="meta">
                            {{ b.date }} {{ b.time }} · {{ b.pairs }} {{ t('shoe.bills.pairs') }}<template v-if="b.customer"> · {{ b.customer }}</template>
                            <template v-if="all && b.branch"> · {{ b.branch }}</template>
                        </span>
                        <span class="meta r">
                            <template v-if="b.discount > 0">{{ money(b.discount) }} {{ t('shoe.bills.saving') }}</template>
                            <template v-if="!b.mine"> {{ t('shoe.bills.otherCounter') }}</template>
                        </span>
                    </component>
                </template>
                <div v-if="!bills.length" class="vm-empty" data-test="bills-empty">{{ t('shoe.bills.none') }}</div>
            </div>
        </div>
    </AppLayout>
</template>
