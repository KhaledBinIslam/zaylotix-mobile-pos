import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { usePermissions } from '@/composables/usePermissions';

/**
 * New Valance (feature `shoe_quick`) — the ONE list of the shop's everyday destinations. The dashboard draws it as cards, the laptop sidebar (AppLayout)
 * as a menu: one definition, so a button can never be on one and missing from the other. Each item is gated by the same permission the screen itself
 * requires (the owner passes all), so a cashier never sees a button that would only end in "no access".
 *
 * Stock is bought in one place — the head office — so a counter has no "add article" entry (it can still look at the one shared stock), and the head office has no POS (it never rings a sale).
 * `path` is how the sidebar knows which entry is the current page: the shoe pages all tell the shell `active="home"`, so the address is the reliable signal.
 * `card` is the icon drawn on a dashboard card, `side` the key of the shell's own small icon set (AppLayout ICONS).
 */
export const SHOE_CARD_ICONS = {
    add: '<path d="M12 5v14M5 12h14"/><rect x="3" y="3" width="18" height="18" rx="4"/>',
    pos: '<path d="M4 7V5a1 1 0 0 1 1-1h2M4 17v2a1 1 0 0 0 1 1h2M20 7V5a1 1 0 0 0-1-1h-2M20 17v2a1 1 0 0 1-1 1h-2M4 12h16"/>',
    exchange: '<path d="M7 7h11l-3-3M17 17H6l3 3"/>',
    label: '<path d="M4 6v12M7 6v12M10 6v12M14 6v12M17 6v12M20 6v12"/>',
    printer: '<path d="M6 9V3h12v6M6 18H4v-7h16v7h-2"/><rect x="6" y="14" width="12" height="7" rx="1"/>',
    stock: '<path d="M21 8 12 3 3 8l9 5 9-5zM3 8v8l9 5 9-5V8M12 13v8"/>',
    sales: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    bill: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3zM9 8h6M9 12h6"/>',
    history: '<path d="M3 12a9 9 0 1 0 3-6.7M3 4v5h5M12 7v5l3 2"/>',
    due: '<path d="M4 5h16v14H4zM4 10h16M8 15h3"/>',
    khata: '<path d="M5 4a2 2 0 0 1 2-2h12v18H7a2 2 0 0 0-2 2zM5 4v18M9 7h6M9 11h6"/>',
};

export function useShoeNav() {
    const page = usePage();
    const { t } = useI18n();
    const { hasPerm } = usePermissions();
    const hasFeature = (key) => (page.props.features || []).includes(key);
    const shop = computed(() => page.props.shop);
    const isCounter = computed(() => !!shop.value?.parent_shop_id);
    const isHeadOffice = computed(() => !!shop.value?.is_head_office);
    const url = computed(() => String(page.url || '').split('?')[0]);
    const onPath = (p) => url.value === p || url.value.startsWith(p + '/');

    const items = computed(() => [
        // ---- selling
        { key: 'pos', group: 'sell', label: t('shoe.home.pos'), sub: t('shoe.sub.pos'), card: 'pos', side: 'cart', href: route('app.pos'), on: onPath('/app/pos'), show: hasPerm('pos') && !isHeadOffice.value },
        { key: 'history', group: 'sell', label: t('shoe.home.history'), sub: t('shoe.sub.history'), card: 'history', side: 'receipt', href: route('app.sales'), on: onPath('/app/sales'), show: hasPerm('sales_history') },
        { key: 'exchange', group: 'sell', label: t('shoe.home.exchange'), sub: t('shoe.sub.exchange'), card: 'exchange', side: 'undo', href: route('app.returns.index'), on: onPath('/app/returns'), show: hasPerm('returns') },
        { key: 'bill', group: 'sell', label: t('shoe.home.bill'), sub: t('shoe.sub.bill'), card: 'bill', side: 'invoice', href: route('app.shoe.bills'), on: onPath('/app/shoe/bills'), show: hasPerm('sales_history') || hasPerm('pos') },
        { key: 'due', group: 'sell', label: t('shoe.home.due'), sub: t('shoe.sub.due'), card: 'due', side: 'users', href: route('app.customers'), on: onPath('/app/customers'), show: hasPerm('customers') && !hasFeature('no_due_sales') },
        { key: 'sales', group: 'sell', label: t('shoe.home.sales'), sub: t('shoe.sub.sales'), card: 'sales', side: 'barChart', href: route('app.shoe.sales'), on: onPath('/app/shoe/sales'), show: hasPerm('reports') || hasPerm('sales_history') },
        // the day-by-day sales / expense / profit book, only where the shop has switched the button on (it is always in More as well)
        { key: 'khata', group: 'sell', label: t('nav.dailyKhata'), sub: t('shoe.sub.khata'), card: 'khata', side: 'invoice', href: route('app.dailyKhata'), on: onPath('/app/daily-khata'), show: hasFeature('shoe_daily_khata') && hasPerm('reports') && hasFeature('reports') },
        // ---- stock and labels (adding articles happens at the head office only; every branch can LOOK at the one shared stock)
        { key: 'add', group: 'stock', label: t('shoe.home.addProduct'), sub: t('shoe.sub.add'), card: 'add', side: 'box', href: route('app.shoe.add'), on: onPath('/app/shoe/add'), show: hasPerm('stock') && !isCounter.value },
        { key: 'stock', group: 'stock', label: t('shoe.home.stock'), sub: t('shoe.sub.stock'), card: 'stock', side: 'box', href: route('app.shoe.stock'), on: onPath('/app/shoe/stock'), show: hasPerm('stock') },
        { key: 'label', group: 'stock', label: t('shoe.home.label'), sub: t('shoe.sub.label'), card: 'label', side: 'tag', href: route('app.barcodeLabels.index'), on: onPath('/app/barcode-labels'), show: hasPerm('barcode_labels') },
        { key: 'labelSettings', group: 'stock', label: t('shoe.home.labelSettings'), sub: t('shoe.sub.labelSettings'), card: 'printer', side: 'settings', href: route('app.settings.receiptLabel'), on: onPath('/app/settings/receipt-label'), show: hasPerm('settings') },
    ].filter((x) => x.show));

    const groups = computed(() => [
        { key: 'sell', label: t('shoe.nav.sell'), items: items.value.filter((x) => x.group === 'sell') },
        { key: 'stock', label: t('shoe.nav.stock'), items: items.value.filter((x) => x.group === 'stock') },
    ].filter((g) => g.items.length));

    return { items, groups, isCounter, isHeadOffice };
}
