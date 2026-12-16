<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import Sheet from '@/Components/Sheet.vue';
import { useI18n } from '@/composables/useI18n';
import { usePollingReload } from '@/composables/usePollingReload';

// NOT named `branches`: that is the layout's shared prop (the header branch switcher), and a page prop of the same name replaces it
// cashBox is null for anyone who may not open Accounts (or a shop without that feature): they get the khata exactly as it always was
const props = defineProps({ khata: Object, cashBox: { type: Object, default: null }, branchOptions: Array, filters: Object });
const branches = computed(() => props.branchOptions || []);
const { t } = useI18n();
// with the khata_sale_profit switch "net profit" IS the sales profit (the server sends it that way), so the gross column would only repeat it
const page = usePage();
const saleProfitOnly = computed(() => (page.props.features || []).includes('khata_sale_profit'));

const money = (n) => Math.round(Number(n) || 0).toLocaleString('en-IN');
const profitClass = (n) => (Number(n) < 0 ? 'neg' : 'pos');
const rows = computed(() => props.khata?.rows ?? []);
const totals = computed(() => props.khata?.totals ?? {});
const cash = computed(() => Number(props.cashBox?.cash) || 0);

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

// ---- live: whatever any device writes (a sale, an expense, a withdrawal) shows up here by itself ----
const { pollReload, pollOnVisible } = usePollingReload();
const clock = () => new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
const updatedAt = ref(clock());
let timer = null;
function refreshNow() {
    // never while someone is typing in the sheet, and never in a background tab
    if (sheet.value || form.processing || document.visibilityState !== 'visible') return;
    pollReload({ only: ['khata', 'cashBox'], preserveScroll: true, preserveState: true, onSuccess: () => { updatedAt.value = clock(); } });
}
// every 5 s: one refresh is a handful of small summed queries (about 55 ms for a month on a 9,600-bill shop), and it skips a hidden tab
onMounted(() => { timer = setInterval(refreshNow, 5000); });
onBeforeUnmount(() => clearInterval(timer));
pollOnVisible(refreshNow);

// ---- "I took cash out" — written through the cash ledger's own endpoint, so every other screen agrees at once ----
const sheet = ref(false);
const form = useForm({ type: 'withdraw', amount: '', note: '' });
const amountNum = computed(() => Number(form.amount) || 0);
const cashAfter = computed(() => cash.value - amountNum.value);
const QUICK = [500, 1000, 2000, 5000];
function openSheet() {
    form.reset();
    form.clearErrors();
    sheet.value = true;
}
function saveWithdraw() {
    if (amountNum.value <= 0 || form.processing) return;
    form.post(route('app.cashLedger.store'), {
        preserveScroll: true,
        onSuccess: () => { sheet.value = false; form.reset(); updatedAt.value = clock(); },
    });
}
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

        <!-- cash in hand — the number the clients asked for, first thing on the page -->
        <div v-if="cashBox" class="card cash-hero" :class="{ low: cash < 0 }" data-test="cash-hero">
            <div class="ch-top">
                <div class="ch-main">
                    <div class="ch-label">💵 {{ t('dk.cashNow') }}</div>
                    <div class="ch-amount" data-test="cash-now">৳{{ money(cash) }}</div>
                    <div class="ch-bank">🏦 {{ t('dk.bankNow') }}: <b data-test="bank-now">৳{{ money(cashBox.bank) }}</b></div>
                </div>
                <div class="ch-actions">
                    <button type="button" class="btn sm" data-test="withdraw-open" @click="openSheet">⬆ {{ t('dk.withdrawBtn') }}</button>
                    <Link v-if="cashBox.can_expense" class="btn ghost sm" :href="route('app.expenses')">🧾 {{ t('dk.addExpense') }}</Link>
                </div>
            </div>
            <div v-if="cash < 0" class="ch-warn">⚠ {{ t('dk.negCash') }}</div>
            <div class="ch-live"><span class="dot"></span>{{ t('dk.live') }} · {{ t('dk.liveAt') }} <b>{{ updatedAt }}</b></div>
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

        <div class="kpis">
            <div class="card kpi">
                <div class="kl">{{ t('dk.sales') }}</div>
                <div class="kv" data-test="kpi-sales">৳{{ money(totals.sales) }}</div>
            </div>
            <div class="card kpi">
                <div class="kl">{{ t('dk.expense') }}</div>
                <div class="kv" style="color:var(--rose)" data-test="kpi-expense">৳{{ money(totals.expense + totals.damage) }}</div>
            </div>
            <div v-if="cashBox" class="card kpi">
                <div class="kl">{{ t('dk.withdraw') }}</div>
                <div class="kv" style="color:var(--rose)" data-test="kpi-withdraw">৳{{ money(totals.withdraw) }}</div>
            </div>
            <div class="card kpi" :class="{ wide: !cashBox }">
                <div class="kl">{{ t('dk.netProfit') }}</div>
                <div class="kv big" :class="profitClass(totals.net)" data-test="kpi-net">৳{{ money(totals.net) }}</div>
            </div>
        </div>

        <div class="dk-wrap">
            <table class="dk">
                <thead>
                    <tr>
                        <th>{{ t('dk.date') }}</th>
                        <th>{{ t('dk.bills') }}</th>
                        <th>{{ t('dk.sales') }}</th>
                        <th v-if="!saleProfitOnly">{{ t('dk.grossProfit') }}</th>
                        <th>{{ t('dk.expense') }}</th>
                        <th v-if="cashBox">{{ t('dk.withdrawShort') }}</th>
                        <th>{{ t('dk.netProfit') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.date" :class="{ quiet: !r.count && !r.expense && !r.damage && !r.returns && !r.withdraw }">
                        <td class="d">{{ dayLabel(r.date) }}</td>
                        <td>{{ r.count }}</td>
                        <td>{{ money(r.sales) }}</td>
                        <td v-if="!saleProfitOnly">{{ money(r.gross_profit) }}</td>
                        <td>{{ money(r.expense + r.damage) }}</td>
                        <td v-if="cashBox" :class="{ taken: r.withdraw > 0 }">{{ r.withdraw > 0 ? money(r.withdraw) : '–' }}</td>
                        <td :class="profitClass(r.net)"><b>{{ money(r.net) }}</b></td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="d">{{ t('dk.total') }}</td>
                        <td>{{ totals.count }}</td>
                        <td>{{ money(totals.sales) }}</td>
                        <td v-if="!saleProfitOnly">{{ money(totals.gross_profit) }}</td>
                        <td>{{ money(totals.expense + totals.damage) }}</td>
                        <td v-if="cashBox">{{ money(totals.withdraw) }}</td>
                        <td :class="profitClass(totals.net)"><b>{{ money(totals.net) }}</b></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- who took what out of the till in this period -->
        <div v-if="cashBox" class="card taken-card" data-test="taken-list">
            <div class="tk-head">
                <b>⬆ {{ t('dk.takenList') }}</b>
                <Link :href="route('app.cashLedger.index')" class="tk-link">{{ t('dk.allLedger') }} →</Link>
            </div>
            <div v-if="!cashBox.entries.length" class="tk-none">{{ t('dk.takenNone') }}</div>
            <div v-for="(e, i) in cashBox.entries" :key="i" class="tk-row">
                <div class="tk-mid">
                    <b>{{ e.by || '—' }}</b><span v-if="e.partner" class="tk-badge">{{ t('dk.partner') }}</span>
                    <span class="tk-sub">{{ dayLabel(e.date) }}<template v-if="e.branch"> · {{ e.branch }}</template><template v-if="e.note"> · {{ e.note }}</template></span>
                </div>
                <div class="tk-amt">৳{{ money(e.amount) }}</div>
            </div>
        </div>

        <div style="color:var(--mut);font-size:12px;margin-top:8px">{{ t(saleProfitOnly ? 'dk.noteSaleProfit' : 'dk.note') }}</div>
        <div v-if="cashBox" style="color:var(--mut);font-size:12px;margin-top:4px">{{ t('dk.noteCash') }}</div>

        <Sheet v-if="cashBox" v-model="sheet" :title="t('dk.sheetTitle')">
            <div class="wd-now">💵 {{ t('dk.cashNow') }}: <b>৳{{ money(cash) }}</b></div>
            <div class="field">
                <label>{{ t('dk.sheetAmount') }}</label>
                <input v-model="form.amount" type="number" inputmode="decimal" min="0" step="any" data-test="withdraw-amount" placeholder="0">
                <div v-if="form.errors.amount" style="color:var(--rose);font-size:12px;margin-top:6px">{{ form.errors.amount }}</div>
            </div>
            <div class="wd-quick">
                <button v-for="q in QUICK" :key="q" type="button" @click="form.amount = q">৳{{ money(q) }}</button>
            </div>
            <div v-if="amountNum > 0" class="wd-after" :class="{ over: cashAfter < 0 }" data-test="withdraw-after">
                {{ t('dk.sheetAfter') }}: <b>৳{{ money(cashAfter) }}</b>
            </div>
            <div v-if="amountNum > 0 && cashAfter < 0" class="ch-warn" style="margin-bottom:10px">⚠ {{ t('dk.sheetOver') }}</div>
            <div class="field">
                <label>{{ t('dk.sheetNote') }}</label>
                <input v-model="form.note" maxlength="255" data-test="withdraw-note">
            </div>
            <button type="button" class="btn" :disabled="form.processing || amountNum <= 0" data-test="withdraw-save" @click="saveWithdraw">{{ form.processing ? '...' : '✅ ' + t('dk.sheetSave') }}</button>
            <button type="button" class="btn ghost" style="margin-top:10px" @click="sheet = false">{{ t('common.cancel') }}</button>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.cash-hero { border-left: 5px solid var(--green); margin-bottom: 14px; }
.cash-hero.low { border-left-color: var(--rose); }
.ch-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 14px; flex-wrap: wrap; }
.ch-label { font-size: 13px; color: var(--mut); font-weight: 650; }
.ch-amount { font-size: 34px; font-weight: 900; line-height: 1.15; color: var(--green); letter-spacing: -.5px; }
.cash-hero.low .ch-amount { color: var(--rose); }
.ch-bank { font-size: 13px; color: var(--mut); margin-top: 2px; }
.ch-bank b { color: var(--ink); }
.ch-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.ch-actions .btn { min-height: 44px; text-decoration: none; }
.ch-warn { margin-top: 10px; font-size: 13px; color: var(--rose); font-weight: 650; }
.ch-live { margin-top: 10px; font-size: 12px; color: var(--mut); display: flex; align-items: center; gap: 6px; }
.dot { width: 8px; height: 8px; border-radius: 50%; background: var(--green); animation: dkpulse 2s ease-in-out infinite; }
@keyframes dkpulse { 0%, 100% { opacity: 1; } 50% { opacity: .3; } }
@media (prefers-reduced-motion: reduce) { .dot { animation: none; } }

.kpis { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 14px; }
@media (min-width: 760px) { .kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
.kpi { text-align: center; }
.kpi.wide { grid-column: 1 / -1; }
.kl { color: var(--mut); font-size: 13px; }
.kv { font-size: 20px; font-weight: 850; }
.kv.big { font-size: 24px; font-weight: 900; }

.dk-wrap { overflow-x: auto; border-radius: 14px; background: var(--card, #fff); }
.dk { width: 100%; border-collapse: collapse; font-size: 13px; white-space: nowrap; }
.dk th, .dk td { padding: 9px 10px; text-align: right; border-bottom: 1px solid rgba(0,0,0,.06); }
.dk th:first-child, .dk td:first-child { text-align: left; position: sticky; left: 0; background: inherit; }
.dk thead th { background: rgba(0,0,0,.04); font-weight: 700; }
.dk tfoot td { font-weight: 800; background: rgba(0,0,0,.05); border-bottom: 0; }
.dk tr.quiet td { color: var(--mut); }
.dk td.taken { color: var(--rose); font-weight: 700; }
.pos { color: var(--green, #16a34a); }
.neg { color: var(--rose, #e11d48); }

.taken-card { margin-top: 14px; }
.tk-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 8px; }
.tk-link { font-size: 12.5px; color: var(--sky); text-decoration: none; font-weight: 650; }
.tk-none { color: var(--mut); font-size: 13px; padding: 6px 0; }
.tk-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 0; border-top: 1px solid var(--line); }
.tk-mid { min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.tk-sub { font-size: 12px; color: var(--mut); overflow-wrap: anywhere; }
.tk-badge { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 99px; font-size: 11.5px; font-weight: 700; background: var(--panel2); color: var(--mut); }
.tk-amt { font-weight: 850; color: var(--rose); white-space: nowrap; }

.wd-now { font-size: 14px; margin-bottom: 12px; }
.wd-quick { display: flex; gap: 8px; flex-wrap: wrap; margin: -2px 0 12px; }
.wd-quick button { min-height: 40px; padding: 0 14px; border-radius: 10px; border: 1.5px solid var(--line2); background: var(--panel); color: var(--ink); font-weight: 650; font-size: 14px; }
.wd-after { font-size: 14px; margin-bottom: 10px; color: var(--mut); }
.wd-after b { color: var(--green); font-size: 16px; }
.wd-after.over b { color: var(--rose); }
</style>
