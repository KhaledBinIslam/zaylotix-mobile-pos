<script setup>
import { Link, usePage, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import Toast from '@/Components/Toast.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import ZaylotixMark from '@/Components/ZaylotixMark.vue';
import Sheet from '@/Components/Sheet.vue';
import ReceiptMemo from '@/Components/ReceiptMemo.vue';
import { useToast } from '@/composables/useToast';
import { useI18n } from '@/composables/useI18n';
import { useOfflineSync } from '@/composables/useOfflineSync';
import { useVersionCheck } from '@/composables/useVersionCheck';
import { usePermissions } from '@/composables/usePermissions';
import { reportClientError } from '@/support/reportClientError';
import { useNavItems } from '@/composables/useNavItems';
import { useShoeNav } from '@/composables/useShoeNav';
import { buildOfflineSaleSnapshot } from '@/support/offlineSaleSnapshot';
import { buildReceiptWhatsAppText, whatsAppUrlFor } from '@/support/receiptMessage';
import { canDiscardEntry as canDiscardQueuedEntry, classifyOfflineFailure } from '@/support/offlineQueue';
import { ICONS } from '@/support/navIcons';
// New Valance (shoe_quick): a per-shop palette scoped to .theme-newvalance — inert unless the shop has the switch (see the file's own header)
import '../../css/newvalance.css';
import '../../css/newvalance-yellow.css'; // light yellow and white instead of maroon, only with the shoe_theme_yellow switch
import '../../css/newvalance-orange.css'; // light orange and white, only with the shoe_theme_orange switch
import '../../css/dolce.css'; // DOLCE brand red: every rule is scoped to html.theme-dolce, which only a shop with the dolce_theme switch gets
import { useShoeQuick } from '@/composables/useShoeQuick';

const props = defineProps({ active: { type: String, default: 'home' } });

const page = usePage();
const { shoeQuick, singleShop: shoeSingleShop, mode: shoeMode, toggleMode: toggleShoeMode } = useShoeQuick();
// DOLCE brand red: a class on <html> only while the shop has the dolce_theme switch (everything it changes is scoped to that class in css/dolce.css)
const dolceTheme = computed(() => (page.props.features || []).includes('dolce_theme'));
watch(dolceTheme, (on) => { if (typeof document !== 'undefined') document.documentElement.classList.toggle('theme-dolce', on); }, { immediate: true });
onBeforeUnmount(() => { if (typeof document !== 'undefined') document.documentElement.classList.remove('theme-dolce'); });
// the header title: the shoe shop's own name, DOLCE's own brand, or the platform's name for everyone else
const brandTitle = computed(() => (shoeQuick.value ? shoeBrand.value : (dolceTheme.value ? 'DOLCE' : 'Zaylotix POS')));
// a one-outlet shoe shop: its own name is already the header, so the line under it would only repeat it
const shoeNameOnce = computed(() => shoeQuick.value && shoeSingleShop.value);
const offlineSync = useOfflineSync();
// Phase 40 — "নতুন সংস্করণ এসেছে" banner for a tab that sits open across a
// deploy (docs/CUSTOMIZATION_AUDIT.md কারণ ৩); refresh stays the USER's
// choice, this never reloads on its own
const versionCheck = useVersionCheck();
const reloadForNewVersion = () => window.location.reload();
// Pending-sales sheet now shows every still-unsynced entry (pending AND
// failed), not just failures — open state moved into useOfflineSync.js
// itself (pendingSheetOpen) so Pos/Index.vue's own "pending sales" button
// can open the SAME sheet this file renders, not a second instance.

// Offline-sync resolution UI (see docs/FIX_PLAN.md — the "product not
// found" fix). Only one remap-in-progress or one cancel-in-progress at a
// time, keyed by entry+item id, rather than per-row component state —
// simpler than it sounds since the failed sheet only ever shows a
// handful of stuck entries at once.
const activeRemap = ref(null); // { entryId, productId } | null
const remapQuery = ref('');
const remapResults = ref([]);
let remapSearchTimer = null;
function openRemap(entryId, productId) {
    activeRemap.value = { entryId, productId };
    remapQuery.value = '';
    remapResults.value = [];
}
function closeRemap() {
    activeRemap.value = null;
    remapQuery.value = '';
    remapResults.value = [];
}
watch(remapQuery, (q) => {
    clearTimeout(remapSearchTimer);
    if (!q || q.trim().length < 2) {
        remapResults.value = [];
        return;
    }
    remapSearchTimer = setTimeout(async () => {
        try {
            const res = await fetch(route('app.products.search') + '?q=' + encodeURIComponent(q.trim()));
            const data = await res.json();
            remapResults.value = data.results || [];
        } catch {
            remapResults.value = [];
        }
    }, 300);
});
function pickRemapResult(product) {
    if (!activeRemap.value) return;
    offlineSync.resolveItem(activeRemap.value.entryId, activeRemap.value.productId, product.id, product.name);
    closeRemap();
}

// Full read-only bill breakdown for a failed entry — the cashier asked:
// seeing just a bare product name isn't enough to decide whether to
// drop/remap/cancel a stuck sale; they need to see what was actually in
// it (qty, price, discount, how it was being paid) the same way they'd
// look at any other receipt. Everything here reads straight from the
// already-stored payload (no server round-trip) — unit_price is a
// display-only snapshot (see Pos/Index.vue's lineSnapshot()), never the
// authoritative price, so the total shown here is clearly labeled
// approximate; the real figure is only ever decided at actual sync time.
function billSummary(entry) {
    const problemIds = new Set((entry.problemItems || []).map((p) => p.product_id));
    const items = (entry.payload.items || []).map((item) => {
        const price = item.unit_price;
        const lineTotal = price != null ? price * item.qty - (item.discount || 0) : null;
        return {
            ...item,
            isProblem: problemIds.has(item.product_id),
            lineTotal,
        };
    });
    const knownTotal = items.reduce((sum, i) => (i.lineTotal != null ? sum + i.lineTotal : sum), 0);
    const hasUnknownPrice = items.some((i) => i.lineTotal == null);
    const overallDiscount = entry.payload.discount || 0;
    const payments = entry.payload.payments || [];
    const tendered = payments.reduce((sum, p) => sum + Number(p.amount || 0), 0);
    const approxTotal = Math.max(0, knownTotal - overallDiscount);
    return {
        items,
        hasUnknownPrice,
        overallDiscount,
        couponCode: entry.payload.coupon_code || null,
        payments,
        tendered,
        approxTotal,
        isCredit: payments.length === 0 && !entry.payload.complimentary,
        approxDue: Math.max(0, approxTotal - tendered),
        customerName: entry.payload.customer_name || null,
        customerPhone: entry.payload.customer_phone || null,
        complimentary: !!entry.payload.complimentary,
    };
}

// Generic stuck-bill fix panel (see docs/FIX_PLAN.md's pending-sales-sheet
// fix) — for a 'permanent' failure that ISN'T a named missing product (the
// problemItems remap above handles that one), the cashier needs a way to
// correct the customer/items/discount themselves and immediately resubmit
// under the same client_uuid. Only one entry's panel open at a time, same
// convention as activeRemap/cancelingEntryId above.
const editingEntryId = ref(null);
const editForm = ref({ customerPhone: '', customerName: '', items: [] });
const editCustomerResults = ref([]);
let editCustomerSearchTimer = null;

function fixHintKey(entry) {
    return {
        needs_customer: 'offline.fixHintNeedsCustomer',
        insufficient_stock: 'offline.fixHintInsufficientStock',
        invalid_discount: 'offline.fixHintInvalidDiscount',
        generic: 'offline.fixHintGeneric',
    }[classifyOfflineFailure(entry.error)];
}

function startEdit(entry) {
    editingEntryId.value = entry.id;
    editForm.value = {
        customerPhone: entry.payload.customer_phone || '',
        customerName: entry.payload.customer_name || '',
        items: (entry.payload.items || []).map((i) => ({ ...i })),
    };
    editCustomerResults.value = [];
}
function closeEdit() {
    editingEntryId.value = null;
    editCustomerResults.value = [];
}
watch(() => editForm.value.customerName, (q) => {
    clearTimeout(editCustomerSearchTimer);
    if (!q || q.trim().length < 2 || editForm.value.customerPhone.trim()) {
        editCustomerResults.value = [];
        return;
    }
    editCustomerSearchTimer = setTimeout(async () => {
        try {
            const res = await fetch(route('app.customers.search') + '?q=' + encodeURIComponent(q.trim()));
            const data = await res.json();
            editCustomerResults.value = data.results || [];
        } catch {
            editCustomerResults.value = [];
        }
    }, 300);
});
function pickEditCustomer(c) {
    editForm.value.customerPhone = c.phone;
    editForm.value.customerName = c.name;
    editCustomerResults.value = [];
}
function removeEditItem(productId) {
    editForm.value.items = editForm.value.items.filter((i) => i.product_id !== productId);
}
function saveEdit(entry) {
    offlineSync.editEntry(entry.id, {
        customer_phone: editForm.value.customerPhone.trim(),
        customer_name: editForm.value.customerName.trim(),
        items: editForm.value.items,
    });
    closeEdit();
}
function markFullCashAndRetry(entry) {
    offlineSync.editEntry(entry.id, { payments: [{ method: 'cash', amount: billSummary(entry).approxTotal }] });
}
function removeDiscountAndRetry(entry) {
    offlineSync.editEntry(entry.id, { coupon_code: '', redeem_points: 0 });
}

const cancelingEntryId = ref(null);
const cancelReason = ref('');
function startCancel(entryId) {
    cancelingEntryId.value = entryId;
    cancelReason.value = '';
}
function confirmCancel() {
    offlineSync.cancelWithReason(cancelingEntryId.value, cancelReason.value);
    cancelingEntryId.value = null;
    cancelReason.value = '';
}

// "can this person discard this specific entry" (docs/FIX_PLAN.md Phase
// 12): anyone with the shop's return/void permission (the same one that
// already gates reversing a REAL synced sale) can discard any stuck
// offline entry; a cashier without it can only discard their OWN —
// queuedByUserId is local-only attribution (see offlineQueue.js), never
// server-validated, because this data never reached the server to begin
// with; this is a UI-level courtesy, not an enforceable security boundary.
function canDiscardEntry(entry) {
    return canDiscardQueuedEntry(entry, hasPerm('returns'), page.props.auth?.user?.id);
}

// Print/WhatsApp for a STILL-QUEUED (pending or failed) entry, reachable
// any time later from the pending-sales sheet — not just the one-shot
// moment right after checkout that Pos/Index.vue's own receipt sheet
// already covers. Builds the same display-only snapshot either way.
const printPreviewEntry = ref(null);
const printPreviewOpen = ref(false);
const printPreviewSale = computed(() => (printPreviewEntry.value ? buildOfflineSaleSnapshot(printPreviewEntry.value.payload) : null));
function openPrintPreview(entry) {
    printPreviewEntry.value = entry;
    printPreviewOpen.value = true;
}
function printPendingMemo() {
    window.print();
}
function sendPendingMemoWA() {
    if (!printPreviewSale.value) return;
    if (!offlineSync.isOnline.value) {
        toast(t('pos.whatsappNeedsInternet'));
        return;
    }
    window.open(whatsAppUrlFor(printPreviewSale.value, buildReceiptWhatsAppText(shop.value, printPreviewSale.value, t)), '_blank');
}

// Local→real invoice mapping (see useOfflineSync.js's trySync()) — loaded
// fresh each time the sheet opens, not kept live-reactive, since it only
// ever changes as a side effect of a sync this same session would already
// be refreshing the sheet for anyway.
const recentlySynced = ref([]);
// pendingSheetOpen lives in useOfflineSync.js (module-level) specifically
// so it can be opened from anywhere — this page's own banner, OR a
// "pending sales" button on Pos/Index.vue/Clothing/Pos.vue — a plain
// watch here (rather than a wrapper function every opener would need to
// remember to call) means the synced-map refresh happens no matter which
// one actually opened it.
watch(() => offlineSync.pendingSheetOpen.value, (open) => {
    if (open) offlineSync.getSyncedMap().then((map) => { recentlySynced.value = map; });
});
// "as of when" for the offline banner — a shop owner looking at possibly
// hours-old stock/prices while offline needs to know how stale it is, not
// just a bare "no internet" message
const lastOnlineText = computed(() => {
    if (!offlineSync.lastOnlineAt.value) return null;
    return new Date(offlineSync.lastOnlineAt.value).toLocaleTimeString(lang.value === 'bn' ? 'bn-BD' : 'en-US', { hour: '2-digit', minute: '2-digit' });
});
const impersonating = computed(() => page.props.impersonating);
function stopImpersonating() {
    router.post(route('admin.impersonate.stop'));
}
const shop = computed(() => page.props.shop);
// owner-only branch switcher — null (nothing rendered) for any shop with no
// sibling branches, or for a staff account (always fixed to one branch)
const branches = computed(() => page.props.branches);
function switchBranch(event) {
    const id = event.target.value;
    if (!id) return;
    router.post(route('app.branches.switch', id));
}
const platformLogoUrl = computed(() => page.props.platformLogoUrl);
const user = computed(() => page.props.auth?.user);
const { hasPerm, isOwner } = usePermissions();
const hasFeature = (key) => (page.props.features || []).includes(key);
// same signal Stock/Index.vue uses to swap "পণ্য" (product) for "খাবার/মেনু"
// (food/menu) wording on the Stock nav links — see that file's own comment.
// Deliberately the shop's actual business type (shop.business_type_slug,
// see Shop::isRestaurant()), NOT the restaurant_tables feature flag — a
// flag can be granted to a non-restaurant shop (e.g. the flagship demo,
// seeded with every feature to showcase the platform) without making it a
// restaurant. Using the flag here previously routed such a shop's "Sell"
// button to the Tables screen instead of the normal POS, breaking add-to-
// cart entirely for that shop's whole business type.
const isRestaurant = computed(() => shop.value?.business_type_slug === 'restaurant');
const { toast } = useToast();
const { t, lang } = useI18n();

// shop owners get no other warning before the subscription/trial expiry
// date actually locks them out (see CheckSubscriptionActive middleware) —
// this shows the countdown everywhere in the app once it's close, so it's
// never a surprise. Only the owner sees it (a cashier calling the shop
// owner about billing isn't their job); shown on every page since a shop
// owner might not visit Home for days.
const daysLeft = computed(() => {
    if (!shop.value?.subscription_expiry) return null;
    const expiry = new Date(shop.value.subscription_expiry);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    expiry.setHours(0, 0, 0, 0);
    return Math.round((expiry - today) / 86400000);
});
const showExpiryBanner = computed(() => isOwner.value && daysLeft.value !== null && daysLeft.value <= 7);

// entirely optional shift/cash-drawer tracking (see WorkPeriodController) —
// a shop that never opens one never sees any of this UI at all
const activeWorkPeriod = computed(() => page.props.activeWorkPeriod);
const now = ref(Date.now());
let clockTimer = null;
onMounted(() => { clockTimer = setInterval(() => { now.value = Date.now(); }, 30000); });
onBeforeUnmount(() => clearInterval(clockTimer));

/*
 * An expired login, said out loud, everywhere.
 *
 * Sessions last 12 hours. A shop opens the app in the morning and
 * leaves it open; the page never navigates, so it never gets redirected
 * to the login screen and everything LOOKS normal — while every save
 * comes back 419 and Inertia routes a 419 nowhere at all. Baby Park's
 * owner account spent an afternoon pressing "আর্টিকেল যোগ করুন" with
 * no article created and no error logged anywhere.
 *
 * The article form handles its own; this is every other screen — stock
 * edits, a sale, a stock-in — which would fail just as quietly.
 */
const sessionExpired = ref(false);
router.on('invalid', (event) => {
    if (event.detail?.response?.status !== 419) {
        return; // anything else keeps Inertia's own handling
    }

    event.preventDefault();
    sessionExpired.value = true;
    // leaves a server-side trace of WHICH request hit the dead session —
    // the "logged out again and again" report had none (Baby Park, 2026-11-24)
    const res = event.detail?.response;
    reportClientError(new Error('419 session expired'), 'inertia:' + (res?.config?.method || 'get') + ' ' + (res?.config?.url || location.pathname));
});
const workPeriodElapsed = computed(() => {
    if (!activeWorkPeriod.value) return '';
    const mins = Math.max(0, Math.floor((now.value - new Date(activeWorkPeriod.value.opened_at).getTime()) / 60000));
    // Reported bug: a 38-day-old shift showed as "920h 44m" — hours never
    // rolled into days (see docs/FIX_PLAN.md). Days are the normal unit
    // once a shift has run this long; hours/minutes still cover the
    // common same-day case exactly as before.
    const days = Math.floor(mins / 1440);
    const h = Math.floor((mins % 1440) / 60);
    const m = mins % 60;
    if (days > 0) return `${days}d ${h}h`;
    return h > 0 ? `${h}h ${m}m` : `${m}m`;
});
// 24+ hours open is almost certainly forgotten, not a genuinely long shift
// — same visual urgency the offline/expiry banners already use, never
// auto-closes it (cash reconciliation needs the owner to physically count
// the drawer, not something this app should ever guess at).
const workPeriodUrgent = computed(() => {
    if (!activeWorkPeriod.value) return false;
    const mins = (now.value - new Date(activeWorkPeriod.value.opened_at).getTime()) / 60000;
    return mins >= 1440;
});

// Failed-sync banner: shows the most recent failure's own reason (instead
// of just a bare count) so it's obvious at a glance whether this is a
// stale-session blip or something that genuinely needs fixing, and gets
// the same urgent (red) styling the offline/expiry banners already use
// once ANY failed entry has sat unresolved for a week — see
// docs/FIX_PLAN.md. Pure display; never auto-discards anything.
const latestFailedReason = computed(() => {
    const failed = offlineSync.queue.value.filter((s) => s.status === 'failed' || s.status === 'shop_mismatch');
    if (!failed.length) return null;
    return failed[failed.length - 1].error;
});
const oldestFailedDays = computed(() => {
    const failed = offlineSync.queue.value.filter((s) => s.status === 'failed' || s.status === 'shop_mismatch');
    if (!failed.length) return 0;
    const oldestQueuedAt = Math.min(...failed.map((s) => s.queuedAt));
    return Math.floor((now.value - oldestQueuedAt) / 86400000);
});
const failedBannerUrgent = computed(() => oldestFailedDays.value >= 7);

const closeShiftSheet = ref(false);
const closeShiftForm = useForm({ closing_cash: '' });
function submitCloseShift() {
    closeShiftForm.post(route('app.workPeriod.close', activeWorkPeriod.value.id), { onSuccess: () => { closeShiftSheet.value = false; closeShiftForm.reset(); } });
}
const expiryBannerText = computed(() => {
    const d = daysLeft.value;
    const plan = shop.value?.plan === 'trial' ? t('expiry.trialWord') : t('expiry.subWord');
    if (d < 0) return t('expiry.expired');
    if (d === 0) return `${plan} ${t('expiry.today')}`;
    return `${plan} ${t('expiry.soon', { d })}`;
});

watch(() => page.props.flash?.success, (msg) => { if (msg) toast(msg); });
watch(() => page.props.flash?.error, (msg) => { if (msg) toast(msg); });

// notification bell — payment-received confirmations and expiry reminders
// (see App\Notifications) show up here, shared on every request via
// HandleInertiaRequests so the unread badge is always current. This is a
// small dropdown anchored near the bell (not the big bottom Sheet used
// elsewhere) — a full-screen sheet was overkill for "you have 1 message".
const notifOpen = ref(false);
const unreadCount = computed(() => page.props.notifications?.unread_count || 0);
const notificationItems = computed(() => page.props.notifications?.items || []);

function toggleNotifications() {
    notifOpen.value = !notifOpen.value;
    // Opening the bell counts as "seen" — clear the badge right away instead
    // of making the user click each message (or a separate mark-all button)
    // just to get the "1" to go away.
    if (notifOpen.value) markAllRead();
}
function markNotificationRead(n) {
    if (n.read) return;
    router.post(route('app.notifications.read', n.id), {}, { preserveScroll: true });
}
function openNotificationWhatsapp(n) {
    window.open(n.whatsapp_url, '_blank');
}
function markAllRead() {
    if (!unreadCount.value) return;
    router.post(route('app.notifications.readAll'), {}, { preserveScroll: true });
}

function logout() {
    if (!confirm(t('common.logoutConfirm'))) return;
    router.post(route('app.logout'));
}

// language toggle, reachable from every page now (not just the "আরো" page)
// — a simple switch since there are only two languages: the button always
// shows the *other* language, tap to switch to it. Mirrored to localStorage
// so /login (no user yet) still remembers the last choice on this browser.
function setLang(value) {
    localStorage.setItem('zaylotix_lang', value);
    router.patch(route('app.settings.lang'), { lang: value }, { preserveScroll: true });
}
function toggleLang() {
    setLang(lang.value === 'bn' ? 'en' : 'bn');
}

function goBack() {
    window.history.back();
}

// Grouped nav for the desktop sidebar + the "আরো" page sheet-opening
// helpers below — shared with Home.vue's Quick Actions grid via
// useNavItems(), so the two surfaces can never drift to different
// routes/gates for the same destination.
const { navGroups: sidebarGroups, mobileSellHref, mobileSellActive } = useNavItems(props.active);

// Missing feature (see docs/FIX_PLAN.md Phase 8): the mobile bottom nav's
// two flexible slots (between the always-fixed Home/Sell/More) were
// hardcoded to Stock + Due for every shop regardless of business type.
// Reuses the exact same item definitions (href/icon/show) already computed
// for the desktop sidebar — never a second, separately-maintained list —
// restricted to a curated subset sensible as a one-tap bottom-nav
// destination (kept in sync with SettingController::updateMobileNav()'s
// own whitelist). Falls back to Shop::MOBILE_NAV_DEFAULT (['stock','due'])
// when unset, and silently skips a saved key that no longer resolves to
// anything visible (e.g. a feature since turned off) rather than rendering
// a dead tab.
const MOBILE_NAV_CANDIDATE_KEYS = ['stock', 'due', 'sales', 'customerList', 'reports', 'quotations', 'purchaseHistory', 'suppliers', 'promotions', 'accounts', 'expenses', 'onlineOrders', 'channels', 'couriers', 'ads', 'onlineProfit'];
const mobileNavCandidates = computed(() => sidebarGroups.value.flatMap((g) => g.items).filter((i) => MOBILE_NAV_CANDIDATE_KEYS.includes(i.key)));
// New Valance (shoe_quick) only: stock is bought at the head office, so a counter's bottom bar has no Stock tab (its second tab is the sales list instead)
const shoeCounter = computed(() => shoeQuick.value && !!shop.value?.parent_shop_id);
// ...and the app shows THE SHOP'S OWN name, not the platform's (the head office is the first entry of the owner's branch list)
const shoeBrand = computed(() => (shoeQuick.value ? (branches.value?.[0]?.name || shop.value?.name || '') : ''));
// New Valance (shoe_quick) only: the laptop sidebar leads with the shop's own everyday jobs (the same list the dashboard shows as cards — useShoeNav),
// followed by the head office's purchase/damage/count entries and the usual Accounts + Settings groups; the generic selling/inventory items this shop never
// uses (units, price update, promotions …) are left out. Any other shop gets exactly the list it always had.
const { groups: shoeGroups } = useShoeNav();
const SHOE_HEAD_OFFICE_EXTRAS = ['purchase', 'purchaseHistory', 'suppliers', 'damage', 'count'];
const sidebarList = computed(() => {
    if (!shoeQuick.value) return sidebarGroups.value;
    const curated = shoeGroups.value.map((g) => ({ label: g.label, items: g.items.map((x) => ({ key: x.key, label: x.label, href: x.href, icon: x.side, on: x.on, show: true })) }));
    if (!shoeCounter.value) {
        const extras = sidebarGroups.value.flatMap((g) => g.items).filter((i) => SHOE_HEAD_OFFICE_EXTRAS.includes(i.key) && i.show);
        const stockGroup = curated.find((g) => g.items.some((i) => ['stock', 'add', 'label'].includes(i.key)));
        if (stockGroup) stockGroup.items.push(...extras);
        else if (extras.length) curated.push({ label: t('shoe.nav.stock'), items: extras });
    }
    const keepAsIs = sidebarGroups.value.filter((g) => !g.items.some((i) => ['sell', 'stock'].includes(i.key)));

    return [...curated, ...keepAsIs];
});
// Roxie (feature mobile_drawer): a menu button in the phone header slides every option in from the side — the very list the laptop sidebar
// shows, from the same sidebarList, so it can never drift. Closes on a page change, on the dark area, or on Esc. Off for every other shop.
const mobileDrawerEnabled = computed(() => hasFeature('mobile_drawer'));
const drawerOpen = ref(false);
router.on('navigate', () => { drawerOpen.value = false; });
function onDrawerKey(e) { if (e.key === 'Escape') drawerOpen.value = false; }
watch(drawerOpen, (open) => {
    document.body.style.overflow = open ? 'hidden' : '';
    if (open) window.addEventListener('keydown', onDrawerKey); else window.removeEventListener('keydown', onDrawerKey);
});
onBeforeUnmount(() => { window.removeEventListener('keydown', onDrawerKey); document.body.style.overflow = ''; });
const mobileNavSlots = computed(() => {
    const picked = shoeCounter.value ? ['sales', 'due'] : (shop.value?.mobile_nav_items || ['stock', 'due']);
    return picked
        .map((key) => mobileNavCandidates.value.find((i) => i.key === key))
        .filter((i) => i && i.show)
        // navLabel (set on a handful of items above, see their own comment)
        // is a short, bottom-nav-specific label — falls back to the item's
        // normal sidebar label when no shorter variant was defined.
        .map((i) => ({ ...i, label: i.navLabel || i.label }));
});
</script>

<template>
    <div class="lg:flex lg:min-h-screen lg:bg-[var(--bg2)]" :class="{ 'theme-newvalance': shoeQuick }">
        <!-- desktop sidebar (web view) — hidden on phone/APK widths, where the
             bottom tab bar below is used instead -->
        <aside class="zx-side hidden lg:flex lg:flex-col lg:w-64 lg:shrink-0 lg:sticky lg:top-0 lg:h-screen">
            <Link :href="route('app.home')" :aria-label="t('nav.home')" class="p-5 border-b zx-side-sep flex items-center gap-2" style="color:inherit;text-decoration:none" data-test="home-side">
                <!-- a shop's own uploaded logo (More → logo) takes priority here
                     over the platform's own brand mark — this header is the one
                     place a shop is "branded" in daily use, unlike receipts/
                     labels which always show the shop's logo regardless -->
                <img v-if="shop?.logo_url" :src="shop.logo_url" class="w-[34px] h-[34px] object-contain rounded-lg shrink-0">
                <span v-else-if="shoeQuick" class="vm-side-monogram" aria-hidden="true">{{ (shoeBrand || '?').trim().charAt(0).toUpperCase() }}</span>
                <img v-else-if="platformLogoUrl" :src="platformLogoUrl" class="w-[34px] h-[34px] object-contain rounded-lg shrink-0">
                <ZaylotixMark v-else :size="34" />
                <div>
                    <div class="font-extrabold text-base leading-tight zx-side-brand">{{ brandTitle }}</div>
                    <div class="text-[12px] zx-side-dim leading-tight" v-if="shop && !shoeNameOnce">{{ shop.name }}</div>
                </div>
            </Link>

            <div v-if="branches" class="px-3 pt-3">
                <select :value="shop?.id" style="font-size:12.5px;margin:0" @change="switchBranch">
                    <option v-for="b in branches" :key="b.id" :value="b.id">🏬 {{ b.name }}{{ b.area ? ' — ' + b.area : '' }}</option>
                </select>
            </div>

            <nav class="flex-1 p-3 space-y-3 overflow-y-auto">
                <Link
                    :href="route('app.home')"
                    class="nav-item flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium"
                    :class="active === 'home' ? 'nav-item-on' : 'zx-side-item'"
                >
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.home"></svg> {{ t('nav.home') }}
                </Link>

                <div v-for="group in sidebarList" :key="group.label">
                    <template v-if="group.items.some(i => i.show)">
                        <div class="px-3 pt-1 pb-1 text-[12px] font-bold uppercase tracking-wide zx-side-label">{{ group.label }}</div>
                        <Link
                            v-for="item in group.items.filter(i => i.show)" :key="item.key"
                            :href="item.href"
                            class="nav-item flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium"
                            :class="item.on ? 'nav-item-on' : 'zx-side-item'"
                        >
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS[item.icon]"></svg> {{ item.label }}
                        </Link>
                    </template>
                </div>
            </nav>

            <div class="p-3 border-t zx-side-sep space-y-1">
                <button v-if="isOwner" class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium zx-side-item" @click="toggleNotifications">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.bell"></svg> {{ t('notif.title') }}
                    <span v-if="unreadCount" class="ml-auto min-w-[18px] h-[18px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center">{{ unreadCount }}</span>
                </button>
                <button class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium zx-side-item" @click="toggleLang">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.globe"></svg> {{ lang === 'bn' ? 'English' : 'বাংলা' }}
                </button>
                <button class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium zx-side-danger" @click="logout">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.logout"></svg> {{ t('common.logout') }}
                </button>
            </div>

            <div v-if="!shoeQuick || shop?.support_contact_name || shop?.support_contact_phone" class="p-4 border-t zx-side-sep text-center text-[12px] zx-side-dim">
                <template v-if="!shoeQuick">A <a href="https://zaylotix.com/" target="_blank" class="font-semibold zx-side-brand">Zaylotix</a> product</template>
                <template v-if="shop?.support_contact_name || shop?.support_contact_phone"><br v-if="!shoeQuick">
                    {{ t('more.supportContact') }}:
                    <span v-if="shop?.support_contact_name" class="font-semibold zx-side-item">{{ shop.support_contact_name }}</span>
                    <a v-if="shop?.support_contact_phone" :href="'tel:' + shop.support_contact_phone" class="font-semibold zx-side-item">{{ shop.support_contact_phone }}</a>
                </template>
            </div>
        </aside>

        <!-- the mobile/APK phone-frame UI — full width on phone, centered
             alongside the sidebar on desktop -->
        <div class="lg:flex-1 lg:flex lg:justify-center lg:py-6">
            <div id="phone">
                <div v-if="!shoeQuick && !dolceTheme" class="brandbar lg:hidden">
                    A <a href="https://zaylotix.com/" target="_blank" rel="noopener">Zaylotix →</a> product
                    <template v-if="shop?.support_contact_name">&nbsp;•&nbsp; {{ shop.support_contact_name }}</template>
                    <template v-if="shop?.support_contact_phone">&nbsp;•&nbsp; <a :href="'tel:' + shop.support_contact_phone">{{ shop.support_contact_phone }}</a></template>
                </div>

                <div id="top" class="lg:hidden">
                    <!-- see the desktop sidebar's matching comment above — same priority order.
                         Compacted (Phase 8, see docs/FIX_PLAN.md): smaller logo, and the logout
                         button dropped its text label to match the bell/lang icon-only circles —
                         together these free up noticeably more width for the shop name/branch
                         picker next to them on a narrow phone. -->
                    <button v-if="mobileDrawerEnabled" type="button" class="topbtn" style="margin-right:8px" data-test="drawer-open" :aria-label="t('nav.menu')" @click="drawerOpen = true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" style="width:18px;height:18px"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
                    </button>
                    <Link :href="route('app.home')" :aria-label="t('nav.home')" style="display:flex;flex:0 0 auto;color:inherit;text-decoration:none" data-test="home-logo">
                        <img v-if="shop?.logo_url" :src="shop.logo_url" style="width:32px;height:32px;object-fit:contain;border-radius:var(--radius-sm);flex:0 0 auto">
                        <span v-else-if="shoeQuick" class="vm-monogram" aria-hidden="true">{{ (shoeBrand || '?').trim().charAt(0).toUpperCase() }}</span>
                        <img v-else-if="platformLogoUrl" :src="platformLogoUrl" style="width:32px;height:32px;object-fit:contain;border-radius:var(--radius-sm);flex:0 0 auto">
                        <ZaylotixMark v-else :size="32" />
                    </Link>
                    <div class="btitle">
                        <b style="font-size:15.5px;display:block;line-height:1.15"><Link :href="route('app.home')" style="color:inherit;text-decoration:none" data-test="home-name">{{ brandTitle }}</Link></b>
                        <span style="font-size:11px" class="btitle-sub" v-if="shop && !branches && !shoeNameOnce"><Link :href="route('app.home')" style="color:inherit;text-decoration:none">{{ shop.name }} • {{ shop.area }}</Link></span>
                        <select v-if="branches" :value="shop?.id" style="font-size:11px;margin:2px 0 0;padding:2px 6px;height:auto" @change="switchBranch">
                            <option v-for="b in branches" :key="b.id" :value="b.id">🏬 {{ b.name }}{{ b.area ? ' — ' + b.area : '' }}</option>
                        </select>
                    </div>
                    <!-- New Valance only: the day / night switch sits in the header of every screen of the shop -->
                    <button v-if="shoeQuick" type="button" class="topbtn" style="margin-left:auto" data-test="shoe-mode" :aria-label="shoeMode === 'dark' ? t('shoe.home.day') : t('shoe.home.night')" @click="toggleShoeMode">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px"><template v-if="shoeMode === 'dark'"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></template><path v-else d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
                    </button>
                    <button
                        v-if="isOwner"
                        class="topbtn"
                        :style="`${shoeQuick ? 'margin-left:6px' : 'margin-left:auto'};position:relative;font-size:16px`"
                        @click="toggleNotifications"
                    >
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px" v-html="ICONS.bell"></svg>
                        <span v-if="unreadCount" style="position:absolute;top:-3px;right:-3px;min-width:16px;height:16px;padding:0 3px;border-radius:9px;background:var(--rose);color:#fff;font-size:9px;font-weight:800;display:flex;align-items:center;justify-content:center">{{ unreadCount }}</span>
                    </button>
                    <button
                        class="topbtn"
                        :style="`${isOwner || shoeQuick ? 'margin-left:6px' : 'margin-left:auto'};font-size:12.5px`"
                        :title="lang === 'bn' ? 'English' : 'বাংলা'"
                        @click="toggleLang"
                    >
                        {{ lang === 'bn' ? 'EN' : 'বাং' }}
                    </button>
                    <button
                        class="langbtn topbtn"
                        style="margin-left:6px"
                        :title="t('common.logout')"
                        @click="logout"
                    >
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px" v-html="ICONS.logout"></svg>
                    </button>
                </div>

                <div id="view">
                    <button v-if="impersonating" class="expiry-banner urgent" style="width:100%;text-align:left;cursor:pointer" @click="stopImpersonating">
                        🕵 {{ t('impersonate.banner', { admin: impersonating.adminName || 'Admin' }) }}
                    </button>
                    <div v-if="!offlineSync.isOnline.value" class="expiry-banner urgent">
                        📴 {{ t('offline.banner') }}
                        <span v-if="lastOnlineText">{{ t('offline.lastSyncedAt', { time: lastOnlineText }) }}</span>
                    </div>
                    <div v-if="versionCheck.newVersionAvailable.value && !versionCheck.dismissed.value" class="expiry-banner" style="display:flex;align-items:center;justify-content:space-between;gap:8px">
                        <span>⬆ {{ t('version.newBuild') }}</span>
                        <span style="display:flex;gap:6px">
                            <button type="button" class="btn sm" style="width:auto;padding:4px 12px" @click="reloadForNewVersion">{{ t('version.refresh') }}</button>
                            <button type="button" class="btn sm ghost" style="width:auto;padding:4px 10px" @click="versionCheck.dismissed.value = true">✕</button>
                        </span>
                    </div>
                    <!-- Last-chance countdown before 'auto' mode actually
                         sends anything (docs/FIX_PLAN.md Phase 12) — shown
                         only in auto mode (maybeAutoSync() never starts it
                         in review mode at all), separate from the plain
                         pending/failed banner below. -->
                    <div v-if="offlineSync.autoSyncCountdown.value !== null" class="expiry-banner" style="display:flex;align-items:center;justify-content:space-between;gap:8px">
                        <span>⏳ {{ t('offline.autoSyncCountdown', { n: offlineSync.pendingCount.value, s: offlineSync.autoSyncCountdown.value }) }}</span>
                        <button type="button" class="btn sm ghost" style="width:auto;padding:4px 12px" @click="offlineSync.cancelAutoSync">{{ t('offline.stopSync') }}</button>
                    </div>
                    <button v-if="offlineSync.pendingCount.value || offlineSync.failedCount.value" class="expiry-banner" :class="{ urgent: failedBannerUrgent }" style="width:100%;text-align:left;cursor:pointer" @click="offlineSync.pendingSheetOpen.value = true">
                        <template v-if="offlineSync.failedCount.value">
                            ⚠ {{ t('offline.failedCount', { n: offlineSync.failedCount.value }) }}<span v-if="latestFailedReason" style="display:block;font-size:11.5px;font-weight:400;opacity:.85">{{ latestFailedReason }}</span>
                            <span v-if="failedBannerUrgent" style="display:block;font-size:11.5px;font-weight:700">{{ t('offline.stuckLong', { n: oldestFailedDays }) }}</span>
                        </template>
                        <template v-else>🔄 {{ t('offline.pendingCount', { n: offlineSync.pendingCount.value }) }}</template>
                    </button>
                    <div v-if="showExpiryBanner" class="expiry-banner" :class="{ urgent: daysLeft <= 1 }">
                        ⏰ {{ expiryBannerText }} <a href="tel:01979894356">01979894356</a>
                    </div>
                    <button v-if="activeWorkPeriod" class="expiry-banner" :class="{ urgent: workPeriodUrgent }" style="width:100%;text-align:left;cursor:pointer" @click="closeShiftSheet = true">
                        🕒 {{ t('workPeriod.running', { time: workPeriodElapsed }) }}
                    </button>
                    <button v-if="active !== 'home'" class="backbtn" @click="goBack">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M15 19l-7-7 7-7" /></svg>
                        {{ t('common.back') }}
                    </button>
                    <slot />
                </div>

                <nav id="nav" class="lg:hidden">
                    <Link :href="route('app.home')" class="tab" :class="{ on: active === 'home' }">
                        <svg viewBox="0 0 24 24"><path d="M3 10.5 12 3l9 7.5" /><path d="M5 9.5V21h14V9.5" /></svg>
                        <span>{{ t('nav.home') }}</span>
                    </Link>
                    <Link v-if="mobileNavSlots[0]" :href="mobileNavSlots[0].href" class="tab" :class="{ on: mobileNavSlots[0].on }">
                        <svg viewBox="0 0 24 24" v-html="ICONS[mobileNavSlots[0].icon]"></svg>
                        <span>{{ mobileNavSlots[0].label }}</span>
                    </Link>
                    <Link v-if="hasPerm('pos') && !shop?.is_warehouse && !shop?.is_head_office" :href="mobileSellHref" class="tab sell" :class="{ on: mobileSellActive }">
                        <span class="fab"><svg viewBox="0 0 24 24"><path d="M4 7V5a1 1 0 0 1 1-1h2M4 17v2a1 1 0 0 0 1 1h2M20 7V5a1 1 0 0 0-1-1h-2M20 17v2a1 1 0 0 1-1 1h-2M4 12h16" /></svg></span>
                        <span>{{ t('nav.sell') }}</span>
                    </Link>
                    <Link v-if="mobileNavSlots[1]" :href="mobileNavSlots[1].href" class="tab" :class="{ on: mobileNavSlots[1].on }">
                        <svg viewBox="0 0 24 24" v-html="ICONS[mobileNavSlots[1].icon]"></svg>
                        <span>{{ mobileNavSlots[1].label }}</span>
                    </Link>
                    <Link :href="route('app.more')" class="tab" :class="{ on: active === 'more' }">
                        <svg viewBox="0 0 24 24"><circle cx="12" cy="6" r="1.6" /><circle cx="12" cy="12" r="1.6" /><circle cx="12" cy="18" r="1.6" /></svg>
                        <span>{{ t('nav.more') }}</span>
                    </Link>
                </nav>
            </div>
        </div>
    </div>

    <!-- phone side menu (feature mobile_drawer) -->
    <template v-if="mobileDrawerEnabled && drawerOpen">
        <div class="zx-drawer-scrim lg:hidden" data-test="drawer-scrim" @click="drawerOpen = false"></div>
        <aside class="zx-side zx-drawer lg:hidden" data-test="drawer" role="dialog" :aria-label="t('nav.menu')">
            <div class="p-4 border-b zx-side-sep flex items-center gap-2">
                <Link :href="route('app.home')" :aria-label="t('nav.home')" style="display:flex;flex:0 0 auto;color:inherit;text-decoration:none">
                    <img v-if="shop?.logo_url" :src="shop.logo_url" class="w-[34px] h-[34px] object-contain rounded-lg shrink-0">
                    <ZaylotixMark v-else :size="34" />
                </Link>
                <div style="min-width:0;flex:1">
                    <div class="font-extrabold text-base leading-tight zx-side-brand"><Link :href="route('app.home')" style="color:inherit;text-decoration:none">{{ shoeQuick ? shoeBrand : (shop?.name || 'Zaylotix POS') }}</Link></div>
                    <div class="text-[12px] zx-side-dim leading-tight" v-if="shop && !shoeQuick">{{ [shop.area, user?.name].filter(Boolean).join(' • ') }}</div>
                </div>
                <button type="button" class="zx-drawer-x" data-test="drawer-close" :aria-label="t('nav.menuClose')" @click="drawerOpen = false">✕</button>
            </div>
            <div v-if="branches" class="px-3 pt-3">
                <select :value="shop?.id" style="font-size:12.5px;margin:0" @change="switchBranch">
                    <option v-for="b in branches" :key="b.id" :value="b.id">🏬 {{ b.name }}{{ b.area ? ' — ' + b.area : '' }}</option>
                </select>
            </div>
            <nav class="flex-1 p-3 space-y-3 overflow-y-auto">
                <Link :href="route('app.home')" class="nav-item flex items-center gap-3 px-3 py-3 rounded-lg text-sm font-medium" :class="active === 'home' ? 'nav-item-on' : 'zx-side-item'">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.home"></svg> {{ t('nav.home') }}
                </Link>
                <div v-for="group in sidebarList" :key="group.label">
                    <template v-if="group.items.some(i => i.show)">
                        <div class="px-3 pt-1 pb-1 text-[12px] font-bold uppercase tracking-wide zx-side-label">{{ group.label }}</div>
                        <Link v-for="item in group.items.filter(i => i.show)" :key="item.key" :href="item.href" class="nav-item flex items-center gap-3 px-3 py-3 rounded-lg text-sm font-medium" :class="item.on ? 'nav-item-on' : 'zx-side-item'" :data-test="'drawer-' + item.key">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS[item.icon]"></svg> {{ item.label }}
                        </Link>
                    </template>
                </div>
            </nav>
            <div class="p-3 border-t zx-side-sep space-y-1">
                <button class="w-full flex items-center gap-3 px-3 py-3 rounded-lg text-sm font-medium zx-side-item" @click="toggleLang">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.globe"></svg> {{ lang === 'bn' ? 'English' : 'বাংলা' }}
                </button>
                <button class="w-full flex items-center gap-3 px-3 py-3 rounded-lg text-sm font-medium zx-side-danger" @click="logout">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 shrink-0" v-html="ICONS.logout"></svg> {{ t('common.logout') }}
                </button>
            </div>
        </aside>
    </template>

    <template v-if="notifOpen">
        <div class="notif-scrim" @click="notifOpen = false"></div>
        <div class="notif-dropdown">
            <div class="notif-head">
                <b>🔔 {{ t('notif.title') }}</b>
                <button v-if="unreadCount" class="notif-markall" @click="markAllRead">{{ t('notif.markAll') }}</button>
            </div>
            <div v-if="notificationItems.length" class="notif-list">
                <div
                    v-for="n in notificationItems" :key="n.id"
                    class="notif-item" :class="{ unread: !n.read }"
                    @click="markNotificationRead(n)"
                >
                    <b>{{ n.title }}</b>
                    <span style="white-space:pre-line">{{ n.message }}</span>
                    <span class="notif-time">{{ n.created_at }}</span>
                    <button v-if="n.whatsapp_url" type="button" class="btn wa sm" style="margin-top:6px" @click.stop="openNotificationWhatsapp(n)">
                        💬 {{ t('notif.sendWhatsapp') }}
                    </button>
                </div>
            </div>
            <div v-else class="notif-empty">🔔 {{ t('notif.empty') }}</div>
        </div>
    </template>

    <Sheet v-model="offlineSync.pendingSheetOpen.value" :title="t('offline.pendingSalesTitle')">
        <div v-if="shop?.offline_sync_mode === 'review'" style="font-size:12.5px;color:var(--mut);margin-bottom:10px">ℹ {{ t('offline.reviewModeHint') }}</div>
        <div v-if="!offlineSync.queue.value.length" class="empty"><div class="big">✅</div>{{ t('offline.nothingPending') }}</div>
        <button v-if="offlineSync.queue.value.length" class="btn sm" style="width:100%;margin-bottom:10px" :disabled="offlineSync.syncing.value" @click="offlineSync.syncAll()">
            {{ offlineSync.syncing.value ? '...' : t('offline.syncAll') }}
        </button>
        <div v-for="entry in offlineSync.queue.value" :key="entry.id" class="card" style="margin-bottom:10px">
            <div class="row" style="cursor:default;padding:0 0 8px">
                <div class="ava pill" :class="entry.status === 'pending' ? 'sky' : 'rose'" style="border-radius:12px;padding:0;width:42px;height:42px;font-size:18px">{{ entry.status === 'pending' ? '🔄' : '⚠' }}</div>
                <div class="mid">
                    <b>{{ t('offline.saleQueuedAt', { time: new Date(entry.queuedAt).toLocaleString() }) }}{{ entry.queuedByUserName ? t('offline.queuedBy', { name: entry.queuedByUserName }) : '' }}</b>
                    <span v-if="entry.error">{{ entry.error }}</span>
                    <span v-else>{{ t('offline.waitingToSync') }}</span>
                </div>
            </div>

            <!-- Full read-only bill breakdown — see billSummary()'s own
                 comment for why this exists: a bare product name isn't
                 enough to decide what to do with a stuck sale. -->
            <div v-if="entry.payload?.items?.length" style="padding:8px 0;border-top:1px solid var(--line)">
                <div v-for="item in billSummary(entry).items" :key="item.product_id" class="row" style="cursor:default;padding:4px 0" :style="item.isProblem ? 'background:var(--roseSoft);border-radius:8px' : ''">
                    <div class="mid">
                        <b>{{ item.isProblem ? '❓ ' : '' }}{{ item.product_name || t('offline.unknownProduct') }}<span v-if="item.variant_label"> ({{ item.variant_label }})</span></b>
                        <span>{{ item.qty }}{{ item.unit_label ? ' ' + item.unit_label : '' }} × {{ item.unit_price != null ? '৳' + item.unit_price : '—' }}<template v-if="item.discount"> − ৳{{ item.discount }} {{ t('offline.discountAbbrev') }}</template></span>
                    </div>
                    <div class="end">{{ item.lineTotal != null ? '৳' + item.lineTotal.toFixed(2) : '—' }}</div>
                </div>

                <div class="row" style="cursor:default;padding:6px 0;border-top:1px dashed var(--line2)">
                    <div class="mid">
                        <b>{{ t('offline.approxTotal') }}</b>
                        <span v-if="billSummary(entry).hasUnknownPrice">{{ t('offline.priceUnknownHint') }}</span>
                        <span v-else-if="billSummary(entry).complimentary">{{ t('offline.complimentarySale') }}</span>
                        <span v-else-if="billSummary(entry).payments.length">{{ billSummary(entry).payments.map(p => `${p.method}: ৳${p.amount}`).join(', ') }}</span>
                        <span v-else>{{ t('offline.fullyDue') }}{{ billSummary(entry).customerName ? ' — ' + billSummary(entry).customerName : '' }}{{ billSummary(entry).customerPhone ? ' (' + billSummary(entry).customerPhone + ')' : '' }}</span>
                    </div>
                    <div class="end"><b>৳{{ billSummary(entry).approxTotal.toFixed(2) }}</b></div>
                </div>
                <div v-if="!billSummary(entry).complimentary && billSummary(entry).approxDue > 0 && !billSummary(entry).hasUnknownPrice" style="font-size:12.5px;color:var(--rose);padding:2px 0 0">
                    {{ t('offline.approxDue') }}: ৳{{ billSummary(entry).approxDue.toFixed(2) }}
                </div>
            </div>

            <!-- Permanent failure WITH named problem items — fix each one
                 in place (never discard the rest of the bill over it). -->
            <template v-if="entry.status === 'failed' && entry.failureKind === 'permanent' && entry.problemItems?.length">
                <div v-for="item in entry.problemItems" :key="item.product_id" style="padding:8px 0;border-top:1px solid var(--line)">
                    <div style="font-size:13px;margin-bottom:6px">❓ {{ item.product_name || t('offline.unknownProduct') }}</div>
                    <template v-if="activeRemap?.entryId === entry.id && activeRemap?.productId === item.product_id">
                        <input v-model="remapQuery" :placeholder="t('offline.searchProduct')" style="margin-bottom:6px">
                        <div v-for="r in remapResults" :key="r.id" class="row" style="cursor:pointer;padding:6px 0" @click="pickRemapResult(r)">
                            <div class="mid"><b>{{ r.name }}</b><span>৳{{ r.price }} · {{ t('offline.stockAbbrev') }}: {{ r.stock }}</span></div>
                        </div>
                        <button class="btn sm ghost" style="width:100%" @click="closeRemap">{{ t('common.cancel') }}</button>
                    </template>
                    <div v-else class="btnrow">
                        <button class="btn sm ghost" style="flex:1" @click="openRemap(entry.id, item.product_id)">{{ t('offline.matchAnother') }}</button>
                        <button class="btn sm ghost" style="flex:1" @click="offlineSync.dropItem(entry.id, item.product_id)">{{ t('offline.dropItem') }}</button>
                    </div>
                </div>
            </template>

            <!-- Generic stuck-bill fix (see docs/FIX_PLAN.md) — for a
                 failure that ISN'T a named missing product (due needs a
                 customer, bad coupon, insufficient stock with no specific
                 problemItems — the block above handles that one case).
                 Available for any failed entry, even one that ALSO has
                 problemItems, since a bill can have more than one issue. -->
            <template v-if="entry.status === 'failed' && entry.failureKind === 'permanent' && editingEntryId !== entry.id">
                <div class="btnrow" style="margin-top:8px">
                    <button class="btn sm ghost" style="flex:1" @click="startEdit(entry)">{{ t('offline.fixBill') }}</button>
                </div>
            </template>
            <template v-else-if="editingEntryId === entry.id">
                <div style="padding-top:8px;border-top:1px solid var(--line)">
                    <div style="font-size:12.5px;color:var(--mut);margin-bottom:8px">{{ t(fixHintKey(entry)) }}</div>

                    <div class="btnrow" style="margin-bottom:8px">
                        <button class="btn sm ghost" style="flex:1" @click="markFullCashAndRetry(entry)">{{ t('offline.markFullCash') }}</button>
                        <button v-if="entry.payload.coupon_code || entry.payload.redeem_points" class="btn sm ghost" style="flex:1" @click="removeDiscountAndRetry(entry)">{{ t('offline.removeDiscount') }}</button>
                    </div>

                    <div class="field">
                        <label>{{ t('pos.mobileLabel') }}</label>
                        <input v-model="editForm.customerPhone" inputmode="tel" placeholder="01XXXXXXXXX">
                    </div>
                    <div class="field">
                        <label>{{ t('pos.customerName') }}</label>
                        <input v-model="editForm.customerName" :placeholder="t('offline.searchCustomerByName')">
                        <div v-for="c in editCustomerResults" :key="c.id" class="row" style="cursor:pointer;padding:6px 0" @click="pickEditCustomer(c)">
                            <div class="mid"><b>{{ c.name }}</b><span>{{ c.phone }}</span></div>
                        </div>
                    </div>

                    <div v-for="item in editForm.items" :key="item.product_id" class="row" style="cursor:default;padding:4px 0">
                        <div class="mid"><b>{{ item.product_name || t('offline.unknownProduct') }}</b></div>
                        <input v-model.number="item.qty" type="number" min="0.001" step="0.001" style="width:64px;margin:0;text-align:center">
                        <button class="btn sm rose" style="width:auto;padding:0 10px" @click="removeEditItem(item.product_id)">✕</button>
                    </div>

                    <div class="btnrow" style="margin-top:8px">
                        <button class="btn sm" style="flex:1" @click="saveEdit(entry)">{{ t('offline.saveAndRetry') }}</button>
                        <button class="btn sm ghost" style="flex:1" @click="closeEdit">{{ t('common.cancel') }}</button>
                    </div>
                </div>
            </template>

            <div v-if="cancelingEntryId === entry.id" style="padding-top:8px;border-top:1px solid var(--line)">
                <input v-model="cancelReason" :placeholder="t('offline.cancelReasonPlaceholder')" style="margin-bottom:6px">
                <div class="btnrow">
                    <button class="btn sm rose" style="flex:1" @click="confirmCancel">{{ t('offline.confirmCancel') }}</button>
                    <button class="btn sm ghost" style="flex:1" @click="cancelingEntryId = null">{{ t('common.cancel') }}</button>
                </div>
            </div>
            <template v-else>
                <div v-if="entry.payload?.items?.length" class="btnrow" style="margin-top:8px">
                    <button class="btn sm ghost" style="flex:1" @click="openPrintPreview(entry)">{{ t('pos.print') }}</button>
                    <button class="btn sm ghost" style="flex:1" @click="openPrintPreview(entry); sendPendingMemoWA()">💬 WhatsApp</button>
                </div>
                <div class="btnrow" style="margin-top:8px">
                    <!-- failureKind !== 'permanent' (not just === 'transient') deliberately
                         also covers a legacy entry queued before this fix existed — it has
                         no failureKind at all yet, so it still deserves a plain retry that
                         re-attempts against the current (fixed) server logic, rather than
                         only ever offering "cancel" for something that might now succeed. -->
                    <button v-if="entry.status === 'pending'" class="btn sm" style="flex:1" @click="offlineSync.trySync()">{{ t('offline.syncNow') }}</button>
                    <button v-else-if="entry.status === 'shop_mismatch' || entry.failureKind !== 'permanent'" class="btn sm" style="flex:1" @click="offlineSync.retry(entry.id)">{{ t('offline.retryAll') }}</button>
                    <button v-if="canDiscardEntry(entry)" class="btn sm ghost" style="flex:1" @click="startCancel(entry.id)">{{ t('offline.cancelThisSale') }}</button>
                    <div v-else style="flex:1;font-size:11.5px;color:var(--dim);align-self:center;text-align:center">{{ t('offline.notYourSale') }}</div>
                </div>
            </template>
        </div>

        <template v-if="recentlySynced.length">
            <div class="sechead"><h2>{{ t('offline.recentlySynced') }}</h2></div>
            <div style="font-size:11.5px;color:var(--dim);margin-bottom:6px">{{ t('offline.recentlySyncedHint') }}</div>
            <div v-for="m in recentlySynced" :key="m.localInvoice" class="row" style="cursor:default">
                <div class="mid"><b>{{ m.localInvoice }} → {{ m.realInvoice }}</b><span>{{ new Date(m.syncedAt).toLocaleString() }}</span></div>
            </div>
        </template>
    </Sheet>

    <Sheet v-model="printPreviewOpen" :title="t('offline.receiptPreviewTitle')">
        <template v-if="printPreviewSale">
            <div id="printable-memo" :class="'paper-' + (shop?.memo_settings?.paper_width || '58mm').replace('mm', '')">
                <ReceiptMemo :shop="shop" :sale="printPreviewSale" :platform-logo-url="page.props.platformLogoUrl" id-suffix="-pending" />
            </div>
            <div class="no-print btnrow" style="margin-top:16px">
                <button class="btn wa" style="flex:1" @click="sendPendingMemoWA">💬 WhatsApp</button>
                <button class="btn ghost" style="flex:1" @click="printPendingMemo">{{ t('pos.print') }}</button>
            </div>
        </template>
    </Sheet>

    <Sheet v-model="closeShiftSheet" :title="t('workPeriod.closeTitle')">
        <div v-if="activeWorkPeriod" style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('workPeriod.closeHint', { time: workPeriodElapsed }) }}</div>
        <div class="field">
            <label>{{ t('workPeriod.closingCash') }}</label>
            <input v-model="closeShiftForm.closing_cash" type="number" min="0" placeholder="0">
            <div v-if="closeShiftForm.errors.closing_cash" style="color:var(--rose);font-size:12px;margin-top:6px">{{ closeShiftForm.errors.closing_cash }}</div>
        </div>
        <button class="btn" :disabled="closeShiftForm.processing" @click="submitCloseShift">{{ closeShiftForm.processing ? '...' : t('workPeriod.endButton') }}</button>
    </Sheet>

    <!-- An expired login used to be completely silent: saves stopped
         working and the screen looked fine. Not dismissible, because
         nothing on this page can be saved until they log in again. -->
    <!-- a plain overlay rather than <Sheet>: this one must not be
         dismissible (nothing can be saved until they log in again), and
         Sheet is shared by every screen in the app -->
    <div
        v-if="sessionExpired"
        style="position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;padding:20px"
    >
        <div class="card" style="max-width:360px;width:100%">
            <b style="color:var(--rose);font-size:16px">🔒 {{ t('session.expiredTitle') }}</b>
            <div style="font-size:14px;line-height:1.7;color:var(--mut);margin-top:8px">
                {{ t('session.expiredBody') }}
            </div>
            <a href="/login" class="btn" style="margin-top:14px;display:block;text-align:center;text-decoration:none">
                {{ t('session.expiredAction') }}
            </a>
        </div>
    </div>

    <Toast />
    <ConfirmDialog />
</template>
