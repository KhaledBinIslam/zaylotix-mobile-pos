<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ tables: Array });
const { t, lang } = useI18n();
const GROUPS = [['sales', 'dt.group.sales', '🧾'], ['accounts', 'dt.group.accounts', '💰'], ['books', 'dt.group.books', '📚'], ['kitchen', 'dt.group.kitchen', '👨‍🍳'], ['purchase', 'dt.group.purchase', '🛒'], ['people', 'dt.group.people', '👥']];
const grouped = computed(() => GROUPS.map(([k, label, icon]) => ({ k, label, icon, items: props.tables.filter((x) => x.group === k) })).filter((g) => g.items.length));
const txt = (o) => (lang.value === 'en' ? o.en : o.bn) || o.bn;
</script>

<template>
    <Head :title="t('dt.hubTitle')" />
    <AppLayout active="more">
        <div class="pgttl">{{ t('dt.hubTitle') }}</div>
        <div class="pgsub">{{ t('dt.hubSub') }}</div>
        <HowToHint screen-key="data-tables" />
        <div v-for="g in grouped" :key="g.k" style="margin-bottom:18px">
            <div style="font-weight:800;margin-bottom:8px">{{ g.icon }} {{ t(g.label) }}</div>
            <Link v-for="x in g.items" :key="x.key" :href="route('app.tables.show', x.key)" class="card" style="display:block;margin-bottom:8px;text-decoration:none;color:inherit">
                <b>{{ txt(x.title) }}</b>
                <div style="font-size:12.5px;color:var(--mut);margin-top:2px">{{ txt(x.description) }}</div>
            </Link>
        </div>
    </AppLayout>
</template>
