import { describe, it, expect } from 'vitest';
import { scanBoxSize, SCAN_BOX, SCAN_SUPERSAMPLE } from '../scanBoxSize';

describe('scanBoxSize', () => {
    it("is wide and short, matching a 1D barcode's shape, not a square", () => {
        const box = scanBoxSize(800, 600);
        expect(box.width).toBeGreaterThan(box.height);
    });

    it('never exceeds the viewfinder (html5-qrcode clamps it, which would move the frame)', () => {
        const box = scanBoxSize(300, 200);
        expect(box.width).toBeLessThanOrEqual(300);
        expect(box.height).toBeLessThanOrEqual(200);
    });

    it("is capped on a large viewfinder instead of growing unbounded — the cap is the drawn frame's cap", () => {
        const box = scanBoxSize(2000, 1500);
        expect(box.width).toBe(SCAN_BOX.maxWidth);
        expect(box.height).toBe(SCAN_BOX.height);
    });

    it('is noticeably wider than the old fixed 260x200 box on a typical phone viewfinder', () => {
        const box = scanBoxSize(360, 640); // a common portrait phone viewport width
        expect(box.width).toBeGreaterThan(260);
        expect(box.width).toBe(Math.floor(360 * SCAN_BOX.widthRatio));
    });

    it('works in the enlarged space the picture is laid out in, then equals the drawn frame once scaled back', () => {
        // the camera picture is laid out SCAN_SUPERSAMPLE times the screen's size (see #reader in app.css)
        const box = scanBoxSize(390 * SCAN_SUPERSAMPLE, 693 * SCAN_SUPERSAMPLE, SCAN_SUPERSAMPLE);
        // on screen that is 92% of 390px wide (358px) and 170px tall — what .scan-frame draws
        expect(box.width / SCAN_SUPERSAMPLE).toBeCloseTo(390 * SCAN_BOX.widthRatio, 0);
        expect(box.height / SCAN_SUPERSAMPLE).toBe(SCAN_BOX.height);

        // a wide screen: the width stops at the cap (480 screen pixels), the frame is the same
        const wide = scanBoxSize(1280 * SCAN_SUPERSAMPLE, 720 * SCAN_SUPERSAMPLE, SCAN_SUPERSAMPLE);
        expect(wide.width / SCAN_SUPERSAMPLE).toBe(SCAN_BOX.maxWidth);
        expect(wide.height / SCAN_SUPERSAMPLE).toBe(SCAN_BOX.height);
    });

    it('without an enlarged picture (factor 1, e.g. outside a browser) the box is in plain screen pixels', () => {
        const box = scanBoxSize(390, 693, 1);
        expect(box.height).toBe(SCAN_BOX.height);
        expect(box.width).toBe(Math.floor(390 * SCAN_BOX.widthRatio));
    });

    it("is tall enough for the decoder to cross every bar yet leaves the rest of the picture as the cashier's margin", () => {
        expect(SCAN_BOX.height).toBeGreaterThanOrEqual(120);
        expect(SCAN_BOX.height).toBeLessThanOrEqual(220);
    });
});
