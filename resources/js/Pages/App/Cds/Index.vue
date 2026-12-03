<script setup>
/**
 * Customer Display Screen — a second monitor / tablet facing the customer: the restaurant's menu the way a food-delivery app shows it
 * (photos, descriptions, sizes, what is popular) and, beside it, the live state of today's orders. Read-only: nothing here can change an
 * order. It is a full screen of its own (no cashier menus around it); a small corner button takes the staff back to the app.
 */
import { Head, Link } from '@inertiajs/vue3';
import { onMounted, onBeforeUnmount, ref } from 'vue';
import MenuBoard from '@/Components/MenuBoard.vue';
import { useI18n } from '@/composables/useI18n';
import { usePollingReload } from '@/composables/usePollingReload';

defineProps({ shop: Object, products: Array, popular: { type: Array, default: () => [] }, todaysOrders: Array });
const { t, lang } = useI18n();

const STATUS_LABEL = { pending: 'cds.preparing', cooked: 'cds.ready', served: 'restaurant.served' };
const STATUS_PILL = { pending: 'wait', cooked: 'ready', served: 'done' };

// only the order-status side needs to stay live; the menu itself barely changes mid-service
const { pollReload, pollOnVisible } = usePollingReload();
let pollTimer = null;
function pollCdsNow() {
    pollReload({ only: ['todaysOrders'], preserveScroll: true });
}
onMounted(() => { pollTimer = setInterval(pollCdsNow, 8000); });
pollOnVisible(pollCdsNow);
onBeforeUnmount(() => clearInterval(pollTimer));

function fullscreen() {
    if (document.fullscreenElement) document.exitFullscreen?.();
    else document.documentElement.requestFullscreen?.();
}
</script>

<template>
    <Head :title="t('cds.title')" />
    <div class="cds">
        <div class="cds-main">
            <MenuBoard :shop="shop" :items="products" :popular="popular" :lang="lang">
                <template #hero-end>
                    <div class="cds-tools">
                        <button type="button" @click="fullscreen">⛶ {{ t('cds.fullscreen') }}</button>
                        <Link :href="route('app.home')">✕ {{ t('cds.exit') }}</Link>
                    </div>
                </template>
            </MenuBoard>
        </div>

        <aside class="cds-side">
            <h2>{{ t('cds.ordersHeading') }}</h2>
            <div v-for="o in todaysOrders" :key="o.id" class="cds-order">
                <b>{{ o.table_name || t('restaurant.takeawayLabel') }}</b>
                <div v-for="it in o.items" :key="it.id" class="cds-line">
                    <span>{{ it.qty }}× {{ it.product_name }}</span>
                    <span class="cds-pill" :class="STATUS_PILL[it.status]">{{ t(STATUS_LABEL[it.status]) }}</span>
                </div>
            </div>
            <div v-if="!todaysOrders.length" class="cds-none">🍽<br>{{ t('cds.noOrdersToday') }}</div>
        </aside>
    </div>
</template>

<style scoped>
.cds { display: grid; grid-template-columns: minmax(0, 1fr); min-height: 100vh; background: #F7F5FF; }
@media (min-width: 1000px) { .cds { grid-template-columns: minmax(0, 1fr) 340px; } }
.cds-side { background: #fff; border-left: 1px solid #E4DFF5; padding: 18px 16px; color: #0E0B1A; }
@media (min-width: 1000px) { .cds-side { position: sticky; top: 0; height: 100vh; overflow-y: auto; } }
.cds-side h2 { margin: 0 0 12px; font-size: 18px; font-weight: 800; }
.cds-order { border: 1px solid #E4DFF5; border-radius: 14px; padding: 12px 14px; margin-bottom: 10px; }
.cds-order > b { font-size: 16px; }
.cds-line { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 6px 0; font-size: 14.5px; border-top: 1px solid #F0ECFA; margin-top: 6px; }
.cds-pill { font-size: 12.5px; font-weight: 700; padding: 3px 10px; border-radius: 99px; white-space: nowrap; }
.cds-pill.wait { background: #FFE3EF; color: #B5124F; }
.cds-pill.ready { background: #EFE9FD; color: #6E37E8; }
.cds-pill.done { background: #E3F5EC; color: #188756; }
.cds-none { text-align: center; color: #5B5870; padding: 30px 8px; font-size: 15px; line-height: 2; }
.cds-tools { display: flex; flex-direction: column; gap: 6px; align-items: stretch; }
.cds-tools button, .cds-tools a { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 0 12px; border: 1px solid rgba(255, 255, 255, .3); border-radius: 10px; background: transparent; color: #fff; font-size: 13px; font-weight: 650; text-decoration: none; cursor: pointer; white-space: nowrap; }
</style>
