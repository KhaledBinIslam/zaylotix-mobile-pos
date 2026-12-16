import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * New Valance (feature `shoe_quick`) — the one place the front end asks "is this the shoe-counter shop?" and keeps its day/night choice.
 * For every other shop `shoeQuick` is false and nothing here touches the page: no class, no attribute, no storage read.
 *
 * Night mode (black + yellow) is remembered per USER on this device (localStorage key valance_mode_u<id>), and exists only in this shop.
 *
 * `singleShop`: one outlet with no head office and no counters (New Balance) — screens hide their "counter" switches and words.
 * `shoe_theme_yellow`: the light theme is light yellow and white instead of white and maroon (class vm-yellow on <html>).
 * `shoe_theme_orange`: the same in light orange (classes vm-yellow + vm-orange; it wins when both switches are on).
 */
export function useShoeQuick() {
    const page = usePage();
    const shoeQuick = computed(() => (page.props.features || []).includes('shoe_quick'));
    const userId = computed(() => page.props.auth?.user?.id ?? 0);
    const mode = ref('light');
    const orange = computed(() => shoeQuick.value && (page.props.features || []).includes('shoe_theme_orange'));
    const yellow = computed(() => shoeQuick.value && (orange.value || (page.props.features || []).includes('shoe_theme_yellow')));
    const singleShop = computed(() => !!page.props.shop && !page.props.shop.parent_shop_id && !page.props.shop.is_head_office && (page.props.branches?.length ?? 0) <= 1);

    const key = () => `valance_mode_u${userId.value}`;
    function applyToHtml() {
        if (typeof document === 'undefined') return;
        const html = document.documentElement;
        if (shoeQuick.value) {
            html.classList.add('theme-newvalance');
            html.classList.toggle('vm-yellow', yellow.value);
            html.classList.toggle('vm-orange', orange.value);
            html.setAttribute('data-vmode', mode.value);
        } else if (html.classList.contains('theme-newvalance')) {
            // only ever undoes what this file itself did (e.g. an admin switched the feature off mid-session) — for every other shop this branch never runs
            html.classList.remove('theme-newvalance', 'vm-clean', 'vm-yellow', 'vm-orange');
            html.removeAttribute('data-vmode');
        }
    }
    function load() {
        if (!shoeQuick.value) return;
        try {
            const saved = localStorage.getItem(key());
            mode.value = saved === 'dark' ? 'dark' : 'light';
        } catch (e) { mode.value = 'light'; }
    }
    function setMode(next) {
        mode.value = next === 'dark' ? 'dark' : 'light';
        try { localStorage.setItem(key(), mode.value); } catch (e) { /* private mode: the choice just isn't remembered */ }
        applyToHtml();
    }
    const toggleMode = () => setMode(mode.value === 'dark' ? 'light' : 'dark');

    watch([shoeQuick, yellow, orange], () => { load(); applyToHtml(); }, { immediate: true });

    return { shoeQuick, singleShop, mode, setMode, toggleMode };
}
