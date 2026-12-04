/**
 * New Valance (shoe_quick) — the "amount actually paid" maths of the POS cart, kept out of the page so it can be tested on its own.
 *
 * The price of a shoe line is its MRP. The cashier types what the customer really pays PER PAIR; the difference is the discount, which is saved the way
 * every other line discount already is (sale_items.discount, a flat taka amount for the whole line = per-pair difference x pairs). Nothing here changes
 * what the server does with a discount — it only decides what number goes into that same field.
 */

const r2 = (n) => Math.round((Number(n) || 0) * 100) / 100;

/** Per-pair discount for a sold amount: MRP - sold, never below 0 (a sold amount above MRP is a confirmation case, not a negative discount). */
export function perPairDiscount(mrp, sold) {
    const m = Number(mrp) || 0;
    const s = sold === '' || sold == null ? m : Number(sold);
    if (!Number.isFinite(s)) return 0;
    return Math.max(0, r2(m - s));
}

/** The flat discount for the whole line (what goes into the checkout payload's `discount`): per-pair difference x pairs. */
export function lineDiscountFor(mrp, sold, qty) {
    return r2(perPairDiscount(mrp, sold) * (Number(qty) || 0));
}

/** The sold amount to SHOW for a line whose stored line discount is `lineDiscount`: MRP minus the per-pair share of it. */
export function soldFromLineDiscount(mrp, lineDiscount, qty) {
    const q = Number(qty) || 0;
    const per = q > 0 ? (Number(lineDiscount) || 0) / q : Number(lineDiscount) || 0;

    return r2((Number(mrp) || 0) - per);
}

/** True when the typed amount is more than the MRP — the cashier is asked to confirm before it is accepted (it is then clamped to the MRP: no negative discount). */
export function isAboveMrp(mrp, sold) {
    return (Number(sold) || 0) > (Number(mrp) || 0);
}

/** A sold amount that never exceeds the MRP and is never negative. */
export function clampSold(mrp, sold) {
    const m = Number(mrp) || 0;

    return Math.min(m, Math.max(0, r2(sold)));
}

/** One-tap amounts for a line: the MRP itself, then a few round "less" figures (50 / 100 off, 10% off rounded to 10). Unique, positive, never above the MRP. */
export function quickSoldOptions(mrp) {
    const m = Number(mrp) || 0;
    if (m <= 0) return [];
    const tenth = Math.round((m * 0.9) / 10) * 10;
    const out = [m, m - 50, m - 100, tenth].filter((x) => x > 0 && x <= m);

    return [...new Set(out.map(r2))].sort((a, b) => b - a);
}

/** The date/time presets of the late-entry screen, as "YYYY-MM-DDTHH:mm" strings in local time (what <input type="datetime-local"> takes). */
export function lateEntryPresets(now = new Date()) {
    const pad = (n) => String(n).padStart(2, '0');
    const fmt = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    const at = (daysAgo, h, m) => {
        const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() - daysAgo, h, m);
        return d > now ? now : d; // never in the future
    };

    return {
        now: fmt(now),
        yesterdayNoon: fmt(at(1, 13, 0)),
        yesterdayEvening: fmt(at(1, 19, 0)),
        twoDaysAgo: fmt(at(2, 13, 0)),
    };
}
