// Real-browser QA toolkit for Zaylotix (Playwright). LOCAL ONLY: it refuses any base URL that is not localhost, and the
// server it talks to must be started on the QA database:
//
//   cd public && DB_DATABASE=zaylotix_qa APP_DEBUG=false php -S 127.0.0.1:8765 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
//   (php -S, not `artisan serve`: it passes the DB_DATABASE variable through, so the browser talks to the QA database. See README.md.)
//
// Install once:  cd tests/QA/browser && npm install     (package.json pins playwright ^1.65; Chrome is used via channel 'chrome')
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = process.env.QA_BASE || 'http://127.0.0.1:8765';
if (!/^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?$/.test(BASE)) {
    throw new Error(`REFUSING: browser QA only runs against a local server (got ${BASE})`);
}
const ROOT = path.resolve(__dirname, '../../..');

/** every parameterless GET page under /app (the same set the earlier sweeps used), minus anything that downloads or logs out */
function appPages() {
    const out = execFileSync('php', ['artisan', 'route:list', '--json'], { cwd: ROOT, env: { ...process.env, DB_DATABASE: 'zaylotix_qa' }, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
    const skip = /template|opening-stock\/sheet|logout|download|export|\.pdf|\.csv|impersonate|stream|\/backup|print\/|labels?\/pdf|whatsapp\/send|install|payment-gateways\/.*\/callback/i;
    return JSON.parse(out)
        .filter((r) => r.method.split('|').includes('GET') && r.uri.startsWith('app/') && !r.uri.includes('{') && !skip.test(r.uri))
        .map((r) => '/' + r.uri)
        .sort();
}

async function login(page, phone, password) {
    await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[autocomplete="username"]', phone);
    await page.fill('input[type="password"]', password);
    await Promise.all([page.waitForURL(/\/app\//, { timeout: 20000 }).catch(() => {}), page.click('button[type="submit"]')]);
}

const decode = (s) => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const encode = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** a realistic "there is no data" version of a value: arrays emptied at any depth, numbers zeroed, everything else kept */
function emptyDeep(v) {
    if (Array.isArray(v)) return [];
    if (typeof v === 'number') return 0;
    if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, emptyDeep(x)]));
    return v;
}

/** rewrites the Inertia page object embedded in a document response — what a page component receives */
function mutateProps(props, mode, shared) {
    for (const k of Object.keys(props)) {
        if (shared.has(k)) continue;
        if (mode === 'missing') delete props[k];
        else if (mode === 'null') props[k] = null;
        else if (mode === 'empty') props[k] = emptyDeep(props[k]);
    }
}

const LEAK = /SQLSTATE|Stack trace|Whoops|vendor[\\/]laravel|\bat [^\s]+\.php:\d+|Undefined (variable|array key)|Call to (undefined|a member)/;

/**
 * Opens one URL and reports what a person would experience: HTTP status, uncaught JS errors, console errors, failed
 * requests, a blank screen, a stuck splash, a leaked stack trace, horizontal overflow.
 */
async function probe(page, url, { mode = 'plain', shared = new Set(), settleMs = 600 } = {}) {
    const pageErrors = [];
    const consoleErrors = [];
    const failed = [];
    const onErr = (e) => pageErrors.push(String(e.message || e).split('\n')[0].slice(0, 160));
    const onConsole = (m) => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 160)); };
    const onResp = (r) => { if (r.status() >= 400 && !/favicon|\/sw\.js|client-error-log/.test(r.url())) failed.push(`${r.status()} ${r.url().replace(BASE, '')}`.slice(0, 120)); };
    const onFail = (r) => { if (!/favicon|\/sw\.js/.test(r.url())) failed.push(`ABORT ${r.url().replace(BASE, '')}`.slice(0, 120)); };
    page.on('pageerror', onErr); page.on('console', onConsole); page.on('response', onResp); page.on('requestfailed', onFail);

    let handler = null;
    if (mode !== 'plain') {
        handler = async (route) => {
            if (route.request().resourceType() !== 'document') return route.continue();
            const resp = await route.fetch();
            let body = await resp.text();
            body = body.replace(/data-page="([^"]*)"/, (m, enc) => {
                try {
                    const json = JSON.parse(decode(enc));
                    mutateProps(json.props, mode, shared);
                    return 'data-page="' + encode(JSON.stringify(json)) + '"';
                } catch { return m; }
            });
            return route.fulfill({ response: resp, body });
        };
        await page.route(BASE + url, handler);
    }

    let status = 0;
    let navError = null;
    try {
        const resp = await page.goto(BASE + url, { waitUntil: 'domcontentloaded', timeout: 30000 });
        status = resp ? resp.status() : 0;
        await page.waitForLoadState('networkidle', { timeout: 6000 }).catch(() => {});
        await page.waitForTimeout(settleMs);
    } catch (e) { navError = String(e.message).split('\n')[0].slice(0, 140); }

    const dom = await page.evaluate(() => {
        const text = (document.body.innerText || '').replace(/\s+/g, ' ').trim();
        return {
            appChildren: document.getElementById('app')?.childElementCount ?? -1,
            splash: !!document.getElementById('boot-splash'),
            textLen: text.length, text: text.slice(0, 200),
            overflowX: Math.max(0, document.documentElement.scrollWidth - window.innerWidth),
            navVisible: !!document.querySelector('nav, aside, [class*="bottom-nav"], [class*="tabbar"]'),
            boundary: document.querySelector('[data-aeb]') ? (document.querySelector('.aeb-full') ? 'FULL' : 'BAR') : '',
        };
    }).catch(() => ({ appChildren: -1, splash: false, textLen: 0, text: '', overflowX: 0, navVisible: false }));

    if (handler) await page.unroute(BASE + url, handler).catch(() => {});
    page.off('pageerror', onErr); page.off('console', onConsole); page.off('response', onResp); page.off('requestfailed', onFail);

    const problems = [];
    if (navError) problems.push('NAVERROR ' + navError);
    if (status >= 500) problems.push('HTTP ' + status);
    if (pageErrors.length) problems.push('JSERROR ' + pageErrors[0]);
    if (dom.boundary) problems.push('BOUNDARY-' + dom.boundary + ' (recovered: a message, not a white screen)');
    else if (dom.appChildren === 0 || dom.textLen < 12) problems.push('BLANK');
    if (dom.splash) problems.push('SPLASH-STUCK');
    if (LEAK.test(dom.text)) problems.push('LEAK');
    return { url, mode, status, problems, pageErrors, consoleErrors: [...new Set(consoleErrors)].slice(0, 3), failed: [...new Set(failed)].slice(0, 3), overflowX: dom.overflowX, navVisible: dom.navVisible, text: dom.text.slice(0, 80) };
}

module.exports = { BASE, ROOT, appPages, login, probe };
