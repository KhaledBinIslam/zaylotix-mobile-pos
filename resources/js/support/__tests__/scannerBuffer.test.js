import { describe, expect, it } from 'vitest';
import { createScannerState, reduceScannerKey } from '../scannerBuffer.js';

/** Feeds a whole string as fast (1ms apart) keystrokes, then Enter, and returns the final scan result. */
function feedFast(chars, { gapMs = 1, startAt = 1000, opts } = {}) {
    let state = createScannerState();
    let t = startAt;
    for (const ch of chars) {
        ({ next: state } = reduceScannerKey(state, { key: ch, timestamp: t }, opts));
        t += gapMs;
    }
    return reduceScannerKey(state, { key: 'Enter', timestamp: t }, opts);
}

describe('reduceScannerKey', () => {
    it('recognizes a fast 13-digit barcode terminated by Enter', () => {
        const { scanned } = feedFast('8901234567890');
        expect(scanned).toBe('8901234567890');
    });

    it('recognizes Tab as a terminator too', () => {
        let state = createScannerState();
        let t = 0;
        for (const ch of '12345') {
            ({ next: state } = reduceScannerKey(state, { key: ch, timestamp: t }));
            t += 1;
        }
        const { scanned } = reduceScannerKey(state, { key: 'Tab', timestamp: t });
        expect(scanned).toBe('12345');
    });

    it('does not treat slow human typing as a scan', () => {
        // 100ms between keystrokes — far slower than the 30ms default threshold
        const { scanned } = feedFast('12345', { gapMs: 100 });
        expect(scanned).toBeNull();
    });

    it('rejects a code shorter than the minimum length even if fast', () => {
        const { scanned } = feedFast('12', { gapMs: 1 });
        expect(scanned).toBeNull();
    });

    it('a single slow keystroke in the middle of an otherwise-fast run breaks the streak', () => {
        let state = createScannerState();
        let t = 0;
        const fastPart = '123';
        for (const ch of fastPart) {
            ({ next: state } = reduceScannerKey(state, { key: ch, timestamp: t }));
            t += 1;
        }
        t += 200; // a human pause
        ({ next: state } = reduceScannerKey(state, { key: '4', timestamp: t }));
        t += 1;
        ({ next: state } = reduceScannerKey(state, { key: '5', timestamp: t }));
        t += 1;
        const { scanned } = reduceScannerKey(state, { key: 'Enter', timestamp: t });
        // the slow gap resets the buffer, so only "45" was ever fast-typed — too short
        expect(scanned).toBeNull();
    });

    /**
     * Liberty Bali live bug ("Product not found: C807"): a wired USB
     * scanner that presses Shift separately before EVERY uppercase
     * character used to get its buffer wiped on each Shift keydown — a
     * real "ZC807" came through as just "C807" (everything before the
     * last Shift lost). Shift is part of how a scanner types uppercase,
     * never a sign the scan ended.
     */
    it('keeps the buffer across per-character Shift presses (uppercase-typing scanners)', () => {
        let state = createScannerState();
        let t = 0;
        // Shift, Z, Shift, C, 8, 0, 7 — exactly how the failing scanner types "ZC807"
        for (const key of ['Shift', 'Z', 'Shift', 'C', '8', '0', '7']) {
            ({ next: state } = reduceScannerKey(state, { key, timestamp: t }));
            t += 1;
        }
        const { scanned } = reduceScannerKey(state, { key: 'Enter', timestamp: t });
        expect(scanned).toBe('ZC807');
    });

    it('a non-Shift control key mid-run still resets the buffer (human editing)', () => {
        let state = createScannerState();
        let t = 0;
        for (const ch of 'ABCD') {
            ({ next: state } = reduceScannerKey(state, { key: ch, timestamp: t }));
            t += 1;
        }
        ({ next: state } = reduceScannerKey(state, { key: 'Backspace', timestamp: t }));
        t += 1;
        const { scanned } = reduceScannerKey(state, { key: 'Enter', timestamp: t });
        expect(scanned).toBeNull();
    });

    it('slow human typing stays rejected even with interleaved Shift presses', () => {
        let state = createScannerState();
        let t = 0;
        // a human typing "ZC807" by hand: shift+letter pairs ~150ms apart
        for (const key of ['Shift', 'Z', 'Shift', 'C', '8', '0', '7']) {
            ({ next: state } = reduceScannerKey(state, { key, timestamp: t }));
            t += 150;
        }
        const { scanned } = reduceScannerKey(state, { key: 'Enter', timestamp: t });
        expect(scanned).toBeNull();
    });

    /**
     * Liberty Bali: long printed text codes scanned with a wireless scanner. One late batch of keystrokes
     * mid-code used to wipe the buffer and the till answered "not found: <the tail>".
     */
    describe('a wireless stall in the middle of a long code', () => {
        const LONG = 'CITY-BABY-50108-NNXXZ-COFFE-31';
        function feedWithStall(code, { at, stallMs, gapMs = 20, stalls = 1 }) {
            let state = createScannerState();
            let t = 1000;
            for (let i = 0; i < code.length; i++) {
                ({ next: state } = reduceScannerKey(state, { key: code[i], timestamp: t }));
                t += stalls > 0 && i >= at && i < at + stalls ? stallMs : gapMs;
            }
            return reduceScannerKey(state, { key: 'Enter', timestamp: t });
        }

        it('still reads the whole code after one 90ms stall', () => {
            expect(feedWithStall(LONG, { at: 14, stallMs: 90 }).scanned).toBe(LONG);
        });

        it('still reads the whole code after a 200ms stall', () => {
            expect(feedWithStall(LONG, { at: 14, stallMs: 200 }).scanned).toBe(LONG);
        });

        it('reads it across two or three separate stalls', () => {
            expect(feedWithStall(LONG, { at: 8, stallMs: 120, stalls: 3 }).scanned).toBe(LONG);
        });

        it('a pause over 300ms still splits the code exactly as it always did (the tail is what gets scanned)', () => {
            expect(feedWithStall(LONG, { at: 14, stallMs: 400 }).scanned).toBe('-NNXXZ-COFFE-31');
        });

        it('gives up after more stalls than a scan plausibly has', () => {
            expect(feedWithStall(LONG, { at: 6, stallMs: 100, stalls: 5 }).scanned).not.toBe(LONG);
        });

        it('a stall before the run is clearly a scanner (third character) still splits it, as before', () => {
            expect(feedWithStall('12345678', { at: 2, stallMs: 150 }).scanned).toBe('45678');
        });

        it('a stall right after the fourth character is already forgiven', () => {
            expect(feedWithStall('12345678', { at: 3, stallMs: 150 }).scanned).toBe('12345678');
        });

        it('a hand-typed code with a short rhythm is still not a scan', () => {
            expect(feedWithStall(LONG, { at: 0, stallMs: 80, gapMs: 80, stalls: 0 }).scanned).toBeNull();
        });
    });

    it('an empty Enter press (no buffer at all) never scans', () => {
        const state = createScannerState();
        const { scanned } = reduceScannerKey(state, { key: 'Enter', timestamp: 0 });
        expect(scanned).toBeNull();
    });

    it('respects custom minLength/maxGapMs options', () => {
        const opts = { minLength: 6, maxGapMs: 10 };
        const shortResult = feedFast('12345', { gapMs: 1, opts }); // 5 chars, below minLength 6
        expect(shortResult.scanned).toBeNull();

        const longResult = feedFast('123456', { gapMs: 1, opts });
        expect(longResult.scanned).toBe('123456');

        const tooSlowResult = feedFast('123456', { gapMs: 15, opts }); // above maxGapMs 10
        expect(tooSlowResult.scanned).toBeNull();
    });

    it('state resets cleanly after a successful scan for the next one', () => {
        const first = feedFast('11112222', { gapMs: 1 });
        expect(first.scanned).toBe('11112222');
        expect(first.next).toEqual(createScannerState());
    });
});
