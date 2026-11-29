<script setup>
// The app-wide safety net against a WHITE SCREEN (stability audit 2026-11-28).
//
// 81 of the 110 pages put <AppLayout> inside their own template, so a render error in a page's own template used to
// take the layout, the navigation and everything else with it: an empty screen, no message, nothing to tap. Vue has no
// built-in boundary and the app had none. This component sits above Inertia's <App> and catches what any page,
// widget or event handler throws:
//   - the screen still has usable content (one card/widget failed)  → a slim, dismissible banner; the page stays usable
//   - nothing usable is left (blank)                                 → a full-screen recovery card: reload / home / back
// The error is logged to the server like every other client error (reportClientError). A successful navigation clears
// it, so one broken page never poisons the next one. Text is bilingual so it needs no i18n or layout to render.
import { nextTick, onBeforeUnmount, onErrorCaptured, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { reportClientError } from '@/support/reportClientError';
import { useI18n } from '@/composables/useI18n';

const failed = ref(false);
const blank = ref(false);
const dismissed = ref(false);

// is anything useful left on screen, apart from our own recovery UI?
function screenIsBlank() {
    const app = document.getElementById('app');
    if (!app) return true;
    const rest = [...app.children].filter((el) => !el.hasAttribute('data-aeb'));
    return rest.length === 0 || rest.every((el) => (el.innerText || '').trim().length < 12);
}

let failedUrl = '';

onErrorCaptured((err, _instance, info) => {
    reportClientError(err, 'render:' + info);
    failed.value = true;
    dismissed.value = false;
    failedUrl = window.location.pathname + window.location.search;
    // let Vue finish patching what it can, then see what is actually left
    nextTick(() => setTimeout(() => { blank.value = screenIsBlank(); }, 80));
    return false; // handled here — do not let it escape as an unhandled error
});

// Moving on to a DIFFERENT page gives the next one a clean start. Inertia also fires 'navigate' for the very page that
// just failed (its initial visit completes right after the failed mount, and a reload lands on it again) — that one
// must not wipe the message, or the white screen comes straight back.
const stopNavListener = router.on('navigate', (event) => {
    if (failed.value && (event.detail?.page?.url || '') === failedUrl) return;
    failed.value = false;
    blank.value = false;
    dismissed.value = false;
});
onBeforeUnmount(() => stopNavListener());

// useI18n reads the user's language from Inertia's shared props; if even that is unavailable we show both languages.
// (Everything here is wrapped: the recovery UI must never be the thing that throws.)
let t = (k) => k;
try { t = useI18n().t; } catch { /* keep the key-as-text fallback below */ }
const say = (key, bn, en) => {
    try { const v = t(key); if (v && v !== key) return v; } catch { /* fall through */ }
    return `${bn} / ${en}`;
};
// template expressions cannot see window globals, so the actions live here
const reload = () => window.location.reload();
const goBack = () => window.history.back();
</script>

<template>
    <slot />
    <div v-if="failed && blank" data-aeb class="aeb-full" role="alert">
        <div class="aeb-card">
            <div class="aeb-icon">⚠️</div>
            <h2>{{ say('boundary.title', 'পেজটি দেখাতে সমস্যা হয়েছে', 'This page could not be displayed') }}</h2>
            <p>{{ say('boundary.body', 'আপনার তথ্য নিরাপদ আছে। পেজটি আবার লোড করুন, না হলে হোমে যান।', 'Your data is safe. Reload the page, or go Home.') }}</p>
            <button type="button" class="aeb-btn primary" @click="reload">↻ {{ say('boundary.reload', 'আবার লোড করুন', 'Reload') }}</button>
            <a class="aeb-btn" href="/app/home">🏠 {{ say('boundary.home', 'হোম', 'Home') }}</a>
            <button type="button" class="aeb-btn" @click="goBack">← {{ say('boundary.back', 'ফিরে যান', 'Go back') }}</button>
        </div>
    </div>
    <div v-else-if="failed && !dismissed" data-aeb class="aeb-bar" role="alert">
        <span>⚠️ {{ say('boundary.bar', 'এই পেজের একটি অংশ দেখাতে সমস্যা হয়েছে।', 'Part of this page could not be displayed.') }}</span>
        <button type="button" @click="reload">↻ {{ say('boundary.reload', 'আবার লোড করুন', 'Reload') }}</button>
        <button type="button" aria-label="close" @click="dismissed = true">✕</button>
    </div>
</template>

<style scoped>
.aeb-full { position: fixed; inset: 0; z-index: 100000; display: flex; align-items: center; justify-content: center; padding: 20px; background: var(--bg, #f6f7f5); }
.aeb-card { width: 100%; max-width: 380px; text-align: center; background: #fff; border-radius: 18px; padding: 28px 22px; box-shadow: 0 10px 40px rgba(0, 0, 0, 0.12); }
.aeb-icon { font-size: 40px; margin-bottom: 6px; }
.aeb-card h2 { font-size: 18px; margin: 0 0 8px; color: #1a1a1a; }
.aeb-card p { font-size: 14px; margin: 0 0 18px; color: #555; line-height: 1.5; }
.aeb-btn { display: block; width: 100%; box-sizing: border-box; margin-top: 10px; padding: 13px; border-radius: 12px; border: 1.5px solid #d6d9d4; background: #fff; color: #222; font-size: 15px; font-weight: 700; text-decoration: none; cursor: pointer; }
.aeb-btn.primary { background: var(--green, #1fa463); border-color: var(--green, #1fa463); color: #fff; }
.aeb-bar { position: fixed; top: 0; left: 0; right: 0; z-index: 100000; display: flex; align-items: center; gap: 10px; padding: 10px 14px; background: #fff3cd; color: #664d03; font-size: 13px; border-bottom: 1px solid #ffe69c; }
.aeb-bar span { flex: 1; }
.aeb-bar button { border: 0; background: transparent; color: inherit; font-weight: 700; font-size: 13px; cursor: pointer; padding: 4px 6px; }
</style>
