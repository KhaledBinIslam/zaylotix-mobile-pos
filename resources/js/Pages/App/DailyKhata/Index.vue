<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';

// NOT named `branches`: that is the layout's shared prop (the header branch switcher), and a page prop of the same name replaces it
const props = defineProps({ khata: Object, branchOptions: Array, filters: Object });
const branches = computed(() => props.branchOptions || []);
const { t } = useI18n();

const money = (n) => Math.round(Number(n) || 0).toLocaleString('en-IN');
const profitClass = (n) => (Number(n) < 0 ? 'neg' : 'pos');
const rows = computed(() => props.khata?.rows ?? []);
const totals = computed(() => props.khata?.totals ?? {});

const RANGES = [
    ['today', 'dk.today'],
    ['week', 'dk.week'],
    ['month', 'dk.month'],
    ['lastmonth', 'dk.lastMonth'],
];

function go(extra) {
    router.get(route('app.dailyKhata'), { ...props.filters, ...extra }, { preserveScroll: true, preserveState: true });
}
const dayLabel = (iso) => {
    const d = new Date(iso + 'T00:00:00');
    return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' }) + ' ' + d.toLocaleDateString('en-GB', { weekday: 'short' });
};
</script>

<template>
    <Head :title="t('dk.title')" />
    <AppLayout active="more">
        <div class="pgttl">{{ t('dk.title') }}</div>
        <div class="pgsub">{{ t('dk.subtitle') }}</div>
        <HowToHint screen-key="daily-khata" />

        <div v-if="branches.length > 1" class="card" style="margin-bottom:12px">
            <label style="font-size:13px;color:var(--mut)">{{ t('dk.branch') }}</label>
            <select :value="filters.branch" @change="go({ branch: $event.target.value })" style="width:100%">
                <option value="all">{{ t('dk.allBranches') }}</option>
                <option v-for="b in branches" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
            </select>
        </div>

        <div class="seg" style="margin-bottom:10px">
            <button v-for="[key, label] in RANGES" :key="key" type="button" :class="{ on: filters.range === key }" @click="go({ range: key })">{{ t(label) }}</button>
        </div>
        <div class="f2" style="margin-bottom:14px">
            <div>
                <label style="font-size:12px;color:var(--mut)">{{ t('dk.from') }}</label>
                <input type="date" :value="filters.from" @change="go({ range: 'custom', from: $event.target.value })">
            </div>
            <div>
                <label style="font-size:12px;color:var(--mut)">{{ t('dk.to') }}</label>
                <input type="date" :value="filters.to" @change="go({ range: 'custom', to: $event.target.value })">
            </div>
        </div>

        <div class="f2" style="margin-bottom:6px">
            <div class="card" style="text-align:center">
                <div style="color:var(--mut);font-size:13px">{{ t('dk.sales') }}</div>
                <div style="font-size:20px;font-weight:850">৳{{ money(totals.sales) }}</div>
            </div>
            <div class="card" style="text-align:center">
                <div style="color:var(--mut);font-size:13px">{{ t('dk.expense') }}</div>
                <div style="font-size:20px;font-weight:850;color:var(--rose)">৳{{ money(totals.expense + totals.damage) }}</div>
            </div>
        </div>
        <div class="card" style="text-align:center;margin-bottom:14px">
            <div style="color:var(--mut);font-size:13px">{{ t('dk.netProfit') }}</div>
            <div style="font-size:24px;font-weight:900" :class="profitClass(totals.net)">৳{{ money(totals.net) }}</div>
        </div>

        <div class="dk-wrap">
            <table class="dk">
                <thead>
                    <tr>
                        <th>{{ t('dk.date') }}</th>
                        <th>{{ t('dk.bills') }}</th>
                        <th>{{ t('dk.sales') }}</th>
                        <th>{{ t('dk.grossProfit') }}</th>
                        <th>{{ t('dk.expense') }}</th>
                        <th>{{ t('dk.netProfit') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.date" :class="{ quiet: !r.count && !r.expense && !r.damage && !r.returns }">
                        <td class="d">{{ dayLabel(r.date) }}</td>
                        <td>{{ r.count }}</td>
                        <td>{{ money(r.sales) }}</td>
                        <td>{{ money(r.gross_profit) }}</td>
                        <td>{{ money(r.expense + r.damage) }}</td>
                        <td :class="profitClass(r.net)"><b>{{ money(r.net) }}</b></td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="d">{{ t('dk.total') }}</td>
                        <td>{{ totals.count }}</td>
                        <td>{{ money(totals.sales) }}</td>
                        <td>{{ money(totals.gross_profit) }}</td>
                        <td>{{ money(totals.expense + totals.damage) }}</td>
                        <td :class="profitClass(totals.net)"><b>{{ money(totals.net) }}</b></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div style="color:var(--mut);font-size:12px;margin-top:8px">{{ t('dk.note') }}</div>
    </AppLayout>
</template>

<style scoped>
.dk-wrap { overflow-x: auto; border-radius: 14px; background: var(--card, #fff); }
.dk { width: 100%; border-collapse: collapse; font-size: 13px; white-space: nowrap; }
.dk th, .dk td { padding: 9px 10px; text-align: right; border-bottom: 1px solid rgba(0,0,0,.06); }
.dk th:first-child, .dk td:first-child { text-align: left; position: sticky; left: 0; background: inherit; }
.dk thead th { background: rgba(0,0,0,.04); font-weight: 700; }
.dk tfoot td { font-weight: 800; background: rgba(0,0,0,.05); border-bottom: 0; }
.dk tr.quiet td { color: var(--mut); }
.pos { color: var(--green, #16a34a); }
.neg { color: var(--rose, #e11d48); }
</style>
