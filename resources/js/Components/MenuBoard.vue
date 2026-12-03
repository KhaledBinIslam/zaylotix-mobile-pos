<script setup>
/**
 * The menu a customer browses — one component for the customer's own phone (the QR menu, interactive: a "+" on every dish) and for the
 * display facing the customer at the counter (read-only). Laid out the way people already know from food-delivery apps: a header with
 * the restaurant, a search box and category chips that stay on screen, the popular dishes first, then every category as a section of
 * cards (name, description, price on the left, the photo on the right). Everything shown is the restaurant's own data: the dishes,
 * photos, sizes, add-ons and prices the owner entered, and what really sold best in the last 30 days — nothing is made up.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    shop: { type: Object, default: () => ({}) },
    items: { type: Array, default: () => [] },
    popular: { type: Array, default: () => [] },
    interactive: { type: Boolean, default: false },
    qtyOf: { type: Function, default: () => 0 },
    lang: { type: String, default: 'bn' },
});
const emit = defineEmits(['add', 'sub']);

const L = computed(() => (props.lang === 'en'
    ? { search: 'Search the menu…', popular: 'Popular', from: 'from', min: 'min', soldOut: 'Sold out today', none: 'Nothing matches your search.', sizes: 'Sizes', addons: 'Add-ons', add: 'Add to order', close: 'Close', empty: 'The menu is not set up yet.', prep: 'Ready in' }
    : { search: 'মেনুতে খুঁজুন…', popular: 'জনপ্রিয়', from: 'থেকে', min: 'মিনিট', soldOut: 'আজ শেষ', none: 'কিছু পাওয়া যায়নি।', sizes: 'সাইজ', addons: 'অ্যাড-অন', add: 'অর্ডারে যোগ করুন', close: 'বন্ধ', empty: 'মেনু এখনো সাজানো হয়নি।', prep: 'তৈরি হতে' }));

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const hasSizes = (i) => (i.variations?.length || 0) > 0;
const hasOptions = (i) => hasSizes(i) || (i.addons?.length || 0) > 0;
const fromPrice = (i) => (hasSizes(i) ? Math.min(...i.variations.map((v) => Number(v.price))) : i.price);
const qty = (i) => Number(props.qtyOf(i.id) || 0);

const q = ref('');
const shown = computed(() => {
    const term = q.value.trim().toLowerCase();
    if (!term) return props.items;
    return props.items.filter((i) => [i.name, i.name_en, i.description, i.category].some((x) => (x || '').toLowerCase().includes(term)));
});
const categories = computed(() => {
    const by = new Map();
    for (const i of shown.value) {
        if (!by.has(i.category)) by.set(i.category, { name: i.category, emoji: i.category_emoji, items: [] });
        by.get(i.category).items.push(i);
    }
    return [...by.values()].sort((a, b) => a.name.localeCompare(b.name, 'bn'));
});
const popularItems = computed(() => (q.value.trim() ? [] : props.popular.map((id) => props.items.find((i) => i.id === id)).filter(Boolean)));
const isPopular = (i) => props.popular.includes(i.id);

// ---- the chips follow the page as it scrolls, and a tap on a chip scrolls to its section
const active = ref('');
const secId = (key) => 'mb-sec-' + key;
let observer = null;
function observeSections() {
    observer?.disconnect();
    if (typeof IntersectionObserver === 'undefined') return;
    observer = new IntersectionObserver((entries) => {
        const visible = entries.filter((e) => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0];
        if (visible) active.value = visible.target.dataset.sec;
    }, { rootMargin: '-140px 0px -65% 0px' });
    document.querySelectorAll('.mb [data-sec]').forEach((el) => observer.observe(el));
}
onMounted(() => nextTick(observeSections));
watch([categories, popularItems], () => nextTick(observeSections));
onBeforeUnmount(() => observer?.disconnect());
function go(key) {
    document.getElementById(secId(key))?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    active.value = key;
}
const chips = ref(null);
watch(active, () => nextTick(() => chips.value?.querySelector('.on')?.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'smooth' })));

// ---- a dish's details (the photo, the words, every size and add-on with its price)
const detail = ref(null);
</script>

<template>
    <div class="mb">
        <header class="mb-hero">
            <img v-if="shop.logo_url" :src="shop.logo_url" class="mb-logo" alt="">
            <div v-else class="mb-logo mb-logo-em">🍽</div>
            <div class="mb-hero-text">
                <h1>{{ shop.name }}</h1>
                <p v-if="shop.area">📍 {{ shop.area }}</p>
            </div>
            <slot name="hero-end"></slot>
        </header>
        <slot name="after-hero"></slot>

        <div class="mb-bar">
            <input v-model="q" class="mb-search" type="search" :placeholder="L.search" :aria-label="L.search">
            <nav ref="chips" class="mb-chips">
                <button v-if="popularItems.length" type="button" :class="{ on: active === 'pop' }" @click="go('pop')">🔥 {{ L.popular }}</button>
                <button v-for="(c, n) in categories" :key="c.name" type="button" :class="{ on: active === 'c' + n }" @click="go('c' + n)">{{ c.emoji }} {{ c.name }}</button>
            </nav>
        </div>

        <section v-if="popularItems.length" :id="secId('pop')" class="mb-sec" data-sec="pop">
            <h2>🔥 {{ L.popular }}</h2>
            <div class="mb-pop">
                <button v-for="i in popularItems" :key="'p' + i.id" type="button" class="mb-pop-card" @click="detail = i">
                    <img v-if="i.photo_url" :src="i.photo_url" :alt="i.name" loading="lazy">
                    <span v-else class="ph">{{ i.emoji || i.category_emoji }}</span>
                    <b>{{ i.name }}</b>
                    <span class="pr"><small v-if="hasSizes(i)">{{ L.from }} </small>{{ money(fromPrice(i)) }}</span>
                </button>
            </div>
        </section>

        <section v-for="(c, n) in categories" :key="c.name" :id="secId('c' + n)" class="mb-sec" :data-sec="'c' + n">
            <h2>{{ c.emoji }} {{ c.name }} <small>{{ c.items.length }}</small></h2>
            <div class="mb-grid">
                <article v-for="i in c.items" :key="i.id" class="mb-card" :class="{ out: i.sold_out }" @click="detail = i">
                    <div class="mb-info">
                        <h3>{{ i.name }}</h3>
                        <div v-if="i.name_en" class="mb-en">{{ i.name_en }}</div>
                        <p v-if="i.description" class="mb-desc">{{ i.description }}</p>
                        <div class="mb-meta">
                            <span class="mb-price"><small v-if="hasSizes(i)">{{ L.from }} </small>{{ money(fromPrice(i)) }}</span>
                            <span v-if="i.prep" class="mb-tag">⏱ {{ i.prep }} {{ L.min }}</span>
                            <span v-if="isPopular(i)" class="mb-tag hot">🔥 {{ L.popular }}</span>
                            <span v-if="i.sold_out" class="mb-tag out">{{ L.soldOut }}</span>
                        </div>
                    </div>
                    <div class="mb-photo">
                        <img v-if="i.photo_url" :src="i.photo_url" :alt="i.name" loading="lazy">
                        <div v-else class="mb-ph">{{ i.emoji || i.category_emoji }}</div>
                        <template v-if="interactive && !i.sold_out">
                            <div v-if="qty(i) && !hasOptions(i)" class="mb-step" @click.stop>
                                <button type="button" aria-label="−" @click="emit('sub', i)">−</button><b>{{ qty(i) }}</b><button type="button" aria-label="+" @click="emit('add', i)">+</button>
                            </div>
                            <button v-else type="button" class="mb-add" :aria-label="L.add" @click.stop="emit('add', i)">+<span v-if="qty(i)" class="mb-badge">{{ qty(i) }}</span></button>
                        </template>
                    </div>
                </article>
            </div>
        </section>

        <p v-if="!items.length" class="mb-empty">{{ L.empty }}</p>
        <p v-else-if="!shown.length" class="mb-empty">{{ L.none }}</p>

        <div v-if="detail" class="mb-modal" @click.self="detail = null">
            <div class="mb-sheet" role="dialog" aria-modal="true" :aria-label="detail.name">
                <button type="button" class="mb-x" :aria-label="L.close" @click="detail = null">✕</button>
                <img v-if="detail.photo_url" :src="detail.photo_url" class="mb-bigph" :alt="detail.name">
                <div v-else class="mb-bigph mb-ph">{{ detail.emoji || detail.category_emoji }}</div>
                <div class="mb-sheet-body">
                    <h2>{{ detail.name }}</h2>
                    <div v-if="detail.name_en" class="mb-en">{{ detail.name_en }}</div>
                    <p v-if="detail.description" class="mb-desc full">{{ detail.description }}</p>
                    <div class="mb-meta">
                        <span class="mb-price big"><small v-if="hasSizes(detail)">{{ L.from }} </small>{{ money(fromPrice(detail)) }}</span>
                        <span v-if="detail.prep" class="mb-tag">⏱ {{ L.prep }} {{ detail.prep }} {{ L.min }}</span>
                        <span v-if="detail.sold_out" class="mb-tag out">{{ L.soldOut }}</span>
                    </div>
                    <template v-if="hasSizes(detail)">
                        <h4>📏 {{ L.sizes }}</h4>
                        <div v-for="v in detail.variations" :key="v.name" class="mb-row"><span>{{ v.name }}</span><b>{{ money(v.price) }}</b></div>
                    </template>
                    <template v-if="detail.addons?.length">
                        <h4>➕ {{ L.addons }}</h4>
                        <div v-for="a in detail.addons" :key="a.name" class="mb-row"><span>{{ a.name }}</span><b>+{{ money(a.price) }}</b></div>
                    </template>
                    <button v-if="interactive && !detail.sold_out" type="button" class="mb-cta" @click="emit('add', detail); detail = null">{{ L.add }}</button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Zaylotix brand — purple for what is active, pink as a soft highlight, near-black ink, lavender page; flat colours, no gradients.
   Text is never below 12px. */
.mb { --brand: #6E37E8; --brand-soft: #EFE9FD; --pink: #F72F82; --pink-soft: #FFE3EF; --pink-ink: #B5124F; --ink: #0E0B1A; --mut: #5B5870; --line: #E4DFF5; --bg: #F7F5FF; --card: #fff;
    background: var(--bg); color: var(--ink); min-height: 100%; font-family: system-ui, 'Noto Sans Bengali', 'Hind Siliguri', sans-serif; }
.mb-hero { display: flex; align-items: center; gap: 14px; padding: 18px 18px 16px; background: var(--ink); color: #fff; }
.mb-logo { width: 56px; height: 56px; border-radius: 14px; object-fit: cover; background: var(--brand); flex: none; }
.mb-logo-em { display: flex; align-items: center; justify-content: center; font-size: 28px; }
.mb-hero-text { flex: 1; min-width: 0; }
.mb-hero h1 { margin: 0; font-size: 22px; font-weight: 800; line-height: 1.2; }
.mb-hero p { margin: 3px 0 0; font-size: 13.5px; opacity: .8; }
.mb-bar { position: sticky; top: 0; z-index: 20; background: var(--bg); padding: 10px 16px 0; border-bottom: 1px solid var(--line); }
.mb-search { width: 100%; box-sizing: border-box; height: 44px; padding: 0 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--card); font-size: 15px; color: var(--ink); }
.mb-search:focus { outline: 2px solid var(--brand); outline-offset: 1px; }
.mb-chips { display: flex; gap: 8px; overflow-x: auto; padding: 10px 0 10px; scrollbar-width: none; }
.mb-chips::-webkit-scrollbar { display: none; }
.mb-chips button { flex: none; height: 40px; padding: 0 16px; border: 1px solid var(--line); border-radius: 99px; background: var(--card); color: var(--ink); font-size: 14.5px; font-weight: 650; white-space: nowrap; cursor: pointer; }
.mb-chips button.on { background: var(--brand); border-color: var(--brand); color: #fff; }
.mb-sec { padding: 18px 16px 4px; scroll-margin-top: 130px; }
.mb-sec h2 { margin: 0 0 12px; font-size: 19px; font-weight: 800; display: flex; align-items: baseline; gap: 8px; }
.mb-sec h2 small { font-size: 13px; font-weight: 600; color: var(--mut); }
.mb-pop { display: flex; gap: 12px; overflow-x: auto; padding-bottom: 6px; scrollbar-width: none; }
.mb-pop::-webkit-scrollbar { display: none; }
.mb-pop-card { flex: none; width: 150px; padding: 0 0 10px; text-align: left; border: 1px solid var(--line); border-radius: 14px; background: var(--card); overflow: hidden; cursor: pointer; }
.mb-pop-card img, .mb-pop-card .ph { display: flex; align-items: center; justify-content: center; width: 100%; height: 96px; object-fit: cover; background: var(--brand-soft); font-size: 40px; }
.mb-pop-card b { display: block; margin: 8px 10px 0; font-size: 14.5px; line-height: 1.3; }
.mb-pop-card .pr { display: block; margin: 2px 10px 0; font-size: 14px; font-weight: 800; }
.mb-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }
@media (min-width: 760px) { .mb-grid { grid-template-columns: repeat(2, 1fr); } }
@media (min-width: 1240px) { .mb-grid { grid-template-columns: repeat(3, 1fr); } }
.mb-card { position: relative; display: flex; justify-content: space-between; gap: 12px; padding: 14px; background: var(--card); border: 1px solid var(--line); border-radius: 16px; cursor: pointer; }
.mb-card.out { opacity: .55; }
.mb-info { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.mb-info h3 { margin: 0; font-size: 16.5px; font-weight: 750; line-height: 1.3; }
.mb-en { font-size: 13px; color: var(--mut); margin-top: 1px; }
.mb-desc { margin: 6px 0 0; font-size: 13.5px; line-height: 1.45; color: var(--mut); display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.mb-desc.full { display: block; -webkit-line-clamp: unset; line-clamp: unset; }
.mb-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; margin-top: auto; padding-top: 10px; }
.mb-price { font-size: 16px; font-weight: 850; }
.mb-price small, .mb-pop-card .pr small { font-size: 12.5px; font-weight: 600; color: var(--mut); margin-right: 4px; }
.mb-price.big { font-size: 22px; }
.mb-tag { font-size: 12px; font-weight: 650; padding: 3px 9px; border-radius: 99px; background: var(--brand-soft); color: var(--brand); }
.mb-tag.hot { background: var(--pink-soft); color: var(--pink-ink); }
.mb-tag.out { background: #EDEAF5; color: var(--mut); }
.mb-photo { position: relative; flex: none; width: 112px; height: 112px; }
.mb-photo img, .mb-ph { width: 112px; height: 112px; border-radius: 14px; object-fit: cover; background: var(--brand-soft); display: flex; align-items: center; justify-content: center; font-size: 46px; }
.mb-add { position: absolute; right: -6px; bottom: -6px; width: 40px; height: 40px; border-radius: 50%; border: 3px solid var(--card); background: var(--brand); color: #fff; font-size: 24px; font-weight: 600; line-height: 1; cursor: pointer; }
.mb-badge { position: absolute; top: -8px; left: -8px; min-width: 22px; height: 22px; padding: 0 6px; border-radius: 11px; background: var(--ink); color: #fff; font-size: 12.5px; font-weight: 800; display: flex; align-items: center; justify-content: center; }
.mb-step { position: absolute; right: -6px; bottom: -6px; display: flex; align-items: center; background: var(--brand); color: #fff; border-radius: 99px; border: 3px solid var(--card); }
.mb-step button { width: 38px; height: 36px; background: transparent; border: 0; color: #fff; font-size: 22px; line-height: 1; cursor: pointer; }
.mb-step b { min-width: 20px; text-align: center; font-size: 15px; }
.mb-empty { text-align: center; color: var(--mut); padding: 40px 16px; font-size: 15px; }
.mb-modal { position: fixed; inset: 0; z-index: 80; background: rgba(14, 11, 26, .55); display: flex; align-items: flex-end; justify-content: center; }
@media (min-width: 760px) { .mb-modal { align-items: center; } }
.mb-sheet { position: relative; width: 100%; max-width: 520px; max-height: 90vh; overflow-y: auto; background: var(--card); border-radius: 20px 20px 0 0; }
@media (min-width: 760px) { .mb-sheet { border-radius: 20px; } }
.mb-x { position: absolute; top: 12px; right: 12px; z-index: 2; width: 40px; height: 40px; border-radius: 50%; border: 0; background: var(--card); box-shadow: 0 1px 6px rgba(14, 11, 26, .25); font-size: 16px; cursor: pointer; }
.mb-bigph { display: flex; align-items: center; justify-content: center; width: 100%; height: 220px; object-fit: cover; background: var(--brand-soft); font-size: 90px; border-radius: 20px 20px 0 0; }
.mb-sheet-body { padding: 16px 18px 22px; }
.mb-sheet-body h2 { margin: 0; font-size: 22px; font-weight: 800; }
.mb-sheet-body h4 { margin: 16px 0 6px; font-size: 15px; font-weight: 800; }
.mb-row { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid var(--line); font-size: 15px; }
.mb-cta { width: 100%; height: 50px; margin-top: 18px; border: 0; border-radius: 14px; background: var(--brand); color: #fff; font-size: 16px; font-weight: 800; cursor: pointer; }
</style>
