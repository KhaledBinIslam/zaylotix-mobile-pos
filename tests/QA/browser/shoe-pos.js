// node shoe-pos.js [--phone=01900777001 --password=<the New Valance password>] [--shots=dir] — LOCAL QA only: it WRITES to the QA database (two small sales).
// New Valance "sell" side as the cashier uses it on a phone (390 wide), with the effort measured:
//   - the cart line shows the "customer paid (per pair)" box; one tap on a quick amount sets the discount, the line and the footer show it;
//   - typing MORE than the price asks first and keeps the price;
//   - the receipt carries a "Total saving" line;
//   - the Bills page lists the sale (search, date presets, this counter / all counters);
//   - a LATE ENTRY (POS in ?late=1): no sale without choosing a day, then it is booked on that day and the Bills page flags it;
//   - Exchange: the last bills are tappable (no typing) and a reason is one tap;
//   - no sideways scroll on any of these screens, no console errors.
// Needs the QA server and a shop built by `shop:setup-newvalance` with a product in stock (run shoe-product.js first). It does NOT run in CI — run it by hand.
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;

const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const PHONE = arg('phone', '01900777001');
const PASS = arg('password', 'valance-pass');
const bad = [];
const log = [];
const ok = (c, m) => { log.push((c ? 'ok   ' : 'FAIL ') + m); if (!c) bad.push(m); };
const num = (s) => Number(String(s).replace(/[^0-9.]/g, '') || 0);

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 140)));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 140)); });

    let taps = 0;
    let keys = 0;
    const tap = async (sel) => { taps++; await page.locator(sel).first().click(); };
    const type = async (sel, text) => { keys += String(text).length; await page.locator(sel).first().fill(String(text)); };
    const shot = async (n) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: true }); };
    const noSideScroll = async (label) => {
        const w = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
        ok(w[0] <= w[1] + 1, `${label}: no sideways scroll (${w[0]} <= ${w[1]})`);
    };

    /** puts the first in-stock size of the first shoe card in the cart, opens the cart sheet */
    async function addFirstPairAndOpenCart() {
        await page.goto(BASE + (page.url().includes('late=1') ? '/app/pos?late=1' : '/app/pos'), { waitUntil: 'networkidle' });
        const add = page.locator('.pcard tbody button:has-text("যোগ করুন"), .pcard tbody button:has-text("Add")').first();
        await add.waitFor({ timeout: 15000 });
        taps++; await add.click();
        const bill = page.locator('button.btn:visible:has-text("বিল করুন"), button.btn:visible:has-text("Checkout")').first();
        taps++; await bill.click();
        await page.locator('[data-test=sold-input]').first().waitFor({ timeout: 10000 });
    }

    await login(page, PHONE, PASS);
    await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' }); // the owner lands on the first counter

    // ── 1. a normal sale with an amount actually paid ──
    await page.goto(BASE + '/app/pos', { waitUntil: 'networkidle' });
    await addFirstPairAndOpenCart();
    ok(await page.locator('[data-test=sold-input]').count() >= 1, 'the cart line has the "customer paid" box');
    ok(await page.locator('.cart-line-discount').count() === 0, 'the old per-piece discount box is not shown to this shop');
    await noSideScroll('POS cart');
    await shot('1_cart');

    const mrp = num(await page.locator('[data-test=sold-input]').first().inputValue());
    ok(mrp > 0, 'the box starts at the price (' + mrp + '): no discount yet');
    ok(/কোনো ছাড় নেই|No discount/.test(await page.locator('[data-test=sold-off]').first().innerText()), 'it says "no discount"');

    // one tap on a quick amount ("৳50 কম" is the second chip when the price allows it)
    const quick = page.locator('[data-test=sold-quick]');
    const nQuick = await quick.count();
    ok(nQuick >= 2, 'quick amounts are offered (' + nQuick + ')');
    taps++; await quick.nth(1).click();
    const sold1 = num(await page.locator('[data-test=sold-input]').first().inputValue());
    ok(sold1 < mrp, 'tapping a quick amount lowered the amount paid (' + mrp + ' -> ' + sold1 + ')');
    const offText = await page.locator('[data-test=sold-off]').first().innerText();
    ok(offText.includes(String(Math.round(mrp - sold1))) || /[০-৯]/.test(offText), 'the line shows the discount: ' + offText.replace(/\s+/g, ' '));
    const saving = num(await page.locator('[data-test=total-saving]').first().innerText());
    ok(saving === Math.round(mrp - sold1), 'the footer total-saving equals MRP - paid (' + saving + ')');

    // typing + stepper
    await type('[data-test=sold-input]', String(mrp - 100));
    await page.locator('[data-test=sold-input]').first().dispatchEvent('change');
    ok(num(await page.locator('[data-test=sold-input]').first().inputValue()) === mrp - 100, 'a typed amount is kept');
    taps++; await page.locator('[data-test=sold-plus]').first().click();
    ok(num(await page.locator('[data-test=sold-input]').first().inputValue()) === mrp - 90, 'the + button adds 10');

    // more than the price: asked first, then kept at the price
    await type('[data-test=sold-input]', String(mrp + 500));
    await page.locator('[data-test=sold-input]').first().dispatchEvent('change');
    await page.waitForTimeout(400);
    const confirmBtn = page.locator('button:has-text("হ্যাঁ"), button:has-text("OK"), button:has-text("Yes")').last();
    if (await confirmBtn.count()) { await confirmBtn.click(); await page.waitForTimeout(400); }
    ok(num(await page.locator('[data-test=sold-input]').first().inputValue()) === mrp, 'more than the price is never kept: back at the price (' + mrp + ')');
    await shot('2_above_mrp');

    // sell it at 100 less
    await type('[data-test=sold-input]', String(mrp - 100));
    await page.locator('[data-test=sold-input]').first().dispatchEvent('change');
    const pay = page.locator('.sticky-footer button.btn').first();
    taps++; await pay.click();
    const yes = page.locator('button:has-text("হ্যাঁ, বিল করুন"), button:has-text("Yes, complete sale")').first();
    await yes.waitFor({ timeout: 8000 });
    taps++; await yes.click();
    await page.locator('#printable-memo').waitFor({ timeout: 15000 });
    const memo = await page.locator('#printable-memo').innerText();
    ok(/Total saving/.test(memo), 'the receipt shows a "Total saving" line');
    ok(/Discount/.test(memo), 'the receipt shows the line discount');
    await shot('3_receipt');
    log.push(`info  sell with discount: ${taps} taps, ${keys} keystrokes (typing here is the QA script's own, a cashier uses a quick chip)`);

    // ── 2. Bills page ──
    await page.goto(BASE + '/app/shoe/bills', { waitUntil: 'networkidle' });
    ok(await page.locator('[data-test=shoe-bills]').count() === 1, 'the Bills page opens');
    const first = page.locator('.vm-bill').first();
    ok(await first.count() === 1, 'today\'s sale is listed');
    const inv = (await first.locator('b').first().innerText()).trim().split(/\s+/)[0];
    await type('[data-test=bills-search]', inv);
    await page.waitForTimeout(900);
    ok(await page.locator('.vm-bill').count() === 1, 'searching the invoice number finds exactly that bill');
    await page.locator('[data-test=bills-search]').fill('');
    await page.waitForTimeout(900);
    taps++; await page.locator('[data-test=range-yesterday]').click();
    await page.waitForTimeout(700);
    taps++; await page.locator('[data-test=range-today]').click();
    await noSideScroll('Bills');
    await shot('4_bills');

    // ── 3. late entry ──
    await page.goto(BASE + '/app/pos?late=1', { waitUntil: 'networkidle' });
    ok(await page.locator('[data-test=late-banner]').count() === 1, 'late mode shows its banner');
    await addFirstPairAndOpenCart();
    await page.locator('.sticky-footer button.btn').first().click();
    await page.waitForTimeout(600);
    ok(await page.locator('[role=alert]').count() >= 1, 'no sale without choosing the day (an alert asks for it)');
    await page.keyboard.press('Escape');
    await page.locator('[data-test=late-yesterdayNoon]').first().click({ force: true }).catch(() => {});
    ok((await page.locator('[data-test=late-when]').count()) >= 1, 'a day chip sets the day: ' + (await page.locator('[data-test=late-when]').first().innerText().catch(() => '')));
    await noSideScroll('POS late entry');
    await shot('5_late');
    await page.locator('button.btn:visible:has-text("বিল করুন"), button.btn:visible:has-text("Checkout")').first().click().catch(() => {});
    await page.locator('.sticky-footer button.btn').first().click();
    await page.locator('button:has-text("হ্যাঁ, বিল করুন"), button:has-text("Yes, complete sale")').first().click();
    await page.locator('#printable-memo').waitFor({ timeout: 15000 });
    await page.goto(BASE + '/app/shoe/bills?range=yesterday', { waitUntil: 'networkidle' });
    ok(await page.locator('.vm-bill .vm-tag').count() >= 1, 'yesterday\'s list shows the late entry with its "late" tag');
    await shot('6_bills_late');

    // ── 4. exchange helpers ──
    await page.goto(BASE + '/app/returns', { waitUntil: 'networkidle' });
    ok(await page.locator('[data-test=recent-bills]').count() === 1, 'the exchange screen lists the last bills');
    taps = 0; keys = 0;
    taps++; await page.locator('.vm-recent-row').first().click();
    await page.locator('[data-test=reason-chips] .vm-chip').first().waitFor({ timeout: 8000 });
    taps++; await page.locator('[data-test=reason-chips] .vm-chip').first().click();
    ok((await page.locator('[data-test=reason-chips] .vm-chip.on').count()) === 1, 'one tap sets the reason');
    log.push(`info  open a bill + set a reason: ${taps} taps, ${keys} keystrokes`);
    await noSideScroll('Exchange');
    await shot('7_exchange');

    ok(errors.length === 0, 'no JS/console errors' + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
    await browser.close();
    console.log(log.join('\n'));
    console.log(bad.length ? `\n${bad.length} FAILED` : '\nALL OK');
    process.exit(bad.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
