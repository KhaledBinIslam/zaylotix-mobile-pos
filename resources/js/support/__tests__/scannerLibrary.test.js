import { describe, it, expect, beforeEach, vi } from 'vitest';

// the real html5-qrcode and the .wasm are not needed to test the decisions
vi.mock('zxing-wasm/reader/zxing_reader.wasm?url', () => ({ default: '/build/assets/zxing_reader.wasm' }));
class FakeHtml5Qrcode {
    constructor() { this.qrcode = { secondaryDecoder: { name: 'zxing-js' }, primaryDecoder: { name: 'native' } }; }
    static getCameras() { return Promise.resolve([]); }
    start(id, cfg) { this.started = { id, cfg }; return Promise.resolve(); }
}
vi.mock('html5-qrcode', () => ({ Html5Qrcode: FakeHtml5Qrcode, Html5QrcodeSupportedFormats: { CODE_128: 1 } }));

import { ensureFastEngine, loadScannerLibrary, usingFastEngine, __resetScannerEngineForTests } from '../scannerLibrary';

beforeEach(() => __resetScannerEngineForTests());

describe('ensureFastEngine', () => {
    it('leaves a browser that has its own BarcodeDetector completely alone (Android Chrome)', async () => {
        const load = vi.fn();
        const win = { BarcodeDetector: class {} };
        expect(await ensureFastEngine({ win, load })).toBe(true);
        expect(load).not.toHaveBeenCalled();
        expect(usingFastEngine()).toBe(false);
    });

    it('loads the WebAssembly engine once when there is none (iPhone Safari), however many callers ask', async () => {
        const load = vi.fn().mockResolvedValue(undefined);
        const win = {};
        const [a, b, c] = await Promise.all([ensureFastEngine({ win, load }), ensureFastEngine({ win, load }), ensureFastEngine({ win, load })]);
        expect([a, b, c]).toEqual([true, true, true]);
        expect(load).toHaveBeenCalledTimes(1);
        expect(usingFastEngine()).toBe(true);
        expect(await ensureFastEngine({ win, load })).toBe(true);
        expect(load).toHaveBeenCalledTimes(1);
    });

    it('falls back (false, no throw) when the engine fails to load, and tries again on the next call', async () => {
        const load = vi.fn().mockRejectedValueOnce(new Error('wasm blocked')).mockResolvedValue(undefined);
        const win = {};
        expect(await ensureFastEngine({ win, load })).toBe(false);
        expect(usingFastEngine()).toBe(false);
        expect(await ensureFastEngine({ win, load })).toBe(true);
        expect(load).toHaveBeenCalledTimes(2);
    });

    it('falls back when the engine takes too long (weak connection) instead of leaving the camera closed', async () => {
        const load = vi.fn(() => new Promise(() => {})); // never settles
        expect(await ensureFastEngine({ win: {}, load, timeoutMs: 20 })).toBe(false);
        expect(usingFastEngine()).toBe(false);
    });
});

describe('loadScannerLibrary', () => {
    it('returns the stock html5-qrcode when the browser has its own detector — the Android path is untouched', async () => {
        const lib = await loadScannerLibrary({ win: { BarcodeDetector: class {} } });
        expect(lib.Html5Qrcode).toBe(FakeHtml5Qrcode);
        const scanner = new lib.Html5Qrcode();
        expect(scanner.qrcode.secondaryDecoder).toBeTruthy();
        scanner.start({}, { videoConstraints: { width: { ideal: 1280 } } });
        expect(scanner.started.cfg.videoConstraints.width.ideal).toBe(1280); // still 720p-class on the native path
    });

    it('returns the stock html5-qrcode when the fast engine failed to load — the old JavaScript decoder still scans', async () => {
        const lib = await loadScannerLibrary({ win: {}, load: () => Promise.reject(new Error('no wasm')) });
        expect(lib.Html5Qrcode).toBe(FakeHtml5Qrcode);
        expect(new lib.Html5Qrcode().qrcode.secondaryDecoder).toBeTruthy();
    });

    it('with the fast engine installed, keeps only that engine (no slow second-opinion decoder every other frame)', async () => {
        const lib = await loadScannerLibrary({ win: {}, load: async () => {} });
        const scanner = new lib.Html5Qrcode('reader', {});
        expect(scanner).toBeInstanceOf(FakeHtml5Qrcode);
        expect(scanner.qrcode.secondaryDecoder).toBeUndefined();
        expect(scanner.qrcode.primaryDecoder).toBeTruthy();
        expect(lib.Html5QrcodeSupportedFormats.CODE_128).toBe(1);
        expect(lib.Html5Qrcode.getCameras).toBeTypeOf('function'); // statics still inherited

        const original = { fps: 25, qrbox: 200, videoConstraints: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } } };
        await scanner.start({ facingMode: 'environment' }, original, () => {}, () => {});
        expect(scanner.started.cfg.videoConstraints).toMatchObject({ facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } });
        expect(original.videoConstraints.width.ideal).toBe(1280); // the caller's own options are not mutated
        expect(scanner.started.cfg.fps).toBe(25);
    });
});
