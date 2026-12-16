<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';
import { useShoeQuick } from '@/composables/useShoeQuick';

/**
 * New Valance (shoe_quick) — Sales summary. The headline IS Reports::combinedRangeStats (so it can never disagree with Reports / Daily Khata); the tables
 * split the same figures by counter, day, payment method and article, and the article table closes on the net with two reconciling rows.
 * Cost / profit keys exist only when the server sent them (`withCost`).
 */
const props = defineProps({ data: Object, range: Object, scope: String, canPickScope: Boolean, counterName: String, withCost: Boolean });
const { t } = useI18n();
const { singleShop } = useShoeQuick();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const PRESETS = [['today', 'shoe.common.today'], ['yesterday', 'shoe.common.yesterday'], ['week', 'shoe.common.week'], ['month', 'shoe.common.month'], ['custom', 'shoe.sales.custom']];
const from = ref(props.range.from);
const to = ref(props.range.to);
const totals = computed(() => props.data.totals);
const r = computed(() => props.data.reconcile);
const empty = computed(() => !props.data.days.length);
const dayLabel = (iso) => { const d = new Date(iso + 'T00:00:00'); return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' }) + ' ' + d.toLocaleDateString('en-GB', { weekday: 'short' }); };
const modeLabel = (m) => { const k = 'shoe.sales.mode.' + m; const s = t(k); return s === k ? m : s; };

const query = (extra = {}) => {
    const q = { preset: props.range.preset, scope: props.scope, ...extra };
    if (q.preset === 'custom') { q.from = extra.from ?? props.range.from; q.to = extra.to ?? props.range.to; }
    return q;
};
const go = (extra) => router.get(route('app.shoe.sales'), query(extra), { preserveState: true, preserveScroll: true, replace: true });
const exportHref = (format) => route('app.shoe.sales.export', { format, ...query() });
</script>

<template>
    <Head :title="t('shoe.sales.title')" />
    <AppLayout active="home">
        <div class="vm-wrap" data-test="shoe-sales">
            <Link :href="route('app.home')" class="vm-note" style="display:inline-block;margin-bottom:4px">{{ t('shoe.stock.back') }}</Link>
            <div class="vm-title">{{ t('shoe.sales.title') }}</div>
            <div class="vm-sub">{{ t('shoe.sales.sub') }}</div>
            <HowToHint :text="t('shoe.sales.howTo')" />

            <div class="vm-chips" style="margin-bottom:10px">
                <button v-for="[p, label] in PRESETS" :key="p" type="button" class="vm-chip" :class="{ on: range.preset === p }" :data-test="'sales-preset-' + p" @click="p === 'custom' ? go({ preset: 'custom', from: range.from, to: range.to }) : go({ preset: p })">{{ t(label) }}</button>
            </div>
            <div v-if="range.preset === 'custom'" style="display:grid;grid-template-columns:1fr 1fr auto;gap:8px;align-items:end;margin-bottom:10px" data-test="sales-custom">
                <label><span class="vm-label">{{ t('shoe.sales.from') }}</span><input v-model="from" type="date" data-test="sales-from" style="width:100%" /></label>
                <label><span class="vm-label">{{ t('shoe.sales.to') }}</span><input v-model="to" type="date" data-test="sales-to" style="width:100%" /></label>
                <button type="button" class="vm-chip on" data-test="sales-apply" @click="go({ preset: 'custom', from, to })">{{ t('shoe.sales.show') }}</button>
            </div>
            <div v-if="canPickScope && !singleShop" class="vm-chips" style="margin-bottom:12px">
                <button type="button" class="vm-chip" :class="{ on: scope === 'all' }" data-test="sales-scope-all" @click="go({ scope: 'all' })">{{ t('shoe.sales.scopeAll') }}</button>
                <button type="button" class="vm-chip" :class="{ on: scope === 'this' }" data-test="sales-scope-this" @click="go({ scope: 'this' })">{{ t('shoe.sales.scopeThis') }} · {{ counterName }}</button>
            </div>
            <div v-else-if="!singleShop" class="vm-note" style="margin-bottom:10px">{{ counterName }}</div>

            <div class="vm-sum" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-bottom:12px" data-test="sales-summary">
                <div style="grid-column:1 / -1"><div class="vm-note">{{ t('shoe.sales.net') }}</div><b style="font-size:26px" data-test="sales-net">{{ money(totals.net) }}</b></div>
                <div><div class="vm-note">{{ t('shoe.sales.bills') }}</div><b data-test="sales-bills">{{ totals.bills }}</b></div>
                <div><div class="vm-note">{{ t('shoe.sales.pairsSold') }}</div><b data-test="sales-pairs">{{ totals.pairs_sold }}</b></div>
                <div><div class="vm-note">{{ t('shoe.sales.gross') }}</div><b>{{ money(totals.gross) }}</b></div>
                <div><div class="vm-note">{{ t('shoe.sales.returns') }}</div><b>{{ money(totals.returns) }}<span v-if="totals.pairs_returned" class="vm-note"> · {{ totals.pairs_returned }} {{ t('shoe.common.pairs') }}</span></b></div>
                <div><div class="vm-note">{{ t('shoe.sales.discount') }}</div><b>{{ money(totals.discount) }}</b></div>
                <template v-if="withCost">
                    <div><div class="vm-note">{{ t('shoe.sales.cogs') }}</div><b data-test="sales-cogs">{{ money(totals.cogs) }}</b></div>
                    <div style="grid-column:1 / -1"><div class="vm-note">{{ t('shoe.sales.profit') }}</div><b style="font-size:20px" data-test="sales-profit">{{ money(totals.profit) }}</b></div>
                </template>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:6px 0 16px">
                <a :href="exportHref('csv')" class="vm-bigbtn ghost" style="text-align:center;text-decoration:none;display:flex;align-items:center;justify-content:center" data-test="sales-export-csv">⬇ {{ t('shoe.sales.exportCsv') }}</a>
                <a :href="exportHref('pdf')" class="vm-bigbtn ghost" style="text-align:center;text-decoration:none;display:flex;align-items:center;justify-content:center" data-test="sales-export-pdf">⬇ {{ t('shoe.sales.exportPdf') }}</a>
            </div>

            <div v-if="empty" class="vm-note" style="padding:24px 0;text-align:center" data-test="sales-empty">{{ t('shoe.sales.empty') }}</div>

            <template v-else>
                <div v-if="!singleShop" class="vm-label">{{ t('shoe.sales.counters') }}</div>
                <div v-if="!singleShop" style="overflow-x:auto;margin-bottom:16px">
                    <table class="vm-table" data-test="sales-table-counters">
                        <thead><tr><th>{{ t('shoe.sales.name') }}</th><th>{{ t('shoe.sales.bills') }}</th><th>{{ t('shoe.sales.pairs') }}</th><th>{{ t('shoe.sales.net') }}</th><th v-if="withCost">{{ t('shoe.sales.profit') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="c in data.counters" :key="c.shop_id"><td>{{ c.name }}</td><td>{{ c.bills }}</td><td>{{ c.pairs }}</td><td>{{ money(c.net) }}</td><td v-if="withCost">{{ money(c.profit) }}</td></tr>
                        </tbody>
                    </table>
                </div>

                <template v-if="data.staff">
                    <div class="vm-label">{{ t('shoe.sales.staff') }}</div>
                    <div style="overflow-x:auto;margin-bottom:16px">
                        <table class="vm-table" data-test="sales-table-staff">
                            <thead><tr><th>{{ t('shoe.sales.name') }}</th><th>{{ t('shoe.sales.bills') }}</th><th>{{ t('shoe.sales.pairs') }}</th><th>{{ t('shoe.sales.net') }}</th><th v-if="withCost">{{ t('shoe.sales.profit') }}</th></tr></thead>
                            <tbody>
                                <template v-for="c in data.staff" :key="c.user_id">
                                    <tr><td>{{ c.name }}</td><td>{{ c.bills }}</td><td>{{ c.pairs }}</td><td>{{ money(c.net) }}</td><td v-if="withCost">{{ money(c.profit) }}</td></tr>
                                    <tr v-if="c.methods.length"><td :colspan="withCost ? 5 : 4" class="vm-note" style="white-space:normal">{{ c.methods.map((m) => modeLabel(m.mode) + ' ' + money(m.total)).join('  ·  ') }}</td></tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </template>

                <div class="vm-label">{{ t('shoe.sales.days') }}</div>
                <div style="overflow-x:auto;margin-bottom:16px">
                    <table class="vm-table" data-test="sales-table-days">
                        <thead><tr><th>{{ t('shoe.sales.date') }}</th><th>{{ t('shoe.sales.bills') }}</th><th>{{ t('shoe.sales.gross') }}</th><th>{{ t('shoe.sales.returns') }}</th><th>{{ t('shoe.sales.net') }}</th><th v-if="withCost">{{ t('shoe.sales.profit') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="d in data.days" :key="d.date"><td>{{ dayLabel(d.date) }}</td><td>{{ d.bills }}</td><td>{{ money(d.gross) }}</td><td>{{ money(d.returns) }}</td><td>{{ money(d.net) }}</td><td v-if="withCost">{{ money(d.profit) }}</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="vm-label">{{ t('shoe.sales.payments') }}</div>
                <div style="overflow-x:auto;margin-bottom:16px">
                    <table class="vm-table" data-test="sales-table-payments">
                        <thead><tr><th>{{ t('shoe.sales.method') }}</th><th>{{ t('shoe.sales.bills') }}</th><th>{{ t('shoe.sales.gross') }}</th></tr></thead>
                        <tbody><tr v-for="p in data.payments" :key="p.mode"><td>{{ modeLabel(p.mode) }}</td><td>{{ p.bills }}</td><td>{{ money(p.total) }}</td></tr></tbody>
                    </table>
                </div>

                <div class="vm-label">{{ t('shoe.sales.articles') }}</div>
                <div style="overflow-x:auto;margin-bottom:24px">
                    <table class="vm-table" data-test="sales-table-articles">
                        <thead><tr><th>{{ t('shoe.old.article') }}</th><th>{{ t('shoe.sales.pairs') }}</th><th>{{ t('shoe.sales.revenue') }}</th><th v-if="withCost">{{ t('shoe.sales.profit') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="a in data.articles" :key="a.name"><td>{{ a.name }}</td><td>{{ a.pairs }}</td><td>{{ money(a.revenue) }}</td><td v-if="withCost">{{ money(a.profit) }}</td></tr>
                            <tr v-if="r.others_pairs > 0"><td>{{ t('shoe.sales.others') }}</td><td>{{ r.others_pairs }}</td><td>{{ money(r.others_revenue) }}</td><td v-if="withCost"></td></tr>
                            <tr data-test="sales-row-adjust"><td>{{ t('shoe.sales.billAdjust') }}</td><td></td><td>{{ money(r.bill_adjust) }}</td><td v-if="withCost"></td></tr>
                            <tr data-test="sales-row-returns"><td>{{ t('shoe.sales.returnsRow') }}</td><td></td><td>{{ money(r.returns) }}</td><td v-if="withCost"></td></tr>
                        </tbody>
                        <tfoot><tr data-test="sales-row-grand"><td>{{ t('shoe.sales.netRow') }}</td><td></td><td>{{ money(r.grand) }}</td><td v-if="withCost"></td></tr></tfoot>
                    </table>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
