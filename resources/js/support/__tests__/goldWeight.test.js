import { describe, expect, it } from 'vitest';
import { convertKarat, label, oldGoldValue, price, split, toGrams, toPoints } from '../goldWeight';

describe('gold weights', () => {
    it('counts a vori as 960 points = 11.664 g', () => {
        expect(toPoints({ vori: 1 })).toBe(960);
        expect(toPoints({ anna: 16 })).toBe(960);
        expect(toPoints({ rati: 6 })).toBe(toPoints({ anna: 1 }));
        expect(toGrams(960)).toBeCloseTo(11.664, 6);
    });

    it('matches the jeweller\'s own screen: 2 anna 4 rati of 21K to 22K needs 1 anna 2 rati of pure gold', () => {
        const w = toPoints({ anna: 2, rati: 4 });
        expect(toGrams(w)).toBeCloseTo(1.944, 3);
        const r = convertKarat(w, 21, 22);
        expect(r.kind).toBe('pure');
        expect(r.add).toBe(80);
        expect(label(r.add)).toBe('1 আনা 2 রতি');
        expect(toGrams(r.add)).toBeCloseTo(0.972, 3);
        expect(label(r.total)).toBe('4 আনা');
        expect(toGrams(r.total)).toBeCloseTo(2.916, 3);
        expect(r.finalKarat).toBeCloseTo(22, 6);
    });

    it('lowers the karat with alloy and refuses a question with no answer', () => {
        const r = convertKarat(960, 22, 21);
        expect(r.kind).toBe('alloy');
        expect(r.finalKarat).toBeCloseTo(21, 6);
        expect(convertKarat(960, 22, 24)).toBeNull();
        expect(convertKarat(0, 21, 22)).toBeNull();
        expect(convertKarat(960, 30, 22)).toBeNull();
        expect(convertKarat(960, 22, 22).kind).toBe('same');
    });

    it('splits points back and prices a piece and old gold', () => {
        expect(split(960 + 120 + 30 + 5)).toEqual({ vori: 1, anna: 2, rati: 3, point: 5 });
        expect(price(480, 100000, 2500, 500)).toBe(53000);
        expect(oldGoldValue(960, 100000, 15)).toBe(85000);
    });
});
