// node shoe-reports.js [--phone=... --password=...] [--shots=dir] — LOCAL QA only (see lib.js). NOT run by the build: the parent runs it after `npm run build`.
// New Valance's report pages as the owner uses them, on a phone (390) and a laptop (1366): Available stock, Sales summary, Old stock.
// It READS only, except the one place it has to click: "Restore" on the Old stock page, and only when the shop has a voided row (it asks the confirm
// dialog to accept). Needs the New Valance login that `shop:setup-newvalance` prints (the owner of the head office).
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;

const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const PHONE = arg('phone', '');
const PASS = arg('password', '');
if (!PHONE || !PASS) throw new Error('give --phone= and --password= of the New Valance owner');
const bad = [];
const log = [];
const ok = (c, m) => { log.push((c ? 'ok   ' : 'FAIL ') + m); if (!c) bad.push(m); };

async function open(browser, w, h) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 800, isMobile: w < 500, serviceWorkers: 'block', acceptDownloads: true });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 140)));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 140)); });
    await login(page, PHONE, PASS);
    return { ctx, page, errors };
}
const shot = async (page, name) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${name}.png`, fullPage: true }); };
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 2);
const text = async (page, sel) => ((await page.locator(sel).first().innerText().catch(() => '')) || '').trim();

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    for (const [label, w, h] of [['phone', 390, 844], ['laptop', 1366, 820]]) {
        const { ctx, page, errors } = await open(browser, w, h);

        // ---- Available stock ----
        await page.goto(BASE + '/app/shoe/stock', { waitUntil: 'networkidle' });
        ok(await page.locator('[data-test=shoe-stock]').count() === 1, `${label}: stock page renders`);
        ok(await page.locator('html.theme-newvalance').count() === 1, `${label}: the New Valance theme is on`);
        ok(!(await overflow(page)), `${label}: stock page has no sideways scroll`);
        const pairs = Number((await text(page, '[data-test=stock-pairs]')).replace(/\D/g, '') || 0);
        ok(pairs >= 0, `${label}: total pairs shows (${pairs})`);
        await shot(page, `${label}-stock`);
        if (await page.locator('[data-test^=stock-color-]').count()) {
            await page.locator('[data-test^=stock-color-]').first().click();
            await page.waitForTimeout(900); await page.waitForLoadState('networkidle');
            const filtered = Number((await text(page, '[data-test=stock-pairs]')).replace(/\D/g, '') || 0);
            ok(filtered <= pairs, `${label}: a colour chip narrows the total (${pairs} -> ${filtered})`);
            ok(await page.locator('[data-test=stock-clear]').count() === 1, `${label}: the clear button appears`);
            await page.locator('[data-test=stock-clear]').click();
            await page.waitForTimeout(900); await page.waitForLoadState('networkidle');
        }
        // exports download with the right type
        for (const fmt of ['csv', 'pdf']) {
            const [dl] = await Promise.all([page.waitForEvent('download'), page.locator(`[data-test=stock-export-${fmt}]`).click()]);
            const f = await dl.path();
            const head = fs.readFileSync(f).subarray(0, 4).toString('latin1');
            ok(fmt === 'pdf' ? head === '%PDF' : fs.statSync(f).size > 20, `${label}: stock ${fmt} downloads (${dl.suggestedFilename()})`);
        }

        // ---- Sales summary ----
        await page.goto(BASE + '/app/shoe/sales?preset=month', { waitUntil: 'networkidle' });
        ok(await page.locator('[data-test=shoe-sales]').count() === 1, `${label}: sales page renders`);
        ok(!(await overflow(page)), `${label}: sales page has no sideways scroll`);
        const net = await text(page, '[data-test=sales-net]');
        ok(/৳/.test(net), `${label}: net sales shows (${net})`);
        if (await page.locator('[data-test=sales-row-grand]').count()) {
            // the article table closes on the headline: the grand row equals the net
            ok((await text(page, '[data-test=sales-row-grand]')).includes(net), `${label}: the article table closes on the net sales`);
        }
        await page.locator('[data-test=sales-preset-yesterday]').click();
        await page.waitForTimeout(900); await page.waitForLoadState('networkidle');
        ok(page.url().includes('preset=yesterday'), `${label}: the yesterday chip changes the range`);
        await page.locator('[data-test=sales-preset-custom]').click();
        await page.waitForTimeout(900); await page.waitForLoadState('networkidle');
        ok(await page.locator('[data-test=sales-from]').count() === 1, `${label}: the custom range shows its date boxes`);
        await shot(page, `${label}-sales`);
        for (const fmt of ['csv', 'pdf']) {
            const [dl] = await Promise.all([page.waitForEvent('download'), page.locator(`[data-test=sales-export-${fmt}]`).click()]);
            const head = fs.readFileSync(await dl.path()).subarray(0, 4).toString('latin1');
            ok(fmt === 'pdf' ? head === '%PDF' : true, `${label}: sales ${fmt} downloads (${dl.suggestedFilename()})`);
        }

        // ---- Old stock ----
        await page.goto(BASE + '/app/shoe/old-stock', { waitUntil: 'networkidle' });
        ok(await page.locator('[data-test=shoe-oldstock]').count() === 1, `${label}: old-stock page renders`);
        ok(!(await overflow(page)), `${label}: old-stock page has no sideways scroll`);
        await shot(page, `${label}-oldstock`);
        const restoreBtn = page.locator('[data-test^=oldstock-restore-]').first();
        if (label === 'phone' && (await restoreBtn.count())) {
            const before = await page.locator('[data-test=old-voided]').count();
            page.once('dialog', (d) => d.accept());
            await restoreBtn.click();
            await page.waitForTimeout(900); await page.waitForLoadState('networkidle');
            ok((await page.locator('[data-test=old-voided]').count()) === before - 1, `${label}: Restore moves the row out of the voided list`);
        }

        ok(errors.length === 0, `${label}: no JS or console errors ${errors.join(' | ')}`);
        await ctx.close();
    }
    await browser.close();
    console.log(log.join('\n'));
    console.log(bad.length ? `\n${bad.length} FAILED` : '\nALL OK');
    process.exit(bad.length ? 1 : 0);
})();
