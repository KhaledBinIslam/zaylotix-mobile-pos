// node failures.js [--only=expense|pos] — what a person SEES when a request fails, in a real browser, on the QA shop (Baby Park).
// Injects: 5xx from a proxy (HTML), JSON 500, 419, 429, invalid JSON, empty 200, dropped connection, and a request that never answers.
// Reports per scenario: is there a visible message, is the button usable again, was the typed data kept, can the user just retry.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');

const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const only = arg('only', '');

const html = (status, body) => ({ status, contentType: 'text/html', body });
const json = (status, body) => ({ status, contentType: 'application/json', body: JSON.stringify(body) });
const SCENARIOS = {
    'proxy 502 (HTML)': { fulfill: html(502, '<html><body><h1>502 Bad Gateway</h1></body></html>') },
    'proxy 503 (HTML)': { fulfill: html(503, '<html><body>Service Unavailable</body></html>') },
    'json 500': { fulfill: json(500, { message: 'সার্ভারে সাময়িক সমস্যা হয়েছে।' }) },
    '419 expired': { fulfill: json(419, { message: 'CSRF token mismatch.' }) },
    '429 throttled': { fulfill: json(429, { message: 'Too Many Attempts.' }) },
    'invalid JSON (200)': { fulfill: { status: 200, contentType: 'application/json', body: '<<not json>>' } },
    'empty 200': { fulfill: { status: 200, contentType: 'application/json', body: '' } },
    'connection dropped': { abort: true },
    'never answers (66s)': { hang: true },
};

/** the toast lives only ~2.6s: sample it continuously instead of looking once at the end */
async function watchToast(page, ms) {
    const seen = new Set();
    const end = Date.now() + ms;
    while (Date.now() < end) {
        const t = await page.evaluate(() => { const e = document.getElementById('toast'); if (!e) return ''; const st = getComputedStyle(e); return st.display !== 'none' && st.visibility !== 'hidden' && parseFloat(st.opacity) > 0.1 ? e.innerText.trim() : ''; }).catch(() => '');
        if (t) seen.add(t);
        await page.waitForTimeout(120);
    }
    return [...seen];
}

async function snapshot(page, extra = {}) {
    return page.evaluate((x) => {
        const vis = (el) => !!(el && el.offsetParent !== null);
        const toastEls = [...document.querySelectorAll('[role=alert], [class*="toast"], [class*="Toast"], .flash, [class*="banner"]')].filter(vis);
        const msg = toastEls.map((e) => e.innerText.trim()).filter(Boolean).join(' || ').slice(0, 160);
        const modal = !!document.querySelector('#inertia-modal, iframe');
        const text = ((document.body && document.body.innerText) || '').replace(/\s+/g, ' ').trim();
        const btn = x.btnSelector ? document.querySelector(x.btnSelector) : null;
        return { msg, modal, blank: text.length < 15 || (document.getElementById('app')?.childElementCount === 0), btnDisabled: btn ? btn.disabled : null, btnText: btn ? btn.innerText.trim().slice(0, 12) : null, inputKept: x.inputSelector ? (document.querySelector(x.inputSelector)?.value ?? null) : null };
    }, extra).catch(() => ({ msg: '(page was reloading)', modal: false, blank: false, btnDisabled: null, btnText: null, inputKept: null }));
}

async function runExpense(browser) {
    console.log('\n== FORM: add an expense (Inertia form post)');
    for (const [name, sc] of Object.entries(SCENARIOS)) {
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        const page = await ctx.newPage();
        await login(page, '01864987754', 'qa1234');
        await page.goto(BASE + '/app/expenses', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(700);
        await page.locator('button.btn').first().click();
        await page.waitForTimeout(400);
        const amount = page.locator('input[type=number]').last();
        await amount.fill('1500');
        let intercepted = 0;
        await page.route('**/app/expenses', async (route) => {
            if (route.request().method() !== 'POST') return route.continue();
            intercepted++;
            if (sc.abort) return route.abort('failed');
            if (sc.hang) return new Promise(() => {}); // never answers
            return route.fulfill(sc.fulfill);
        });
        const save = page.locator('button.btn:not(.ghost)').last();
        await save.click();
        const toasts = await watchToast(page, sc.hang ? 66000 : 3500);
        const s = await snapshot(page, { btnSelector: 'button.btn:not(.ghost):last-of-type', inputSelector: 'input[type=number]:last-of-type' }); s.msg = toasts.join(" || ") || s.msg;
        // can the user simply try again once the network is fine?
        await page.unroute('**/app/expenses');
        let retryWorks = 'n/a';
        const saveBtn = page.locator('button.btn:not(.ghost)').last();
        if (await saveBtn.isEnabled().catch(() => false)) {
            const before = (await (await page.request.get(BASE + '/app/expenses')).text()).length;
            await saveBtn.click().catch(() => {});
            await page.waitForTimeout(2500);
            retryWorks = await page.locator('input[type=number]').last().isVisible().catch(() => false) ? 'sheet still open' : 'saved/closed';
        } else retryWorks = 'STUCK: button disabled, only a reload helps';
        console.log(`  ${name.padEnd(22)} message:${s.msg ? ' "' + s.msg.slice(0, 60) + '"' : ' NONE'} | modal:${s.modal} | blank:${s.blank} | button:${s.btnText}${s.btnDisabled ? ' (disabled)' : ''} | typed data kept:${s.inputKept === '1500'} | retry: ${retryWorks}`);
        await ctx.close();
    }
}

async function runPos(browser) {
    console.log('\n== POS: bill a sale (raw fetch checkout)');
    for (const [name, sc] of Object.entries(SCENARIOS)) {
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        const page = await ctx.newPage();
        await login(page, '01864987754', 'qa1234');
        await page.goto(BASE + '/app/pos', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(1200);
        await page.locator('button', { hasText: 'যোগ করুন' }).first().click({ timeout: 8000 });
        await page.waitForTimeout(400);
        await page.locator('text=/কার্ট|টাকা|৳/').last().click();
        await page.waitForTimeout(700);
        await page.route('**/app/pos/checkout', async (route) => {
            if (sc.abort) return route.abort('failed');
            if (sc.hang) return new Promise(() => {});
            return route.fulfill(sc.fulfill);
        });
        await page.locator('button:visible', { hasText: 'বিল করুন •' }).first().click();
        await page.waitForTimeout(500);
        await page.locator('button:visible', { hasText: 'হ্যাঁ, বিল করুন' }).first().click();
        const toasts = await watchToast(page, sc.hang ? 66000 : 3500);
        const s = await snapshot(page, {}); s.msg = toasts.join(" || ") || s.msg;
        if (process.env.QA_SHOTS) await page.screenshot({ path: process.env.QA_SHOTS + '/pos_' + name.replace(/[^a-z0-9]+/gi, '_') + '.png' }).catch(() => {});
        const cartKept = await page.locator('button:visible', { hasText: /বিল করুন/ }).count();
        const anyDisabled = await page.locator('button:disabled:visible', { hasText: /বিল|\.\.\./ }).count();
        console.log(`  ${name.padEnd(22)} message:${s.msg ? ' "' + s.msg.slice(0, 70) + '"' : ' NONE'} | modal:${s.modal} | blank:${s.blank} | bill button on screen:${cartKept > 0} | disabled bill/spinner buttons:${anyDisabled}`);
        await ctx.close();
    }
}

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    if (!only || only === 'expense') await runExpense(browser);
    if (!only || only === 'pos') await runPos(browser);
    await browser.close();
})();
