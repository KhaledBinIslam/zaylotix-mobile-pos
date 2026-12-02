<script setup>
/**
 * The one data table of the app. It owns no data: every search, date range, branch, filter, sort, page and page size is sent to
 * the server (DataTableController) which answers with the rows of that page, the totals of the whole filtered set and the
 * paging numbers. Column visibility is remembered per table on this device. Export links reuse the current filters.
 */
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({
    def: { type: Object, required: true },
    rows: { type: Array, required: true },
    meta: { type: Object, required: true },
    summary: { type: Object, default: () => ({}) },
    state: { type: Object, required: true },
    branches: { type: Array, default: () => [] },
    pageSizes: { type: Array, default: () => [10, 25, 50, 100] },
});

const { t, lang } = useI18n();
const label = (o) => (lang.value === 'en' ? o.en : o.bn) || o.bn;
const loading = ref(false);
const colsOpen = ref(false);
const expanded = ref(new Set());

// ---- column visibility (remembered on this device)
const storeKey = 'dt_cols_' + props.def.key;
const hiddenByDefault = props.def.columns.filter((c) => c.hidden).map((c) => c.key);
const shown = ref(new Set(props.def.columns.map((c) => c.key).filter((k) => !hiddenByDefault.includes(k))));
try {
    const saved = JSON.parse(localStorage.getItem(storeKey) || 'null');
    if (Array.isArray(saved)) shown.value = new Set(saved.filter((k) => props.def.columns.some((c) => c.key === k)));
} catch (e) { /* storage blocked: defaults */ }
const visible = computed(() => props.def.columns.filter((c) => shown.value.has(c.key)));
function toggleCol(key) {
    const next = new Set(shown.value);
    next.has(key) ? next.delete(key) : next.add(key);
    if (next.size === 0) return; // never an empty table
    shown.value = next;
    try { localStorage.setItem(storeKey, JSON.stringify([...next])); } catch (e) { /* ignore */ }
}

// ---- talking to the server
function params(extra = {}) {
    const s = { ...props.state, ...extra };
    const p = {};
    if (s.q) p.q = s.q;
    if (s.from) p.from = s.from;
    if (s.to) p.to = s.to;
    if (s.sort) p.sort = s.sort;
    if (s.dir) p.dir = s.dir;
    if (s.per_page) p.per_page = s.per_page;
    if (s.branch && props.branches.length) p.branch = s.branch;
    if (extra.page && extra.page > 1) p.page = extra.page;
    const f = {};
    for (const [k, v] of Object.entries(s.filters || {})) if (v !== '' && v != null) f[k] = v;
    if (Object.keys(f).length) p.filters = f;
    return p;
}
function url(extra = {}) {
    return route('app.tables.show', props.def.key);
}
function go(extra = {}) {
    // any change except paging itself starts again from page 1
    router.get(url(), params({ page: 1, ...extra }), {
        preserveState: true, preserveScroll: true, replace: true,
        onStart: () => { loading.value = true; }, onFinish: () => { loading.value = false; },
    });
}
let timer = null;
const search = ref(props.state.q || '');
function onSearch() {
    clearTimeout(timer);
    timer = setTimeout(() => go({ q: search.value }), 350);
}
onBeforeUnmount(() => clearTimeout(timer));

function sortBy(c) {
    if (!c.sortable) return;
    go({ sort: c.key, dir: props.state.sort === c.key && props.state.dir === 'asc' ? 'desc' : 'asc' });
}
function setFilter(key, value) {
    go({ filters: { ...props.state.filters, [key]: value } });
}
function reset() {
    search.value = '';
    router.get(url(), props.branches.length ? { branch: props.state.branch } : {}, { preserveState: true, replace: true, onStart: () => { loading.value = true; }, onFinish: () => { loading.value = false; } });
}
function exportUrl(kind) {
    const p = params({ page: 1 });
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries(p)) {
        if (k === 'filters') for (const [fk, fv] of Object.entries(v)) q.append(`filters[${fk}]`, fv);
        else q.append(k, v);
    }
    q.append('export', kind);
    return url() + '?' + q.toString();
}
function printNow() { window.print(); }

// ---- paging
const pages = computed(() => {
    const last = props.meta.last_page, cur = props.meta.page, out = [];
    for (let i = Math.max(1, cur - 2); i <= Math.min(last, cur + 2); i++) out.push(i);
    return out;
});

// ---- cells
const num = (n, dp = 2) => {
    const v = Number(n) || 0;
    return v.toLocaleString('en-IN', { minimumFractionDigits: Number.isInteger(v) ? 0 : Math.min(dp, 2), maximumFractionDigits: dp });
};
const isRight = (c) => c.align ? c.align === 'right' : ['money', 'number', 'percent'].includes(c.type);
function cellText(c, v) {
    if (v && typeof v === 'object' && (v.bn !== undefined || v.en !== undefined)) return label(v); // a label in both languages (statement lines)
    if (v === null || v === undefined || v === '') return '—';
    if (c.type === 'money') return '৳' + num(v);
    if (c.type === 'percent') return num(v, 1) + '%';
    if (c.type === 'number') return typeof v === 'number' ? num(v, 3) : v;
    return v;
}
const hasDetails = (r) => Array.isArray(r._details) && r._details.length > 0;
function toggleRow(r) {
    const next = new Set(expanded.value);
    next.has(r._id) ? next.delete(r._id) : next.add(r._id);
    expanded.value = next;
}
const hasSummary = computed(() => Object.keys(props.summary || {}).length > 0);
const noteText = computed(() => (props.def.note ? label(props.def.note) : ''));
const colspan = computed(() => visible.value.length + 1);
</script>

<template>
    <div class="dt">
        <div class="dt-bar no-print">
            <input v-if="!def.statement" class="dt-search" type="search" v-model="search" :placeholder="t('dt.search')" @input="onSearch">
            <template v-if="def.showsDate">
                <label class="dt-f"><span>{{ t('dt.from') }}</span><input type="date" :value="state.from || ''" @change="go({ from: $event.target.value })"></label>
                <label class="dt-f"><span>{{ t('dt.to') }}</span><input type="date" :value="state.to || ''" @change="go({ to: $event.target.value })"></label>
            </template>
            <label v-if="branches.length" class="dt-f"><span>{{ t('dt.branch') }}</span>
                <select :value="state.branch" @change="go({ branch: $event.target.value })">
                    <option v-if="!def.singleBranch" value="all">{{ t('dt.allBranches') }}</option>
                    <option v-for="b in branches" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </select>
            </label>
            <label v-for="f in def.filters" :key="f.key" class="dt-f"><span>{{ label(f) }}</span>
                <select :value="state.filters[f.key] || ''" @change="setFilter(f.key, $event.target.value)">
                    <option v-if="!f.noAll" value="">{{ t('dt.all') }}</option>
                    <option v-for="o in f.options" :key="o.value" :value="o.value">{{ label(o) }}</option>
                </select>
            </label>
            <button class="dt-btn" type="button" @click="reset">↺ {{ t('dt.reset') }}</button>
        </div>

        <div class="dt-bar no-print">
            <label v-if="!def.statement" class="dt-f"><span>{{ t('dt.rows') }}</span>
                <select :value="state.per_page" @change="go({ per_page: Number($event.target.value) })">
                    <option v-for="n in pageSizes" :key="n" :value="n">{{ n }}</option>
                </select>
            </label>
            <div class="dt-cols">
                <button class="dt-btn" type="button" @click="colsOpen = !colsOpen">☰ {{ t('dt.columns') }}</button>
                <div v-if="colsOpen" class="dt-pop">
                    <label v-for="c in def.columns" :key="c.key"><input type="checkbox" :checked="shown.has(c.key)" @change="toggleCol(c.key)"> {{ label(c) }}</label>
                </div>
            </div>
            <a class="dt-btn" :href="exportUrl('csv')">⬇ CSV</a>
            <a class="dt-btn" :href="exportUrl('xlsx')">⬇ Excel</a>
            <button class="dt-btn" type="button" @click="printNow">🖨 {{ t('dt.print') }}</button>
            <span v-if="!def.statement" class="dt-count">{{ meta.total }} {{ t('dt.records') }}</span>
        </div>

        <div class="dt-print-head"><b>{{ label(def.title) }}</b> <span v-if="state.from || state.to">{{ state.from }} → {{ state.to }}</span></div>
        <div v-if="noteText" class="dt-note">{{ noteText }}</div>

        <div class="dt-wrap" :class="{ busy: loading, stmt: def.statement }">
            <div v-if="loading" class="dt-loading">{{ t('dt.loading') }}</div>
            <table class="dt-table">
                <thead>
                    <tr>
                        <th class="dt-exp"></th>
                        <th v-for="c in visible" :key="c.key" :class="{ r: isRight(c), s: c.sortable }" @click="sortBy(c)">
                            {{ label(c) }}<span v-if="c.sortable" class="arrow">{{ state.sort === c.key ? (state.dir === 'asc' ? ' ▲' : ' ▼') : ' ↕' }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length">
                        <td :colspan="colspan" class="dt-empty">{{ t('dt.empty') }}</td>
                    </tr>
                    <template v-for="r in rows" :key="r._id">
                        <tr :class="[{ open: expanded.has(r._id) }, r._kind ? 'k-' + r._kind : '']">
                            <td class="dt-exp"><button v-if="hasDetails(r)" type="button" class="dt-x" :aria-label="t('dt.details')" @click="toggleRow(r)">{{ expanded.has(r._id) ? '▾' : '▸' }}</button></td>
                            <td v-for="(c, ci) in visible" :key="c.key" :class="{ r: isRight(c) }" :style="ci === 0 && r._indent ? { paddingLeft: (10 + r._indent * 18) + 'px' } : null" @click="hasDetails(r) && c.type !== 'actions' ? toggleRow(r) : null">
                                <template v-if="c.type === 'badge' && r[c.key] && typeof r[c.key] === 'object'"><span class="bdg" :class="r[c.key].badge">{{ r[c.key].v }}</span></template>
                                <template v-else-if="c.type === 'image'">
                                    <img v-if="r[c.key]?.src" :src="r[c.key].src" class="dt-img" alt="">
                                    <span v-else class="dt-emoji">{{ r[c.key]?.emoji || '🍽' }}</span>
                                </template>
                                <template v-else-if="c.type === 'actions'">
                                    <a v-for="(a, i) in r[c.key] || []" :key="i" :href="a.href" class="dt-link" @click.stop>{{ label(a) }}</a>
                                </template>
                                <template v-else>{{ r._kind && ci > 0 && (r[c.key] === undefined || r[c.key] === null) ? '' : cellText(c, r[c.key]) }}</template>
                            </td>
                        </tr>
                        <tr v-if="expanded.has(r._id) && hasDetails(r)" class="dt-sub">
                            <td :colspan="colspan">
                                <table class="dt-mini">
                                    <thead><tr><th>{{ t('dt.item') }}</th><th class="r">{{ t('dt.qty') }}</th><th class="r">{{ t('dt.price') }}</th><th class="r">{{ t('dt.amount') }}</th></tr></thead>
                                    <tbody><tr v-for="(d, i) in r._details" :key="i"><td>{{ d.name }}</td><td class="r">{{ num(d.qty, 3) }}</td><td class="r">৳{{ num(d.price) }}</td><td class="r">৳{{ num(d.total) }}</td></tr></tbody>
                                </table>
                            </td>
                        </tr>
                    </template>
                </tbody>
                <tfoot v-if="hasSummary && rows.length">
                    <tr>
                        <td class="dt-exp"></td>
                        <td v-for="(c, i) in visible" :key="c.key" :class="{ r: isRight(c) }">
                            <template v-if="summary[c.key] !== undefined">{{ typeof summary[c.key] === 'string' ? summary[c.key] : cellText(c, summary[c.key]) }}</template>
                            <template v-else-if="i === 0">{{ t('dt.total') }}</template>
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div v-if="!def.statement" class="dt-pager no-print">
            <span>{{ meta.from || 0 }}–{{ meta.to || 0 }} / {{ meta.total }}</span>
            <div>
                <button class="dt-btn" type="button" :disabled="meta.page <= 1" @click="go({ page: meta.page - 1 })">‹</button>
                <button v-for="p in pages" :key="p" type="button" class="dt-btn" :class="{ on: p === meta.page }" @click="go({ page: p })">{{ p }}</button>
                <button class="dt-btn" type="button" :disabled="meta.page >= meta.last_page" @click="go({ page: meta.page + 1 })">›</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.dt { font-size: 13px; }
.dt-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-bottom: 8px; }
.dt-search { flex: 1 1 200px; min-width: 160px; padding: 9px 11px; border: 1px solid #d9d9d9; border-radius: 9px; background: #fff; }
.dt-f { display: flex; flex-direction: column; gap: 2px; font-size: 11px; color: #777; }
.dt-f input, .dt-f select { padding: 7px 8px; border: 1px solid #d9d9d9; border-radius: 8px; background: #fff; font-size: 13px; min-width: 110px; }
.dt-btn { padding: 8px 12px; border: 1px solid #d9d9d9; border-radius: 8px; background: #fff; font-size: 13px; text-decoration: none; color: inherit; cursor: pointer; }
.dt-btn.on { background: #f26a1b; color: #fff; border-color: #f26a1b; }
.dt-btn:disabled { opacity: .4; cursor: default; }
.dt-count { margin-left: auto; color: #777; align-self: center; }
.dt-cols { position: relative; }
.dt-pop { position: absolute; z-index: 30; top: 100%; left: 0; background: #fff; border: 1px solid #ddd; border-radius: 10px; padding: 8px 10px; box-shadow: 0 8px 24px rgba(0,0,0,.15); display: flex; flex-direction: column; gap: 6px; min-width: 190px; max-height: 320px; overflow: auto; }
.dt-wrap { position: relative; overflow: auto; max-height: 68vh; border: 1px solid #e5e5e5; border-radius: 12px; background: #fff; -webkit-overflow-scrolling: touch; }
.dt-wrap.busy { opacity: .55; }
/* a statement is read top to bottom and its last line is the one that matters (net profit, owner equity): never hide it in an inner scroll */
.dt-wrap.stmt { max-height: none; overflow-y: visible; }
.dt-loading { position: sticky; top: 0; left: 0; z-index: 25; background: #fff7ef; text-align: center; padding: 6px; color: #b45309; font-weight: 700; }
.dt-table { width: 100%; border-collapse: separate; border-spacing: 0; min-width: 640px; }
.dt-table th, .dt-table td { padding: 9px 10px; text-align: left; border-bottom: 1px solid #f0f0f0; white-space: nowrap; }
.dt-table th.r, .dt-table td.r { text-align: right; font-variant-numeric: tabular-nums; }
.dt-table thead th { position: sticky; top: 0; z-index: 10; background: #f6f6f7; font-weight: 700; color: #444; user-select: none; }
.dt-table thead th.s { cursor: pointer; }
.dt-table thead th .arrow { color: #aaa; font-size: 10px; }
.dt-table tbody tr:hover td { background: #fffaf5; }
.dt-table tr.open td { background: #fff7ef; }
.dt-table tfoot td { position: sticky; bottom: 0; background: #fff1e0; font-weight: 800; border-top: 2px solid #f4b97a; z-index: 9; }
.dt-exp { width: 26px; padding: 0 0 0 6px !important; }
.dt-x { border: 0; background: transparent; cursor: pointer; font-size: 13px; color: #888; }
.dt-empty { text-align: center; color: #888; padding: 34px 10px !important; white-space: normal; }
.dt-sub td { background: #fcfcfc; padding: 6px 10px 10px 36px; }
.dt-mini { border-collapse: collapse; min-width: 320px; }
.dt-mini th, .dt-mini td { padding: 4px 10px; border-bottom: 1px solid #eee; font-size: 12.5px; text-align: left; }
.dt-mini .r { text-align: right; }
.dt-img { width: 38px; height: 38px; object-fit: cover; border-radius: 8px; }
.dt-emoji { display: inline-flex; width: 38px; height: 38px; align-items: center; justify-content: center; background: #fff3e6; border-radius: 8px; font-size: 20px; }
.dt-link { color: #c2570c; text-decoration: none; font-weight: 700; margin-right: 10px; }
.bdg { display: inline-block; padding: 2px 9px; border-radius: 99px; font-size: 11.5px; font-weight: 700; background: #eee; color: #555; }
.bdg.green { background: #e3f6e9; color: #14753a; } .bdg.amber { background: #fff1d6; color: #a15c07; } .bdg.red { background: #fde4e4; color: #b42318; }
.bdg.blue { background: #e3effd; color: #1d5fb8; } .bdg.gray { background: #eee; color: #666; }
.dt-pager { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 10px; color: #666; }
.dt-pager .dt-btn { margin-left: 4px; }
.dt-print-head { display: none; }
.dt-note { font-size: 12.5px; color: #6b5b3e; background: #fff8ea; border: 1px solid #f1e0b8; border-radius: 10px; padding: 8px 11px; margin-bottom: 8px; line-height: 1.5; }
.dt-table tr.k-head td { background: #f6f6f7; font-weight: 800; color: #444; }
.dt-table tr.k-sub td { font-weight: 800; border-top: 1px solid #ddd; }
.dt-table tr.k-total td { font-weight: 850; background: #fff1e0; border-top: 2px solid #f4b97a; border-bottom: 2px solid #f4b97a; }
@media (max-width: 640px) {
    .dt-table th, .dt-table td { padding: 8px 8px; font-size: 12.5px; }
    .dt-table th:nth-child(2), .dt-table td:nth-child(2) { position: sticky; left: 0; background: #fff; z-index: 5; box-shadow: 2px 0 0 #f0f0f0; }
    .dt-table thead th:nth-child(2) { z-index: 12; background: #f6f6f7; }
    .dt-f input, .dt-f select { min-width: 96px; }
}
@media print {
    .no-print { display: none !important; }
    .dt-print-head { display: block; margin-bottom: 8px; font-size: 15px; }
    .dt-wrap { max-height: none; overflow: visible; border: 0; }
    .dt-table thead th, .dt-table tfoot td { position: static; }
    .dt-table { min-width: 0; font-size: 11px; }
    .dt-table th, .dt-table td { white-space: normal; padding: 4px 5px; }
}
</style>
