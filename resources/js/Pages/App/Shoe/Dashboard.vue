<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { useShoeQuick } from '@/composables/useShoeQuick';
import { useShoeNav, SHOE_CARD_ICONS } from '@/composables/useShoeNav';

/**
 * New Valance (shoe_quick) — the home screen: a welcome band with the shop's and the counter's name, the owner's counter switch, and one card per
 * everyday job (the same list the laptop sidebar shows — composables/useShoeNav.js). No numbers or charts yet: the area is kept clean on purpose until the
 * owner says what he wants to see there. Returned by HomeController only for a shop with the switch; every other shop's Home page and props are untouched.
 * The shell's header (phone), bottom bar (phone) and sidebar (laptop) are all visible here, like on every other screen of the shop.
 */
const props = defineProps({
    shopName: String,
    branchName: { type: String, default: null },
    isHeadOffice: { type: Boolean, default: false },
    isCounter: { type: Boolean, default: false },
    branchList: { type: Array, default: () => [] },
});
const { t, lang } = useI18n();
const { mode, toggleMode } = useShoeQuick();
const { items } = useShoeNav();

const today = computed(() => new Date().toLocaleDateString(lang.value === 'bn' ? 'bn-BD' : 'en-GB', { weekday: 'long', day: 'numeric', month: 'long' }));

function pickBranch(id) {
    router.post(route('app.branches.switch', id));
}
</script>

<template>
    <Head :title="shopName" />
    <AppLayout active="home">
        <div class="vm-home" data-test="shoe-dashboard">
            <section class="vm-hero">
                <div class="vm-hero-text">
                    <div class="vm-hero-hi">{{ t('shoe.home.welcome') }}</div>
                    <div class="vm-home-name" data-test="shoe-shop-name">{{ shopName }}</div>
                    <div v-if="branchName" class="vm-home-branch">{{ isHeadOffice ? t('shoe.home.headOffice') + ' · ' : '' }}{{ branchName }}</div>
                    <div class="vm-hero-date">{{ today }}</div>
                </div>
                <button type="button" class="vm-mode" data-test="shoe-mode" :aria-label="mode === 'dark' ? t('shoe.home.day') : t('shoe.home.night')" @click="toggleMode">{{ mode === 'dark' ? '☀' : '☾' }}</button>
            </section>

            <!-- the owner's switch row (head office + counters) -->
            <div v-if="branchList.length > 1" class="vm-pick" data-test="shoe-pick-branch">
                <span class="vm-pick-title">{{ t('shoe.home.pickBranch') }}</span>
                <div class="vm-chips">
                    <button v-for="b in branchList" :key="b.id" type="button" class="vm-chip" :class="{ on: b.current }" :data-test="'pick-' + b.id" @click="b.current || pickBranch(b.id)">{{ b.head ? t('shoe.home.headOffice') + ' · ' : '' }}{{ b.name }}</button>
                </div>
            </div>

            <h2 class="vm-sec">{{ t('shoe.home.quick') }}</h2>
            <div class="vm-grid">
                <Link v-for="x in items" :key="x.key" :href="x.href" class="vm-tile" :data-test="'tile-' + x.key">
                    <span class="vm-ico">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" v-html="SHOE_CARD_ICONS[x.card]"></svg>
                    </span>
                    <span class="vm-tile-label">{{ x.label }}</span>
                    <span class="vm-tile-sub">{{ x.sub }}</span>
                </Link>
            </div>
        </div>
    </AppLayout>
</template>
