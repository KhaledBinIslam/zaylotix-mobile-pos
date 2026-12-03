<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import DataTable from '@/Components/DataTable.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';

defineProps({ def: Object, rows: Array, meta: Object, summary: Object, state: Object, branchOptions: Array, pageSizes: Array });
const { t, lang } = useI18n();
</script>

<template>
    <Head :title="lang === 'en' ? def.title.en : def.title.bn" />
    <AppLayout active="more">
        <div class="pgttl">{{ lang === 'en' ? def.title.en : def.title.bn }}</div>
        <div class="pgsub">{{ lang === 'en' ? def.description.en : def.description.bn }}</div>
        <HowToHint :text="def.how ? (lang === 'en' ? def.how.en : def.how.bn) : def.statement ? t('dt.howStatement') : t('dt.how')" />
        <DataTable :def="def" :rows="rows" :meta="meta" :summary="summary" :state="state" :branches="branchOptions" :page-sizes="pageSizes" />
    </AppLayout>
</template>
