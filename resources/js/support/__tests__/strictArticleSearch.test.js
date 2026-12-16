import { describe, expect, it } from 'vitest';
import { strictArticleFilter } from '@/support/strictArticleSearch';

const products = ['L-104', 'L-105', 'L-1045', 'L-204', 'G-104'].map((name, i) => ({ id: i + 1, name }));
const find = (q, list = products) => strictArticleFilter(list, q).map((p) => p.name);

describe('strictArticleFilter', () => {
    it('shows only the article itself when it exists', () => {
        expect(find('L-104')).toEqual(['L-104']);
        expect(find('l 104')).toEqual(['L-104']);
        expect(find('l104')).toEqual(['L-104']);
    });

    it('shows nothing when the article does not exist: no typo matches', () => {
        expect(find('L-106')).toEqual([]);
        expect(find('L-999')).toEqual([]);
        expect(find('L-304')).toEqual([]);
    });

    it('lists what starts with a half-typed article', () => {
        expect(find('L-10')).toEqual(['L-104', 'L-105', 'L-1045']);
    });

    it('takes the number alone', () => {
        expect(find('104')).toEqual(['L-104', 'G-104']);
        expect(find('১০৪')).toEqual(['L-104', 'G-104']);
    });

    it('finds an article by its barcode or a size barcode', () => {
        const list = [...products, { id: 9, name: 'B-7', variants: [{ barcode: '8801234567890', scan_code: 'ZV42' }] }];
        expect(find('8801234567890', list)).toEqual(['B-7']);
        expect(find('ZV42', list)).toEqual(['B-7']);
    });

    it('leaves the list alone while the box is empty', () => {
        expect(find('')).toEqual(products.map((p) => p.name));
    });
});
