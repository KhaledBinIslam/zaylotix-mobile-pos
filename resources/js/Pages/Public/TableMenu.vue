<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({ shop: Object, slug: String, tables: Array, selected: String, items: Array });

const money = (n) => '৳' + Math.round(n).toLocaleString('en-IN');
const tableToken = ref(props.tables.some((t) => t.token === props.selected) ? props.selected : '');
const tableName = computed(() => props.tables.find((t) => t.token === tableToken.value)?.name || '');
const cart = ref([]); // one line per distinct (dish, size, add-ons, note): { key, id, name, variation, addons, note, price, qty }
const cat = ref('all');
const name = ref('');
const note = ref('');
const sending = ref(false);
const error = ref('');
const done = ref(null);
const cartOpen = ref(false);

const categories = computed(() => [...new Set(props.items.map((i) => i.category))]);
const shown = computed(() => props.items.filter((i) => cat.value === 'all' || i.category === cat.value));
const count = computed(() => cart.value.reduce((s, l) => s + l.qty, 0));
const total = computed(() => cart.value.reduce((s, l) => s + l.price * l.qty, 0));
const qtyOf = (id) => cart.value.filter((l) => l.id === id).reduce((s, l) => s + l.qty, 0);
const hasOptions = (i) => (i.variations?.length || 0) > 0 || (i.addons?.length || 0) > 0;
const fromPrice = (i) => (i.variations?.length ? Math.min(...i.variations.map((v) => Number(v.price))) : i.price);

// ---- choosing a size / add-ons
const pick = ref(null);
const pickVariation = ref('');
const pickAddons = ref([]);
const pickNote = ref('');
const pickPrice = computed(() => {
    if (!pick.value) return 0;
    let p = Number(pick.value.price);
    if (pickVariation.value) p = Number(pick.value.variations.find((v) => v.name === pickVariation.value)?.price ?? p);
    for (const a of pickAddons.value) p += Number(pick.value.addons.find((x) => x.name === a)?.price ?? 0);
    return p;
});
function addLine(i, variation, addons, noteText, price) {
    const key = [i.id, variation || '', [...addons].sort().join(','), (noteText || '').trim().toLowerCase()].join('|');
    const found = cart.value.find((l) => l.key === key);
    if (found) found.qty = Math.min(20, found.qty + 1);
    else cart.value.push({ key, id: i.id, name: i.name, variation: variation || null, addons: [...addons], note: (noteText || '').trim() || null, price, qty: 1 });
}
function add(i) {
    if (i.sold_out) return;
    if (hasOptions(i)) {
        pick.value = i;
        pickVariation.value = i.variations?.length ? i.variations[0].name : '';
        pickAddons.value = [];
        pickNote.value = '';
        return;
    }
    addLine(i, null, [], '', i.price);
}
function confirmPick() {
    addLine(pick.value, pickVariation.value, pickAddons.value, pickNote.value, pickPrice.value);
    pick.value = null;
}
function toggleAddon(n) { pickAddons.value = pickAddons.value.includes(n) ? pickAddons.value.filter((x) => x !== n) : [...pickAddons.value, n]; }
function incLine(l) { l.qty = Math.min(20, l.qty + 1); }
function decLine(l) {
    l.qty -= 1;
    if (l.qty <= 0) cart.value = cart.value.filter((x) => x.key !== l.key);
}
function subDish(i) { // the "−" on a plain dish's card
    const l = cart.value.find((x) => x.id === i.id);
    if (l) decLine(l);
}
const labelOf = (l) => [l.variation, ...l.addons.map((a) => '+ ' + a)].filter(Boolean).join(' ');

async function send() {
    error.value = '';
    if (!tableToken.value) { error.value = 'আগে আপনার টেবিল বেছে নিন।'; return; }
    sending.value = true;
    try {
        const { data } = await window.axios.post(route('menu.order', props.slug), {
            table_token: tableToken.value, name: name.value, note: note.value,
            items: cart.value.map((l) => ({ product_id: l.id, qty: l.qty, variation: l.variation, addons: l.addons, note: l.note })),
        });
        done.value = data;
        cart.value = [];
        cartOpen.value = false;
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = (errs && Object.values(errs)[0]?.[0]) || (e.response?.status === 429 ? 'একটু অপেক্ষা করে আবার চেষ্টা করুন।' : 'অর্ডার পাঠানো যায়নি — আবার চেষ্টা করুন বা ওয়েটারকে বলুন।');
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <Head :title="shop.name + ' — মেনু'" />
    <div class="tm">
        <div class="head">
            <img v-if="shop.logo_url" :src="shop.logo_url" class="logo">
            <div v-else class="logo emoji">🍽</div>
            <div>
                <div class="shopname">{{ shop.name }}</div>
                <div v-if="shop.area" class="area">📍 {{ shop.area }}</div>
            </div>
        </div>

        <div v-if="done" class="done">
            <div class="big">✅</div>
            <h2>অর্ডার পাঠানো হয়েছে!</h2>
            <p>{{ done.table }} — {{ done.count }}টি আইটেম রান্নাঘরে চলে গেছে। খাবার তৈরি হলে ওয়েটার নিয়ে আসবেন। বিল টেবিলেই ক্যাশে দিবেন।</p>
            <button class="btn" @click="done = null">আরও অর্ডার করুন</button>
        </div>

        <template v-else>
            <div class="card">
                <label>আপনার টেবিল</label>
                <select v-model="tableToken">
                    <option value="" disabled>টেবিল বেছে নিন…</option>
                    <option v-for="t in tables" :key="t.token" :value="t.token">{{ t.name }}</option>
                </select>
            </div>

            <div class="chips">
                <button :class="{ on: cat === 'all' }" @click="cat = 'all'">সব</button>
                <button v-for="c in categories" :key="c" :class="{ on: cat === c }" @click="cat = c">{{ c }}</button>
            </div>

            <div v-for="i in shown" :key="i.id" class="item" :class="{ out: i.sold_out }">
                <img v-if="i.photo_url" :src="i.photo_url" class="ph">
                <div v-else class="ph emoji">{{ i.emoji || i.category_emoji }}</div>
                <div class="mid">
                    <b>{{ i.name }}</b>
                    <div class="sub">{{ i.name_en }}<template v-if="i.prep"> · ⏱ {{ i.prep }} মিনিট</template></div>
                    <div v-if="i.description" class="sub">{{ i.description }}</div>
                    <div class="price">{{ hasOptions(i) && i.variations?.length ? 'থেকে ' : '' }}{{ money(fromPrice(i)) }}<span v-if="i.sold_out" class="so"> · আজ শেষ</span></div>
                    <div v-if="hasOptions(i)" class="sub">📏 {{ i.variations?.map((v) => v.name).join(' / ') }}<template v-if="i.addons?.length"> · ➕ অ্যাড-অন আছে</template></div>
                </div>
                <div v-if="!i.sold_out" class="qty">
                    <button v-if="qtyOf(i.id) && !hasOptions(i)" class="r" @click="subDish(i)">−</button>
                    <span v-if="qtyOf(i.id)" class="n">{{ qtyOf(i.id) }}</span>
                    <button class="r plus" @click="add(i)">+</button>
                </div>
            </div>
            <div v-if="!items.length" class="empty">মেনু এখনো সাজানো হয়নি।</div>
            <div style="height:90px"></div>

            <div v-if="count" class="bar" @click="cartOpen = true">
                <span>🛒 {{ count }}টি আইটেম</span><b>{{ money(total) }} · অর্ডার দেখুন ›</b>
            </div>

            <!-- size / add-on chooser -->
            <div v-if="pick" class="sheet-bg" @click.self="pick = null">
                <div class="sheet">
                    <h3>{{ pick.name }}</h3>
                    <template v-if="pick.variations?.length">
                        <div class="oh">সাইজ বেছে নিন</div>
                        <label v-for="v in pick.variations" :key="v.name" class="orow"><span><input v-model="pickVariation" type="radio" :value="v.name"> {{ v.name }}</span><b>{{ money(v.price) }}</b></label>
                    </template>
                    <template v-if="pick.addons?.length">
                        <div class="oh">অ্যাড-অন</div>
                        <label v-for="a in pick.addons" :key="a.name" class="orow"><span><input type="checkbox" :checked="pickAddons.includes(a.name)" @change="toggleAddon(a.name)"> {{ a.name }}</span><b>+{{ money(a.price) }}</b></label>
                    </template>
                    <input v-model="pickNote" placeholder="রান্নাঘরের জন্য নোট (ঐচ্ছিক) — যেমন ঝাল কম" maxlength="200" style="margin-top:10px">
                    <button class="btn" @click="confirmPick">অর্ডারে যোগ করুন · {{ money(pickPrice) }}</button>
                </div>
            </div>

            <div v-if="cartOpen" class="sheet-bg" @click.self="cartOpen = false">
                <div class="sheet">
                    <h3>আপনার অর্ডার <span v-if="tableName">— {{ tableName }}</span></h3>
                    <div v-for="l in cart" :key="l.key" class="line">
                        <span>
                            {{ l.name }}
                            <small v-if="labelOf(l)" class="opt">{{ labelOf(l) }}</small>
                            <small v-if="l.note" class="opt">📝 {{ l.note }}</small>
                        </span>
                        <span class="lq"><button class="r sm" @click="decLine(l)">−</button><b>{{ l.qty }}</b><button class="r sm" @click="incLine(l)">+</button><b class="amt">{{ money(l.price * l.qty) }}</b></span>
                    </div>
                    <div class="line tot"><span>মোট</span><b>{{ money(total) }}</b></div>
                    <input v-model="name" placeholder="আপনার নাম (ঐচ্ছিক)" maxlength="60">
                    <input v-model="note" placeholder="রান্নাঘরের জন্য নোট (ঐচ্ছিক) — যেমন তাড়াতাড়ি" maxlength="200">
                    <div v-if="!tableToken" class="warn">⚠ উপরে আপনার টেবিল বেছে নিন।</div>
                    <div v-if="error" class="err">{{ error }}</div>
                    <button class="btn" :disabled="sending" @click="send">{{ sending ? 'পাঠানো হচ্ছে…' : '✅ অর্ডার পাঠান' }}</button>
                    <div class="hint">বিল টেবিলেই ক্যাশে দিবেন।</div>
                </div>
            </div>
        </template>
    </div>
</template>

<style scoped>
.tm { max-width: 560px; margin: 0 auto; padding: 14px 14px 20px; font-family: system-ui, "Noto Sans Bengali", sans-serif; color: #1a1a1a; }
.head { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
.logo { width: 50px; height: 50px; border-radius: 12px; object-fit: cover; background: #fff3e6; }
.emoji { display: flex; align-items: center; justify-content: center; font-size: 28px; }
.shopname { font-size: 19px; font-weight: 850; } .area { font-size: 12.5px; color: #777; }
.card { background: #fff; border: 1px solid #eee; border-radius: 14px; padding: 12px; margin-bottom: 12px; }
.card label { font-size: 13px; color: #777; display: block; margin-bottom: 4px; }
select, input { width: 100%; padding: 11px; border: 1px solid #ddd; border-radius: 10px; font-size: 15px; margin-bottom: 8px; box-sizing: border-box; background: #fff; }
/* the page styles every input as a text box; radios and ticks are drawn by hand so they always look like what they are */
input[type=radio], input[type=checkbox] { -webkit-appearance: none; appearance: none; width: 22px; height: 22px; padding: 0; margin: 0 10px 0 0; border: 2px solid #c4c4c4; background: #fff; flex: none; position: relative; vertical-align: middle; }
input[type=radio] { border-radius: 50%; }
input[type=checkbox] { border-radius: 6px; }
input[type=radio]:checked { border-color: #f26a1b; background: #f26a1b; box-shadow: inset 0 0 0 4px #fff; }
input[type=checkbox]:checked { border-color: #f26a1b; background: #f26a1b; }
input[type=checkbox]:checked::after { content: '✓'; color: #fff; position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 15px; font-weight: 800; line-height: 1; }
.orow > span { display: flex; align-items: center; }
.sheet h3 { margin: 0 0 6px; font-size: 18px; font-weight: 800; }
.chips { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 8px; margin-bottom: 8px; }
.chips button { white-space: nowrap; border: 1px solid #ddd; background: #fff; border-radius: 99px; padding: 7px 14px; font-size: 14px; }
.chips button.on { background: #f26a1b; color: #fff; border-color: #f26a1b; }
.item { display: flex; align-items: center; gap: 12px; background: #fff; border: 1px solid #eee; border-radius: 14px; padding: 10px; margin-bottom: 9px; }
.item.out { opacity: .5; }
.ph { width: 56px; height: 56px; border-radius: 12px; object-fit: cover; background: #fff3e6; flex-shrink: 0; }
.mid { flex: 1; min-width: 0; } .sub { font-size: 12px; color: #888; } .price { font-weight: 800; margin-top: 2px; } .so { color: #c0392b; font-weight: 600; }
.qty { display: flex; align-items: center; gap: 8px; }
.r { width: 34px; height: 34px; border-radius: 10px; border: 1px solid #ddd; background: #fff; font-size: 20px; line-height: 1; }
.r.sm { width: 28px; height: 28px; font-size: 17px; }
.r.plus { background: #f26a1b; color: #fff; border-color: #f26a1b; } .n { min-width: 18px; text-align: center; font-weight: 800; }
.bar { position: fixed; left: 12px; right: 12px; bottom: 12px; max-width: 536px; margin: 0 auto; background: #1f9d55; color: #fff; padding: 14px 16px; border-radius: 14px; display: flex; justify-content: space-between; font-size: 15px; box-shadow: 0 6px 20px rgba(0,0,0,.25); }
.sheet-bg { position: fixed; inset: 0; background: rgba(0,0,0,.45); display: flex; align-items: flex-end; justify-content: center; z-index: 50; }
.sheet { background: #fff; width: 100%; max-width: 560px; border-radius: 18px 18px 0 0; padding: 16px; max-height: 85vh; overflow: auto; }
.line { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 6px 0; border-bottom: 1px dashed #eee; } .tot { font-size: 17px; margin-bottom: 10px; }
.opt { display: block; color: #a15c07; font-size: 12px; }
.lq { display: flex; align-items: center; gap: 6px; } .amt { min-width: 56px; text-align: right; }
.oh { font-weight: 800; margin: 10px 0 2px; } .orow { display: flex; justify-content: space-between; padding: 8px 2px; border-bottom: 1px solid #f0f0f0; cursor: pointer; }
.btn { width: 100%; background: #f26a1b; color: #fff; border: 0; border-radius: 12px; padding: 14px; font-size: 16px; font-weight: 800; margin-top: 8px; }
.btn:disabled { opacity: .6; }
.err { color: #c0392b; margin: 6px 0; } .warn { color: #b9770e; margin: 6px 0; } .hint { text-align: center; color: #888; font-size: 12.5px; margin-top: 8px; }
.done { text-align: center; padding: 30px 10px; } .done .big { font-size: 56px; } .empty { text-align: center; color: #888; padding: 30px; }
</style>
