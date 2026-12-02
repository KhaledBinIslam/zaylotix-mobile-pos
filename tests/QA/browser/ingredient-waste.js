// node ingredient-waste.js [--shots=dir] — LOCAL QA only (MariaDB demo restaurant). The owner writes off an ingredient from the Ingredients screen:
// the loss preview, the stock going down, a too-large quantity refused, then the wastage table, the stock table and the Profit & Loss all show it.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const shots = arg('shots', '');
const out = []; const ok = (name, pass, note = '') => out.push(`${pass ? 'PASS' : 'FAIL'} ${name}${note ? ' — ' + note : ''}`);
(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const p = await (await browser.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' })).newPage();
    const errs = []; p.on('pageerror', (e) => errs.push(String(e).slice(0, 120)));
    await login(p, '01800000501', '123456');

    await p.goto(`${BASE}/app/ingredients`, { waitUntil: 'networkidle' });
    const card = p.locator('.card', { hasText: 'মুরগি' }).first();
    const stockText = await card.innerText();
    const before = Number((stockText.match(/([\d.]+)\s*(kg|liter|litre|piece)/) || [])[1]);
    ok('the ingredient card shows its stock', before > 0, 'stock ' + before);

    await card.locator('button', { hasText: 'নষ্ট' }).click();
    await p.waitForSelector('text=নষ্ট হওয়া কাঁচামাল', { timeout: 6000 });
    // too much: the shelf holds only `before`, the form must refuse and keep the sheet open
    await p.locator('input[type=number]').last().fill(String(before + 50));
    await p.locator('button', { hasText: 'নষ্ট লিখুন' }).click();
    await p.waitForTimeout(1500);
    const err = await p.locator('text=স্টকে এত নেই').count();
    ok('more than the shelf holds is refused with a message', err > 0);

    // a proper one: 1.5 kg expired
    await p.locator('input[type=number]').last().fill('1.5');
    await p.locator('.seg button', { hasText: 'মেয়াদ শেষ' }).click();
    const preview = await p.locator('text=আনুমানিক ক্ষতি').first().innerText();
    ok('the loss is previewed before saving (1.5 x 190 = 285)', /285/.test(preview), preview);
    if (shots) await p.screenshot({ path: shots + '/w1_waste_sheet.png' });
    await p.locator('button', { hasText: 'নষ্ট লিখুন' }).click();
    await p.waitForTimeout(2000);
    const after = await p.locator('.card', { hasText: 'মুরগি' }).first().innerText();
    const stockAfter = Number((after.match(/([\d.]+)\s*(kg|liter|litre|piece)/) || [])[1]);
    ok('the stock went down by 1.5', Math.abs(before - 1.5 - stockAfter) < 0.01, `${before} -> ${stockAfter}`);

    // the wastage table
    await p.goto(`${BASE}/app/tables/ingredient-waste`, { waitUntil: 'networkidle' });
    const t = await p.locator('table.dt-table tbody tr').first().innerText();
    ok('the wastage table lists it first (newest)', /মুরগি/.test(t) && /মেয়াদ শেষ/.test(t) && /285/.test(t), t.replace(/\s+/g, ' ').slice(0, 100));
    if (shots) await p.screenshot({ path: shots + '/w2_waste_table.png' });

    // the ingredient stock table
    await p.goto(`${BASE}/app/tables/ingredients?q=${encodeURIComponent('মুরগি')}`, { waitUntil: 'networkidle' });
    const cells = await p.locator('table.dt-table tbody tr', { hasText: 'মুরগি' }).first().locator('td').allInnerTexts();
    const wasted = Number(String(cells[5]).replace(/,/g, ''));
    const lossCell = Number(String(cells[6]).replace(/[^0-9.]/g, ''));
    ok('the stock table shows it as wasted with its loss (at least this 1.5 kg / 285)', wasted >= 1.5 && lossCell >= 285, 'wasted ' + wasted + ', loss ' + lossCell);

    // the Profit & Loss
    await p.goto(`${BASE}/app/tables/profit-loss`, { waitUntil: 'networkidle' });
    const pl = await p.locator('table.dt-table tbody tr', { hasText: 'নষ্ট হওয়া কাঁচামাল' }).first().innerText();
    const num = Number((pl.replace(/,/g, '').match(/৳\s*([\d.]+)/) || [])[1]);
    ok('the Profit & Loss has an ingredient wastage line of at least 285', num >= 285, pl.replace(/\s+/g, ' '));
    if (shots) await p.screenshot({ path: shots + '/w3_pl.png', fullPage: true });

    // and the Accounts page carries the ingredient stock as something the business owns
    await p.goto(`${BASE}/app/accounts`, { waitUntil: 'networkidle' });
    const acc = await p.evaluate(() => document.body.innerText);
    ok('the Accounts page lists the ingredient stock', /কাঁচামাল স্টক/.test(acc));
    if (shots) await p.screenshot({ path: shots + '/w4_accounts.png', fullPage: true });

    ok('no uncaught JS errors', errs.length === 0, errs[0] || '');
    console.log(out.join('\n'));
    await browser.close();
})();
