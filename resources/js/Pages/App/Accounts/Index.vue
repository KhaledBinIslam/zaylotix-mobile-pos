<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({
    shop: Object, cash: Number, bank: Number, stockValue: Number, ingredientStock: { type: Number, default: 0 }, receivable: Number, codReceivable: { type: Number, default: 0 },
    payable: Number, assets: Number, liabilities: Number, netWorth: Number,
    capital: Number, retained: Number, totalExpenses: Number, totalDamage: Number, totalReturns: Number,
    profitMonth: { type: Object, default: null }, hasOnline: { type: Boolean, default: false },
});

const features = computed(() => usePage().props.features || []);
const { t } = useI18n();

const money = (n) => '৳' + Math.round(n).toLocaleString('en-IN');

// VAT is a plain on/off from the owner's side — 'turnover' is a legacy
// third mode from an older 3-way selector; a shop still sitting in it (from
// before this simplification) reads as "on" here too, and saving a rate
// while there collapses it to 'full' going forward (checkout still knows
// how to bill an untouched 'turnover' shop correctly either way).
const vatOn = ref(props.shop?.vat_mode !== 'none');
function toggleVat(enabled) {
    vatOn.value = enabled;
    router.patch(route('app.settings.vat'), { vat_mode: enabled ? 'full' : 'none' }, { preserveScroll: true });
}

const vatRateInput = ref(props.shop?.vat_mode === 'turnover' ? props.shop?.turnover_rate : props.shop?.vat_rate);
function saveVatRate() {
    router.patch(route('app.settings.vat'), {
        vat_mode: 'full',
        rate: vatRateInput.value,
    }, { preserveScroll: true });
}

const serviceChargeRate = ref(props.shop?.service_charge_rate ?? '');
function saveServiceCharge() {
    router.patch(route('app.settings.serviceCharge'), {
        service_charge_rate: serviceChargeRate.value === '' ? null : serviceChargeRate.value,
    }, { preserveScroll: true });
}

const defaultCreditLimit = ref(props.shop?.default_credit_limit ?? '');
function saveCreditLimit() {
    router.patch(route('app.settings.creditLimit'), {
        default_credit_limit: defaultCreditLimit.value === '' ? null : defaultCreditLimit.value,
    }, { preserveScroll: true });
}

const defaultVariantSizes = ref(props.shop?.default_variant_sizes ?? '');
const defaultVariantColors = ref(props.shop?.default_variant_colors ?? '');
function saveVariantDefaults() {
    router.patch(route('app.settings.variantDefaults'), {
        default_variant_sizes: defaultVariantSizes.value === '' ? null : defaultVariantSizes.value,
        default_variant_colors: defaultVariantColors.value === '' ? null : defaultVariantColors.value,
    }, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('nav.accounts')" />
    <AppLayout active="more">
        <div class="pgttl">{{ t('nav.accounts') }}</div>
        <div class="pgsub">{{ t('acc.subtitle') }}</div>

        <div class="card" style="background:var(--greenSoft);margin-bottom:16px;text-align:center">
            <div style="color:var(--mut);font-size:13px">{{ t('acc.businessValue') }}</div>
            <div style="font-size:32px;font-weight:850;color:var(--green);letter-spacing:-.5px">{{ money(netWorth) }}</div>
            <div style="font-size:12px;color:var(--dim)">{{ t('acc.assetsMinusLiabilities') }}</div>
        </div>

        <!-- Khaled: offline profit, online profit, total profit and each product's profit, in the accounts -->
        <Link v-if="profitMonth" :href="route('app.accounts.profit')" class="card" style="display:block;text-decoration:none;color:inherit;margin-bottom:16px">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                <b>📈 {{ t('accProfit.thisMonth') }}</b><span style="color:var(--mut);font-size:12px">{{ t('accProfit.details') }} ›</span>
            </div>
            <div style="display:flex;justify-content:space-between;padding:2px 0"><span>🏪 {{ t('accProfit.offline') }}</span><b :style="{ color: profitMonth.offline.profit >= 0 ? 'var(--green)' : 'var(--rose)' }">{{ money(profitMonth.offline.profit) }}</b></div>
            <div v-if="hasOnline || profitMonth.online.bills > 0" style="display:flex;justify-content:space-between;padding:2px 0"><span>🛵 {{ t('accProfit.online') }}</span><b :style="{ color: profitMonth.online.profit >= 0 ? 'var(--green)' : 'var(--rose)' }">{{ money(profitMonth.online.profit) }}</b></div>
            <div class="hr" style="margin:6px 0"></div>
            <div style="display:flex;justify-content:space-between;font-weight:800"><span>{{ t('accProfit.total') }}</span><b :style="{ color: profitMonth.total.profit >= 0 ? 'var(--green)' : 'var(--rose)' }">{{ money(profitMonth.total.profit) }}</b></div>
        </Link>

        <div class="sechead"><h2>{{ t('acc.assets') }}</h2><span class="link">{{ money(assets) }}</span></div>
        <div class="row"><div class="ava">💵</div><div class="mid"><b>{{ t('acc.cashInHand') }}</b></div><div class="end"><b style="color:var(--green)">{{ money(cash) }}</b></div></div>
        <div class="row"><div class="ava">🏦</div><div class="mid"><b>{{ t('acc.bankMfs') }}</b></div><div class="end"><b style="color:var(--green)">{{ money(bank) }}</b></div></div>
        <!-- Khaled read this as "how much has the shop bought" and asked
             where the real figure was. It is the shelves right now, at
             what they cost — so the row says so. -->
        <!-- Khaled: "stock mulle click korle details e jate ese jai" — the
             figure opens its own serial-by-serial breakdown -->
        <Link :href="route('app.accounts.stockValue')" class="row" style="text-decoration:none;color:inherit;cursor:pointer">
            <div class="ava">📦</div>
            <div class="mid"><b>{{ t('acc.stockValue') }}</b><div style="font-size:11px;color:var(--mut);margin-top:2px">{{ t('acc.stockValueHint') }} · {{ t('acc.tapForDetails') }}</div></div>
            <div class="end"><b style="color:var(--green)">{{ money(stockValue) }}</b><span style="color:var(--mut);margin-left:6px">›</span></div>
        </Link>
        <!-- a restaurant's raw materials (the ingredients on its shelves), at what they cost — part of what the business owns -->
        <div v-if="ingredientStock > 0" class="row">
            <div class="ava">🧂</div>
            <div class="mid"><b>{{ t('acc.ingredientStock') }}</b><div style="font-size:11px;color:var(--mut);margin-top:2px">{{ t('acc.ingredientStockHint') }}</div></div>
            <div class="end"><b style="color:var(--green)">{{ money(ingredientStock) }}</b></div>
        </div>
        <div v-if="!features.includes('no_due_sales') || receivable > 0" class="row"><div class="ava">🧾</div><div class="mid"><b>{{ t('acc.receivable') }}</b></div><div class="end"><b style="color:var(--green)">{{ money(receivable) }}</b></div></div>
        <div v-if="codReceivable > 0" class="row"><div class="ava">🛵</div><div class="mid"><b>{{ t('acc.codReceivable') }}</b><span>{{ t('acc.codReceivableSub') }}</span></div><div class="end"><b style="color:var(--green)">{{ money(codReceivable) }}</b></div></div>

        <div class="sechead"><h2>{{ t('acc.liabilities') }}</h2><span class="link" style="color:var(--rose)">{{ money(liabilities) }}</span></div>
        <div class="row"><div class="ava">📋</div><div class="mid"><b>{{ t('acc.payable') }}</b></div><div class="end"><b style="color:var(--rose)">{{ money(payable) }}</b></div></div>

        <div class="sechead"><h2>{{ t('acc.capital') }}</h2></div>
        <div class="row"><div class="ava">🤝</div><div class="mid"><b>{{ t('acc.ownerCapital') }}</b></div><div class="end"><b>{{ money(capital) }}</b></div></div>
        <div class="row"><div class="ava">📊</div><div class="mid"><b>{{ t(features.includes('khata_sale_profit') ? 'acc.saleProfit' : 'acc.retainedProfit') }}</b></div><div class="end"><b data-test="acc-profit">{{ money(retained) }}</b></div></div>

        <div class="sechead"><h2>{{ t('acc.damageReturn') }}</h2></div>
        <div class="row"><div class="ava">🗑</div><div class="mid"><b>{{ t('acc.damage') }}</b></div><div class="end"><b style="color:var(--rose)">{{ money(totalDamage) }}</b></div></div>
        <div class="row"><div class="ava">↩</div><div class="mid"><b>{{ t('acc.returns') }}</b></div><div class="end"><b style="color:var(--rose)">{{ money(totalReturns) }}</b></div></div>

        <template v-if="features.includes('vat')">
            <div class="sechead"><h2>{{ t('acc.vatSection') }}</h2></div>
            <div class="card">
                <div style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('acc.vatHint') }}</div>
                <div class="seg">
                    <button :class="{ on: vatOn }" @click="toggleVat(true)">{{ t('more.on') }}</button>
                    <button :class="{ on: !vatOn }" @click="toggleVat(false)">{{ t('more.off') }}</button>
                </div>
                <div v-if="vatOn" style="display:flex;gap:8px;margin-top:10px;align-items:center">
                    <input v-model="vatRateInput" type="number" inputmode="decimal" min="0" max="100" step="0.5" :placeholder="t('acc.vatRateLabel')" style="flex:1;margin:0">
                    <span style="color:var(--mut);font-size:13px">%</span>
                    <button class="btn sm" style="width:auto;padding:0 16px" @click="saveVatRate">{{ t('stock.save') }}</button>
                </div>
            </div>
        </template>

        <template v-if="shop?.business_type_slug === 'restaurant' && features.includes('restaurant_tables')">
            <div class="sechead"><h2>{{ t('acc.serviceChargeSection') }}</h2></div>
            <div class="card">
                <div style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('acc.serviceChargeHint') }}</div>
                <div style="display:flex;gap:8px">
                    <input v-model="serviceChargeRate" type="number" inputmode="decimal" min="0" max="100" step="0.5" :placeholder="t('acc.serviceChargeOffPlaceholder')" style="flex:1;margin:0">
                    <button class="btn sm" style="width:auto;padding:0 16px" @click="saveServiceCharge">{{ t('stock.save') }}</button>
                </div>
            </div>
        </template>

        <template v-if="features.includes('credit_limit')">
            <div class="sechead"><h2>{{ t('acc.creditLimitSection') }}</h2></div>
            <div class="card">
                <div style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('acc.creditLimitHint') }}</div>
                <div style="display:flex;gap:8px">
                    <input v-model="defaultCreditLimit" type="number" inputmode="decimal" min="0" step="50" :placeholder="t('acc.creditLimitOffPlaceholder')" style="flex:1;margin:0">
                    <button class="btn sm" style="width:auto;padding:0 16px" @click="saveCreditLimit">{{ t('stock.save') }}</button>
                </div>
            </div>
        </template>

        <template v-if="features.includes('product_variants')">
            <div class="sechead"><h2>{{ t('acc.variantDefaultsSection') }}</h2></div>
            <div class="card">
                <div style="font-size:12.5px;color:var(--mut);margin-bottom:10px">{{ t('acc.variantDefaultsHint') }}</div>
                <div style="display:flex;flex-direction:column;gap:8px">
                    <input v-model="defaultVariantSizes" type="text" :placeholder="t('acc.variantDefaultsSizesPlaceholder')" style="margin:0">
                    <input v-model="defaultVariantColors" type="text" :placeholder="t('acc.variantDefaultsColorsPlaceholder')" style="margin:0">
                    <button class="btn sm" style="width:auto;padding:0 16px;align-self:flex-start" @click="saveVariantDefaults">{{ t('stock.save') }}</button>
                </div>
            </div>
        </template>
    </AppLayout>
</template>
