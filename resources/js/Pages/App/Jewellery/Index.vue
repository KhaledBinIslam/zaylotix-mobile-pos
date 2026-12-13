<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import HowToHint from '@/Components/HowToHint.vue';
import Pagination from '@/Components/Pagination.vue';
import { label, price, split, toPoints } from '@/support/goldWeight';

/**
 * গয়নার স্টক ও দর (feature: jewellery). Type the day's rate per vori once and every piece gets its new price; a new piece is
 * added by its weight. Selling, stock and invoices stay the ordinary POS — a piece is a normal product.
 */
const props = defineProps({ items: Object, summary: Array, rates: Array, categories: Array, filters: Object, canManage: Boolean });

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');

// ---- today's rate
const rateRows = reactive(props.rates.map((r) => ({ ...r, rate: r.rate ?? '' })));
const ratesOpen = ref(!props.rates.some((r) => r.rate));
const savingRates = ref(false);
function saveRates() {
    savingRates.value = true;
    router.post(route('app.jewellery.rates'), { rates: rateRows.map((r) => ({ metal: r.metal, grade: r.grade, rate: r.rate === '' ? null : r.rate })) }, {
        preserveScroll: true,
        onSuccess: () => { ratesOpen.value = false; },
        onFinish: () => { savingRates.value = false; },
    });
}
const rateOf = (metal, grade) => Number(rateRows.find((r) => r.metal === metal && r.grade === grade)?.rate) || 0;

// ---- filters
const q = ref(props.filters.q || '');
function go(patch = {}) {
    const next = { metal: props.filters.metal, grade: props.filters.grade, q: q.value, ...patch };
    router.get(route('app.jewellery.index'), Object.fromEntries(Object.entries(next).filter(([, v]) => v)), { preserveState: true, preserveScroll: true, replace: true });
}

const goldPoints = computed(() => props.summary.filter((s) => s.metal === 'gold').reduce((a, s) => a + s.points, 0));
const silverPoints = computed(() => props.summary.filter((s) => s.metal === 'silver').reduce((a, s) => a + s.points, 0));
const totalValue = computed(() => props.summary.reduce((a, s) => a + s.value, 0));
const totalPieces = computed(() => props.summary.reduce((a, s) => a + s.pieces, 0));
const vori = (points) => (points / 960).toFixed(2);

// ---- add / correct a piece
const sheet = ref(false);
const editing = ref(null);
const blank = { title: '', metal: 'gold', grade: '22', category_id: '', vori: '', anna: '', rati: '', point: '', making_charge: '', stone_charge: '', qty: 1, cost: '' };
const form = useForm({ ...blank });
const formPoints = computed(() => toPoints(form));
const formPrice = computed(() => price(formPoints.value, rateOf(form.metal, form.grade), form.making_charge, form.stone_charge));

function openAdd() {
    editing.value = null;
    form.defaults({ ...blank });
    form.reset();
    form.clearErrors();
    sheet.value = true;
}
function openEdit(item) {
    editing.value = item;
    const w = split(item.points);
    form.clearErrors();
    Object.assign(form, { ...blank, title: item.title, metal: item.metal, grade: item.grade, vori: w.vori || '', anna: w.anna || '', rati: w.rati || '', point: w.point || '', making_charge: item.making || '', stone_charge: item.stone || '' });
    sheet.value = true;
}
function save() {
    const options = { preserveScroll: true, onSuccess: () => { sheet.value = false; } };
    if (editing.value) form.put(route('app.jewellery.update', editing.value.id), options);
    else form.post(route('app.jewellery.store'), options);
}
const firstError = computed(() => Object.values(form.errors)[0] || '');
</script>

<template>
    <Head title="গয়নার স্টক ও দর" />
    <AppLayout active="jewellery">
        <div class="pgttl" data-test="jewellery-page">💍 গয়নার স্টক ও দর</div>
        <div class="pgsub">সোনা-রুপার ওজন, আজকের দর আর দাম</div>
        <HowToHint text="প্রতিদিন সকালে প্রতি ভরির দর লিখে সেভ করুন — সব গয়নার দাম নিজে থেকে বদলে যাবে। নতুন গয়না যোগ করতে শুধু ওজন আর মজুরি দিন। বিক্রি আগের মতোই 'বিক্রি' পেজ থেকে হবে। দর সেভ করলে হাতে বদলানো দামও নতুন দরে বসে যায়।" />

        <div class="card" style="margin-bottom:14px">
            <button type="button" class="jw-head" data-test="rates-toggle" @click="ratesOpen = !ratesOpen">
                <b>📈 আজকের দর (প্রতি ভরি)</b>
                <span>{{ ratesOpen ? '▲' : '▼' }}</span>
            </button>
            <div v-if="!ratesOpen" class="jw-chips">
                <span v-for="r in rateRows.filter((x) => x.rate)" :key="r.metal + r.grade" class="pill mut">{{ r.label }}: {{ money(r.rate) }}</span>
            </div>
            <template v-else>
                <div class="jw-rates">
                    <div v-for="r in rateRows" :key="r.metal + r.grade" class="field">
                        <label>{{ r.metal === 'gold' ? 'সোনা ' : '' }}{{ r.label }}</label>
                        <input v-model="r.rate" type="number" inputmode="numeric" min="0" :disabled="!canManage" :data-test="'rate-' + r.metal + '-' + r.grade">
                    </div>
                </div>
                <button v-if="canManage" class="btn" :disabled="savingRates" data-test="rates-save" @click="saveRates">{{ savingRates ? 'সেভ হচ্ছে…' : 'দর সেভ করুন ও সব দাম ঠিক করুন' }}</button>
            </template>
        </div>

        <div class="jw-stats">
            <div class="stat gold"><div class="k">সোনা স্টকে</div><div class="v" data-test="stock-gold">{{ vori(goldPoints) }} ভরি</div></div>
            <div class="stat sky"><div class="k">রুপা স্টকে</div><div class="v">{{ vori(silverPoints) }} ভরি</div></div>
            <div class="stat"><div class="k">মোট পিস</div><div class="v">{{ totalPieces }}</div></div>
            <div class="stat mint"><div class="k">বিক্রয়মূল্য</div><div class="v">{{ money(totalValue) }}</div></div>
        </div>
        <details v-if="summary.length" class="card" style="margin-bottom:14px">
            <summary style="cursor:pointer;font-weight:700">ক্যারেট অনুযায়ী হিসাব</summary>
            <div v-for="s in summary" :key="s.metal + s.grade" class="jw-line">
                <span>{{ s.metal === 'gold' ? 'সোনা ' : '' }}{{ s.label }} · {{ s.pieces }} পিস</span>
                <span><b>{{ s.weight }}</b> · {{ money(s.value) }}</span>
            </div>
        </details>

        <button v-if="canManage" class="btn" style="margin-bottom:12px" data-test="jewellery-add" @click="openAdd">+ নতুন গয়না যোগ করুন</button>

        <div class="field" style="margin-bottom:8px">
            <input v-model="q" type="search" placeholder="নাম বা কোড দিয়ে খুঁজুন" data-test="jewellery-search" @keyup.enter="go()" @search="go()">
        </div>
        <div class="seg" style="margin-bottom:8px">
            <button :class="{ on: !filters.metal }" @click="go({ metal: null, grade: null })">সব</button>
            <button :class="{ on: filters.metal === 'gold' }" data-test="filter-gold" @click="go({ metal: 'gold' })">সোনা</button>
            <button :class="{ on: filters.metal === 'silver' }" data-test="filter-silver" @click="go({ metal: 'silver' })">রুপা</button>
        </div>
        <div class="seg" style="margin-bottom:14px">
            <button :class="{ on: !filters.grade }" @click="go({ grade: null })">সব ক্যারেট</button>
            <button v-for="g in ['22', '21', '18', 'sonaton']" :key="g" :class="{ on: filters.grade === g }" @click="go({ grade: g })">{{ g === 'sonaton' ? 'সনাতন' : g + 'K' }}</button>
        </div>

        <div class="jw-list">
            <div v-for="i in items.data" :key="i.id" class="card" data-test="jewellery-item">
                <div style="display:flex;justify-content:space-between;gap:10px">
                    <div style="min-width:0">
                        <b>{{ i.emoji }} {{ i.title }}</b>
                        <div class="jw-sub">{{ i.code }} · {{ i.category || '' }}</div>
                    </div>
                    <span class="pill mut" style="flex:none">{{ i.metal === 'gold' ? 'সোনা ' : '' }}{{ i.gradeLabel }}</span>
                </div>
                <div class="jw-line"><span>ওজন</span><b>{{ i.weight }}</b></div>
                <div class="jw-line"><span>মজুরি{{ i.stone ? ' + পাথর' : '' }}</span><span>{{ money(i.making) }}{{ i.stone ? ' + ' + money(i.stone) : '' }}</span></div>
                <div class="jw-line"><span>দাম</span><b data-test="item-price">{{ money(i.price) }}</b></div>
                <div class="jw-line"><span>স্টক</span><b :style="i.stock <= 0 ? 'color:var(--rose)' : ''">{{ i.stock }} পিস</b></div>
                <button v-if="canManage" class="btn ghost" style="margin-top:8px" data-test="item-edit" @click="openEdit(i)">ওজন / মজুরি ঠিক করুন</button>
            </div>
        </div>
        <div v-if="!items.data.length" class="empty"><div class="big">💍</div>কোনো গয়না পাওয়া যায়নি</div>
        <Pagination :links="items.links" />

        <Sheet v-model="sheet" :title="editing ? 'ওজন / মজুরি ঠিক করুন' : 'নতুন গয়না'">
            <div class="field"><label>নাম</label><input v-model="form.title" placeholder="যেমন: নেকলেস, ঝুমকা" data-test="jw-title"></div>
            <template v-if="!editing">
                <div class="grid2">
                    <div class="field"><label>ধাতু</label>
                        <select v-model="form.metal" data-test="jw-metal"><option value="gold">সোনা</option><option value="silver">রুপা</option></select>
                    </div>
                    <div class="field"><label>ক্যারেট</label>
                        <select v-model="form.grade" data-test="jw-grade"><option value="22">22K</option><option value="21">21K</option><option value="18">18K</option><option value="sonaton">সনাতন</option></select>
                    </div>
                </div>
                <div class="field"><label>ক্যাটাগরি</label>
                    <select v-model="form.category_id"><option value="">—</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.emoji }} {{ c.name }}</option></select>
                </div>
            </template>
            <label style="font-weight:700;font-size:13px">ওজন</label>
            <div class="jw-weight">
                <div class="field"><label>ভরি</label><input v-model="form.vori" type="number" inputmode="decimal" min="0" data-test="jw-vori"></div>
                <div class="field"><label>আনা</label><input v-model="form.anna" type="number" inputmode="decimal" min="0" data-test="jw-anna"></div>
                <div class="field"><label>রতি</label><input v-model="form.rati" type="number" inputmode="decimal" min="0" data-test="jw-rati"></div>
                <div class="field"><label>পয়েন্ট</label><input v-model="form.point" type="number" inputmode="numeric" min="0"></div>
            </div>
            <div class="grid2">
                <div class="field"><label>মজুরি (৳)</label><input v-model="form.making_charge" type="number" inputmode="numeric" min="0" data-test="jw-making"></div>
                <div class="field"><label>পাথর (৳)</label><input v-model="form.stone_charge" type="number" inputmode="numeric" min="0"></div>
            </div>
            <div v-if="!editing" class="grid2">
                <div class="field"><label>কয়টি আছে</label><input v-model="form.qty" type="number" inputmode="numeric" min="0" data-test="jw-qty"></div>
                <div class="field"><label>কেনা দাম (প্রতি পিস)</label><input v-model="form.cost" type="number" inputmode="numeric" min="0" placeholder="ফাঁকা = আজকের দরে"></div>
            </div>
            <div class="card" style="margin-bottom:10px;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap">
                <span>{{ label(formPoints) }}</span>
                <b data-test="jw-preview">দাম: {{ rateOf(form.metal, form.grade) ? money(formPrice) : 'আগে দর লিখুন' }}</b>
            </div>
            <div v-if="firstError" role="alert" class="card" style="background:var(--roseSoft);color:var(--rose);margin-bottom:10px;font-size:13px">{{ firstError }}</div>
            <button class="btn" :disabled="form.processing" data-test="jw-save" @click="save">{{ form.processing ? 'সেভ হচ্ছে…' : 'সেভ করুন' }}</button>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.jw-head { display: flex; justify-content: space-between; width: 100%; background: none; border: 0; padding: 0; color: inherit; font: inherit; cursor: pointer; }
.jw-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
.jw-rates { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 0 10px; margin-top: 12px; }
.jw-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 14px; }
.jw-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 12px; margin-bottom: 12px; }
.jw-weight { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
.jw-sub { font-size: 12px; color: var(--mut); }
.jw-line { display: flex; justify-content: space-between; gap: 10px; font-size: 13.5px; margin-top: 6px; }
</style>
