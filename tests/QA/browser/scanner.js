// node scanner.js [--phone=..] [--password=..] — real-browser test of the POS scanners on the LOCAL QA database.
//  hardware: keyboard-wedge bursts typed into the page at several speeds / shift patterns
//  camera:   getUserMedia is replaced by a canvas stream showing a real CODE_128 barcode (JsBarcode); html5-qrcode must decode it
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01864987754'); const password = arg('password', 'qa1234');
const CODES = (arg('codes', 'DF-GS-10001-BK-39,DF-GS-10001-BK-40')).split(',');
const JSB = fs.readFileSync(path.resolve(__dirname, '../../../node_modules/jsbarcode/dist/JsBarcode.all.min.js'), 'utf8');

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function cartHas(page, needle) { return page.evaluate((n) => (document.body.innerText || '').includes(n), needle); }

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true, args: ['--use-fake-ui-for-media-stream'] });
    const results = [];
    const fresh = async () => {
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block', permissions: ['camera'] });
        const page = await ctx.newPage();
        await login(page, phone, password);
        await page.goto(BASE + '/app/pos', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(2500);
        return { ctx, page };
    };

    if (arg('only', '') !== 'camera') {
    // ---- hardware scanner
    for (const [label, gap, shifty] of [['USB fast 5ms', 5, false], ['USB fast, shift per capital', 5, true], ['Bluetooth 40ms gaps', 40, false], ['Bluetooth 55ms gaps', 55, false], ['too slow 90ms (human-like, must NOT scan)', 90, false]]) {
        const { ctx, page } = await fresh();
        const code = CODES[0];
        for (const ch of code) {
            if (shifty && /[A-Z]/.test(ch)) { await page.keyboard.down('Shift'); await page.keyboard.press(ch); await page.keyboard.up('Shift'); } else await page.keyboard.press(ch);
            await sleep(gap);
        }
        await page.keyboard.press('Enter');
        await page.waitForTimeout(1500);
        const ok = await cartHas(page, 'GS-10001');
        results.push({ test: `hardware: ${label}`, ok: label.startsWith('too slow') ? !ok : ok });
        await ctx.close();
    }
    // hardware scan while focus is inside the search box and inside a number field
    {
        const { ctx, page } = await fresh();
        const search = page.locator('input[type=search], input[placeholder]').first();
        await search.click().catch(() => {});
        for (const ch of CODES[1]) { await page.keyboard.press(ch); await sleep(5); }
        await page.keyboard.press('Enter');
        await page.waitForTimeout(1500);
        results.push({ test: 'hardware: scan while the search box has focus', ok: await cartHas(page, 'GS-10001') });
        await ctx.close();
    }

    }
    // ---- camera scanner with a synthetic camera showing a real barcode
    for (const code of CODES) {
        const { ctx, page } = await fresh();
        await page.addInitScript(JSB); await page.addInitScript((w) => { window.__BW = w; }, +arg('bw', 3));
        await page.addInitScript((c) => {
            const cv = document.createElement('canvas'); cv.width = 1280; cv.height = 720;
            const g = cv.getContext('2d');
            const BW = window.__BW || 3; const draw = () => { g.fillStyle = '#fff'; g.fillRect(0, 0, 1280, 720); const b = document.createElement('canvas'); window.JsBarcode(b, c, { format: 'CODE128', width: BW, height: 220, displayValue: true, margin: 20 }); g.drawImage(b, (1280 - b.width) / 2, (720 - b.height) / 2); };
            draw(); setInterval(draw, 100);
            const stream = cv.captureStream(15);
            const real = navigator.mediaDevices;
            navigator.mediaDevices.getUserMedia = async () => stream;
            navigator.mediaDevices.enumerateDevices = async () => [{ deviceId: 'fake', kind: 'videoinput', label: 'fake back camera', groupId: 'g' }];
        }, code);
        await page.reload({ waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(2500);
        await page.locator('button', { hasText: '📷' }).first().click({ timeout: 8000 }).catch((e) => results.push({ test: `camera: ${code} (button)`, ok: false, note: String(e.message).slice(0, 80) }));
        let got = false;
        for (let i = 0; i < 20 && !got; i++) { await page.waitForTimeout(500); got = await cartHas(page, 'GS-10001'); }
        const hint = await page.evaluate(() => document.querySelector('.scan-hint')?.innerText || '');
        results.push({ test: `camera: decode CODE_128 ${code}`, ok: got, note: hint.slice(0, 80) });
        await ctx.close();
    }
    for (const r of results) console.log((r.ok ? 'PASS ' : 'FAIL ') + r.test + (r.note ? ' — ' + r.note : ''));
    await browser.close();
})();
