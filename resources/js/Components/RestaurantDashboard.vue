<script setup>
/** The home screen of a restaurant: today's money and orders, the kitchen queue, best sellers, ingredients running low, riders' cash. */
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { useNavItems } from '@/composables/useNavItems';

defineProps({ data: { type: Object, required: true }, shopName: String });
const { t } = useI18n();
const { hasPerm, hasFeature } = useNavItems();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const num = (n) => Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
function newOrder() { router.post(route('app.restaurant.order.open')); }
</script>

<template>
    <div class="rd">
        <div class="rd-actions">
            <button v-if="hasPerm('pos')" class="rd-primary" @click="newOrder">➕ {{ t('rd.newOrder') }}</button>
            <Link v-if="hasPerm('pos')" :href="route('app.restaurant.tables.index')" class="rd-btn">🍽 {{ t('rd.tables') }}</Link>
            <Link v-if="hasPerm('pos')" :href="route('app.kds.index')" class="rd-btn">👨‍🍳 {{ t('rd.kitchen') }}</Link>
            <Link v-if="hasPerm('stock')" :href="route('app.restaurant.menu.index')" class="rd-btn">📖 {{ t('nav.menuManagement') }}</Link>
            <Link v-if="hasFeature('online_business')" :href="route('app.onlineOrders.index')" class="rd-btn">🛵 {{ t('rd.online') }}</Link>
            <Link v-if="hasPerm('reports') && hasFeature('reports')" :href="route('app.tables.show', 'profit-loss')" class="rd-btn">💰 {{ t('rd.profitLoss') }}</Link>
            <Link :href="route('app.tables.index')" class="rd-btn">📋 {{ t('rd.tablesData') }}</Link>
        </div>

        <div class="rd-kpis">
            <div class="rd-kpi main"><span>{{ t('rd.todaySales') }}</span><b>{{ money(data.today.sales) }}</b></div>
            <div class="rd-kpi"><span>{{ t('rd.orders') }}</span><b>{{ data.today.orders }}</b>
                <small>{{ t('rd.dineIn') }} {{ data.today.dine_in }} · {{ t('rd.takeaway') }} {{ data.today.takeaway }} · {{ t('rd.onlineShort') }} {{ data.today.online }}<template v-if="data.today.delivery"> · {{ t('rd.delivery') }} {{ data.today.delivery }}</template></small>
            </div>
            <div class="rd-kpi" :class="{ alert: data.kitchen.pending_orders > 0 }"><span>{{ t('rd.pendingKitchen') }}</span><b>{{ data.kitchen.pending_orders }}</b></div>
            <div class="rd-kpi"><span>{{ t('rd.expenses') }}</span><b>{{ money(data.today.expenses) }}</b></div>
            <div v-if="data.today.gross_profit !== null" class="rd-kpi"><span>{{ t('rd.grossProfit') }}</span><b :class="data.today.gross_profit < 0 ? 'neg' : 'pos'">{{ money(data.today.gross_profit) }}</b></div>
        </div>

        <div class="rd-cols">
            <section class="rd-box">
                <h3>{{ t('rd.kitchenQueue') }}</h3>
                <table v-if="data.kitchen.queue.length" class="rd-t">
                    <thead><tr><th>{{ t('rd.table') }}</th><th class="r">{{ t('rd.items') }}</th><th class="r">{{ t('rd.waiting') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="q in data.kitchen.queue" :key="q.id"><td>{{ q.table }}</td><td class="r">{{ q.items }}</td><td class="r" :class="{ neg: q.minutes >= 20 }">{{ q.minutes }} {{ t('rd.min') }}</td></tr>
                    </tbody>
                </table>
                <div v-else class="rd-empty">✅ {{ t('rd.kitchenClear') }}</div>
            </section>

            <section class="rd-box">
                <h3>{{ t('rd.bestSellers') }} <small>({{ data.best.label === 'today' ? t('rd.today') : t('rd.last30') }})</small></h3>
                <table v-if="data.best.rows.length" class="rd-t">
                    <thead><tr><th>{{ t('rd.dish') }}</th><th class="r">{{ t('rd.qty') }}</th><th class="r">{{ t('rd.amount') }}</th></tr></thead>
                    <tbody><tr v-for="b in data.best.rows" :key="b.name"><td>{{ b.name }}</td><td class="r">{{ num(b.qty) }}</td><td class="r">{{ money(b.revenue) }}</td></tr></tbody>
                </table>
                <div v-else class="rd-empty">{{ t('rd.noSalesYet') }}</div>
            </section>

            <section v-if="data.ingredients" class="rd-box">
                <h3>{{ t('rd.lowIngredients') }} <span v-if="data.ingredients.low_count" class="rd-pill">{{ data.ingredients.low_count }}</span></h3>
                <table v-if="data.ingredients.rows.length" class="rd-t">
                    <thead><tr><th>{{ t('rd.ingredient') }}</th><th class="r">{{ t('rd.left') }}</th><th class="r">{{ t('rd.reorder') }}</th></tr></thead>
                    <tbody><tr v-for="i in data.ingredients.rows" :key="i.name"><td>{{ i.name }}</td><td class="r neg">{{ num(i.stock) }} {{ i.unit }}</td><td class="r">{{ i.reorder ?? '—' }}</td></tr></tbody>
                </table>
                <div v-else class="rd-empty">✅ {{ t('rd.stockOk') }}</div>
                <Link :href="route('app.tables.show', 'ingredients')" class="rd-more">{{ t('rd.allIngredients') }} ›</Link>
            </section>

            <section v-if="data.riders" class="rd-box">
                <h3>{{ t('rd.riders') }}</h3>
                <div class="rd-mini">
                    <span>{{ t('rd.onlineToday') }}: <b>{{ data.riders.orders_today }}</b></span>
                    <span>{{ t('rd.delivered') }}: <b>{{ data.riders.delivered_today }}</b></span>
                    <span>{{ t('rd.onTheWay') }}: <b>{{ data.riders.on_the_way }}</b></span>
                    <span>{{ t('rd.preparing') }}: <b>{{ data.riders.preparing }}</b></span>
                </div>
                <table v-if="data.riders.owing.length" class="rd-t">
                    <thead><tr><th>{{ t('rd.rider') }}</th><th class="r">{{ t('rd.orders') }}</th><th class="r">{{ t('rd.owes') }}</th></tr></thead>
                    <tbody><tr v-for="r in data.riders.owing" :key="r.name"><td>{{ r.name }}</td><td class="r">{{ r.orders }}</td><td class="r neg">{{ money(r.owed) }}</td></tr></tbody>
                    <tfoot><tr><td>{{ t('rd.total') }}</td><td></td><td class="r">{{ money(data.riders.outstanding_total) }}</td></tr></tfoot>
                </table>
                <div v-else class="rd-empty">✅ {{ t('rd.ridersClear') }}</div>
                <Link :href="route('app.tables.show', 'riders')" class="rd-more">{{ t('rd.riderTable') }} ›</Link>
            </section>
        </div>
    </div>
</template>

<style scoped>
.rd-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0 14px; }
.rd-primary { background: #f26a1b; color: #fff; border: 0; border-radius: 12px; padding: 12px 18px; font-weight: 800; font-size: 15px; cursor: pointer; }
.rd-btn { background: #fff; border: 1px solid #e3e3e3; border-radius: 12px; padding: 12px 14px; font-weight: 700; text-decoration: none; color: inherit; font-size: 14px; }
.rd-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 14px; }
.rd-kpi { background: #fff; border: 1px solid #ececec; border-radius: 14px; padding: 12px 14px; display: flex; flex-direction: column; gap: 3px; }
.rd-kpi span { font-size: 12.5px; color: #777; }
.rd-kpi b { font-size: 22px; font-weight: 850; font-variant-numeric: tabular-nums; }
.rd-kpi small { font-size: 11.5px; color: #888; }
.rd-kpi.main { background: #fff3e6; border-color: #f4c89a; }
.rd-kpi.alert { background: #fff1d6; border-color: #f0c36d; }
.pos { color: #16803c; } .neg { color: #c0392b; }
.rd-cols { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 12px; }
.rd-box { background: #fff; border: 1px solid #ececec; border-radius: 14px; padding: 12px 14px; }
.rd-box h3 { font-size: 14.5px; margin: 0 0 8px; display: flex; align-items: center; gap: 6px; }
.rd-box h3 small { color: #888; font-weight: 500; }
.rd-pill { background: #fde4e4; color: #b42318; border-radius: 99px; padding: 1px 8px; font-size: 12px; }
.rd-t { width: 100%; border-collapse: collapse; font-size: 13px; }
.rd-t th, .rd-t td { padding: 6px 4px; text-align: left; border-bottom: 1px solid #f2f2f2; }
.rd-t th { color: #888; font-weight: 600; font-size: 12px; } .rd-t .r { text-align: right; font-variant-numeric: tabular-nums; }
.rd-t tfoot td { font-weight: 800; border-bottom: 0; }
.rd-empty { color: #888; padding: 10px 0; font-size: 13px; }
.rd-more { display: inline-block; margin-top: 8px; font-size: 12.5px; color: #c2570c; text-decoration: none; font-weight: 700; }
.rd-mini { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 12.5px; color: #666; margin-bottom: 8px; }
</style>
