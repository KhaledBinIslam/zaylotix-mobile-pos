// node tables.js [--phone=01800000501 --password=123456] [--shots=dir] — LOCAL QA only (MariaDB): opens every data table the hub offers as the owner,
// then every sortable column both ways, every filter option, search, paging and both exports; fails on any non-200 or SQL error. Screenshots optional.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01800000501'); const password = arg('password', '123456'); const shots = arg('shots', '');
(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 800 }, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    await login(page, phone, password);
    const version = await page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset.page || '{}').version || '');
    const inertia = (u) => page.request.get(BASE + u, { headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version }, failOnStatusCode: false });
    let checks = 0; const bad = [];
    const check = async (u, label) => { checks++; const r = await inertia(u); if (r.status() !== 200) { bad.push(`${r.status()} ${label || u}`); return null; } try { return (await r.json()).props; } catch { bad.push('not json ' + u); return null; } };

    const hub = await check('/app/tables', 'hub');
    const keys = (hub?.tables || []).map((t) => t.key);
    console.log('tables on the hub:', keys.join(', '));
    for (const key of keys) {
        const base = `/app/tables/${key}`;
        const p = await check(base);
        if (!p) continue;
        const q = (s) => `${base}?${s}`;
        for (const c of p.def.columns.filter((c) => c.sortable)) for (const d of ['asc', 'desc']) await check(q(`sort=${c.key}&dir=${d}`), `${key} sort ${c.key} ${d}`);
        for (const f of p.def.filters) for (const o of f.options.slice(0, 6)) await check(q(`filters[${f.key}]=${encodeURIComponent(o.value)}`), `${key} filter ${f.key}=${o.value}`);
        await check(q('q=a&per_page=10&page=2'), `${key} search+page`);
        await check(q('from=2020-01-01&to=2099-12-31&per_page=100'), `${key} wide range`);
        for (const kind of ['csv', 'xlsx']) { checks++; const r = await page.request.get(BASE + q(`export=${kind}&per_page=100`), { failOnStatusCode: false }); if (r.status() !== 200) bad.push(`${r.status()} ${key} export ${kind}`); }
        console.log(`  ${key.padEnd(15)} rows ${String(p.meta.total).padStart(6)}  columns ${p.def.columns.length}  filters ${p.def.filters.length}`);
    }
    if (shots) {
        for (const key of ['sales', 'riders', 'ingredients', 'menu', 'kitchen-orders', 'profit-loss', 'balance-sheet', 'daily-sales', 'monthly-sales', 'expense-summary', 'food-cost', 'receivables', 'payables', 'supplier-payments', 'cash-closing', 'chart-of-accounts', 'journal-entries', 'general-ledger', 'trial-balance', 'cash-book', 'cash-flow', 'customer-ledger', 'supplier-ledger', 'books-check']) {
            await page.goto(`${BASE}/app/tables/${key}`, { waitUntil: 'networkidle' });
            await page.screenshot({ path: `${shots}/${key}_desktop.png` });
        }
        await page.setViewportSize({ width: 390, height: 844 });
        for (const key of ['sales', 'riders', 'profit-loss', 'balance-sheet']) { await page.goto(`${BASE}/app/tables/${key}`, { waitUntil: 'networkidle' }); await page.screenshot({ path: `${shots}/${key}_mobile.png` }); }
    }
    console.log(bad.length ? `FAIL ${bad.length} of ${checks}:\n  ` + bad.slice(0, 15).join('\n  ') : `PASS all ${checks} requests answered 200`);
    await browser.close();
    process.exit(bad.length ? 1 : 0);
})();
