<script setup>
import { Head } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import QRCode from 'qrcode';
import AppLayout from '@/Layouts/AppLayout.vue';
import HowToHint from '@/Components/HowToHint.vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ shopUrl: String, tables: Array });
const { t } = useI18n();
const shopQr = ref('');
const cards = ref([]);
function printNow() { window.print(); }

onMounted(async () => {
    const opts = { width: 240, margin: 1 };
    shopQr.value = await QRCode.toDataURL(props.shopUrl, opts);
    cards.value = await Promise.all(props.tables.map(async (x) => ({ ...x, img: await QRCode.toDataURL(x.url, opts) })));
});
</script>

<template>
    <Head :title="t('qr.title')" />
    <AppLayout active="more">
        <div class="no-print">
            <div class="pgttl">{{ t('qr.title') }}</div>
            <div class="pgsub">{{ t('qr.subtitle') }}</div>
            <HowToHint screen-key="restaurant-qr" />
            <button class="btn" style="margin-bottom:14px" @click="printNow">🖨 {{ t('qr.print') }}</button>
        </div>

        <div class="grid">
            <div class="qc">
                <div class="nm">{{ t('qr.shopQr') }}</div>
                <img v-if="shopQr" :src="shopQr" alt="QR">
                <div class="how">{{ t('qr.scanToOrder') }}</div>
            </div>
            <div v-for="c in cards" :key="c.id" class="qc">
                <div class="nm">{{ c.name }}</div>
                <img :src="c.img" alt="QR">
                <div class="how">{{ t('qr.scanToOrder') }}</div>
            </div>
        </div>
        <div v-if="!tables.length" class="empty no-print">{{ t('qr.noTables') }}</div>
    </AppLayout>
</template>

<style scoped>
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; }
.qc { border: 2px dashed #bbb; border-radius: 14px; padding: 10px; text-align: center; background: #fff; break-inside: avoid; }
.qc img { width: 100%; max-width: 190px; }
.nm { font-weight: 850; font-size: 18px; margin-bottom: 4px; } .how { font-size: 12px; color: #666; }
@media print { .no-print { display: none !important; } }
</style>
