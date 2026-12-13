// node jewellery-demo.js [--shots=dir] — LOCAL QA only: it WRITES to the QA database (a rate change, one new piece, one sale).
// The two demo accounts on a phone and on a laptop: ornaments (huge colour x size stock at the counter) and jewellery
// (rate -> prices, add a piece by weight, the karat converter with the jeweller's own example, sell a piece).
// Needs the QA server (see lib.js) and `php artisan shop:setup-jewellery-demo`.
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;
const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const log = [];
const bad = [];
const ok = (c, m) => { log.push((c ? 'ok   ' : 'FAIL ') + m); if (!c) bad.push(m); };
const PHONE_VIEW = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' };
const LAPTOP_VIEW = { viewport: { width: 1366, height: 768 }, serviceWorkers: 'block' };

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const errors = [];
    const open = async (view, phone) => {
        const ctx = await browser.newContext(view);
        const page = await ctx.newPage();
        page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 160)));
        page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 160)); });
        await login(page, phone, '123456');
        return { ctx, page };
    };
    const shot = async (page, n, full = false) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: full }); };
    const noSideScroll = async (page, what) => ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), what + ': no sideways scroll');

    // ── JEWELLERY, phone ──
    {
        const { ctx, page } = await open(PHONE_VIEW, '01800000602');
        await page.goto(BASE + '/app/jewellery/calculator', { waitUntil: 'networkidle' });
        await page.locator('[data-test=k-anna]').fill('2');
        await page.locator('[data-test=k-rati]').fill('4');
        await page.locator('[data-test=k-calc]').click();
        ok((await page.locator('[data-test=k-add]').innerText()).trim() === '1 আনা 2 রতি', 'converter: 2 anna 4 rati 21K -> 22K needs 1 anna 2 rati');
        ok((await page.locator('[data-test=k-total]').innerText()).trim() === '4 আনা', 'converter: total weight after adding is 4 anna');
        ok((await page.locator('[data-test=k-final]').innerText()).trim() === '22.00K', 'converter: final karat 22.00K');
        await noSideScroll(page, 'calculator');
        await shot(page, 'j1_converter', true);
        await page.locator('[data-test=tab-price]').click();
        await page.locator('[data-test=p-anna]').fill('8');
        ok((await page.locator('[data-test=p-total]').innerText()).includes('1,05,000'), 'price tab: 8 anna of 22K at 2,10,000 = 1,05,000');
        await page.locator('[data-test=tab-old]').click();
        await page.locator('[data-test=o-vori]').fill('1');
        ok((await page.locator('[data-test=o-total]').innerText()).includes('1,78,500'), 'old gold: 1 vori less 15% = 1,78,500');

        await page.goto(BASE + '/app/jewellery', { waitUntil: 'networkidle' });
        await page.waitForSelector('[data-test=jewellery-item]');
        await noSideScroll(page, 'jewellery stock');
        await shot(page, 'j2_stock');
        ok(/ভরি/.test(await page.locator('[data-test=stock-gold]').innerText()), 'total gold in stock is shown in vori');

        // a new rate reprices; put it back afterwards
        await page.locator('[data-test=rates-toggle]').click();
        const rateBox = page.locator('[data-test=rate-gold-22]');
        const before = await rateBox.inputValue();
        await page.locator('[data-test=jewellery-search]').fill('JW-1001');
        await page.locator('[data-test=jewellery-search]').press('Enter');
        await page.waitForFunction(() => document.querySelectorAll('[data-test=jewellery-item]').length === 1);
        const priceOf = async () => (await page.locator('[data-test=item-price]').first().innerText()).trim();
        const price1 = await priceOf();
        await rateBox.fill(String(Number(before) + 9600));
        await page.locator('[data-test=rates-save]').click();
        await page.waitForFunction((p) => document.querySelector('[data-test=item-price]').innerText.trim() !== p, price1);
        ok(true, `rate change repriced JW-1001: ${price1} -> ${await priceOf()}`);
        await page.locator('[data-test=rates-toggle]').click();
        await rateBox.fill(before);
        await page.locator('[data-test=rates-save]').click();
        await page.waitForFunction((p) => document.querySelector('[data-test=item-price]').innerText.trim() === p, price1);
        ok(true, 'putting the rate back restores the price');

        await page.locator('[data-test=jewellery-add]').click();
        await page.locator('[data-test=jw-title]').fill('QA আংটি');
        await page.locator('[data-test=jw-anna]').fill('4');
        await page.locator('[data-test=jw-making]').fill('1000');
        ok((await page.locator('[data-test=jw-preview]').innerText()).includes('53,500'), 'add form previews the price before saving (4 anna 22K + 1000)');
        await shot(page, 'j3_add');
        await page.locator('[data-test=jw-save]').click();
        await page.waitForSelector('[data-test=jw-save]', { state: 'hidden' });
        await page.goto(BASE + '/app/jewellery?q=QA', { waitUntil: 'networkidle' });
        ok(await page.locator('[data-test=jewellery-item]').count() >= 1, 'the new piece is in the list');

        await page.goto(BASE + '/app/pos', { waitUntil: 'networkidle' });
        await page.waitForSelector('.pcard');
        await shot(page, 'j4_pos');
        await noSideScroll(page, 'jewellery POS');
        await page.locator('.pcard:has-text("QA আংটি") .pcard-main').first().click();
        await page.locator('.posbar .cartcount').waitFor();
        ok((await page.locator('.posbar').innerText()).includes('53,500'), 'the piece goes to the counter at the same price');
        await page.goto(BASE + '/app/jewellery', { waitUntil: 'networkidle' });
        await page.locator('[data-test=drawer-open]').click();
        await page.waitForTimeout(400);
        await shot(page, 'j5_menu');
        ok(await page.getByText('ক্যারেট কনভার্টার').count() > 0, 'the converter is in the side menu');
        await ctx.close();
    }

    // ── JEWELLERY, laptop ──
    {
        const { ctx, page } = await open(LAPTOP_VIEW, '01800000602');
        for (const [path, name] of [['/app/jewellery', 'j6_stock_laptop'], ['/app/jewellery/calculator', 'j7_calc_laptop'], ['/app/sales', 'j8_sales'], ['/app/bookings', 'j9_bookings'], ['/app', 'j10_home']]) {
            await page.goto(BASE + path, { waitUntil: 'networkidle' });
            await noSideScroll(page, 'laptop ' + path);
            await shot(page, name);
        }
        await ctx.close();
    }

    // ── ORNAMENTS ──
    {
        const { ctx, page } = await open(PHONE_VIEW, '01800000601');
        const t = Date.now();
        await page.goto(BASE + '/app/pos', { waitUntil: 'networkidle' });
        await page.waitForSelector('.pcard');
        log.push('info ornaments POS ready in ' + (Date.now() - t) + ' ms');
        await noSideScroll(page, 'ornaments POS');
        await shot(page, 'o1_pos');
        await page.locator('.pcard .pcard-main').first().click();
        await page.waitForTimeout(600);
        await shot(page, 'o2_pick');
        await page.goto(BASE + '/app/stock', { waitUntil: 'networkidle' });
        await shot(page, 'o3_stock');
        ok(await page.getByText('ক্যারেট কনভার্টার').count() === 0, 'the ornaments shop has no jewellery menu');
        const res = await page.goto(BASE + '/app/jewellery');
        ok(res.status() === 403, 'the ornaments shop cannot open the jewellery page');
        await ctx.close();
    }
    {
        const { ctx, page } = await open(LAPTOP_VIEW, '01800000601');
        for (const [path, name] of [['/app', 'o4_home'], ['/app/pos', 'o5_pos_laptop'], ['/app/sales', 'o6_sales'], ['/app/bookings', 'o7_bookings']]) {
            await page.goto(BASE + path, { waitUntil: 'networkidle' });
            await noSideScroll(page, 'laptop ' + path);
            await shot(page, name);
        }
        await ctx.close();
    }

    await browser.close();
    ok(errors.length === 0, 'no page/console errors' + (errors.length ? ': ' + errors.join(' | ') : ''));
    console.log(log.join('\n'));
    console.log(bad.length ? `\n${bad.length} FAILED` : '\nALL OK');
    process.exit(bad.length ? 1 : 0);
})();
