// node restaurant-flows.js [--phone=01800000501 --password=123456] [--shots=dir] — LOCAL QA only (it creates and bills ONE order in the QA demo).
// The restaurant as the people who work in it use it, in a real browser, counting taps and watching the clock:
//   WAITER on a phone      — opens an order, adds dishes (one with a size), reviews the order, seats it at a table
//   KITCHEN on a tablet    — accepts the ticket, starts it, marks it ready
//   CASHIER on a landscape tablet — bills it with a discount, cash received and change
//   OWNER on a laptop      — opens the home screen: today's sales, orders, what is owed, what sells, what needs a look
// Every step asserts what a person must see; the report says how many taps and how long.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01800000501');
const password = arg('password', '123456');
const shots = arg('shots', '');

const results = [];
const bad = [];
const ok = (cond, msg) => { if (!cond) bad.push(msg); };

async function ctxFor(browser, w, h, touch) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: touch, isMobile: w < 500, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 100)));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 100)); });
    await login(page, phone, password);
    return { ctx, page, errors };
}

/** counts one tap */
function tapper() {
    const t = { n: 0, t0: Date.now() };
    t.tap = async (loc) => { t.n++; await loc.click({ timeout: 8000 }); };
    return t;
}

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    let orderUrl = null;
    let orderId = null;

    // ------------------------------------------------------------ WAITER (phone)
    {
        const { ctx, page, errors } = await ctxFor(browser, 390, 844, true);
        const t = tapper();
        await page.goto(BASE + '/app/restaurant/tables', { waitUntil: 'networkidle' });
        const tilesOnScreen = await page.locator('.tbl').count();
        ok(tilesOnScreen >= 6, `waiter: the floor shows its ${tilesOnScreen} tables`);
        const names = await page.locator('.tbl .tn').allInnerTexts();
        ok(names.indexOf('টেবিল ২') > -1 && names.indexOf('টেবিল ২') < names.indexOf('টেবিল ১০'), 'waiter: Table 2 comes before Table 10');

        t.t0 = Date.now();
        await t.tap(page.locator('.tbl-actions .btn').first()); // new order
        await page.waitForURL(/\/app\/restaurant\/orders\/\d+/, { timeout: 15000 });
        orderUrl = new URL(page.url()).pathname;
        orderId = orderUrl.split('/').pop();
        await page.waitForLoadState('networkidle');
        const firstCards = await page.locator('.pcard-main').count();
        ok(firstCards > 5, 'waiter: the menu is the first thing on the order screen (' + firstCards + ' dishes)');
        const cartHiddenAtStart = !(await page.locator('.order-panel').isVisible());
        ok(cartHiddenAtStart, 'waiter: on a phone the order panel is not in front of the menu');

        // two plain dishes (one of them twice) ...
        const plain = page.locator('.pcard-main:not(:has(.ps:has-text("সাইজ")))');
        await t.tap(plain.nth(0));
        await t.tap(plain.nth(0));
        await t.tap(plain.nth(2));
        // ... and one with sizes / add-ons
        const withOptions = page.locator('.pcard-main:has-text("সাইজ/অ্যাড-অন")').first();
        await t.tap(withOptions);
        await page.locator('.opt-sheet').waitFor({ timeout: 8000 });
        const sizeRows = await page.locator('.opt-sheet .opt-row').count();
        ok(sizeRows >= 2, 'waiter: the size / add-on sheet lists its choices (' + sizeRows + ')');
        await t.tap(page.locator('.opt-sheet .btn'));
        await page.waitForTimeout(900);

        const bar = page.locator('.posbar button');
        ok(await bar.isVisible(), 'waiter: the order bar is at the bottom');
        const barText = (await bar.innerText()).replace(/\s+/g, ' ');
        ok(/৳\d/.test(barText), 'waiter: the bar shows the running total (' + barText + ')');
        await t.tap(bar);
        await page.locator('.order-panel.cart-open').waitFor({ timeout: 5000 });
        const lines = await page.locator('.order-panel .cart-line').count();
        ok(lines >= 3, 'waiter: the order lists the dishes (' + lines + ' lines)');
        const noteInputsBefore = await page.locator('.order-panel .cart-line-discount input').count();
        ok(noteInputsBefore === 0, 'waiter: a line is compact — note / discount are hidden until asked for');
        await t.tap(page.locator('.order-panel .cart-line-actions .lx').first());
        ok((await page.locator('.order-panel .cart-line-discount input').count()) === 2, 'waiter: "⋯" opens the note and the discount of that line');

        // seat it
        const seat = page.locator('.order-panel select').first();
        if (await seat.count()) {
            await seat.selectOption({ index: 1 });
            t.n++;
            await t.tap(page.locator('.order-panel button:has-text("বসিয়ে দিন")'));
            await page.waitForTimeout(1200);
        }
        const waiterMs = Date.now() - t.t0;
        results.push({ role: 'waiter (phone)', task: 'new order + 3 dishes (one with a size) + seat at a table', taps: t.n, seconds: (waiterMs / 1000).toFixed(1), errors });
        if (shots) await page.screenshot({ path: `${shots}/flow_waiter_cart.png` });
        await ctx.close();
    }

    // ------------------------------------------------------------ KITCHEN (tablet)
    {
        const { ctx, page, errors } = await ctxFor(browser, 820, 1180, true);
        const t = tapper();
        t.t0 = Date.now();
        await page.goto(BASE + '/app/kds', { waitUntil: 'networkidle' });
        // the new order is the newest ticket: the last one in the list that has an "accept all" button
        const accept = page.locator('button:has-text("সব গ্রহণ")');
        const tickets = await accept.count();
        ok(tickets >= 1, 'kitchen: the new order has a ticket (' + tickets + ' tickets with several dishes)');
        await t.tap(accept.last());
        await page.waitForTimeout(1200);
        await t.tap(page.locator('button:has-text("সব রান্না শুরু")').last());
        await page.waitForTimeout(1200);
        await t.tap(page.locator('button:has-text("সব রান্না হয়ে গেছে")').last());
        await page.waitForTimeout(1200);
        results.push({ role: 'kitchen (tablet)', task: 'accept → start → ready for a whole ticket', taps: t.n, seconds: ((Date.now() - t.t0) / 1000).toFixed(1), errors });
        if (shots) await page.screenshot({ path: `${shots}/flow_kitchen.png` });
        await ctx.close();
    }

    // ------------------------------------------------------------ CASHIER (landscape tablet)
    {
        const { ctx, page, errors } = await ctxFor(browser, 1180, 820, true);
        const t = tapper();
        t.t0 = Date.now();
        await page.goto(BASE + orderUrl, { waitUntil: 'networkidle' });
        ok(await page.locator('.order-panel').isVisible(), 'cashier: on a landscape tablet the order sits beside the menu');
        const subtotalText = await page.locator('.sticky-footer').innerText();
        await t.tap(page.locator('.sticky-footer button:has-text("বিল করুন")').first());
        await page.locator('.checkout-cols').waitFor({ timeout: 8000 });
        const totalBefore = Number((await page.locator('.checkout-cols b[style*="gold"]').innerText()).replace(/[^\d]/g, ''));
        await t.tap(page.locator('.chips-q button:has-text("10%")'));
        await page.waitForTimeout(300);
        const totalAfter = Number((await page.locator('.checkout-cols b[style*="gold"]').innerText()).replace(/[^\d]/g, ''));
        ok(totalAfter < totalBefore && Math.abs(totalBefore - totalAfter - Math.round(totalBefore * 0.1)) <= 2, `cashier: 10% off takes ৳${totalBefore} to ৳${totalAfter}`);
        const quick = page.locator('.chips-q button').filter({ hasText: /^৳/ }).first();
        await t.tap(quick);
        const change = await page.locator('.change-line').innerText();
        ok(/ফেরত দিন/.test(change), 'cashier: the change to give back is shown (' + change.replace(/\s+/g, ' ') + ')');
        if (shots) await page.screenshot({ path: `${shots}/flow_cashier_bill.png` });
        await t.tap(page.locator('.checkout-cols button.btn:has-text("বিল করুন")'));
        await page.waitForURL(/\/app\/sales\/\d+/, { timeout: 15000 });
        results.push({ role: 'cashier (tablet)', task: 'bill with 10% off, cash received, change shown', taps: t.n, seconds: ((Date.now() - t.t0) / 1000).toFixed(1), errors });
        await ctx.close();
    }

    // ------------------------------------------------------------ OWNER (laptop)
    {
        const { ctx, page, errors } = await ctxFor(browser, 1366, 800, false);
        const t0 = Date.now();
        await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });
        const home = await page.locator('.rd').innerText();
        const seconds = ((Date.now() - t0) / 1000).toFixed(1);
        for (const [label, re] of [['today\'s sales', /আজকের বিক্রি/], ['orders', /অর্ডার/], ['what is owed to us', /কাস্টমারের বাকি/], ['what is selling', /সেরা বিক্রির খাবার/], ['what needs a look', /নজর দিন|কিছু নজর দেওয়ার নেই/]]) {
            ok(re.test(home), `owner: the home screen answers "${label}"`);
        }
        results.push({ role: 'owner (laptop)', task: 'first look at the home screen (sales, orders, dues, best sellers, attention)', taps: 0, seconds, errors });
        if (shots) await page.screenshot({ path: `${shots}/flow_owner_home.png`, fullPage: false });
        await ctx.close();
    }

    await browser.close();
    for (const r of results) console.log(`${r.role.padEnd(18)} ${String(r.taps).padStart(2)} taps  ${String(r.seconds).padStart(5)}s  ${r.task}${r.errors.length ? '  ERRORS: ' + r.errors.join(' | ') : ''}`);
    console.log(bad.length ? `\nFAIL ${bad.length}:\n  ` + bad.join('\n  ') : '\nPASS — every step showed what a person needs to see');
    process.exit(bad.length ? 1 : 0);
})().catch((e) => { console.error('SCRIPT ERROR', e.message); process.exit(2); });
