<script setup>
import { onMounted, watch, ref, computed, nextTick } from 'vue';
import { labelSizeMm } from '@/support/labelSizes';
import { thermalModuleWidth, THERMAL_BAR_HEIGHT_MM, mmToPx } from '@/support/barcodeFit';

/** One printable barcode label card — shared by BarcodeLabels/Index.vue's real print run and Settings/ReceiptLabel.vue's live preview, so they can never visually drift apart. */
const props = defineProps({
    label: { type: Object, required: true }, // { name, variantLabel, barcode, scanCode, price, discount_price }
    shop: { type: Object, default: null },
    settings: { type: Object, required: true }, // Shop::LABEL_SETTINGS_DEFAULTS-shaped
    domId: { type: String, required: true }, // unique id for this card's <svg> — caller guarantees uniqueness across a print run
});

// Phase 43 (docs/BT_PRINT_PLAN.md) — fired once this card's barcode + header
// have actually finished drawing, so a caller doing a bulk html2canvas
// capture (the Bluetooth-print batch) knows precisely when it's safe to
// snapshot this card instead of guessing with a fixed delay.
const emit = defineEmits(['rendered']);

const headerFontSize = ref(14);
const headerEl = ref(null);
const cardEl = ref(null);

const headerText = computed(() => props.shop?.resolved_label_header || props.shop?.name || '');

// Phase 41 (docs/LABEL_PRINT_PLAN.md) — thermal-roll mode: fixed whole-dot
// barcode sizing for the XP-365B instead of the fill-to-width scale below.
// 'classic' (the default for every shop) keeps the old path byte-identical.
const thermal = computed(() => props.settings.print_mode === 'thermal');
const barcodeWarn = ref(''); // '' | 'onedot' | 'overflow'

// Phase 43 fix, generalized — the card previously had no fixed width/
// height of its own in EITHER mode; a thermal (Bluetooth) capture needs
// this for the html2canvas reason below, but classic (browser @page
// print) needed it just as much and didn't have it: without an explicit
// box size, .label-card's height is purely however tall its own content
// (name/variant/barcode/price) happens to be, and @page's mm size only
// bounds the PAGE, not this element -- so whenever a label's content got
// even slightly taller than the configured label height, the box grew
// past the page boundary and Chrome silently continued it onto the NEXT
// physical sticker instead of clipping it. Liberty Bali live: a bigger/
// bolder barcode (this same commit) reopened exactly that drift. Pinning
// every card to its true mm size, in every mode, makes `overflow: hidden`
// (label-card's own CSS) actually have a box to clip against.
//
// (Original Phase 43 note, still true for the Bluetooth path specifically:
// outside @media print, the on-screen preview grid used to size this card
// to its grid column, often a very different aspect ratio than the real
// label -- invisible on screen, but the Bluetooth capture (html2canvas on
// the LIVE on-screen DOM, never the @media print layout) then force-
// squeezed that wrong-aspect-ratio capture into the label's real pixel
// size, crushing most of the content.)
const cardSizeMm = computed(() => labelSizeMm(props.settings));

// A thermal sticker prints the shop name, the barcode (whose own text
// already identifies the article) and the price — nothing between the
// name and the bars. See THERMAL_BAR_HEIGHT_MM for why, and note that
// show_product_name/show_variant still apply in full to classic mode,
// where the label is a sheet-printed sticker with room to spare.
const showMiddleLines = computed(() => !thermal.value);

/**
 * Shrink-to-fit for the sticker header — mirrors render()'s own two-pass
 * JsBarcode width-measurement pattern below, but for text instead of SVG
 * bars. headerEl is a per-instance template ref (not a document-wide
 * selector), since a bulk print run renders many BarcodeLabelCards on the
 * same page at once and a shared `[data-barcode-header]` selector would
 * always resize the FIRST label on the page, not this one.
 */
async function fitHeaderText() {
    if (!props.settings.show_shop_name || !headerText.value || !headerEl.value) {
        headerFontSize.value = 14;
        return;
    }

    const container = headerEl.value.closest('.label-card');
    if (!container) return;

    const availableWidth = container.clientWidth - 12;
    // thermal: start at ~8pt so the 25mm height budget holds (the shrink
    // loop below still applies for a very long business name)
    let size = thermal.value ? 11 : 14;
    headerFontSize.value = size;
    headerEl.value.style.fontSize = size + 'px';

    await nextTick();

    // iterative, not a single division — a scaled-by-formula guess can still
    // overshoot slightly (font rendering isn't perfectly linear with size),
    // and the label must NEVER clip this text, so keep shrinking until it
    // genuinely fits or hits a floor too small to usefully shrink further
    while (headerEl.value.scrollWidth > availableWidth && size > 4) {
        size -= 1;
        headerEl.value.style.fontSize = size + 'px';
    }
    headerFontSize.value = size;
}

/**
 * docs/ARTICLE_SERIES_PLAN.md §10 — live scan failure, measured and
 * confirmed: a color/variant barcode's full descriptive text (the client's
 * explicit requirement — it stays on the label exactly as before) is
 * physically too long to print at a scannable module width on Khaled's
 * fixed-size label stock, no matter how the available width is used (a
 * dynamic fill-width pass alone, §9, wasn't enough — see the chat for the
 * measurements). So what the BARS actually encode (scanCode, e.g.
 * "ZV4821") is now deliberately a short id-derived code, decoupled from
 * what's PRINTED AS TEXT below them (label.barcode, unchanged) via
 * JsBarcode's own `text` option — encoding and the displayed string are
 * independent by design in that library, not a hack. Falls back to
 * encoding label.barcode itself when scanCode isn't given (the plain
 * product-level label, whose own barcode was already short before this
 * and was never the reported problem).
 *
 * The fill-width pass from §9 still applies on top of this — now against
 * the much shorter scanCode, so a label's bars end up both short AND as
 * thick as the label's own width allows.
 */
async function render() {
    if (!props.label.barcode) return;
    const { default: JsBarcode } = await import('jsbarcode');
    const el = document.getElementById(props.domId);
    if (!el) return;
    const displayValue = props.settings.show_barcode_number !== false;
    const encoded = props.label.scanCode || props.label.barcode;
    // fontSize here only ever reaches classic-mode output — the thermal
    // branch right below always re-passes its own fontSize: 8 regardless
    // of this value, so bumping it never touches Baby Park's dot-exact
    // calibrated thermal labels.
    // height/margin trimmed well below the original 22/2 to compensate: a
    // taller fontSize grows the SVG's total height too, and this card's
    // fixed physical size clips (overflow: hidden) whatever doesn't fit --
    // the price line is last in the stack, so it's the first casualty of a
    // block that grew. Card padding (221) and this margin both cut too,
    // so the net footprint lands smaller than the pre-fontSize-bump
    // original, not just "compensated back to even."
    const opts = { format: 'CODE128', height: isBig.value ? 17 : 20, fontSize: 11, fontOptions: 'bold', margin: isBig.value ? 0 : 1, displayValue, text: props.label.barcode };

    // Phase 41 thermal mode — a fixed whole-dot module width (2 dots =
    // 0.25mm at 203dpi, 1 dot if the value is long), NEVER the fractional
    // fill-to-width scale of the classic branch below: fractional module
    // widths rasterize to uneven bars on a thermal head and scanning dies.
    // Bars ~8mm tall per the 25mm height budget (docs/LABEL_PRINT_PLAN.md).
    if (thermal.value) {
        const usableMm = labelSizeMm(props.settings).width - 5; // 2×2.5mm quiet zone target
        const fit = thermalModuleWidth(encoded, usableMm);
        barcodeWarn.value = fit.fits ? (fit.twoDot ? '' : 'onedot') : 'overflow';
        if (!fit.fits) {
            el.replaceChildren(); // warning text below takes the label instead
            return;
        }
        try {
            // 9mm bars + 8px text: Khaled's explicit live priority is that
            // NOTHING ever gets clipped — a long SKU line at 10px printed
            // wider than the 38mm label (sides cut off), and the taller
            // stack pushed the price off the sticker's bottom. Smaller but
            // complete beats bigger but cut; the scale:3 supersampled
            // capture keeps 8px legible on the thermal head.
            JsBarcode(el, encoded, { ...opts, margin: 0, height: isBig.value ? 20 : mmToPx(THERMAL_BAR_HEIGHT_MM), fontSize: 8, width: mmToPx(fit.moduleMm) });
        } catch (e) { /* invalid barcode value for CODE128 — leave blank */ }
        return;
    }

    try {
        // Dot-aligned instead of the old fractional fill-to-width scale
        // (measured off the on-screen .label-card's clientWidth, which
        // never actually corresponds to the PRINTED physical width once
        // @media print's own @page size takes over). Liberty Bali live:
        // "barcode scan hocche na" on a USB thermal printer (RP400H) --
        // a thermal head can't render a fractional-pixel bar width evenly
        // at its own fixed dot pitch, the exact failure Phase 41 already
        // diagnosed and fixed for the Bluetooth/XP-365B path. Whole-dot
        // alignment never hurts a non-thermal "classic" printer either,
        // so this isn't limited to print_mode:'thermal' anymore.
        const usableMm = labelSizeMm(props.settings).width - 5;
        const fit = thermalModuleWidth(encoded, usableMm);
        barcodeWarn.value = fit.fits ? '' : 'overflow';
        JsBarcode(el, encoded, { ...opts, width: mmToPx(fit.moduleMm) });
    } catch (e) { /* invalid barcode value for CODE128 — leave blank */ }
}

/** 'big' template: every line is sized off --bk, which steps down only until the whole stack fits the sticker. */
function fitBig() {
    const el = cardEl.value;
    if (!isBig.value || !el) return;
    const head = el.querySelector('.label-big-head');
    for (let k = 100; k >= 50; k -= 4) {
        el.style.setProperty('--bk', String(k / 100));
        if (el.scrollHeight <= el.clientHeight + 1 && (!head || head.scrollWidth <= head.clientWidth + 1)) break;
    }
}

onMounted(async () => {
    // 'rendered' MUST fire even if drawing this one card fails. The print
    // path waits for one per label before it rasterizes anything, so a
    // single throw in render() or fitHeaderText() used to strand that
    // count below the total and the whole batch then hung with no error
    // at all — the "print dile kaj korche na" Khaled reported. A card
    // that failed to draw is still a card the batch can get on without.
    try {
        await render();
        await nextTick();
        await fitHeaderText();
        fitBig();
    } catch (e) {
        /* leave this card as it is — never block the rest of the batch */
    } finally {
        emit('rendered');
    }
});

// SEAMAN Phase 7 — undefined/'classic' for every pre-existing shop
const sym = computed(() => (props.settings.price_style === 'tk' ? 'TK - ' : '৳'));
const isDetailed = computed(() => props.settings.template === 'detailed');
// shoe_label_big: article and size/colour as their own lines under the bars, as big as the shop name
const isBig = computed(() => props.settings.template === 'big');

watch(() => [props.label.barcode, props.settings.show_barcode_number, props.settings.print_mode], render);
watch(() => [props.shop?.resolved_label_header, props.shop?.name, props.settings.show_shop_name], async () => {
    await nextTick();
    fitHeaderText();
    fitBig();
}, { flush: 'post' });
watch(() => [props.label.name, props.label.variantLabel, props.label.price, props.label.discount_price, props.settings], () => fitBig(), { flush: 'post', deep: true });
</script>

<template>
    <div ref="cardEl" class="label-card" :class="{ thermal, big: isBig }" :style="{ width: cardSizeMm.width + 'mm', height: cardSizeMm.height + 'mm', margin: '0 auto' }">
        <!-- SEAMAN Phase 7 — 'detailed' template: website on top, the
             name/brand/size lines BELOW the bars; every other shop's card
             renders exactly as before -->
        <div v-if="isDetailed && headerText" class="label-site">{{ headerText }}</div>
        <template v-if="isBig">
            <div v-if="settings.show_shop_name && headerText" class="label-big label-big-head">{{ headerText }}</div>
            <div v-if="label.name || label.variantLabel" class="label-big label-big-detail">
                <span v-if="label.name">{{ label.name }}</span>
                <span v-if="label.variantLabel">{{ label.variantLabel }}</span>
            </div>
        </template>
        <div v-if="!isDetailed && !isBig && settings.show_shop_name && headerText" class="label-head">
            <div ref="headerEl" class="label-shop" :style="{ fontSize: headerFontSize + 'px' }">{{ headerText }}</div>
        </div>
        <!-- name + variant on one line, not two -- frees vertical room for
             a bigger/bolder barcode below. Only ever reached by the plain
             (non-detailed) template with showMiddleLines true, i.e.
             classic-mode, non-detailed shops -- Baby Park's thermal labels
             skip this block entirely (showMiddleLines is false there) and
             Seaman's own 'detailed' lines are at 215-218, untouched. -->
        <div v-if="!isDetailed && !isBig && showMiddleLines && (settings.show_product_name || (settings.show_variant && label.variantLabel))" class="label-name">
            <template v-if="settings.show_product_name">{{ label.name }}</template><template v-if="settings.show_variant && label.variantLabel">{{ settings.show_product_name ? ' ' : '' }}{{ label.variantLabel }}</template>
        </div>
        <!-- Phase 41 — never shrink a too-long barcode silently: say so.
             Screen-only (no-print): the preview is a mandatory tap before
             printing, so the warning is always seen before paper is used. -->
        <div v-if="barcodeWarn === 'overflow'" class="label-warn no-print">⚠ বারকোডটি এই লেবেলের জন্য খুব লম্বা — ছাপা হয়নি</div>
        <div v-else-if="thermal && barcodeWarn === 'onedot'" class="label-warn no-print">⚠ লম্বা বারকোড — সরু বারে ছাপা হবে, স্ক্যান টেস্ট করে নিন</div>
        <svg :id="domId"></svg>
        <template v-if="isDetailed">
            <div class="label-name">{{ label.name }}</div>
            <div class="label-variant">{{ (label.brandName || 'Brand: Nil') + (label.variantLabel ? '  |  Size: ' + label.variantLabel : '') }}</div>
        </template>
        <div v-if="settings.price_mode !== 'none'" class="label-price">
            <!-- detailed template never shows ৳0 — "Price: Nil" instead -->
            <b v-if="isDetailed && !(Number(label.price) > 0) && !(Number(label.discount_price) > 0)" class="label-price-disc">Price: Nil</b>
            <template v-else-if="settings.price_mode === 'both' && label.discount_price">
                <span class="label-price-reg">নিয়মিত {{ sym }}{{ Math.round(label.price) }}</span>
                <b class="label-price-disc">ছাড় {{ sym }}{{ Math.round(label.discount_price) }}</b>
            </template>
            <b v-else class="label-price-disc" :class="{ tk: settings.price_style === 'tk' }">{{ sym }}{{ Math.round(label.discount_price || label.price) }}</b>
        </div>
    </div>
</template>

<style>
.label-card { border: 1px dashed #999; border-radius: 6px; padding: 3px; text-align: center; overflow: hidden; box-sizing: border-box; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.label-head { display: flex; align-items: center; justify-content: center; margin-bottom: 1px; width: 100%; }
.label-shop { font-weight: 900; color: #000; white-space: nowrap; line-height: 1.1; max-width: 100%; }
/* Baby Park live: a long article+size/colour line ("80001 40-41,
   BLACK-RED") used to stay on one nowrap/ellipsis line, which on a narrow
   38mm label either cut the colour off mid-word or visually rode up over
   the barcode below it once the browser's own text-overflow rendering
   disagreed with this card's fixed height. Wrapping to up to 2 lines
   (clamped, not unbounded — a 3rd+ line would push the price off the
   sticker) reads the WHOLE line instead of guessing from a fragment. */
.label-name { font-size: 11px; font-weight: 800; margin-bottom: 1px; color: #000; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; line-height: 1.15; max-width: 100%; }
.label-site { font-size: 7px; font-weight: 900; color: #000; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%; }
.label-variant { font-size: 9px; font-weight: 800; color: #000; margin-bottom: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.label-price { font-size: 12px; color: #000; margin-top: 1px; display: flex; flex-direction: column; align-items: center; gap: 0; line-height: 1.15; }
.label-price-reg { font-size: 8px; color: #888; text-decoration: line-through; }
.label-price-disc { font-size: 12px; }
.label-price-disc.tk { font-size: 16px; }
.label-card.thermal .label-price-disc.tk { font-size: 14px; }
.label-card svg { display: block; margin: 1px auto; max-width: 100%; }

/* Phase 41 — thermal-roll mode: everything pure black (grey fades on a
   thermal head), tight line-height so all six lines fit the 25mm budget.
   Classic mode's rules above stay untouched for every other shop. */
/* flex-start (not center): with the XP-365B's small residual start
   offset, vertically-centered content put dead space at the TOP and
   pushed the price line off the bottom of the physical sticker —
   top-aligning keeps all slack at the bottom where it can absorb the
   offset harmlessly. */
.label-card.thermal { line-height: 1; justify-content: flex-start; padding: 2px 6px; }
.label-card.thermal .label-price-disc { font-size: 10px; }
/* max boldness on every thermal line: thin 600/700-weight strokes come
   out of the capture→downscale→1-bit pipeline broken/faint on the
   thermal head (live print evidence) — the 900-weight shop name was the
   only line that printed solid. */
.label-card.thermal .label-name,
.label-card.thermal .label-variant,
.label-card.thermal .label-price { font-weight: 900; }
.label-card.thermal .label-variant { color: #000; }
.label-card.thermal .label-price-reg { color: #000; }
.label-card.thermal svg { max-width: none; }

/* A thermal sticker is only three blocks now (name, barcode, price) —
   the taller bars take most of the height the two dropped text lines
   freed, and these fixed margins spend the rest so the three don't sit
   crammed against the top edge. Deliberately fixed margins rather than
   auto/space-between — every line's distance from the TOP of the label
   stays predictable, which is what this printer's residual start offset
   needs (see the flex-start note above), and the price never gets pushed
   onto the sticker's bottom edge where an offset would clip it.
   flex-shrink: 0 — the card's height is fixed, so without it an over-tall
   run of content squeezes every box while the text and bars inside keep
   their real size, which is what made the barcode's white background
   paint over the lines above it on a live print. */
.label-card.thermal > * { flex-shrink: 0; }
.label-card.thermal .label-head { margin-bottom: 5px; }
.label-card.thermal svg { margin: 0 auto 3px; }
/* 1.25, not the 1.1 above: at 1.1 a descender ("y" in "Liberty") hangs
   BELOW its own line box, so the barcode — which is positioned from that
   box's bottom edge — printed straight through the tail of the shop
   name. Containing the glyphs in the box is what actually fixes it; the
   margin above is then real, visible breathing room. */
.label-card.thermal .label-shop { line-height: 1.25; }
/* 'big' template (New Balance, 50 x 30 mm). After the thermal rules so it wins over them; other templates never carry .big */
.label-card.big { --bk: 1; padding: 2px 3px; justify-content: safe center; }
.label-card.big > * { flex-shrink: 0; }
.label-big { font-weight: 900; color: #000; line-height: 1.02; max-width: 100%; }
.label-big-head, .label-big-detail { font-size: calc(21px * var(--bk)); }
.label-big-head { white-space: nowrap; overflow: hidden; width: 100%; }
/* article and size/colour share a line while they fit; otherwise size/colour moves down whole, still above the bars */
.label-big-detail { display: flex; flex-wrap: wrap; justify-content: center; column-gap: .35em; width: 100%; }
.label-big-detail span { max-width: 100%; overflow-wrap: anywhere; }
.label-card.big svg { margin: 1px auto; }
.label-card.big .label-price { margin-top: 0; line-height: 1.02; font-weight: 900; }
.label-card.big .label-price-disc, .label-card.big .label-price-disc.tk { font-size: calc(23px * var(--bk)); }
.label-card.big .label-price-reg { font-size: calc(12px * var(--bk)); }
.label-warn { font-size: 8px; font-weight: 700; color: #c0392b; }
/* The dashed border is an on-screen boundary guide only -- BarcodeLabels/
   Index.vue already sets border:none under @media print, but that rule
   and this component's own unconditional border live in different
   bundled files, and equal-specificity + load order let this one win on
   some builds (Liberty Bali live: a dashed line kept printing on every
   sticker). !important here makes it unambiguous regardless of order. */
@media print {
    .label-card { border: none !important; }
}
</style>
