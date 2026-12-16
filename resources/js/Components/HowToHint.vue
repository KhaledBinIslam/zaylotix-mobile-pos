<script setup>
import { ref, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';

// screenKey looks up admin-managed text (see ScreenGuide/Admin/ScreenGuides) --
// text stays as a plain override for the rare case a page wants to pass its
// own hardcoded string directly instead. If neither resolves to anything,
// this renders nothing at all -- an unset guide is not an error, it's the
// admin's choice not to show one there yet.
const props = defineProps({ text: { type: String, default: '' }, screenKey: { type: String, default: '' } });
const { t, lang } = useI18n();
const page = usePage();

const resolvedText = computed(() => {
    if (props.text) return props.text;
    const guide = props.screenKey ? page.props.guides?.[props.screenKey] : null;
    if (!guide) return '';
    return (lang.value === 'en' ? guide.text_en : guide.text_bn) || '';
});

// shown open by default — a collapsed hint a tech-nervous owner has to
// know to tap first isn't really a guide, it's a secret; tapping the
// header still lets them collapse it out of the way once they know it by heart
const open = ref(true);

// New Valance (shoe_quick) only: a hint shows open the FIRST time a screen is seen on this device, then stays folded to its one-line header so it stops taking
// a third of the screen on every visit (tap it to open again). Every other shop keeps the always-open behaviour above, untouched.
const shoeQuick = computed(() => (page.props.features || []).includes('shoe_quick'));
// a shop with the shoe_clean_pos switch asked for no hints at all
const hidden = computed(() => (page.props.features || []).includes('shoe_clean_pos'));
const seenKey = computed(() => 'valance_hint_seen_' + (props.screenKey || (props.text || '').slice(0, 40)));
onMounted(() => {
    if (!shoeQuick.value || typeof localStorage === 'undefined') return;
    try {
        if (localStorage.getItem(seenKey.value)) open.value = false;
        else localStorage.setItem(seenKey.value, '1');
    } catch { /* private mode: leave it open */ }
});
</script>

<template>
    <div v-if="resolvedText && !hidden" class="howto" @click="open = !open">
        <div class="howto-head">📖 {{ t('common.howToDoThis') }} <span>{{ open ? '−' : '+' }}</span></div>
        <div v-if="open" class="howto-body">{{ resolvedText }}</div>
    </div>
</template>
