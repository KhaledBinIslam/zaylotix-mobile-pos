// node sweep.js --phone=01900000099 --password=qa1234 [--mode=plain|empty|null|missing] [--width=390] [--only=substring] [--json=out.json]
//
//  plain   open every page exactly as the server sends it                      (e.g. a brand-new shop: "no data found")
//  empty   same, but every collection the server sent is replaced by an empty one and every number by 0
//  null    every page-specific prop arrives as null                            (backend returned null)
//  missing every page-specific prop is absent                                  (backend returned missing fields)
// Shared props (auth, shop, features, flash…) are always left alone so the page itself, not the whole session, is what is tested.
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, appPages, login, probe } = require('./lib');

const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01900000099'); const password = arg('password', 'qa1234');
const list = arg('list', ''); const from = +arg('from', 0); const to = +arg('to', 9999); const mode = arg('mode', 'plain'); const width = +arg('width', 390); const only = arg('only', ''); const jsonOut = arg('json', '');

(async () => {
    // (re)start the browser and log in — also used to carry on after a browser crash
    const fresh = async () => {
        const b = await chromium.launch({ channel: 'chrome', headless: true });
        const c = await b.newContext({ viewport: { width, height: 844 }, serviceWorkers: 'block' });
        const p = await c.newPage();
        await login(p, phone, password);
        return { b, c, p };
    };
    let { b: browser, c: ctx, p: page } = await fresh();
    if (!/\/app\//.test(page.url())) { console.log('LOGIN FAILED at', page.url()); process.exit(2); }

    // shared props = the keys every page sends (so a mutation never kills the session/layout data itself)
    const keySets = [];
    for (const u of ['/app/home', '/app/stock', '/app/accounts']) {
        const r = await page.request.get(BASE + u, { headers: { 'X-Inertia': 'true', 'X-Inertia-Version': await page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset.page || '{}').version || '') } });
        try { keySets.push(new Set(Object.keys((await r.json()).props || {}))); } catch { /* gated page: ignore */ }
    }
    const shared = new Set([...(keySets[0] || [])].filter((k) => keySets.every((s) => s.has(k))));
    ['errors', 'flash', 'csrf_token', 'auth', 'shop', 'features'].forEach((k) => shared.add(k));

    let pages = (list ? list.split(',') : appPages().filter((u) => !only || u.includes(only))).slice(from, to);
    const rows = [];
    let current = page;
    let skippedApi = 0;
    for (const url of pages) {
        // some GET routes are JSON endpoints (autocomplete, lookups), not pages: there is no page to break
        const probeResp = await current.request.get(BASE + url, { failOnStatusCode: false }).catch(() => null);
        if (probeResp && (/json/i.test(probeResp.headers()['content-type'] || '') || (probeResp.status() < 400 && !(await probeResp.text()).includes('data-page=')))) { skippedApi++; continue; }
        try {
            const t0 = Date.now();
            rows.push(await probe(current, url, { mode, shared }));
            if (process.env.QA_VERBOSE) console.log('   ' + url + ' ' + (Date.now() - t0) + 'ms ' + (rows[rows.length - 1].problems.join(',') || 'ok'));
        } catch (e) {
            // the browser tab itself died (a render loop / out of memory): the worst outcome there is — record it and carry on
            rows.push({ url, mode, status: 0, problems: ['TAB-CRASH ' + String(e.message).split('\n')[0].slice(0, 100)], pageErrors: [], consoleErrors: [], failed: [], overflowX: 0 });
            console.log('  !! BROWSER/TAB CRASH while opening ' + url + ' in mode ' + mode + ' — restarting the browser');
            await browser.close().catch(() => {});
            ({ b: browser, c: ctx, p: current } = await fresh());
        }
    }

    const blank = rows.filter((r) => r.problems.includes('BLANK')).length;
    const recovered = rows.filter((r) => r.problems.some((p) => p.startsWith('BOUNDARY'))).length;
    const crashed = rows.filter((r) => r.problems.some((p) => p.startsWith('TAB-CRASH'))).length;
    const bad = rows.filter((r) => r.problems.length);
    const gated = rows.filter((r) => r.status === 403 || r.status === 404).length;
    console.log(`\nmode=${mode} width=${width} user=${phone}: ${rows.length} pages, ${rows.length - bad.length} clean, ${bad.length} with problems (${gated} gated 403/404 = feature or permission)`);
    for (const r of bad) console.log(`  ${r.url.padEnd(46)} ${String(r.status).padEnd(4)} ${r.problems.join(' | ').slice(0, 150)}`);
    const wide = rows.filter((r) => r.overflowX > 2);
    if (wide.length) { console.log(`  horizontal overflow >2px on ${wide.length}: ` + wide.map((r) => `${r.url}(+${r.overflowX})`).slice(0, 12).join(', ')); }
    if (jsonOut) fs.writeFileSync(jsonOut, JSON.stringify(rows, null, 1));
    await browser.close();
})();
