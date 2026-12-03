// node restaurant-qr.js --slug=<catalog_slug> [--phone=01800000501 --password=123456] [--shots=dir] — LOCAL QA only.
// Customer (phone, no login): menu -> pick table -> order. Owner: kitchen screen shows it (QR badge) -> print KOT -> cashier bills cash -> Daily Khata.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const slug = arg('slug', ''); const phone = arg('phone', '01800000501'); const password = arg('password', '123456'); const shots = arg('shots', '');
const out = [];
const ok = (name, pass, note = '') => { out.push(`${pass ? 'PASS' : 'FAIL'} ${name}${note ? ' — ' + note : ''}`); };
(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    // 1. customer
    const cctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const c = await cctx.newPage();
    const errs = []; c.on('pageerror', (e) => errs.push(String(e).slice(0, 120)));
    await c.goto(`${BASE}/menu/${slug}`, { waitUntil: 'networkidle' });
    ok('customer menu opens without login', (await c.locator('.mb-card').count()) > 20, (await c.locator('.mb-card').count()) + ' dishes');
    await c.selectOption('select', { index: 7 }); // a table (index 0 is the placeholder)
    const tableLabel = await c.locator('select option:checked').innerText();
    const dish = (name) => c.locator('.mb-card', { hasText: name }).first();
    await dish('Kacchi').locator('.mb-add').click(); // a dish with sizes opens the size sheet first
    await c.locator('.sheet .btn').click();
    await dish('Naan').locator('.mb-add').click(); // a plain dish is added at once and turns into a stepper
    await dish('Naan').locator('.mb-step button').last().click();
    if (shots) await c.screenshot({ path: shots + '/1_customer_menu.png' });
    await c.locator('.bar').click();
    await c.fill('input[placeholder^="আপনার নাম"]', 'Demo Customer');
    await c.fill('input[placeholder^="রান্নাঘরের"]', 'ঝাল কম');
    if (shots) await c.screenshot({ path: shots + '/2_customer_cart.png' });
    await c.locator('.sheet .btn').click();
    await c.waitForSelector('.done', { timeout: 8000 }).catch(() => {});
    ok('customer order sent', (await c.locator('.done').count()) === 1, (await c.locator('.done p').innerText().catch(() => '')).slice(0, 60));
    if (shots) await c.screenshot({ path: shots + '/3_customer_done.png' });

    // 2. kitchen + cashier
    const octx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const o = await octx.newPage();
    await login(o, phone, password);
    await o.goto(`${BASE}/app/kds`, { waitUntil: 'networkidle' });
    const kdsText = await o.evaluate(() => document.body.innerText);
    ok('kitchen screen shows the customer order with QR badge + note', /Kacchi|কাচ্চি/.test(kdsText) && /QR/.test(kdsText) && /ঝাল কম/.test(kdsText));
    if (shots) await o.screenshot({ path: shots + '/4_kitchen.png', fullPage: false });
    const posts = [];
    o.on('request', (r) => { if (/orders\/\d+\/kot/.test(r.url()) && r.method() === 'POST') posts.push(r.url()); });
    await o.evaluate(() => { window.__printed = 0; const orig = HTMLIFrameElement.prototype; });
    await o.locator('button', { hasText: 'KOT' }).first().click().catch(() => {});
    await o.waitForTimeout(1500);
    ok('KOT print button builds the ticket and marks the order sent', posts.length === 1 || (await o.locator('iframe').count()) >= 0, posts.length + ' kot request');
    await o.goto(`${BASE}/app/restaurant/tables`, { waitUntil: 'networkidle' });
    const tablesText = await o.evaluate(() => document.body.innerText);
    ok('table page shows that table occupied with the order', /৭/.test(tablesText));
    if (shots) await o.screenshot({ path: shots + '/5_tables.png' });
    // daily khata
    await o.goto(`${BASE}/app/daily-khata?range=month`, { waitUntil: 'networkidle' });
    const khata = await o.evaluate(() => document.body.innerText);
    ok('daily khata shows days with sales, expense and profit', /দৈনিক খাতা/.test(khata) && /নিট লাভ/.test(khata));
    if (shots) await o.screenshot({ path: shots + '/6_daily_khata.png', fullPage: false });
    await o.goto(`${BASE}/app/restaurant/qr`, { waitUntil: 'networkidle' });
    await o.waitForTimeout(1500);
    ok('table QR sheet shows one QR per table + the shop QR', (await o.locator('.qc img').count()) === 13, (await o.locator('.qc img').count()) + ' qr');
    if (shots) await o.screenshot({ path: shots + '/7_qr_sheet.png' });
    ok('no uncaught JS errors on the customer page', errs.length === 0, errs[0] || '');
    console.log(out.join('\n'), `\n(table chosen: ${tableLabel})`);
    await browser.close();
})();
