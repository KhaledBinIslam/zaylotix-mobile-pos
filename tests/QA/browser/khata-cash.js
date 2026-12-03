// node khata-cash.js [--phone=01855425651 --password=123456] [--shots=dir] — LOCAL QA only: it WRITES to the QA database (a deposit, a withdrawal, an expense).
// The Daily Khata's cash side as the owner uses it, on TWO devices: a phone and a laptop. A deposit and an expense written on the laptop must reach the
// phone's khata by themselves (the live refresh), the phone writes a withdrawal through its own sheet and must see the cash fall at once, and the cash
// on the khata must equal the cash ledger's. Needs a shop with the reports + accounts + expenses features (the Roxie demo has them).
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;

const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const PHONE = arg('phone', '01855425651');
const PASS = arg('password', '123456');
const bad = [];
const log = [];
const ok = (c, m) => { log.push((c ? 'ok   ' : 'FAIL ') + m); if (!c) bad.push(m); };
const num = (s) => Number(String(s).replace(/[^0-9-]/g, '') || 0) * (String(s).includes('-') ? -1 : 1);

async function open(browser, w, h) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 800, isMobile: w < 500, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 140)));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 140)); });
    await login(page, PHONE, PASS);
    return { ctx, page, errors };
}

/** another "device" writing through the app's own endpoints (the logged-in session's CSRF cookie) */
async function post(page, url, body) {
    return page.evaluate(async ([u, b]) => {
        const xsrf = decodeURIComponent((document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')) || '').split('=').slice(1).join('='));
        const r = await fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(b), redirect: 'manual' });
        return r.status;
    }, [url, body]);
}

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const A = await open(browser, 390, 844);   // the owner's phone
    const B = await open(browser, 1366, 820);  // a second device (laptop at the counter)
    const a = A.page;
    const b = B.page;

    await a.goto(BASE + '/app/daily-khata?range=today', { waitUntil: 'networkidle' });
    ok(await a.locator('[data-test=cash-hero]').count() === 1, 'the cash card is the first thing on the khata');
    const cash0 = num(await a.locator('[data-test=cash-now]').innerText());
    if (SHOTS) await a.screenshot({ path: SHOTS + '/1_phone_start.png', fullPage: true });

    // --- another device puts money in: the owner's phone must show it by itself (no reload)
    await b.goto(BASE + '/app/daily-khata?range=today', { waitUntil: 'networkidle' });
    const st = await post(b, BASE + '/app/accounts/ledger', { type: 'deposit', amount: 20000, note: 'opening cash' });
    ok([0, 200, 302].includes(st), 'second device wrote a deposit (HTTP ' + st + ')');
    const t0 = Date.now();
    let synced = false;
    while (Date.now() - t0 < 30000) {
        const now = num(await a.locator('[data-test=cash-now]').innerText());
        if (now === cash0 + 20000) { synced = true; break; }
        await a.waitForTimeout(500);
    }
    ok(synced, 'the phone showed the other device\'s deposit by itself in ' + ((Date.now() - t0) / 1000).toFixed(1) + ' s (cash ' + cash0 + ' -> ' + (cash0 + 20000) + ')');

    // --- the owner takes cash out from the khata itself
    await a.locator('[data-test=withdraw-open]').click();
    await a.locator('[data-test=withdraw-amount]').fill('999999');
    ok((await a.locator('[data-test=withdraw-after]').count()) === 1, 'the sheet previews the cash left');
    ok(/৳-/.test(await a.locator('[data-test=withdraw-after]').innerText()), 'a too-big amount previews a negative cash …');
    ok(await a.getByText('আরেকবার দেখে নিন').count() === 1, '… and warns in plain words');
    if (SHOTS) await a.screenshot({ path: SHOTS + '/2_phone_sheet_too_big.png' });
    await a.locator('[data-test=withdraw-amount]').fill('');
    await a.getByRole('button', { name: '৳5,000' }).click();
    ok((await a.locator('[data-test=withdraw-amount]').inputValue()) === '5000', 'the quick button fills 5,000');
    await a.locator('[data-test=withdraw-note]').fill('ঘরের খরচ');
    const after = num(await a.locator('[data-test=withdraw-after]').innerText());
    ok(after === cash0 + 20000 - 5000, 'the preview says ' + after + ' will be left');
    if (SHOTS) await a.screenshot({ path: SHOTS + '/3_phone_sheet_ready.png' });
    const before = Date.now();
    await a.locator('[data-test=withdraw-save]').click();
    await a.waitForFunction((v) => Number((document.querySelector('[data-test=cash-now]')?.innerText || '').replace(/[^0-9-]/g, '')) === v, cash0 + 15000, { timeout: 10000 }).catch(() => {});
    const cash1 = num(await a.locator('[data-test=cash-now]').innerText());
    ok(cash1 === cash0 + 15000, 'right after saving the cash card reads ' + cash1 + ' (' + (Date.now() - before) + ' ms)');
    ok(num(await a.locator('[data-test=kpi-withdraw]').innerText()) >= 5000, 'the "ক্যাশ থেকে তোলা" card shows the withdrawal');
    ok((await a.locator('[data-test=taken-list]').innerText()).includes('ঘরের খরচ'), 'the list says who took it and why');
    ok(await a.locator('[data-test=withdraw-amount]').count() === 0, 'the sheet closed by itself');

    // --- another device records an expense: cash falls and the expense card rises on the phone without a reload
    const kpiBefore = num(await a.locator('[data-test=kpi-expense]').innerText());
    const st2 = await post(b, BASE + '/app/expenses', { amount: 700, method: 'cash', memo: 'chai' });
    ok([0, 200, 302].includes(st2), 'second device wrote an expense (HTTP ' + st2 + ')');
    const t1 = Date.now();
    let synced2 = false;
    while (Date.now() - t1 < 30000) {
        if (num(await a.locator('[data-test=cash-now]').innerText()) === cash1 - 700 && num(await a.locator('[data-test=kpi-expense]').innerText()) === kpiBefore + 700) { synced2 = true; break; }
        await a.waitForTimeout(500);
    }
    ok(synced2, 'the expense reached the phone by itself in ' + ((Date.now() - t1) / 1000).toFixed(1) + ' s (cash and the expense card)');
    if (SHOTS) await a.screenshot({ path: SHOTS + '/4_phone_after.png', fullPage: true });

    // --- the same number on the other screens
    await b.goto(BASE + '/app/accounts/ledger', { waitUntil: 'networkidle' });
    const ledgerText = await b.locator('body').innerText();
    ok(ledgerText.includes((cash1 - 700).toLocaleString('en-IN')), 'the cash ledger page shows the same cash (' + (cash1 - 700).toLocaleString('en-IN') + ')');
    await b.goto(BASE + '/app/daily-khata', { waitUntil: 'networkidle' });
    if (SHOTS) await b.screenshot({ path: SHOTS + '/5_laptop.png', fullPage: true });

    for (const [name, pg] of [['phone', a], ['laptop', b]]) {
        await pg.goto(BASE + '/app/daily-khata?range=month', { waitUntil: 'networkidle' });
        const over = await pg.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        ok(over <= 1, name + ': the page does not scroll sideways (' + over + 'px)');
    }
    ok(A.errors.length === 0, 'no JS / console errors on the phone' + (A.errors.length ? ': ' + A.errors.join(' | ') : ''));
    ok(B.errors.length === 0, 'no JS / console errors on the laptop' + (B.errors.length ? ': ' + B.errors.join(' | ') : ''));

    await browser.close();
    console.log(log.join('\n'));
    console.log(bad.length ? '\nFAIL ' + bad.length + '\n  ' + bad.join('\n  ') : '\nPASS all ' + log.length + ' checks');
    process.exit(bad.length ? 1 : 0);
})();
