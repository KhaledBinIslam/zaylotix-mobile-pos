// node camera-speed.js [--phone=.. --password=..] [--code=DF-GS-10001-BK-39] [--needle=GS-10001] [--bw=300,400,520,640] [--stream=portrait|landscape] — LOCAL QA only.
// The camera scanner against a SYNTHETIC camera (getUserMedia replaced by a canvas stream that shows a real CODE_128 barcode centred in the
// picture, `bw` camera pixels wide, smoothly scaled the way a real lens would):
//   speed    : milliseconds from tapping 📷 until the product is on the screen, for a barcode of that size in the picture
//   geometry : with a blank picture the scanner stays open — the gold frame must sit exactly over the middle of the picture, because that is
//              where the decoder looks (before 2026-12-02 it sat 75px lower on a phone: a label framed "in the frame" was mostly outside the
//              region that is read, and had to be hunted for — Liberty Bali, "onek dhore rakhte hocche camerar samne")
// Chrome on Windows has no native BarcodeDetector, so this exercises the path an iPhone takes: the zxing-cpp WebAssembly detector installed by
// support/scannerLibrary.js (--blockwasm refuses the .wasm file, which makes it fall back to the old pure-JavaScript ZXing decoder). Exit code 1 if any size is not read within 10 s or the frame is more than 2px off the picture's centre.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01864987754'); const password = arg('password', 'qa1234');
const CODE = arg('code', 'DF-GS-10001-BK-39'); const NEEDLE = arg('needle', 'GS-10001');
const SIZES = arg('bw', '300,400,520,640').split(',').map(Number); const portrait = arg('stream', 'portrait') === 'portrait';
const FORMAT = arg('format', 'CODE128'); // JsBarcode name: CODE128 (default), EAN13, UPC …
const JSB = fs.readFileSync(path.resolve(__dirname, '../../../node_modules/jsbarcode/dist/JsBarcode.all.min.js'), 'utf8');

async function newPage(browser, vw, vh, code, width) {
    const ctx = await browser.newContext({ viewport: { width: vw, height: vh }, serviceWorkers: 'block', permissions: ['camera'], hasTouch: vw < 800, isMobile: vw < 500 });
    if (process.argv.includes('--blockwasm')) await ctx.route('**/*.wasm', (r) => r.abort()); // proves the scanner still opens and reads with the old JavaScript decoder when the fast engine cannot load
    const p = await ctx.newPage();
    await login(p, phone, password);
    await p.goto(BASE + '/app/pos', { waitUntil: 'domcontentloaded' });
    await p.waitForTimeout(1500);
    await p.addInitScript(JSB);
    await p.addInitScript(([c, w, port, FORMAT]) => {
        // the picture is a real camera's: how many pixels it has follows what the page asks for (720p-class by default, 1080p when the page asks
        // for width 1920) while the SCENE stays the same — a label is the same fraction of the picture at either resolution, so asking for more
        // pixels is exactly what puts more of them on each bar. w is the label's width in a 720-wide picture.
        const b = document.createElement('canvas');
        if (c) window.JsBarcode(b, c, { format: FORMAT, width: 3, height: 160, displayValue: false, margin: 14, background: '#ffffff' });
        const make = (scale) => {
            const VW = Math.round((port ? 720 : 1280) * scale), VH = Math.round((port ? 1280 : 720) * scale);
            const cv = document.createElement('canvas'); cv.width = VW; cv.height = VH; const g = cv.getContext('2d');
            const draw = () => {
                g.fillStyle = '#d8d8d8'; g.fillRect(0, 0, VW, VH);
                if (!c) return;
                const k = (w * scale) / b.width; const dw = Math.round(b.width * k), dh = Math.round(b.height * k);
                g.imageSmoothingEnabled = true; g.drawImage(b, Math.round((VW - dw) / 2), Math.round((VH - dh) / 2), dw, dh);
            };
            draw(); setInterval(draw, 66);
            return cv.captureStream(15);
        };
        const streams = {};
        navigator.mediaDevices.getUserMedia = async (cons) => {
            const asked = cons && cons.video && cons.video.width && (cons.video.width.ideal || cons.video.width.exact || cons.video.width);
            const scale = Number(asked) >= 1500 ? 1.5 : 1;
            window.__cameraAskedWidth = asked;
            return (streams[scale] = streams[scale] || make(scale));
        };
        navigator.mediaDevices.enumerateDevices = async () => [{ deviceId: 'fake', kind: 'videoinput', label: 'fake back camera', groupId: 'g' }];
    }, [code, width, portrait, FORMAT]);
    await p.reload({ waitUntil: 'domcontentloaded' });
    await p.waitForTimeout(2000);
    return { ctx, p };
}

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true, args: ['--use-fake-ui-for-media-stream'] });
    const bad = []; const out = [];

    // ---- speed
    for (const bw of SIZES) {
        const { ctx, p } = await newPage(browser, 390, 844, CODE, bw);
        const seen = p.waitForFunction((n) => (document.body.innerText || '').includes(n), NEEDLE, { polling: 20, timeout: 10000 }).then(() => true).catch(() => false);
        const t0 = Date.now();
        await p.locator('button', { hasText: '📷' }).first().click({ timeout: 8000 });
        const ok = await seen; const ms = Date.now() - t0;
        const asked = await p.evaluate(() => window.__cameraAskedWidth);
        const engine = await p.evaluate(() => (window.BarcodeDetector ? (/native code/.test(String(window.BarcodeDetector)) ? 'the browser own BarcodeDetector' : 'zxing-cpp WebAssembly BarcodeDetector') : 'JavaScript ZXing (no BarcodeDetector)'));
        out.push(`speed  barcode ${String(bw).padStart(3)}px wide (${(bw / 233).toFixed(2)} px per bar-module): ${ok ? 'read ' + ms + ' ms after tapping the camera button' : 'NOT read within 10 s'} [engine: ${engine}; camera asked for width ${asked}]`);
        if (!ok) bad.push(`a ${bw}px-wide barcode was not read within 10 s`);
        await ctx.close();
    }

    // ---- geometry (blank picture → the scanner stays open)
    for (const [vw, vh, label] of [[390, 844, 'phone 390x844'], [360, 740, 'phone 360x740'], [430, 932, 'phone 430x932'], [1280, 800, 'laptop 1280x800']]) {
        const { ctx, p } = await newPage(browser, vw, vh, '', 0);
        await p.locator('button', { hasText: '📷' }).first().click({ timeout: 8000 });
        await p.waitForFunction(() => { const v = document.querySelector('#reader video'); return v && v.readyState >= 2 && v.videoWidth > 0; }, null, { timeout: 8000 });
        await p.waitForTimeout(400);
        const g = await p.evaluate(() => {
            const r = (el) => { const b = el.getBoundingClientRect(); return { cx: b.x + b.width / 2, cy: b.y + b.height / 2, w: b.width, h: b.height }; };
            const v = document.querySelector('#reader video'); const f = document.querySelector('.scan-frame');
            return { video: r(v), frame: r(f), layoutW: v.clientWidth, screenW: document.querySelector('#scanwrap').clientWidth };
        });
        const dx = Math.abs(g.frame.cx - g.video.cx), dy = Math.abs(g.frame.cy - g.video.cy);
        out.push(`frame  ${label}: frame ${Math.round(g.frame.w)}x${Math.round(g.frame.h)}px, picture ${Math.round(g.video.w)}x${Math.round(g.video.h)}px (laid out ${(g.layoutW / g.screenW).toFixed(1)}x), centre offset ${dx.toFixed(1)}px across, ${dy.toFixed(1)}px down`);
        if (dx > 2 || dy > 2) bad.push(`${label}: the frame is ${dx.toFixed(0)}/${dy.toFixed(0)}px off the middle of the picture`);
        await ctx.close();
    }

    console.log(out.join('\n'));
    console.log(bad.length ? 'FAIL\n  ' + bad.join('\n  ') : 'PASS every barcode size is read quickly and the frame sits over the decoder\'s region');
    await browser.close();
    process.exit(bad.length ? 1 : 0);
})();
