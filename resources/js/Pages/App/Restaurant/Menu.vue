<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ items: Array, categories: Array });
const { t } = useI18n();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const q = ref('');
const cat = ref('all');
const avail = ref('all');

const shown = computed(() => props.items.filter((i) => {
    if (cat.value !== 'all' && String(i.category_id) !== String(cat.value)) return false;
    if (avail.value === 'on' && !i.available) return false;
    if (avail.value === 'off' && i.available) return false;
    const s = q.value.trim().toLowerCase();
    return !s || (i.name || '').toLowerCase().includes(s) || (i.name_en || '').toLowerCase().includes(s);
}));

const SECTION_ICON = { kitchen: '🍳', bar: '🍹', bakery: '🥐' };
const profit = (i) => (i.recipe_cost !== null && i.recipe_cost !== undefined ? i.price - i.recipe_cost : null);

// ---- add / edit sheet
const sheet = ref(false);
const editing = ref(null);
const preview = ref('');
const form = useForm({
    name: '', name_en: '', emoji: '🍽', category_id: '', price: '', description: '', prep_minutes: '', kitchen_section: 'kitchen',
    available: true, variations: [], addons: [], photo: null, remove_photo: false,
});
function openNew() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.variations = []; form.addons = [];
    preview.value = '';
    sheet.value = true;
}
function openEdit(i) {
    editing.value = i;
    form.clearErrors();
    Object.assign(form, {
        name: i.name, name_en: i.name_en || '', emoji: i.emoji || '🍽', category_id: i.category_id ?? '', price: i.price, description: i.description || '',
        prep_minutes: i.prep_minutes ?? '', kitchen_section: i.section, available: i.available,
        variations: (i.variations || []).map((v) => ({ ...v })), addons: (i.addons || []).map((v) => ({ ...v })), photo: null, remove_photo: false,
    });
    preview.value = i.photo_url || '';
    sheet.value = true;
}
function onPhoto(e) {
    const f = e.target.files?.[0];
    if (!f) return;
    form.photo = f; form.remove_photo = false;
    preview.value = URL.createObjectURL(f);
}
function save() {
    const opts = { forceFormData: true, preserveScroll: true, onSuccess: () => { sheet.value = false; } };
    form.transform((d) => ({ ...d, category_id: d.category_id || '', prep_minutes: d.prep_minutes === '' ? '' : d.prep_minutes }));
    if (editing.value) form.post(route('app.restaurant.menu.update', editing.value.id), opts);
    else form.post(route('app.restaurant.menu.store'), opts);
}
function toggle(i) {
    router.post(route('app.restaurant.menu.availability', i.id), { available: !i.available }, { preserveScroll: true });
}
const addRow = (list) => list.push({ name: '', price: '' });
</script>

<template>
    <Head :title="t('menu.title')" />
    <AppLayout active="more">
        <div class="pgttl">{{ t('menu.title') }}</div>
        <div class="pgsub">{{ t('menu.subtitle') }}</div>
        <HowToHint screen-key="restaurant-menu" />

        <div class="mm-bar">
            <input v-model="q" type="search" :placeholder="t('menu.search')" class="mm-search">
            <select v-model="avail"><option value="all">{{ t('menu.allAvail') }}</option><option value="on">{{ t('menu.available') }}</option><option value="off">{{ t('menu.soldOut') }}</option></select>
            <button class="btn" style="width:auto;padding:0 18px" @click="openNew">➕ {{ t('menu.newDish') }}</button>
        </div>
        <div class="mm-chips">
            <button :class="{ on: cat === 'all' }" @click="cat = 'all'">{{ t('menu.all') }} <small>{{ items.length }}</small></button>
            <button v-for="c in categories" :key="c.id" :class="{ on: String(cat) === String(c.id) }" @click="cat = c.id">{{ c.emoji }} {{ c.name }}</button>
        </div>

        <div class="mm-grid">
            <div v-for="i in shown" :key="i.id" class="mm-card" :class="{ off: !i.available }">
                <div class="mm-img" @click="openEdit(i)">
                    <img v-if="i.photo_url" :src="i.photo_url" :alt="i.name">
                    <span v-else class="mm-emoji">{{ i.emoji || '🍽' }}</span>
                    <span class="mm-station">{{ SECTION_ICON[i.section] }} {{ t('kds.section.' + i.section) }}</span>
                </div>
                <div class="mm-body">
                    <div class="mm-name">{{ i.name }}</div>
                    <div class="mm-sub">{{ i.category || '—' }}<template v-if="i.prep_minutes"> · ⏱ {{ i.prep_minutes }} {{ t('rd.min') }}</template></div>
                    <div class="mm-price">{{ money(i.price) }}</div>
                    <div class="mm-cost" v-if="i.recipe_cost !== null">
                        {{ t('menu.recipeCost') }} {{ money(i.recipe_cost) }} ·
                        <b :class="profit(i) < 0 ? 'neg' : 'pos'">{{ t('menu.profit') }} {{ money(profit(i)) }}</b>
                    </div>
                    <div class="mm-cost" v-else>{{ t('menu.noRecipe') }}</div>
                    <div class="mm-opts" v-if="i.variations.length || i.addons.length">
                        <span v-if="i.variations.length">📏 {{ i.variations.map((v) => v.name).join(' / ') }}</span>
                        <span v-if="i.addons.length">➕ {{ i.addons.length }} {{ t('menu.addons') }}</span>
                    </div>
                    <div class="mm-actions">
                        <label v-if="!i.tracked" class="mm-sw"><input type="checkbox" :checked="i.available" @change="toggle(i)"><span>{{ i.available ? t('menu.available') : t('menu.soldOut') }}</span></label>
                        <span v-else class="mm-tracked">{{ i.available ? t('menu.available') : t('menu.soldOut') }} ({{ t('menu.byStock') }})</span>
                        <button class="mm-edit" @click="openEdit(i)">✎ {{ t('menu.edit') }}</button>
                    </div>
                </div>
            </div>
        </div>
        <div v-if="!shown.length" class="empty"><div class="big">🍽</div>{{ t('menu.empty') }}</div>

        <Sheet v-model="sheet" :title="editing ? t('menu.editDish') : t('menu.newDish')" wide>
            <div class="mm-form">
                <div class="mm-photo">
                    <div class="mm-photo-box">
                        <img v-if="preview" :src="preview" alt="">
                        <span v-else style="font-size:42px">{{ form.emoji || '🍽' }}</span>
                    </div>
                    <label class="btn ghost sm" style="width:auto;padding:0 12px;cursor:pointer">📷 {{ t('menu.photo') }}<input type="file" accept="image/*" hidden @change="onPhoto"></label>
                    <button v-if="preview && editing" type="button" class="btn ghost sm" style="width:auto;padding:0 12px" @click="form.photo = null; form.remove_photo = true; preview = ''">✕</button>
                </div>
                <div class="f2">
                    <div><label>{{ t('menu.name') }}</label><input v-model="form.name" maxlength="120"><div class="err" v-if="form.errors.name">{{ form.errors.name }}</div></div>
                    <div><label>{{ t('menu.nameEn') }}</label><input v-model="form.name_en" maxlength="120"></div>
                </div>
                <div class="f2">
                    <div><label>{{ t('menu.category') }}</label>
                        <select v-model="form.category_id"><option value="">—</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.emoji }} {{ c.name }}</option></select>
                    </div>
                    <div><label>{{ t('menu.price') }} (৳)</label><input v-model="form.price" type="number" min="0" step="any" inputmode="decimal"><div class="err" v-if="form.errors.price">{{ form.errors.price }}</div></div>
                </div>
                <div class="f2">
                    <div><label>{{ t('menu.prep') }}</label><input v-model="form.prep_minutes" type="number" min="0" max="600" inputmode="numeric"></div>
                    <div><label>{{ t('menu.station') }}</label>
                        <select v-model="form.kitchen_section"><option value="kitchen">🍳 {{ t('kds.section.kitchen') }}</option><option value="bar">🍹 {{ t('kds.section.bar') }}</option><option value="bakery">🥐 {{ t('kds.section.bakery') }}</option></select>
                    </div>
                </div>
                <label>{{ t('menu.description') }}</label>
                <textarea v-model="form.description" rows="2" maxlength="500"></textarea>

                <div class="mm-sec">
                    <b>📏 {{ t('menu.variations') }}</b> <small>{{ t('menu.variationsHint') }}</small>
                    <div v-for="(v, k) in form.variations" :key="'v' + k" class="mm-row">
                        <input v-model="v.name" :placeholder="t('menu.varName')" maxlength="30">
                        <input v-model="v.price" type="number" min="0" step="any" :placeholder="t('menu.varPrice')">
                        <button type="button" class="mm-x" @click="form.variations.splice(k, 1)">✕</button>
                    </div>
                    <button type="button" class="btn ghost sm" style="width:auto;padding:0 12px" @click="addRow(form.variations)">＋ {{ t('menu.addVariation') }}</button>
                    <div class="err" v-if="form.errors.variations">{{ form.errors.variations }}</div>
                </div>
                <div class="mm-sec">
                    <b>➕ {{ t('menu.addonsTitle') }}</b> <small>{{ t('menu.addonsHint') }}</small>
                    <div v-for="(v, k) in form.addons" :key="'a' + k" class="mm-row">
                        <input v-model="v.name" :placeholder="t('menu.addonName')" maxlength="30">
                        <input v-model="v.price" type="number" min="0" step="any" :placeholder="t('menu.addonPrice')">
                        <button type="button" class="mm-x" @click="form.addons.splice(k, 1)">✕</button>
                    </div>
                    <button type="button" class="btn ghost sm" style="width:auto;padding:0 12px" @click="addRow(form.addons)">＋ {{ t('menu.addAddon') }}</button>
                    <div class="err" v-if="form.errors.addons">{{ form.errors.addons }}</div>
                </div>

                <label v-if="!editing" class="mm-sw" style="margin:10px 0"><input v-model="form.available" type="checkbox"><span>{{ t('menu.availableToday') }}</span></label>
                <button class="btn" :disabled="form.processing" @click="save">{{ form.processing ? '...' : t('menu.save') }}</button>
            </div>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.mm-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 8px; align-items: center; }
.mm-search { flex: 1 1 180px; min-width: 150px; margin: 0; }
.mm-chips { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 8px; margin-bottom: 8px; }
.mm-chips button { white-space: nowrap; border: 1px solid var(--line, #ddd); background: #fff; border-radius: 99px; padding: 7px 14px; font-size: 13.5px; }
.mm-chips button.on { background: #f26a1b; color: #fff; border-color: #f26a1b; }
.mm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 12px; }
.mm-card { background: #fff; border: 1px solid #ececec; border-radius: 16px; overflow: hidden; display: flex; flex-direction: column; }
.mm-card.off { opacity: .6; }
.mm-img { position: relative; height: 130px; background: #fff3e6; cursor: pointer; display: flex; align-items: center; justify-content: center; }
.mm-img img { width: 100%; height: 100%; object-fit: cover; }
.mm-emoji { font-size: 52px; }
.mm-station { position: absolute; left: 8px; top: 8px; background: rgba(0,0,0,.6); color: #fff; font-size: 11px; border-radius: 99px; padding: 2px 8px; }
.mm-body { padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 3px; flex: 1; }
.mm-name { font-weight: 800; font-size: 15px; }
.mm-sub { font-size: 12px; color: #888; }
.mm-price { font-size: 18px; font-weight: 850; }
.mm-cost { font-size: 12px; color: #777; }
.mm-opts { font-size: 12px; color: #555; display: flex; flex-wrap: wrap; gap: 4px 10px; }
.mm-actions { display: flex; align-items: center; justify-content: space-between; margin-top: auto; padding-top: 8px; }
.mm-edit { border: 1px solid #ddd; background: #fff; border-radius: 9px; padding: 5px 10px; font-size: 12.5px; cursor: pointer; }
.mm-sw { display: flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer; }
.mm-tracked { font-size: 12px; color: #888; }
.pos { color: #16803c; } .neg { color: #c0392b; }
.mm-form label { font-size: 13px; color: #777; display: block; margin: 8px 0 3px; }
.mm-photo { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; }
.mm-photo-box { width: 84px; height: 84px; border-radius: 14px; background: #fff3e6; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.mm-photo-box img { width: 100%; height: 100%; object-fit: cover; }
.mm-sec { border-top: 1px dashed #ddd; margin-top: 12px; padding-top: 10px; }
.mm-sec small { color: #888; margin-left: 6px; }
.mm-row { display: flex; gap: 6px; margin: 6px 0; }
.mm-row input { margin: 0; }
.mm-row input:first-child { flex: 2; } .mm-row input:nth-child(2) { flex: 1; }
.mm-x { border: 0; background: transparent; font-size: 16px; color: #b42318; cursor: pointer; }
.err { color: #c0392b; font-size: 12.5px; margin-top: 3px; }
</style>
