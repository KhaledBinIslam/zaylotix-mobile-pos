/**
 * Strict article search (feature `shoe_strict_search`): an exact hit shows only itself, otherwise what starts with the typed text, otherwise nothing.
 * No typo matches, no sound-alikes. Mirrors app/Support/ArticleSearch.php — change both together.
 */
import { normalizeSearch } from '@/support/searchNormalize';

const compact = (normalized) => normalized.replace(/[^\p{L}\p{M}\p{N}]+/gu, '');

/** 0 = exact, 1 = starts with it, null = not this article */
export function articleTier(query, names, barcodes) {
    const q = normalizeSearch(query);
    const cq = compact(q);
    if (!cq) return null;
    if (barcodes.some((code) => code && normalizeSearch(code) === q)) return 0;

    const digits = /^\d+$/.test(cq);
    let best = null;
    for (const name of names) {
        const n = normalizeSearch(name || '');
        if (!n) continue;
        const cn = compact(n);
        if (cn === cq) return 0;
        const runs = n.match(/\d+/g) || [];
        if (digits && runs.includes(cq)) return 0;
        const words = n.split(/[^\p{L}\p{M}\p{N}]+/u).filter(Boolean);
        if (cn.startsWith(cq) || (digits && runs.some((r) => r.startsWith(cq))) || words.some((w) => w.startsWith(cq))) best = 1;
    }

    return best;
}

export function strictArticleFilter(products, query) {
    if (!String(query || '').trim()) return products;
    const tiered = products.map((p) => [p, articleTier(
        query,
        [p.name, p.name_en],
        [p.barcode, ...(p.variants || []).flatMap((v) => [v.barcode, v.scan_code])],
    )]);
    const wanted = tiered.some(([, tier]) => tier === 0) ? 0 : 1;

    return tiered.filter(([, tier]) => tier === wanted).map(([p]) => p);
}
