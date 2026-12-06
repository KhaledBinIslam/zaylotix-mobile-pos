/**
 * The one place that loads the camera-scanner library (html5-qrcode) — every 📷 button goes through loadScannerLibrary().
 *
 * Liberty Bali, 2026-12-06: "iphone e scan onk somoy nicche … ekdom real hardware scanner moto". Measured (tests/QA/browser/camera-speed.js):
 * Android Chrome has a native BarcodeDetector, so html5-qrcode reads with the phone's own fast engine. iPhone Safari (and desktop Chrome on
 * Windows) has none, so html5-qrcode fell back to ZXing-JS — pure JavaScript, which could not read a label less than ~1.3 pixels per bar in the
 * picture at all (a small or far-away label — and an iPhone cannot focus closer than ~12 cm, so every label is small), which is why the cashier had to
 * "hold it close for a long time".
 *
 * The fix: where there is NO native detector, install the zxing-cpp engine (the npm package `barcode-detector`, a WebAssembly build of the same
 * C++ reader that Google's own detector family uses) as `window.BarcodeDetector`. html5-qrcode already knows how to use a BarcodeDetector, so nothing
 * else changes. The .wasm file is served from this site (/build/assets), never from a CDN — a shop must keep scanning with a weak connection.
 *
 * Safety nets, because a scanner that does not open is far worse than a slow one:
 *   - a browser that has its own BarcodeDetector (Android Chrome) is left completely alone — the same path as before this file existed;
 *   - if the WebAssembly engine cannot be loaded or started (old iOS, no WASM, offline first visit, 6 s timeout), the scanner opens exactly as it
 *     did before, with the JavaScript decoder;
 *   - html5-qrcode alternates the native decoder with its JavaScript one, frame by frame, as a "second opinion" — with the fast engine in place that
 *     alternation would make every second frame slow again, so on the polyfilled path only the fast engine is kept;
 *   - on that path the camera is asked for 1080p instead of 720p (the JavaScript decoder needed the smaller frame to stay quick, this one does not).
 */
import wasmUrl from 'zxing-wasm/reader/zxing_reader.wasm?url';

export const WASM_TIMEOUT_MS = 6000;

/** the fast engine decodes a 1080p frame quickly, and 1.5x the pixels is what lets it read a small / far label (720p was chosen for the JavaScript decoder) */
export const FAST_ENGINE_VIDEO = { width: { ideal: 1920 }, height: { ideal: 1080 } };

let enginePromise = null;

/** true once window.BarcodeDetector is the zxing-cpp one we installed (not the browser's own) */
let polyfilled = false;
export const usingFastEngine = () => polyfilled;

function withTimeout(promise, ms) {
    return new Promise((resolve, reject) => {
        const t = setTimeout(() => reject(new Error('barcode engine timeout')), ms);
        promise.then((v) => { clearTimeout(t); resolve(v); }, (e) => { clearTimeout(t); reject(e); });
    });
}

/**
 * Resolves true when a fast BarcodeDetector is available (the browser's own, or our WebAssembly one), false when the caller must carry on with
 * the JavaScript decoder. Never rejects. The loading is shared, so calling it early (warmScannerEngine) makes the later 📷 tap instant.
 */
export function ensureFastEngine({ win = typeof window !== 'undefined' ? window : null, load = defaultLoad, timeoutMs = WASM_TIMEOUT_MS } = {}) {
    if (!win) return Promise.resolve(false);
    if (polyfilled || 'BarcodeDetector' in win) return Promise.resolve(true); // ours is installed, or the browser has its own engine
    if (!enginePromise) {
        enginePromise = withTimeout(load(win), timeoutMs)
            .then(() => { polyfilled = true; return true; })
            .catch(() => { enginePromise = null; return false; }); // next 📷 may try again
    }

    return enginePromise;
}

async function defaultLoad(win) {
    const mod = await import('barcode-detector/ponyfill');
    // the ponyfill does not touch window.BarcodeDetector by itself — we install it only after the WASM really started
    await mod.prepareZXingModule({
        overrides: { locateFile: (path, prefix) => (path.endsWith('.wasm') ? wasmUrl : prefix + path) },
        fireImmediately: true,
    });
    if (!('BarcodeDetector' in win)) win.BarcodeDetector = mod.BarcodeDetector;
}

/** start fetching the engine in the background (call it when the page is idle), so the first 📷 tap does not wait for the download */
export function warmScannerEngine(opts) {
    return ensureFastEngine(opts);
}

/**
 * Drop-in for `await import('html5-qrcode')`: returns { Html5Qrcode, Html5QrcodeSupportedFormats, ... }. When the fast engine is ours, the
 * Html5Qrcode handed back keeps only that engine (see the note above about the alternating "second opinion").
 */
export async function loadScannerLibrary(opts) {
    const [lib, fast] = await Promise.all([import('html5-qrcode'), ensureFastEngine(opts)]);
    if (!fast || !polyfilled) return lib;

    const Base = lib.Html5Qrcode;
    class FastHtml5Qrcode extends Base {
        constructor(...args) {
            super(...args);
            if (this.qrcode) this.qrcode.secondaryDecoder = undefined;
        }

        start(cameraIdOrConfig, configuration, ...rest) {
            const vc = configuration && configuration.videoConstraints;
            const cfg = vc ? { ...configuration, videoConstraints: { ...vc, ...FAST_ENGINE_VIDEO } } : configuration;

            // the full-screen overlay lays the picture out 3x (not 2x) so the decoder really gets the 1080p pixels — see .scan-ss3 in app.css
            if (vc && typeof document !== 'undefined') document.getElementById('scanwrap')?.classList.add('scan-ss3');

            return super.start(cameraIdOrConfig, cfg, ...rest);
        }
    }

    return { ...lib, Html5Qrcode: FastHtml5Qrcode };
}

/** tests only */
export function __resetScannerEngineForTests() {
    enginePromise = null;
    polyfilled = false;
}
