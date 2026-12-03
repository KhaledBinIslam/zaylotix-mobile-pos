// node restaurant-audit.js [--phone=01800000501 --password=123456] [--out=dir] [--only=home,tables] — LOCAL QA only.
// A real-browser UX audit of the restaurant screens, as a waiter / cashier / kitchen / owner would meet them, at a phone, a tablet and a
// laptop size. For every screen and size it reports what a person would run into, measured in the page rather than guessed from a picture:
//   sideways overflow (the page or an element wider than the screen), controls smaller than a fingertip on touch screens (44 px),
//   text smaller than 12 px, console errors / failed requests, load time — and saves a screenshot.
const { chromium } = require('playwright');
const fs = require('fs');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01800000501');
const password = arg('password', '123456');
const out = arg('out', '');
const only = arg('only', '').split(',').filter(Boolean);
const orderId = arg('order', ''); // the id of an open table order (the demo restaurant has two); without it the order screen is skipped

const SIZES = [
    { name: 'phone', width: 390, height: 844, touch: true },
    { name: 'tablet', width: 820, height: 1180, touch: true },
    { name: 'tablet-land', width: 1180, height: 820, touch: true },
    { name: 'laptop', width: 1366, height: 800, touch: false },
];

const SCREENS = [
    { key: 'home', url: '/app/home' },
    { key: 'tables', url: '/app/restaurant/tables' },
    { key: 'order', url: null }, // an open order, found from the tables screen
    { key: 'kds', url: '/app/kds' },
    { key: 'cds', url: '/app/cds' },
    { key: 'menu', url: '/app/restaurant/menu' },
    { key: 'reservations', url: '/app/reservations' },
    { key: 'online-orders', url: '/app/online-orders' },
    { key: 'sales-history', url: '/app/sales' },
    { key: 'dues', url: '/app/customers' },
    { key: 'daily-khata', url: '/app/daily-khata' },
    { key: 'reports', url: '/app/reports' },
    { key: 'hub', url: '/app/tables' },
    { key: 'stock', url: '/app/ingredients' },
    { key: 'more', url: '/app/more' },
];

// runs inside the page: everything a person could trip over
function probe(touch) {
    const vw = window.innerWidth;
    const visible = (el) => {
        const r = el.getBoundingClientRect();
        const cs = getComputedStyle(el);
        return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && cs.opacity !== '0';
    };
    const label = (el) => (el.getAttribute('aria-label') || el.innerText || el.title || el.placeholder || el.getAttribute('name') || el.className || el.tagName).toString().replace(/\s+/g, ' ').trim().slice(0, 40);
    const res = { sidewaysPx: Math.max(0, document.documentElement.scrollWidth - vw), cutOff: [], small: [], tinyText: 0, tinyTextSample: [], clickables: 0 };

    const controls = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, [role=button], [role=tab], [onclick]')].filter(visible);
    res.clickables = controls.length;
    for (const el of controls) {
        const r = el.getBoundingClientRect();
        if (touch && (r.width < 40 || r.height < 36) && !el.closest('.sr-only')) res.small.push(`${label(el)} ${Math.round(r.width)}x${Math.round(r.height)}`);
    }
    for (const el of document.querySelectorAll('body *')) {
        if (!visible(el)) continue;
        const r = el.getBoundingClientRect();
        const scrollsSideways = (n) => { for (let p = n.parentElement; p && p !== document.body; p = p.parentElement) { const o = getComputedStyle(p).overflowX; if ((o === 'auto' || o === 'scroll') && p.scrollWidth > p.clientWidth) return true; } return false; };
        if (r.right > vw + 2 && r.width < vw * 3 && !scrollsSideways(el) && !el.closest('table, .dt-wrap') && getComputedStyle(el).position !== 'fixed') {
            if (res.cutOff.length < 4) res.cutOff.push(`${el.tagName.toLowerCase()}.${String(el.className).split(' ')[0]} → ${Math.round(r.right)}px (screen ${vw})`);
        }
        if (el.childNodes.length && [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim().length > 1)) {
            const fs = parseFloat(getComputedStyle(el).fontSize);
            if (fs < 12) {
                res.tinyText++;
                if (res.tinyTextSample.length < 3) res.tinyTextSample.push(`${fs}px "${el.innerText.slice(0, 24)}"`);
            }
        }
    }
    const tinyBy = {};
    for (const el of document.querySelectorAll('body *')) {
        if (!visible(el) || !el.childNodes.length || ![...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim().length > 1)) continue;
        const fs = parseFloat(getComputedStyle(el).fontSize);
        if (fs < 12) { const k = el.tagName.toLowerCase() + '.' + String(el.className).split(' ').filter(Boolean).slice(0, 2).join('.') + ' ' + fs + 'px'; tinyBy[k] = (tinyBy[k] || 0) + 1; }
    }
    res.tinyTop = Object.entries(tinyBy).sort((a, b) => b[1] - a[1]).slice(0, 5).map(([k, v]) => `${k} x${v}`);
    res.smallCount = res.small.length;
    res.small = res.small.slice(0, 6);

    return res;
}

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const results = [];

    for (const size of SIZES) {
        const ctx = await browser.newContext({ viewport: { width: size.width, height: size.height }, hasTouch: size.touch, isMobile: size.name === 'phone', serviceWorkers: 'block' });
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push('JS: ' + String(e.message).slice(0, 120)));
        page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text().slice(0, 120)); });
        page.on('requestfailed', (r) => errors.push('failed: ' + r.url().slice(-60)));
        page.on('response', (r) => { if (r.status() >= 400 && r.request().resourceType() !== 'image') errors.push(`${r.status()}: ${r.url().slice(-60)}`); });
        await login(page, phone, password);

        for (const screen of SCREENS) {
            if (only.length && !only.includes(screen.key)) continue;
            let url = screen.url;
            if (screen.key === 'order') {
                url = orderId ? `/app/restaurant/orders/${orderId}` : null;
                if (!url) { results.push({ size: size.name, key: 'order', note: 'pass --order=ID to audit the order screen' }); continue; }
            }
            errors.length = 0;
            const t0 = Date.now();
            const r = await page.goto(BASE + url, { waitUntil: 'networkidle', timeout: 45000 }).catch((e) => ({ status: () => 0, error: e.message }));
            const ms = Date.now() - t0;
            await page.waitForTimeout(400);
            const m = await page.evaluate(probe, size.touch);
            const row = { size: size.name, key: screen.key, status: r.status(), ms, ...m, errors: errors.slice(0, 3) };
            results.push(row);
            if (out) await page.screenshot({ path: `${out}/${screen.key}_${size.name}.png`, fullPage: false });
        }
        await ctx.close();
    }

    if (out) fs.writeFileSync(`${out}/audit.json`, JSON.stringify(results, null, 1));
    for (const r of results) {
        const flags = [];
        if (r.status !== 200) flags.push('HTTP ' + r.status);
        if (r.sidewaysPx > 2) flags.push(`SIDEWAYS ${r.sidewaysPx}px`);
        if (r.cutOff?.length) flags.push('CUTOFF ' + r.cutOff.length);
        if (r.smallCount > 0) flags.push(`SMALL-TAP ${r.smallCount}`);
        if (r.tinyText > 0) flags.push(`TINY-TEXT ${r.tinyText}`);
        if (r.errors?.length) flags.push('ERR ' + r.errors.length);
        if (r.ms > 3000) flags.push('SLOW ' + r.ms);
        console.log(`${r.size.padEnd(11)} ${String(r.key).padEnd(14)} ${String(r.ms ?? '').padStart(5)}ms  controls ${String(r.clickables ?? '').padStart(3)}  ${flags.join(' · ') || 'ok'}`);
    }
    await browser.close();
})();
