<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { usePermissions } from '@/composables/usePermissions';
import { useShoeQuick } from '@/composables/useShoeQuick';

/**
 * New Valance (shoe_quick) — the dashboard: nine big buttons and nothing else (no numbers, no charts, no hints). Returned by HomeController only for a shop
 * with the switch; the shared Home page and its props are untouched for everyone else. The shell's header and bottom bar are hidden on this page only
 * (html.vm-clean, scoped under .theme-newvalance in newvalance.css) so the page really is just the shop's name and the buttons.
 */
const props = defineProps({
    shopName: String,
    branchName: { type: String, default: null },
    isHeadOffice: { type: Boolean, default: false },
    isCounter: { type: Boolean, default: false },
    branchList: { type: Array, default: () => [] },
});
const { t } = useI18n();
const { hasPerm } = usePermissions();
const { mode, toggleMode } = useShoeQuick();

onMounted(() => document.documentElement.classList.add('vm-clean'));
onBeforeUnmount(() => document.documentElement.classList.remove('vm-clean'));

// one icon per button, drawn with the same stroke style the shell uses
const ICON = {
    add: '<path d="M12 5v14M5 12h14"/><rect x="3" y="3" width="18" height="18" rx="4"/>',
    pos: '<path d="M4 7V5a1 1 0 0 1 1-1h2M4 17v2a1 1 0 0 0 1 1h2M20 7V5a1 1 0 0 0-1-1h-2M20 17v2a1 1 0 0 1-1 1h-2M4 12h16"/>',
    exchange: '<path d="M7 7h11l-3-3M17 17H6l3 3"/>',
    label: '<path d="M4 6v12M7 6v12M10 6v12M14 6v12M17 6v12M20 6v12"/>',
    printer: '<path d="M6 9V3h12v6M6 18H4v-7h16v7h-2"/><rect x="6" y="14" width="12" height="7" rx="1"/>',
    stock: '<path d="M21 8 12 3 3 8l9 5 9-5zM3 8v8l9 5 9-5V8M12 13v8"/>',
    sales: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    bill: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3zM9 8h6M9 12h6"/>',
    logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
};

// permission = the same grant the screen itself requires; the owner passes all. A button a cashier could not open is simply not shown.
const tiles = computed(() => [
    // stock is bought in one place (the head office), so a counter shows no Add product / Stock button — only selling, exchange, bills and reports
    { key: 'add', label: t('shoe.home.addProduct'), icon: 'add', href: route('app.shoe.add'), show: hasPerm('stock') && !props.isCounter },
    { key: 'pos', label: t('shoe.home.pos'), icon: 'pos', href: route('app.pos'), show: hasPerm('pos') && !props.isHeadOffice },
    { key: 'exchange', label: t('shoe.home.exchange'), icon: 'exchange', href: route('app.returns.index'), show: hasPerm('returns') },
    { key: 'label', label: t('shoe.home.label'), icon: 'label', href: route('app.barcodeLabels.index'), show: hasPerm('barcode_labels') },
    { key: 'labelSettings', label: t('shoe.home.labelSettings'), icon: 'printer', href: route('app.settings.receiptLabel'), show: hasPerm('settings') },
    { key: 'stock', label: t('shoe.home.stock'), icon: 'stock', href: route('app.shoe.stock'), show: hasPerm('stock') && !props.isCounter },
    { key: 'sales', label: t('shoe.home.sales'), icon: 'sales', href: route('app.shoe.sales'), show: hasPerm('reports') || hasPerm('sales_history') },
    { key: 'bill', label: t('shoe.home.bill'), icon: 'bill', href: route('app.shoe.bills'), show: hasPerm('sales_history') || hasPerm('pos') },
].filter((x) => x.show));

function logout() {
    if (!confirm(t('common.logoutConfirm'))) return;
    router.post(route('app.logout'));
}
function pickBranch(id) {
    router.post(route('app.branches.switch', id));
}
</script>

<template>
    <Head :title="shopName" />
    <AppLayout active="home">
        <div class="vm-home" data-test="shoe-dashboard">
            <div class="vm-home-top">
                <div>
                    <div class="vm-home-name" data-test="shoe-shop-name">{{ shopName }}</div>
                    <div v-if="branchName" class="vm-home-branch">{{ isHeadOffice ? t('shoe.home.headOffice') + ' · ' : '' }}{{ branchName }}</div>
                </div>
                <button type="button" class="vm-mode" data-test="shoe-mode" :aria-label="mode === 'dark' ? t('shoe.home.day') : t('shoe.home.night')" @click="toggleMode">{{ mode === 'dark' ? '☀' : '☾' }}</button>
            </div>

            <!-- the owner's switch row (head office + counters): the shell header with the usual picker is hidden on this page -->
            <div v-if="branchList.length > 1" class="vm-pick" data-test="shoe-pick-branch">
                {{ t('shoe.home.pickBranch') }}
                <div class="vm-chips">
                    <button v-for="b in branchList" :key="b.id" type="button" class="vm-chip" :class="{ on: b.current }" :data-test="'pick-' + b.id" @click="b.current || pickBranch(b.id)">{{ b.head ? t('shoe.home.headOffice') + ' · ' : '' }}{{ b.name }}</button>
                </div>
            </div>

            <div class="vm-grid">
                <Link v-for="x in tiles" :key="x.key" :href="x.href" class="vm-tile" :data-test="'tile-' + x.key">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" v-html="ICON[x.icon]"></svg>
                    <span>{{ x.label }}</span>
                </Link>
                <button type="button" class="vm-tile wide" data-test="tile-logout" @click="logout">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" v-html="ICON.logout"></svg>
                    <span>{{ t('shoe.home.logout') }}</span>
                </button>
            </div>
        </div>
    </AppLayout>
</template>
