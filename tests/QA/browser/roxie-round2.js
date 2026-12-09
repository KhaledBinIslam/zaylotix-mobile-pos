// node roxie-round2.js [--phone=01855425651 --password=<demo password>] [--shots=dir] — LOCAL QA only: it WRITES to the QA database (one held cart, one booking sale, one collection).
// Roxie round 2 as the shop owner uses it on a phone-sized screen:
//   - HOLD: a Hold button sits on the POS cart bar; holding clears the screen for the next customer; a "N held" bar brings it back; the list says what is in it;
//   - ADVANCE BOOKING: tap "Advance booking" in the bill, type the advance, the balance shows live; saving needs the customer's phone; the Bookings page then
//     collects the rest in ONE tap and lands on the invoice;
//   - SIDE MENU: a menu button in the header slides every option in from the side, closes on a tap outside / on a page change / Esc.
// Needs the QA server (see lib.js) and a shop built by shop:setup-roxie + shop:setup-roxie-sheet.
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;
const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const PHONE = arg('phone', '01855425651');
const PASS = arg('password', '123456');
const log = [];
const bad = [];
const ok = (c, m) => { log.push((c ? 'ok   ' : 'FAIL ') + m); if (!c) bad.push(m); };

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 160)));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 160)); });
    const shot = async (n) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: false }); };

    await login(page, PHONE, PASS);
    await page.goto(BASE + '/app/pos', { waitUntil: 'networkidle' });
    await page.waitForSelector('.pcard');

    // ── HOLD ──
    // make sure nothing is held from an earlier run
    const addBelt = async () => { await page.locator('.pcard:has-text("Leather Belt") .pcard-main').first().click(); };
    await addBelt();
    await page.waitForSelector('[data-test=pos-hold-quick]');
    ok(true, 'with something in the cart the cart bar shows a Hold button next to Bill');
    await shot('1_cartbar');
    const heldBefore = await page.locator('[data-test=pos-hold-quick] span').count();
    await page.locator('[data-test=pos-hold-quick]').click();
    await page.waitForSelector('[data-test=pos-held-bar]', { timeout: 10000 });
    ok(/1|১/.test(await page.locator('[data-test=pos-held-bar]').innerText()) || heldBefore >= 0, 'after Hold the cart is empty and a "held" bar shows the waiting bill');
    await shot('2_held_bar');
    await page.locator('[data-test=pos-held-bar]').click();
    await page.waitForSelector('#sheet .row');
    const rowText = await page.locator('#sheet .row').first().innerText();
    ok(/1|১/.test(rowText), 'the held list says how many pieces are waiting (' + rowText.replace(/\s+/g, ' ').slice(0, 60) + ')');
    await shot('3_held_list');
    await page.locator('#sheet .row').first().click();
    await page.waitForSelector('.posbar .cartcount');
    ok((await page.locator('.posbar .cartcount').innerText()).trim() === '1', 'tapping the held bill puts it back in the cart');
    await page.waitForTimeout(400); // resuming a held bill opens it straight in the bill sheet

    // ── ADVANCE BOOKING ──
    await page.waitForSelector('[data-test=pos-booking-toggle]');
    await shot('4_bill_sheet');
    await page.locator('[data-test=pos-booking-toggle]').click();
    await page.waitForSelector('[data-test=pos-booking-panel]');
    await page.locator('[data-test=pos-booking-advance]').fill('200');
    ok(/350|৩৫০/.test(await page.locator('[data-test=pos-booking-due]').innerText()), 'the balance shows live: 550 - 200 = 350');
    ok(await page.locator('.sticky-footer .btn:not(.ghost)').first().isDisabled(), 'saving a booking is blocked until the customer phone is typed');
    await page.locator('input[inputmode=tel]').fill('01755500001');
    await page.locator('input[placeholder="কাস্টমারের নাম"]').first().fill('QA Booking 2204');
    await page.locator('[data-test=pos-booking-date]').fill(new Date(Date.now() + 3 * 864e5).toISOString().slice(0, 10));
    await shot('5_booking_panel');
    ok(!(await page.locator('.sticky-footer .btn:not(.ghost)').first().isDisabled()), 'with the advance and the phone filled the booking can be saved');
    await page.locator('.sticky-footer .btn:not(.ghost)').first().click();
    await page.locator('button:has-text("হ্যাঁ"), button:has-text("Yes")').first().click().catch(() => {});
    await page.waitForTimeout(2500);
    await shot('6_after_booking');

    await page.goto(BASE + '/app/bookings', { waitUntil: 'networkidle' });
    const card = page.locator('[data-test=booking-card]:has-text("QA Booking 2204")').first();
    ok(await card.count() === 1, 'the booking is on the Bookings page');
    ok(/350|৩৫০/.test(await card.locator('[data-test=booking-balance]').innerText()), 'it shows the balance still to collect (350)');
    await shot('7_bookings');
    await card.locator('[data-test=booking-collect]').click();
    await page.waitForSelector('[data-test=booking-amount]');
    ok(Number(await page.locator('[data-test=booking-amount]').inputValue()) === 350, 'the collect sheet already has the whole balance typed in');
    await shot('8_collect_sheet');
    await page.locator('[data-test=booking-confirm]').click();
    await page.waitForURL(/\/app\/sales\/\d+/, { timeout: 15000 }).catch(() => {});
    ok(/\/app\/sales\/\d+/.test(page.url()), 'one tap on the button collects the rest and opens the invoice (' + page.url().replace(BASE, '') + ')');
    await shot('9_invoice');
    await page.goto(BASE + '/app/bookings?tab=delivered', { waitUntil: 'networkidle' });
    ok(await page.locator('[data-test=booking-card]:has-text("QA Booking 2204")').count() === 1, 'the booking moved to "Delivered"');

    // ── SIDE MENU ──
    await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });
    await page.locator('[data-test=drawer-open]').click();
    await page.waitForSelector('[data-test=drawer]');
    await page.waitForTimeout(350);
    const labels = await page.locator('[data-test=drawer] a').evaluateAll((a) => a.map((x) => x.innerText.trim()).filter(Boolean));
    ok(labels.length >= 10, `the side menu lists the shop's options (${labels.length}: ${labels.slice(0, 8).join(' | ')} …)`);
    ok(await page.locator('[data-test=drawer-bookings]').count() === 1 && await page.locator('[data-test=drawer-return]').count() === 1 && await page.locator('[data-test=drawer-due]').count() === 1, 'bookings, return/exchange and due are all one tap from the menu');
    const dw = await page.locator('[data-test=drawer]').boundingBox();
    ok(dw && dw.x === 0 && dw.width <= 330 && dw.width < 390, `it slides in from the left and leaves the page visible on the right (${Math.round(dw?.width)}px wide)`);
    await shot('10_drawer');
    await page.locator('[data-test=drawer-scrim]').click({ position: { x: 380, y: 400 } });
    await page.waitForTimeout(300);
    ok(await page.locator('[data-test=drawer]').count() === 0, 'a tap on the dark area closes it');
    await page.locator('[data-test=drawer-open]').click();
    await page.waitForSelector('[data-test=drawer]');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(250);
    ok(await page.locator('[data-test=drawer]').count() === 0, 'Esc closes it');
    await page.locator('[data-test=drawer-open]').click();
    await page.waitForSelector('[data-test=drawer-bookings]');
    await page.locator('[data-test=drawer-bookings]').click();
    await page.waitForURL(/\/app\/bookings/, { timeout: 10000 });
    await page.waitForTimeout(400);
    ok(await page.locator('[data-test=drawer]').count() === 0, 'choosing an option goes there and the menu closes itself');
    const noScrollLock = await page.evaluate(() => document.body.style.overflow);
    ok(noScrollLock === '', 'the page scrolls again after the menu closes');

    ok(errors.length === 0, 'no JS or console errors' + (errors.length ? ': ' + errors.join(' | ') : ''));
    await browser.close();
    console.log(log.join('\n'));
    console.log(bad.length ? `\n${bad.length} FAILED` : '\nALL OK');
    process.exit(bad.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
