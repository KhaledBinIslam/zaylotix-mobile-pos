// Bangladeshi gold weights — the same arithmetic as app/Support/GoldWeight.php (change both together).
// 1 ভরি = 16 আনা, 1 আনা = 6 রতি, 1 রতি = 10 পয়েন্ট => 1 ভরি = 960 পয়েন্ট = 11.664 গ্রাম.
export const POINTS_PER_RATI = 10;
export const POINTS_PER_ANNA = 60;
export const POINTS_PER_VORI = 960;
export const GRAMS_PER_VORI = 11.664;

const n = (v) => {
    const x = Number(v);
    return Number.isFinite(x) && x > 0 ? x : 0;
};

export const toPoints = ({ vori, anna, rati, point } = {}) => n(vori) * POINTS_PER_VORI + n(anna) * POINTS_PER_ANNA + n(rati) * POINTS_PER_RATI + n(point);

export const toGrams = (points) => (points / POINTS_PER_VORI) * GRAMS_PER_VORI;

export const gramsToPoints = (grams) => (n(grams) / GRAMS_PER_VORI) * POINTS_PER_VORI;

export function split(points) {
    const p = Math.max(0, Math.round(points));
    return {
        vori: Math.floor(p / POINTS_PER_VORI),
        anna: Math.floor((p % POINTS_PER_VORI) / POINTS_PER_ANNA),
        rati: Math.floor((p % POINTS_PER_ANNA) / POINTS_PER_RATI),
        point: p % POINTS_PER_RATI,
    };
}

export function label(points) {
    const s = split(points);
    const names = { vori: 'ভরি', anna: 'আনা', rati: 'রতি', point: 'পয়েন্ট' };
    const parts = Object.keys(names).filter((k) => s[k] > 0).map((k) => `${s[k]} ${names[k]}`);
    return parts.length ? parts.join(' ') : '0 আনা';
}

/**
 * How much must be added to move gold from one karat to another.
 * Up: add 24K pure gold — (w*c1 + x*24) / (w + x) = c2  =>  x = w (c2 - c1) / (24 - c2).
 * Down: add alloy (খাদ) — w*c1 / (w + x) = c2  =>  x = w (c1 - c2) / c2.
 * Returns null when the question has no answer (no weight, karat outside 1..24, or "reach 24K by adding 24K").
 */
export function convertKarat(points, current, target) {
    const w = Number(points);
    const c1 = Number(current);
    const c2 = Number(target);
    if (!(w > 0) || !(c1 > 0) || !(c2 > 0) || c1 > 24 || c2 > 24) return null;
    if (c2 === c1) return { kind: 'same', add: 0, total: w, finalKarat: c1 };
    if (c2 > c1) {
        if (c2 >= 24) return null;
        const add = (w * (c2 - c1)) / (24 - c2);
        return { kind: 'pure', add, total: w + add, finalKarat: (w * c1 + add * 24) / (w + add) };
    }
    const add = (w * (c1 - c2)) / c2;
    return { kind: 'alloy', add, total: w + add, finalKarat: (w * c1) / (w + add) };
}

export const price = (points, ratePerVori, making = 0, stone = 0) => Math.round((points / POINTS_PER_VORI) * n(ratePerVori) + n(making) + n(stone));

/** what a customer's old gold is worth: its weight at the day's rate, less the shop's deduction percentage */
export const oldGoldValue = (points, ratePerVori, deductPercent = 0) => Math.round((points / POINTS_PER_VORI) * n(ratePerVori) * (1 - Math.min(100, n(deductPercent)) / 100));
