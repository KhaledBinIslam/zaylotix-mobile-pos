<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';
import { useShoeQuick } from '@/composables/useShoeQuick';
import { fetchWithSessionRetry } from '@/support/fetchWithSessionRetry';
import '../../../../css/newvalance-product.css';

/**
 * New Valance (shoe_quick) — Add product and fast restock on one screen. Everything is a tap: colour chips x size chips make the grid, one number per cell
 * (default 1), one Save. A new article needs only its name and price typed; a restock of a known article needs no typing at all.
 * The server side is ShoeProductController, which hands the grid to the Stock page's own bulk-add (so pooled stock, barcodes and the ledger are the usual ones).
 */
const props = defineProps({
    colors: { type: Array, default: () => [] },       // [{name, short}]
    categories: { type: Array, default: () => [] },   // [{id, name}]
    suppliers: { type: Array, default: () => [] },
    lastSupplierId: { type: Number, default: null },
    canCost: { type: Boolean, default: false },
    recent: { type: Array, default: () => [] },       // cards: {id, name, price, stock, category}
    pre: { type: Object, default: null },             // ?product=ID — opens in restock mode
});
const { t } = useI18n();
useShoeQuick();

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
async function jpost(url, body) {
    const res = await fetchWithSessionRetry(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
        body: JSON.stringify(body),
    });
    let data = null;
    try { data = await res.json(); } catch (e) { /* no body */ }
    return { ok: res.ok, status: res.status, data };
}
async function jget(url) {
    const res = await fetchWithSessionRetry(url, { headers: { Accept: 'application/json' } });
    return res.ok ? res.json() : null;
}

// ── state ──
const mode = ref(props.pre ? 'restock' : 'new');
const colorList = ref([...props.colors]);
const categoryList = ref([...props.categories]);
const name = ref('');
const categoryId = ref(null);
const price = ref('');
const cost = ref('');
const showPrice = ref(false);
const showCost = ref(false);
const colorsSel = ref([]);
const sizesSel = ref([]);
const each = ref(1);
const over = reactive({});          // 'color|size' -> qty chosen by tapping a cell
const supplierId = ref(null);
const payMethod = ref(null);
const busy = ref(false);
const error = ref('');
const existing = ref(null);         // a same-name article the server found
const result = ref(null);           // the success card
const savedMode = ref('new');       // which mode produced it ("Add another (copy this)" only makes sense after a NEW product)
const target = ref(null);           // restock: the picked article's pattern payload
const q = ref('');
const results = ref(null);          // null = show recent
const similar = ref([]);
const addingColor = ref(false);
const newColor = ref('');
const addingCategory = ref(false);
const newCategory = ref('');
const moreSizes = ref(false);

const PRESETS = [
    { key: 'ladies', label: 'Ladies', from: 36, to: 41 },
    { key: 'gents', label: 'Gents', from: 39, to: 45 },
    { key: 'baby', label: 'Baby', from: 18, to: 30 },
];
const presetKey = ref('ladies');
const preset = computed(() => PRESETS.find((p) => p.key === presetKey.value) || PRESETS[0]);
const range = (a, b) => Array.from({ length: b - a + 1 }, (_, i) => String(a + i));
// shoe_free_sizes: no Ladies / Gents / Baby ranges of ours; every size is there to tap, and "from - to" fills a run in one press
const freeSizes = computed(() => (usePage().props.features || []).includes('shoe_free_sizes'));
const sizeFrom = ref('');
const sizeTo = ref('');
const runOk = computed(() => [sizeFrom.value, sizeTo.value].every((v) => Number.isInteger(Number(v)) && Number(v) >= 1 && Number(v) <= 60));
function addRun() {
    if (!runOk.value) return;
    const [a, b] = [Number(sizeFrom.value), Number(sizeTo.value)].sort((x, y) => x - y);
    const all = new Set([...sizesSel.value, ...range(a, b)]);
    sizesSel.value = [...all].sort((x, y) => Number(x) - Number(y) || x.localeCompare(y));
    sizeFrom.value = '';
    sizeTo.value = '';
}
const sizeList = computed(() => {
    const set = new Set(moreSizes.value || freeSizes.value ? range(16, 50) : range(preset.value.from, preset.value.to));
    (target.value ? Object.values(target.value.grid || {}).flatMap((m) => Object.keys(m)) : []).forEach((s) => set.add(s));
    sizesSel.value.forEach((s) => set.add(s));
    return [...set].sort((a, b) => Number(a) - Number(b) || a.localeCompare(b));
});
watch(categoryId, (id) => {
    const n = (categoryList.value.find((c) => c.id === id)?.name || '').toLowerCase();
    if (/ladies|women|girl/.test(n)) presetKey.value = 'ladies';
    else if (/gents|men|boy/.test(n)) presetKey.value = 'gents';
    else if (/baby|kid|child/.test(n)) presetKey.value = 'baby';
});

// ── shoe_article_prefix: tapping Ladies / Gents / Baby writes L- / G- / B- (and the next number) into the article box, but never over a name the owner typed ──
const page = usePage();
const autoName = ref('');   // what was last filled in here
const barePrefix = ref(''); // "L-" — on its own it is not a name yet
let prefixAsk = 0;
watch(categoryId, fillArticleName);
async function fillArticleName() {
    const id = categoryId.value;
    if (!(page.props.features || []).includes('shoe_article_prefix') || mode.value !== 'new' || !id) return;
    if (name.value.trim() !== '' && name.value !== autoName.value) return;
    const mine = ++prefixAsk;
    const d = await jget(route('app.shoe.products.nextName', { category_id: id }));
    if (!d || mine !== prefixAsk || mode.value !== 'new') return;
    if (name.value.trim() !== '' && name.value !== autoName.value) return; // typed while we were asking
    name.value = d.name;
    autoName.value = d.name;
    barePrefix.value = d.prefix;
}

// ── the grid: selected colours x selected sizes, one number each ──
const key = (c, s) => c + '|' + s;
// a NEW article's cells start at "each" (default 1); a RESTOCK's cells start at 0 — the owner taps exactly the boxes that came in, one tap = one pair
const defQty = () => (mode.value === 'restock' ? 0 : each.value);
const cells = computed(() => colorsSel.value.flatMap((c) => sizesSel.value.map((s) => ({ color: c, size: s, qty: key(c, s) in over ? over[key(c, s)] : defQty() }))));
const pairs = computed(() => cells.value.reduce((n, c) => n + c.qty, 0));
watch(each, () => Object.keys(over).forEach((k) => delete over[k]));
// `arr` is the already-unwrapped reactive array (the template passes colorsSel / sizesSel, not their refs)
const toggle = (arr, v) => { const i = arr.indexOf(v); if (i >= 0) arr.splice(i, 1); else arr.push(v); };
const qtyOf = (c, s) => (key(c, s) in over ? over[key(c, s)] : defQty());
const bump = (c, s, by) => { over[key(c, s)] = Math.max(0, qtyOf(c, s) + by); };
const haveColor = (c) => Object.values(target.value?.grid?.[c] || {}).reduce((a, b) => a + b, 0);
const haveSize = (s) => Object.values(target.value?.grid || {}).reduce((a, m) => a + (m[s] || 0), 0);
const haveCell = (c, s) => target.value?.grid?.[c]?.[s];

// restock: open with the article's own colours and sizes already on the grid — no chip to tap, nothing to type, just tap the boxes that came in
function preselect(d) {
    const grid = d?.grid || {};
    colorsSel.value = Object.keys(grid);
    sizesSel.value = [...new Set(Object.values(grid).flatMap((m) => Object.keys(m)))].sort((a, b) => Number(a) - Number(b) || a.localeCompare(b));
    Object.keys(over).forEach((k) => delete over[k]);
}

// ── restock: pick an article ──
let timer = null;
function onSearch() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        const v = q.value.trim();
        if (!v) { results.value = null; return; }
        const d = await jget(route('app.shoe.products.suggest', { q: v }));
        results.value = d?.products || [];
        // a scanner types the code and presses Enter — one exact hit opens straight away
    }, 250);
}
async function onEnter() {
    clearTimeout(timer);
    const v = q.value.trim();
    if (!v) return;
    const d = await jget(route('app.shoe.products.suggest', { q: v }));
    results.value = d?.products || [];
    if (results.value.length === 1) pick(results.value[0]);
}
async function pick(card) {
    const d = await jget(route('app.shoe.products.pattern', card.id));
    if (!d) return;
    target.value = d;
    mode.value = 'restock';
    price.value = String(d.price || '');
    cost.value = '';
    showPrice.value = false;
    showCost.value = false;
    const c = categoryList.value.find((x) => x.id === d.category_id);
    if (c) categoryId.value = c.id;
    if (props.lastSupplierId && props.suppliers.some((s) => s.id === props.lastSupplierId)) supplierId.value = props.lastSupplierId;
    results.value = null;
    q.value = '';
    result.value = null;
    preselect(d);
}
function sameAsLast() {
    const last = target.value?.last;
    if (!last?.pattern) return;
    colorsSel.value = [];
    sizesSel.value = [];
    Object.keys(over).forEach((k) => delete over[k]);
    Object.entries(last.pattern).forEach(([c, m]) => {
        colorsSel.value.push(c);
        Object.entries(m).forEach(([s, n]) => {
            if (!sizesSel.value.includes(s)) sizesSel.value.push(s);
            over[key(c, s)] = n;
        });
    });
    // a cell the last restock did not have stays at 0 — "same as last time" means exactly that pattern
    colorsSel.value.forEach((c) => sizesSel.value.forEach((s) => { if (!(key(c, s) in over)) over[key(c, s)] = 0; }));
    if (last.supplier_id && props.suppliers.some((x) => x.id === last.supplier_id)) supplierId.value = last.supplier_id;
}
function leaveTarget() {
    target.value = null;
    colorsSel.value = [];
    sizesSel.value = [];
    Object.keys(over).forEach((k) => delete over[k]);
}

// ── new: warn when the name already exists ──
let nameTimer = null;
watch(name, (v) => {
    clearTimeout(nameTimer);
    existing.value = null;
    if (mode.value !== 'new' || v.trim().length < 2) { similar.value = []; return; }
    nameTimer = setTimeout(async () => {
        const d = await jget(route('app.shoe.products.suggest', { q: v.trim() }));
        similar.value = (d?.products || []).slice(0, 3);
    }, 300);
});
watch(mode, (m) => { error.value = ''; similar.value = []; if (m === 'new') leaveTarget(); });

// ── chips the owner adds on the spot ──
async function saveColor() {
    const n = newColor.value.trim();
    if (!n) { addingColor.value = false; return; }
    const r = await jpost(route('app.shoe.colors.store'), { name: n });
    if (r.ok) {
        colorList.value = r.data.colors;
        const full = colorList.value.find((c) => c.name.toLowerCase() === n.toLowerCase())?.name;
        if (full && !colorsSel.value.includes(full)) colorsSel.value.push(full);
    }
    newColor.value = '';
    addingColor.value = false;
}
async function saveCategory() {
    const n = newCategory.value.trim();
    if (!n) { addingCategory.value = false; return; }
    const r = await jpost(route('app.shoe.categories.store'), { name: n });
    if (r.ok) {
        categoryList.value = r.data.categories;
        categoryId.value = r.data.category.id;
    }
    newCategory.value = '';
    addingCategory.value = false;
}

// ── save ──
const valid = computed(() => {
    if (pairs.value < 1) return false;
    if (mode.value === 'new') return name.value.trim().length > 0 && name.value.trim() !== barePrefix.value && String(price.value).trim() !== '' && Number(price.value) >= 0;
    return !!target.value;
});
const summary = computed(() => {
    if (pairs.value < 1) return t('shoe.add.pickFirst');
    const vars = { name: mode.value === 'new' ? name.value.trim() : target.value?.name, colors: colorsSel.value.length, sizes: sizesSel.value.length, pairs: pairs.value };
    return t(mode.value === 'new' ? 'shoe.add.sumNew' : 'shoe.add.sumRestock', vars);
});
const hint = computed(() => {
    if (mode.value === 'new' && (!name.value.trim() || name.value.trim() === barePrefix.value)) return t('shoe.add.needName');
    if (mode.value === 'new' && String(price.value).trim() === '') return t('shoe.add.needPrice');
    return '';
});

async function save() {
    if (!valid.value || busy.value) return;
    busy.value = true;
    error.value = '';
    existing.value = null;
    const body = {
        cells: cells.value.filter((c) => c.qty > 0),
        supplier_id: supplierId.value || null,
        payment_method: supplierId.value ? payMethod.value : null,
    };
    let r;
    if (mode.value === 'new') {
        r = await jpost(route('app.shoe.products.store'), { ...body, name: name.value, category_id: categoryId.value, price: price.value, cost: props.canCost && cost.value !== '' ? cost.value : null });
    } else {
        r = await jpost(route('app.shoe.products.restock', target.value.id), {
            ...body,
            price: showPrice.value ? price.value : null,
            cost: props.canCost && showCost.value && cost.value !== '' ? cost.value : null,
        });
    }
    busy.value = false;
    if (r.ok) { savedMode.value = mode.value; result.value = r.data; window.scrollTo?.({ top: 0 }); return; }
    if (r.data?.code === 'exists') { existing.value = r.data.product; error.value = t('shoe.add.exists'); return; }
    error.value = r.data?.message && !r.data?.errors ? r.data.message : (Object.values(r.data?.errors || {}).flat()[0] || t('shoe.add.failed'));
}

// ── after saving ──
function another() {
    // copy this: keep category, price, cost, colours, sizes and supplier — only the name (and the per-cell edits) start over
    result.value = null;
    mode.value = 'new';
    target.value = null;
    name.value = '';
    fillArticleName();
    similar.value = [];
    Object.keys(over).forEach((k) => delete over[k]);
    nextTick(() => document.querySelector('[data-test="inp-name"]')?.focus());
}
async function restockThis() {
    const card = result.value.product;
    // fetch the fresh pattern FIRST and leave the success card up meanwhile: the old `target` still holds the pattern from before this save, and a
    // quick "Same as last time" tap on it would repeat the wrong one
    await pick(card); // pick() puts the article's colours and sizes on the grid with every box at 0
}
async function restockExisting() {
    const card = existing.value;
    existing.value = null;
    error.value = '';
    await pick(card);
}
async function restockSimilar(card) {
    similar.value = [];
    name.value = '';
    await pick(card);
}

// opened with ?product=ID: the server already sent that article's pattern
if (props.pre) {
    target.value = props.pre;
    preselect(props.pre);
    price.value = String(props.pre.price || '');
    if (props.lastSupplierId && props.suppliers.some((s) => s.id === props.lastSupplierId)) supplierId.value = props.lastSupplierId;
    categoryId.value = props.pre.category_id || null;
}
</script>

<template>
    <Head :title="t('shoe.add.title')" />
    <AppLayout active="home">
        <div class="vm-wrap" data-test="shoe-add">
            <div class="vm-title">{{ t('shoe.add.title') }}</div>
            <HowToHint :text="t('shoe.add.howTo')" />

            <!-- done -->
            <div v-if="result" class="vm-done" data-test="done">
                <div class="vm-tick">✓</div>
                <div class="vm-line" data-test="done-line">{{ t('shoe.add.savedLine', { name: result.product.name, pairs: result.pairs }) }}</div>
                <div class="vm-stack">
                    <Link :href="result.label_url" class="vm-bigbtn" data-test="btn-labels">{{ t('shoe.add.printLabels', { pairs: result.pairs }) }}</Link>
                    <button v-if="savedMode === 'new'" type="button" class="vm-bigbtn ghost" data-test="btn-another" @click="another">{{ t('shoe.add.another') }}</button>
                    <button type="button" class="vm-bigbtn ghost" data-test="btn-restock-again" @click="restockThis">{{ t('shoe.add.restockThis') }}</button>
                    <Link :href="route('app.home')" class="vm-bigbtn ghost" data-test="btn-home">{{ t('shoe.add.backHome') }}</Link>
                </div>
            </div>

            <template v-else>
                <div class="vm-seg">
                    <button type="button" :class="{ on: mode === 'new' }" data-test="mode-new" @click="mode = 'new'">{{ t('shoe.add.modeNew') }}</button>
                    <button type="button" :class="{ on: mode === 'restock' }" data-test="mode-restock" @click="mode = 'restock'">{{ t('shoe.add.modeRestock') }}</button>
                </div>

                <!-- NEW: name, category, price (and cost) -->
                <template v-if="mode === 'new'">
                    <label class="vm-label">{{ t('shoe.add.name') }}</label>
                    <input v-model="name" class="vm-field" type="text" maxlength="120" autocomplete="off" :placeholder="t('shoe.add.namePh')" data-test="inp-name" />
                    <div v-if="similar.length" class="vm-res">
                        <button v-for="p in similar" :key="p.id" type="button" :data-test="'similar-' + p.id" @click="restockSimilar(p)">
                            <span>{{ p.name }} <small>· {{ t('shoe.add.existsHint') }}</small></span><small>{{ t('shoe.add.pairsIn', { n: p.stock }) }}</small>
                        </button>
                    </div>

                    <label class="vm-label">{{ t('shoe.add.category') }}</label>
                    <div class="vm-chips">
                        <button v-for="c in categoryList" :key="c.id" type="button" class="vm-chip" :class="{ on: categoryId === c.id }" :data-test="'cat-' + c.id" @click="categoryId = categoryId === c.id ? null : c.id">{{ c.name }}</button>
                        <button type="button" class="vm-chip add" data-test="cat-add" @click="addingCategory = !addingCategory">{{ t('shoe.add.addCategory') }}</button>
                    </div>
                    <div v-if="addingCategory" class="vm-inline">
                        <input v-model="newCategory" class="vm-field" type="text" maxlength="60" :placeholder="t('shoe.add.newCategoryPh')" data-test="inp-newcat" @keyup.enter="saveCategory" />
                        <button type="button" data-test="btn-newcat" @click="saveCategory">{{ t('shoe.add.ok') }}</button>
                    </div>

                    <label class="vm-label">{{ t('shoe.add.price') }}</label>
                    <input v-model="price" class="vm-field" type="number" inputmode="decimal" min="0" data-test="inp-price" />

                    <template v-if="canCost">
                        <label class="vm-label">{{ t('shoe.add.cost') }}</label>
                        <input v-model="cost" class="vm-field" type="number" inputmode="decimal" min="0" data-test="inp-cost" />
                        <div class="vm-chips" style="margin-top: 8px">
                            <button v-for="p in [40, 50, 60, 70]" :key="p" type="button" class="vm-chip" :data-test="'cost-pct-' + p" :disabled="!(Number(price) > 0)" @click="cost = String(Math.round(Number(price) * p / 100))">{{ t('shoe.add.costPct', { p }) }}</button>
                        </div>
                        <div v-if="cost === ''" class="vm-note" style="margin-top: 6px">{{ t('shoe.add.costNone') }}</div>
                    </template>
                </template>

                <!-- RESTOCK: pick the article -->
                <template v-else>
                    <template v-if="!target">
                        <label class="vm-label">{{ t('shoe.add.search') }}</label>
                        <input v-model="q" class="vm-field" type="search" autocomplete="off" data-test="inp-search" @input="onSearch" @keyup.enter="onEnter" />
                        <div class="vm-label">{{ results === null ? t('shoe.add.recent') : '' }}</div>
                        <div class="vm-res">
                            <button v-for="p in (results === null ? recent : results)" :key="p.id" type="button" :data-test="'pick-' + p.id" @click="pick(p)">
                                <span>{{ p.name }}</span><small>{{ t('shoe.add.pairsIn', { n: p.stock }) }}<template v-if="p.category"> · {{ p.category }}</template></small>
                            </button>
                            <div v-if="results !== null && !results.length" class="vm-note">{{ t('shoe.add.noMatch') }}</div>
                        </div>
                    </template>
                    <template v-else>
                        <div class="vm-picked" data-test="picked">
                            <div><b>{{ target.name }}</b><div class="vm-note">{{ t('shoe.add.pairsIn', { n: target.stock }) }} · ৳{{ target.price }}</div></div>
                            <button type="button" data-test="btn-change-product" @click="leaveTarget">⟲</button>
                        </div>
                        <button type="button" class="vm-bigbtn ghost" style="margin-top: 10px" data-test="btn-same-last" :disabled="!target.last" @click="sameAsLast">
                            {{ target.last ? t('shoe.add.sameLast') + ' · ' + t('shoe.add.pairsOne', { n: target.last.pairs }) : t('shoe.add.noLast') }}
                        </button>
                        <div class="vm-chips" style="margin-top: 10px">
                            <button type="button" class="vm-chip add" data-test="btn-price-change" @click="showPrice = !showPrice">{{ t('shoe.add.priceChange') }}</button>
                            <button v-if="canCost" type="button" class="vm-chip add" data-test="btn-cost-change" @click="showCost = !showCost">{{ t('shoe.add.costChange') }}</button>
                        </div>
                        <input v-if="showPrice" v-model="price" class="vm-field" style="margin-top: 8px" type="number" inputmode="decimal" min="0" data-test="inp-price" />
                        <input v-if="showCost && canCost" v-model="cost" class="vm-field" style="margin-top: 8px" type="number" inputmode="decimal" min="0" data-test="inp-cost" />
                    </template>
                </template>

                <!-- colours & sizes (new product, or an article picked for restock) -->
                <template v-if="mode === 'new' || target">
                    <!-- one column so a RESTOCK can put the boxes straight under the article card (order: -1) and keep the colour / size chips below as "another colour / size" -->
                    <div style="display: flex; flex-direction: column">
                    <label class="vm-label">{{ t('shoe.add.colors') }}</label>
                    <div class="vm-chips" style="padding-bottom: 8px">
                        <button v-for="c in colorList" :key="c.name" type="button" class="vm-chip" :class="{ on: colorsSel.includes(c.name) }" :data-test="'color-' + c.name" @click="toggle(colorsSel, c.name)">
                            {{ c.short }}<span v-if="target && haveColor(c.name)" class="vm-stock">{{ haveColor(c.name) }}</span>
                        </button>
                        <button type="button" class="vm-chip add" data-test="color-add" @click="addingColor = !addingColor">{{ t('shoe.add.addColor') }}</button>
                    </div>
                    <div v-if="addingColor" class="vm-inline">
                        <input v-model="newColor" class="vm-field" type="text" maxlength="30" :placeholder="t('shoe.add.newColorPh')" data-test="inp-newcolor" @keyup.enter="saveColor" />
                        <button type="button" data-test="btn-newcolor" @click="saveColor">{{ t('shoe.add.ok') }}</button>
                    </div>

                    <label class="vm-label">{{ t('shoe.add.sizes') }}</label>
                    <template v-if="freeSizes">
                        <div class="vm-inline" style="margin-bottom: 8px">
                            <input v-model="sizeFrom" class="vm-field" style="min-width: 0" type="number" inputmode="numeric" min="1" max="60" :placeholder="t('shoe.add.sizeFrom')" data-test="size-from" @keyup.enter="addRun" />
                            <input v-model="sizeTo" class="vm-field" style="min-width: 0" type="number" inputmode="numeric" min="1" max="60" :placeholder="t('shoe.add.sizeTo')" data-test="size-to" @keyup.enter="addRun" />
                            <button type="button" data-test="size-run" :disabled="!runOk" :style="runOk ? '' : 'opacity:.5'" @click="addRun">{{ t('shoe.add.sizeRun') }}</button>
                        </div>
                        <div class="vm-note" style="margin-bottom: 8px">{{ t('shoe.add.sizeTapHint') }}</div>
                        <div v-if="sizesSel.length" class="vm-chips" style="margin-bottom: 8px">
                            <button type="button" class="vm-chip add" data-test="size-clear" @click="sizesSel = []">{{ t('shoe.add.sizeClear') }}</button>
                        </div>
                    </template>
                    <div v-else class="vm-chips" style="margin-bottom: 8px">
                        <button v-for="p in PRESETS" :key="p.key" type="button" class="vm-chip" :class="{ on: presetKey === p.key && !moreSizes }" :data-test="'sizeset-' + p.key" @click="presetKey = p.key; moreSizes = false">{{ p.label }} {{ p.from }}–{{ p.to }}</button>
                        <button type="button" class="vm-chip add" data-test="size-more" @click="moreSizes = !moreSizes">{{ moreSizes ? t('shoe.add.fewerSizes') : t('shoe.add.moreSizes') }}</button>
                    </div>
                    <div class="vm-chips" style="padding-bottom: 8px">
                        <button v-for="s in sizeList" :key="s" type="button" class="vm-chip" :class="{ on: sizesSel.includes(s) }" :data-test="'size-' + s" @click="toggle(sizesSel, s)">
                            {{ s }}<span v-if="target && haveSize(s)" class="vm-stock">{{ haveSize(s) }}</span>
                        </button>
                    </div>

                    <div v-if="colorsSel.length && sizesSel.length" :style="mode === 'restock' ? 'order: -1' : ''" data-test="grid-block">
                        <label v-if="mode === 'new'" class="vm-label">{{ t('shoe.add.each') }}</label>
                        <div v-if="mode === 'new'" class="vm-stepper">
                            <button type="button" data-test="each-minus" @click="each = Math.max(1, each - 1)">−</button>
                            <b data-test="each-val">{{ each }}</b>
                            <button type="button" data-test="each-plus" @click="each = each + 1">+</button>
                        </div>

                        <label class="vm-label">{{ t('shoe.add.grid') }}</label>
                        <div v-if="mode === 'restock'" class="vm-note" style="margin-bottom: 6px" data-test="restock-tap-hint">{{ t('shoe.add.tapHint') }}</div>
                        <div class="vm-matrix">
                            <table>
                                <thead>
                                    <tr><th></th><th v-for="s in sizesSel" :key="s">{{ s }}</th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="c in colorsSel" :key="c">
                                        <th class="rowh">{{ c }}</th>
                                        <td v-for="s in sizesSel" :key="s">
                                            <button type="button" class="vm-cell" :class="{ on: qtyOf(c, s) > 0 }" :data-test="'cell-' + c + '-' + s" @click="bump(c, s, 1)">
                                                {{ qtyOf(c, s) }}
                                                <small v-if="haveCell(c, s) !== undefined">{{ t('shoe.add.have', { n: haveCell(c, s) }) }}</small>
                                                <span v-if="qtyOf(c, s) > 0" class="vm-minus" role="button" :data-test="'cellminus-' + c + '-' + s" @click.stop="bump(c, s, -1)">−</span>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <template v-if="suppliers.length">
                        <label class="vm-label">{{ t('shoe.add.supplier') }}</label>
                        <div class="vm-chips">
                            <button v-for="s in suppliers" :key="s.id" type="button" class="vm-chip" :class="{ on: supplierId === s.id }" :data-test="'sup-' + s.id" @click="supplierId = supplierId === s.id ? null : s.id">{{ s.name }}</button>
                        </div>
                        <template v-if="supplierId">
                            <label class="vm-label">{{ t('shoe.add.pay') }}</label>
                            <div class="vm-chips">
                                <button v-for="m in [['cash', 'payCash'], ['bank', 'payBank'], ['credit', 'payCredit']]" :key="m[0]" type="button" class="vm-chip" :class="{ on: payMethod === m[0] }" :data-test="'pay-' + m[0]" @click="payMethod = payMethod === m[0] ? null : m[0]">{{ t('shoe.add.' + m[1]) }}</button>
                            </div>
                        </template>
                    </template>

                    </div>

                    <div v-if="error" class="vm-err" data-test="error">
                        {{ error }}
                        <button v-if="existing" type="button" class="vm-chip" style="margin-top: 8px" data-test="exists-restock" @click="restockExisting">{{ t('shoe.add.existsHint') }}</button>
                    </div>

                    <div class="vm-savebar">
                        <div class="vm-sum" data-test="sum">{{ summary }}<template v-if="hint && pairs > 0"> · {{ hint }}</template></div>
                        <button type="button" class="vm-bigbtn" data-test="btn-save" :disabled="!valid || busy" :style="!valid || busy ? 'opacity:.5' : ''" @click="save">{{ busy ? t('shoe.add.saving') : t('shoe.add.save') }}</button>
                    </div>
                </template>
            </template>
        </div>
    </AppLayout>
</template>
