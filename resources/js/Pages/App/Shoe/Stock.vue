<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';
import { useShoeQuick } from '@/composables/useShoeQuick';

/**
 * New Valance (shoe_quick) — Available stock. One pooled figure for the whole business: every article with its colour x size grid, the totals of
 * EVERYTHING the filter matches (not just this page), and CSV / PDF of the same list. Purchase cost shows only when the server sends it (`withCost`).
 */
const props = defineProps({
    filters: Object, summary: Object, articles: Object, facets: Object, withCost: Boolean, canAdd: { type: Boolean, default: true }, oldStockWarning: Object, exportQuery: Object,
});
const { t } = useI18n();
const { singleShop } = useShoeQuick();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const q = ref(props.filters.q || '');
const STATUSES = [['', 'shoe.stock.statusAll'], ['in', 'shoe.stock.statusIn'], ['low', 'shoe.stock.statusLow'], ['out', 'shoe.stock.statusOut']];
const topCategories = computed(() => (props.facets.categories || []).filter((c) => !c.parent_id));
const childrenOf = (id) => (props.facets.categories || []).filter((c) => c.parent_id === id);
const filtered = computed(() => !!(props.filters.q || props.filters.category_id || props.filters.color || props.filters.size || props.filters.status));

function go(extra = {}) {
    const next = { ...props.filters, ...extra };
    Object.keys(next).forEach((k) => { if (next[k] === '' || next[k] === null || next[k] === undefined) delete next[k]; });
    router.get(route('app.shoe.stock'), next, { preserveState: true, preserveScroll: true, replace: true });
}
const toggle = (key, val) => go({ [key]: props.filters[key] === val ? '' : val, page: 1 });

// typing searches after a short pause, not on every key
let timer = null;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(() => { if (v !== (props.filters.q || '')) go({ q: v, page: 1 }); }, 350);
});
onBeforeUnmount(() => clearTimeout(timer));

const exportHref = (format) => route('app.shoe.stock.export', { format, ...props.exportQuery });
const sizeClass = (s) => (s.stock <= 0 ? 'dim' : '');
</script>

<template>
    <Head :title="t('shoe.stock.title')" />
    <AppLayout active="home">
        <div class="vm-wrap" data-test="shoe-stock">
            <Link :href="route('app.home')" class="vm-note" style="display:inline-block;margin-bottom:4px">{{ t('shoe.stock.back') }}</Link>
            <div class="vm-title">{{ t('shoe.stock.title') }}</div>
            <div class="vm-sub">{{ t(singleShop ? 'shoe.stock.subSingle' : 'shoe.stock.sub') }}</div>
            <Link v-if="canAdd" :href="route('app.shoe.add')" class="vm-bigbtn" style="display:flex;align-items:center;justify-content:center;text-decoration:none;margin-bottom:12px" data-test="stock-add-article">+ {{ t('shoe.stock.addArticle') }}</Link>
            <HowToHint :text="t('shoe.stock.howTo')" />

            <Link v-if="oldStockWarning.count > 0" :href="route('app.shoe.oldStock')" class="vm-warn" style="display:block;margin-bottom:10px" data-test="stock-old-warning">
                ⚠ {{ t('shoe.stock.oldWarn', { n: oldStockWarning.count, pairs: oldStockWarning.pairs, days: oldStockWarning.days }) }}
            </Link>

            <div class="vm-sum" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-bottom:12px" data-test="stock-summary">
                <div><div class="vm-note">{{ t('shoe.stock.pairs') }}</div><b style="font-size:22px" data-test="stock-pairs">{{ summary.pairs }}</b></div>
                <div><div class="vm-note">{{ t('shoe.stock.articles') }}</div><b style="font-size:22px" data-test="stock-articles">{{ summary.articles }}</b></div>
                <div><div class="vm-note">{{ t('shoe.stock.retailValue') }}</div><b data-test="stock-retail">{{ money(summary.retail_value) }}</b></div>
                <div v-if="withCost"><div class="vm-note">{{ t('shoe.stock.costValue') }}</div><b data-test="stock-cost">{{ money(summary.cost_value) }}</b></div>
            </div>

            <input v-model="q" type="search" class="vm-search" :placeholder="t('shoe.stock.search')" data-test="stock-search" style="width:100%;margin-bottom:10px" />

            <div v-if="topCategories.length" style="margin-bottom:10px">
                <select :value="filters.category_id || ''" data-test="stock-category" style="width:100%" @change="go({ category_id: $event.target.value, page: 1 })">
                    <option value="">{{ t('shoe.stock.allCategories') }}</option>
                    <template v-for="c in topCategories" :key="c.id">
                        <option :value="c.id">{{ c.name }}</option>
                        <option v-for="s in childrenOf(c.id)" :key="s.id" :value="s.id">— {{ s.name }}</option>
                    </template>
                </select>
            </div>

            <span class="vm-label">{{ t('shoe.stock.status') }}</span>
            <div class="vm-chips" style="margin-bottom:10px">
                <button v-for="[val, label] in STATUSES" :key="val" type="button" class="vm-chip" :class="{ on: (filters.status || '') === val }" :data-test="'stock-status-' + (val || 'all')" @click="go({ status: val, page: 1 })">{{ t(label) }}</button>
            </div>
            <template v-if="facets.colors.length">
                <span class="vm-label">{{ t('shoe.stock.colour') }}</span>
                <div class="vm-chips" style="margin-bottom:10px">
                    <button v-for="c in facets.colors" :key="c" type="button" class="vm-chip" :class="{ on: filters.color && filters.color.toLowerCase() === c.toLowerCase() }" :data-test="'stock-color-' + c" @click="toggle('color', c)">{{ c }}</button>
                </div>
            </template>
            <template v-if="facets.sizes.length">
                <span class="vm-label">{{ t('shoe.stock.size') }}</span>
                <div class="vm-chips" style="margin-bottom:10px">
                    <button v-for="s in facets.sizes" :key="s" type="button" class="vm-chip" :class="{ on: filters.size && filters.size.toLowerCase() === s.toLowerCase() }" :data-test="'stock-size-' + s" @click="toggle('size', s)">{{ s }}</button>
                </div>
            </template>
            <button v-if="filtered" type="button" class="vm-chip" style="margin-bottom:10px" data-test="stock-clear" @click="router.get(route('app.shoe.stock'), {}, { preserveState: true, replace: true }); q = ''">✕ {{ t('shoe.stock.clear') }}</button>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:6px 0 14px">
                <a :href="exportHref('csv')" class="vm-bigbtn ghost" style="text-align:center;text-decoration:none;display:flex;align-items:center;justify-content:center" data-test="stock-export-csv">⬇ {{ t('shoe.stock.exportCsv') }}</a>
                <a :href="exportHref('pdf')" class="vm-bigbtn ghost" style="text-align:center;text-decoration:none;display:flex;align-items:center;justify-content:center" data-test="stock-export-pdf">⬇ {{ t('shoe.stock.exportPdf') }}</a>
            </div>

            <div v-if="!articles.data.length" class="vm-note" style="padding:24px 0;text-align:center" data-test="stock-empty">{{ t('shoe.stock.empty') }}</div>

            <div v-for="a in articles.data" :key="a.id" class="card" style="padding:12px;margin-bottom:12px" data-test="stock-article">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:baseline">
                    <div>
                        <b>{{ a.name }}</b>
                        <div v-if="a.category" class="vm-note">{{ a.category }}</div>
                    </div>
                    <div style="text-align:right">
                        <b>{{ t('shoe.stock.articleTotal', { n: a.pairs }) }}</b>
                        <div class="vm-note">{{ money(a.price) }}<template v-if="withCost"> · {{ money(a.cost) }}</template></div>
                    </div>
                </div>
                <div v-for="c in a.colors" :key="c.color" style="margin-top:10px">
                    <div class="vm-note" style="margin-bottom:6px"><b>{{ c.color }}</b> · {{ c.pairs }}</div>
                    <div class="vm-chips" style="gap:12px 8px">
                        <span v-for="s in c.sizes" :key="s.size" class="vm-chip" :class="sizeClass(s)" style="position:relative;cursor:default">
                            {{ s.size }}<span class="vm-badge">{{ s.stock }}</span>
                        </span>
                    </div>
                </div>
            </div>

            <div v-if="articles.last_page > 1" style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin:8px 0 20px" data-test="stock-pager">
                <button type="button" class="vm-chip" :disabled="articles.page <= 1" @click="go({ page: articles.page - 1 })">{{ t('shoe.stock.prev') }}</button>
                <span class="vm-note">{{ t('shoe.stock.pageOf', { p: articles.page, n: articles.last_page }) }}</span>
                <button type="button" class="vm-chip" :disabled="articles.page >= articles.last_page" @click="go({ page: articles.page + 1 })">{{ t('shoe.stock.next') }}</button>
            </div>

            <Link :href="route('app.shoe.oldStock')" class="vm-bigbtn ghost" style="text-align:center;text-decoration:none;display:flex;align-items:center;justify-content:center" data-test="stock-old-link">{{ t('shoe.stock.oldLink') }}</Link>
        </div>
    </AppLayout>
</template>
