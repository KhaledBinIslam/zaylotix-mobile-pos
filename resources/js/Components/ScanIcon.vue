<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

// The icon on every "scan a barcode" button. A shop with the shoe_clean_pos switch sees a barcode-scanner icon; everyone else the camera they always had.
const page = usePage();
const scanner = computed(() => (page.props.features || []).includes('shoe_clean_pos'));
</script>

<template>
    <svg v-if="scanner" data-test="scan-icon" viewBox="0 0 24 24" width="1.35em" height="1.35em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:inline-block;vertical-align:-0.3em">
        <path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2" />
        <path d="M7.5 8v8M10.5 8v8M13.5 8v8M16.5 8v8" />
    </svg>
    <template v-else>📷</template>
</template>
