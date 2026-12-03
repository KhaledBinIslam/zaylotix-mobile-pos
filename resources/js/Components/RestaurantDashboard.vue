<script setup>
/**
 * The home screen of a restaurant: what an owner asks the moment the app opens — how much did we sell today, how many orders, how much is
 * owed to us, what is selling, and where is something going wrong. Every number is read from the screen it links to.
 */
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { useNavItems } from '@/composables/useNavItems';

const props = defineProps({ data: { type: Object, required: true }, shopName: String });
const { t } = useI18n();
const { hasPerm, hasFeature } = useNavItems();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const num = (n) => Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
function newOrder() { router.post(route('app.restaurant.order.open')); }

// how today compares with yesterday at this same time of day (only said when there is something to compare with)
const vsYesterday = computed(() => {
    const p = props.data.today.vs_yesterday_pct;
    return p === null || p === undefined ? null : { pct: p, up: p >= 0 };
});

// where each "look at this" line leads (only to screens the person may open)
const attn = computed(() => (props.data.attention || []).map((a) => {
    const link = {
        kitchen_late: hasPerm('pos') ? route('app.kds.index') : null,
        ingredients_low: hasFeature('ingredient_tracking') ? route('app.tables.show', 'ingredients') : null,
        sold_out: hasPerm('stock') ? route('app.restaurant.menu.index') : null,
        waste_today: hasFeature('ingredient_tracking') && hasPerm('reports') ? route('app.tables.show', 'ingredient-waste') : null,
        shift_long: null,
    }[a.key] || null;
    const icon = { kitchen_late: '⏱', ingredients_low: '🥬', sold_out: '🚫', waste_today: '🗑', shift_long: '🕒' }[a.key] || '•';

    return { ...a, link, icon, text: t('rd.attn.' + a.key, { n: a.n, amount: money(a.amount) }) };
}));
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
            <div class="rd-kpi main">
                <span>{{ t('rd.todaySales') }}</span>
                <b>{{ money(data.today.sales) }}</b>
                <small v-if="data.today.yesterday_same_time > 0">
                    {{ t('rd.yesterday') }} {{ money(data.today.yesterday_same_time) }}
                    <em v-if="vsYesterday" :class="vsYesterday.up ? 'pos' : 'neg'">{{ vsYesterday.up ? '▲' : '▼' }} {{ Math.abs(vsYesterday.pct) }}%</em>
                </small>
            </div>
            <div class="rd-kpi">
                <span>{{ t('rd.orders') }}</span>
                <b>{{ data.today.orders }}</b>
                <small>{{ t('rd.dineIn') }} {{ data.today.dine_in }} · {{ t('rd.takeaway') }} {{ data.today.takeaway }} · {{ t('rd.onlineShort') }} {{ data.today.online }}<template v-if="data.today.delivery"> · {{ t('rd.delivery') }} {{ data.today.delivery }}</template></small>
            </div>
            <Link v-if="data.dues" :href="route('app.customers')" class="rd-kpi link" :class="{ alert: data.dues.customers > 0 }">
                <span>{{ t('rd.dues') }}</span>
                <b>{{ money(data.dues.customers) }}</b>
                <small>
                    <template v-if="data.dues.customer_count">{{ t('rd.duesFrom', { n: data.dues.customer_count }) }}</template>
                    <template v-else>{{ t('rd.noDues') }}</template>
                    <template v-if="data.dues.suppliers"> · {{ t('rd.supplierDue') }} {{ money(data.dues.suppliers) }}</template>
                </small>
            </Link>
            <Link v-if="hasPerm('pos')" :href="route('app.kds.index')" class="rd-kpi link" :class="{ alert: data.kitchen.pending_orders > 0 }">
                <span>{{ t('rd.pendingKitchen') }}</span>
                <b>{{ data.kitchen.pending_orders }}</b>
            </Link>
            <div class="rd-kpi">
                <span>{{ t('rd.expenses') }}</span>
                <b>{{ money(data.today.expenses) }}</b>
            </div>
            <div v-if="data.today.gross_profit !== null" class="rd-kpi">
                <span>{{ t('rd.grossProfit') }}</span>
                <b :class="data.today.gross_profit < 0 ? 'neg' : 'pos'">{{ money(data.today.gross_profit) }}</b>
            </div>
        </div>

        <section class="rd-box rd-attn" :class="{ ok: !attn.length }">
            <h3>{{ attn.length ? '👀 ' + t('rd.attention') : '✅ ' + t('rd.allGood') }}</h3>
            <ul v-if="attn.length">
                <li v-for="a in attn" :key="a.key">
                    <component :is="a.link ? Link : 'div'" v-bind="a.link ? { href: a.link } : {}" class="rd-attn-row">
                        <span class="ic">{{ a.icon }}</span><span class="tx">{{ a.text }}</span><span v-if="a.link" class="go">›</span>
                    </component>
                </li>
            </ul>
        </section>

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
/* the app's own colour tokens (light and dark), the brand purple for what matters most, text never below 12px */
.rd-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0 14px; }
.rd-primary { background: var(--gold); color: #fff; border: 0; border-radius: 12px; min-height: 44px; padding: 0 18px; font-weight: 800; font-size: 15px; cursor: pointer; }
.rd-btn { display: inline-flex; align-items: center; background: var(--panel); border: 1px solid var(--line); border-radius: 12px; min-height: 44px; padding: 0 14px; font-weight: 700; text-decoration: none; color: var(--ink); font-size: 14px; }
.rd-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: 10px; margin-bottom: 14px; }
.rd-kpi { background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 13px 15px; display: flex; flex-direction: column; gap: 3px; text-decoration: none; color: var(--ink); }
.rd-kpi span { font-size: 13px; color: var(--mut); }
.rd-kpi b { font-size: 24px; font-weight: 850; font-variant-numeric: tabular-nums; line-height: 1.15; }
.rd-kpi small { font-size: 12px; color: var(--mut); line-height: 1.4; }
.rd-kpi small em { font-style: normal; font-weight: 800; margin-left: 4px; }
.rd-kpi.main { background: var(--purpleSoft); border-color: #D3C0F8; border-left: 4px solid var(--purple); }
.rd-kpi.alert { background: var(--goldSoft); border-color: #F5C69C; }
.rd-kpi.link:hover { border-color: var(--line2); }
.pos { color: var(--green2); } .neg { color: var(--rose); }
.rd-attn { margin-bottom: 14px; }
.rd-attn.ok h3 { margin: 0; color: var(--green2); }
.rd-attn ul { list-style: none; margin: 0; padding: 0; }
.rd-attn-row { display: flex; align-items: center; gap: 10px; min-height: 44px; padding: 6px 2px; border-top: 1px solid var(--line); text-decoration: none; color: var(--ink); font-size: 14px; }
.rd-attn li:first-child .rd-attn-row { border-top: 0; }
.rd-attn-row .ic { font-size: 18px; width: 26px; text-align: center; }
.rd-attn-row .tx { flex: 1; }
.rd-attn-row .go { color: var(--dim); font-size: 20px; }
.rd-cols { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 12px; }
.rd-box { background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 13px 15px; }
.rd-box h3 { font-size: 15px; font-weight: 800; margin: 0 0 8px; display: flex; align-items: center; gap: 6px; }
.rd-box h3 small { color: var(--mut); font-weight: 500; font-size: 12.5px; }
.rd-pill { background: var(--roseSoft); color: var(--rose); border-radius: 99px; padding: 1px 9px; font-size: 12px; font-weight: 800; }
.rd-t { width: 100%; border-collapse: collapse; font-size: 13.5px; }
.rd-t th, .rd-t td { padding: 7px 4px; text-align: left; border-bottom: 1px solid var(--line); }
.rd-t th { color: var(--mut); font-weight: 650; font-size: 12px; } .rd-t .r { text-align: right; font-variant-numeric: tabular-nums; }
.rd-t tfoot td { font-weight: 800; border-bottom: 0; }
.rd-empty { color: var(--mut); padding: 10px 0; font-size: 13.5px; }
.rd-more { display: inline-flex; align-items: center; min-height: 36px; margin-top: 6px; font-size: 13px; color: var(--gold2); text-decoration: none; font-weight: 700; }
.rd-mini { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 13px; color: var(--mut); margin-bottom: 8px; }
</style>
