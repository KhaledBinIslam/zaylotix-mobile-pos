<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';
import { useShoeQuick } from '@/composables/useShoeQuick';

/**
 * New Valance (shoe_quick) — Old stock. Three lists: what falls due within the warning window, what has been voided (with an undo), and what was restored.
 * The void itself runs on its own (once a day when a stock page opens, and from cron); this page only shows it and undoes it.
 */
const props = defineProps({ months: Number, warnDays: Number, warnings: Array, voided: Array, restored: Array, canRestore: Boolean, withCost: Boolean });
const { t } = useI18n();
useShoeQuick();

const money = (n) => '৳' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const busy = ref(null);
function restore(row) {
    if (busy.value || !confirm(t('shoe.old.restoreConfirm', { name: row.name, label: row.label, n: row.pairs }))) return;
    busy.value = row.id;
    router.post(route('app.shoe.oldStock.restore', row.id), {}, { preserveScroll: true, onFinish: () => { busy.value = null; } });
}
</script>

<template>
    <Head :title="t('shoe.old.title')" />
    <AppLayout active="home">
        <div class="vm-wrap" data-test="shoe-oldstock">
            <Link :href="route('app.shoe.stock')" class="vm-note" style="display:inline-block;margin-bottom:4px">{{ t('shoe.old.back') }}</Link>
            <div class="vm-title">{{ t('shoe.old.title') }}</div>
            <div class="vm-sub">{{ t('shoe.old.sub', { m: months }) }}</div>
            <HowToHint :text="t('shoe.old.howTo')" />

            <div class="vm-label">{{ t('shoe.old.warnTitle', { d: warnDays }) }}</div>
            <div v-if="!warnings.length" class="vm-note" style="margin-bottom:16px" data-test="old-warn-empty">{{ t('shoe.old.warnEmpty') }}</div>
            <div v-else style="overflow-x:auto;margin-bottom:16px">
                <table class="vm-table" data-test="old-warnings">
                    <thead><tr><th>{{ t('shoe.old.article') }}</th><th>{{ t('shoe.old.pairs') }}</th><th>{{ t('shoe.old.lastActivity') }}</th><th>{{ t('shoe.old.dueOn') }}</th><th v-if="withCost">{{ t('shoe.old.value') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="w in warnings" :key="w.variant_id" class="vm-warn-row">
                            <td>{{ w.name }}<div class="vm-note">{{ w.label }}</div></td>
                            <td>{{ w.pairs }}</td>
                            <td>{{ w.last_activity }}</td>
                            <td>{{ w.due_at }}<div class="vm-note">{{ t('shoe.old.daysLeft', { n: w.days_left }) }}</div></td>
                            <td v-if="withCost">{{ money(w.value) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="vm-label">{{ t('shoe.old.voidedTitle') }}</div>
            <div v-if="!voided.length" class="vm-note" style="margin-bottom:16px" data-test="old-voided-empty">{{ t('shoe.old.voidedEmpty') }}</div>
            <div v-for="v in voided" :key="v.id" class="card" style="padding:12px;margin-bottom:10px" data-test="old-voided">
                <div style="display:flex;justify-content:space-between;gap:10px">
                    <div><b>{{ v.name }}</b><div class="vm-note">{{ v.label }}</div></div>
                    <div style="text-align:right"><b>{{ v.pairs }} {{ t('shoe.common.pairs') }}</b><div v-if="withCost" class="vm-note">{{ money(v.value) }}</div></div>
                </div>
                <div class="vm-note" style="margin:6px 0 8px">{{ t('shoe.old.lastActivity') }}: {{ v.last_activity }} · {{ t('shoe.old.voidedOn') }}: {{ v.voided_at }}<template v-if="v.automatic"> · {{ t('shoe.old.auto') }}</template></div>
                <button v-if="canRestore" type="button" class="vm-bigbtn" :disabled="busy === v.id" :data-test="'oldstock-restore-' + v.id" @click="restore(v)">↩ {{ t('shoe.old.restore') }}</button>
            </div>
            <div v-if="voided.length && !canRestore" class="vm-note" style="margin-bottom:16px" data-test="old-no-restore">{{ t('shoe.old.noRestore') }}</div>

            <template v-if="restored.length">
                <div class="vm-label" style="margin-top:14px">{{ t('shoe.old.restoredTitle') }}</div>
                <div style="overflow-x:auto;margin-bottom:24px">
                    <table class="vm-table" data-test="old-restored">
                        <thead><tr><th>{{ t('shoe.old.article') }}</th><th>{{ t('shoe.old.pairs') }}</th><th>{{ t('shoe.old.voidedOn') }}</th><th>{{ t('shoe.old.restoredOn') }}</th></tr></thead>
                        <tbody><tr v-for="v in restored" :key="v.id"><td>{{ v.name }}<div class="vm-note">{{ v.label }}</div></td><td>{{ v.pairs }}</td><td>{{ v.voided_at }}</td><td>{{ v.restored_at }}</td></tr></tbody>
                    </table>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
