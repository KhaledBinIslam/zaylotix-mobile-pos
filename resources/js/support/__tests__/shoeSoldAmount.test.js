import { describe, expect, it } from 'vitest';
import { clampSold, isAboveMrp, lateEntryPresets, lineDiscountFor, perPairDiscount, quickSoldOptions, soldFromLineDiscount } from '../shoeSoldAmount';

describe('shoe sold amount -> discount', () => {
    it('discount per pair is MRP minus what was paid', () => {
        expect(perPairDiscount(2500, 2300)).toBe(200);
        expect(perPairDiscount(2500, 2500)).toBe(0);
    });

    it('an empty box means "paid the MRP", no discount', () => {
        expect(perPairDiscount(2500, '')).toBe(0);
        expect(perPairDiscount(2500, null)).toBe(0);
    });

    it('never goes negative when more than the MRP is typed', () => {
        expect(perPairDiscount(2500, 2700)).toBe(0);
        expect(isAboveMrp(2500, 2700)).toBe(true);
        expect(isAboveMrp(2500, 2500)).toBe(false);
        expect(clampSold(2500, 2700)).toBe(2500);
        expect(clampSold(2500, -5)).toBe(0);
    });

    it('the stored line discount is per-pair difference x pairs', () => {
        expect(lineDiscountFor(2500, 2300, 3)).toBe(600);
        expect(lineDiscountFor(1999.5, 1800, 2)).toBe(399);
        expect(lineDiscountFor(2500, 2500, 4)).toBe(0);
    });

    it('shows back the same sold amount from a stored line discount (round trip)', () => {
        for (const [mrp, sold, qty] of [[2500, 2300, 3], [1999, 1750, 2], [800, 800, 1], [3333.33, 3000, 3]]) {
            const stored = lineDiscountFor(mrp, sold, qty);
            expect(soldFromLineDiscount(mrp, stored, qty)).toBeCloseTo(sold, 2);
        }
    });

    it('a changed quantity keeps the per-pair amount', () => {
        const stored = lineDiscountFor(2500, 2300, 1); // 200 for one pair
        expect(soldFromLineDiscount(2500, stored * 2, 2)).toBe(2300);
    });

    it('quick amounts are unique, positive, descending and never above the MRP', () => {
        const q = quickSoldOptions(2500);
        expect(q[0]).toBe(2500);
        expect(q).toContain(2450);
        expect(q).toContain(2400);
        expect(q).toContain(2250);
        expect(new Set(q).size).toBe(q.length);
        expect([...q].sort((a, b) => b - a)).toEqual(q);
        expect(quickSoldOptions(60).every((x) => x > 0 && x <= 60)).toBe(true);
        expect(quickSoldOptions(0)).toEqual([]);
    });

    it('late-entry presets are never in the future and are well formed', () => {
        const now = new Date(2026, 11, 4, 10, 30); // 4 Dec 2026 10:30
        const p = lateEntryPresets(now);
        expect(p.now).toBe('2026-12-04T10:30');
        expect(p.yesterdayNoon).toBe('2026-12-03T13:00');
        expect(p.twoDaysAgo).toBe('2026-12-02T13:00');
        for (const v of Object.values(p)) {
            expect(v).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/);
            expect(new Date(v) <= now).toBe(true);
        }
    });
});
