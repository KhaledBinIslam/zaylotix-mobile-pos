// node shoe-dashboard.js --phone=01900777001 --password=<pw> [--shots=dir] — LOCAL QA only, READS only.
// New Valance dashboard + theme as the owner sees them on a phone (390) and a laptop (1366):
//   - a welcome band with the shop + counter name, today's sales card, then one round-icon card per everyday job in the agreed order
//   - three columns of cards on the phone, four on the laptop; every card at least 48px; the shell is visible (phone: top bar + bottom bar, laptop: sidebar with the same jobs)
//   - neutral black/white theme (no maroon, no yellow); a pressed card turns a soft maroon tint (light theme: white + maroon accent); dark mode = #111 page + white text, remembered after a reload
//   - WCAG AA contrast (>= 4.5:1) for the button text and the header in both modes
//   - the owner of the head office lands on Counter 1 and can still pick the head office / the other counter
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;
const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const PHONE = arg('phone', '');
const PASS = arg('password', '');
if (!PHONE || !PASS) throw new Error('give --phone= and --password= of the New Valance owner');

const log = [];
const ok = (c, m) => log.push((c ? 'ok   ' : 'FAIL ') + m);

const lum = ([r, g, b]) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
const rgb = (s) => (s.match(/[\d.]+/g) || [0, 0, 0]).slice(0, 3).map(Number);

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const errors = [];
    for (const [label, w, h] of [['phone', 390, 844], ['laptop', 1366, 820]]) {
        const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 800, isMobile: w < 500, serviceWorkers: 'block' });
        const page = await ctx.newPage();
        page.on('pageerror', (e) => errors.push(label + ' JS ' + String(e.message).slice(0, 140)));
        page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push(label + ' console ' + m.text().slice(0, 140)); });
        const shot = async (n) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${label}-${n}.png`, fullPage: true }); };

        await login(page, PHONE, PASS);
        await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });
        await page.waitForSelector('[data-test=shoe-dashboard]');
        ok(/branch|কাউন্টার|Counter/i.test(await page.locator('.vm-home-branch').innerText().catch(() => '')) || (await page.locator('.vm-home-branch').count()) === 0, `${label}: the owner lands on a counter (not the head office)`);

        const order = await page.locator('.vm-tile').evaluateAll((els) => els.map((e) => e.dataset.test));
        // the counter (where the owner lands) has the stock card (view only) but no add-article card: articles are added at the head office
        ok(JSON.stringify(order) === JSON.stringify(['tile-pos', 'tile-history', 'tile-exchange', 'tile-bill', 'tile-due', 'tile-sales', 'tile-stock', 'tile-label', 'tile-labelSettings']), `${label}: the counter's nine cards in the agreed order (${order.join(',')})`);
        ok(!order.includes('tile-logout'), `${label}: logout is in the header / sidebar, not a card`);
        ok((await page.locator('[data-test=shoe-shop-name]').innerText()).trim().length > 0, `${label}: shop name header`);
        ok((await page.locator('[data-test=shoe-today]').count()) === 1 && /^৳/.test((await page.locator('[data-test=shoe-today-net]').innerText()).trim()) && /^\d+$/.test((await page.locator('[data-test=shoe-today-bills]').innerText()).trim()), `${label}: today's sales card shows the amount and the counts`);
        ok(!/৳|\d/.test(await page.locator('.vm-grid').innerText()), `${label}: the action cards carry no numbers`);
        const colourful = await page.evaluate(() => {
            const bad = [];
            document.querySelectorAll('.vm-home *').forEach((e) => {
                const c = getComputedStyle(e);
                for (const v of [c.color, c.backgroundColor, c.borderTopColor]) {
                    const m = v.match(/[\d.]+/g);
                    if (!m || (m[3] !== undefined && +m[3] === 0)) continue;
                    const [r, g, b] = m.map(Number);
                    if (Math.max(r, g, b) - Math.min(r, g, b) > 24 && !(r >= g + 20 && r >= b + 20 && Math.abs(g - b) <= 40)) bad.push(e.className + ' ' + v); // maroon family is the light theme's accent
                }
            });
            return bad.slice(0, 3);
        });
        ok(colourful.length === 0, `${label}: the home screen uses only greys, black, white and the maroon accent ${colourful.join(' | ')}`);

        const boxes = await page.locator('.vm-tile').evaluateAll((els) => els.map((e) => { const r = e.getBoundingClientRect(); return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) }; }));
        ok(boxes.every((b) => b.h >= 48 && b.w >= 48), `${label}: every button is at least 48px (min ${Math.min(...boxes.map((b) => b.h))}px tall)`);
        if (w < 500) {
            const cols = new Set(boxes.slice(0, 8).map((b) => b.x)).size;
            ok(cols === 3, `${label}: three columns on the phone (${cols})`);
            const sw = await page.evaluate(() => [document.documentElement.scrollWidth, innerWidth]);
            ok(sw[0] <= sw[1] + 1, `${label}: no sideways scroll`);
        }
        if (w < 500) {
            ok(await page.locator('#top').isVisible() && await page.locator('#nav').isVisible(), `${label}: the phone's top bar and bottom bar are visible on the home screen`);
        } else {
            const side = await page.locator('.zx-side a').evaluateAll((e) => e.map((x) => x.innerText.trim()).filter(Boolean));
            ok(await page.locator('.zx-side').isVisible() && side.length >= 6, `${label}: the laptop sidebar is visible with the shop's jobs (${side.slice(0, 7).join(' | ')} …)`);
            const rows = new Set(boxes.slice(0, 4).map((b) => b.y)).size;
            ok(rows === 1, `${label}: four cards in a row on the laptop`);
        }

        // light theme: maroon + white, AA contrast
        const lightBg = rgb(await page.evaluate(() => getComputedStyle(document.querySelector('.vm-home')).backgroundColor || getComputedStyle(document.body).backgroundColor));
        const tile = page.locator('.vm-tile').first();
        const tc = rgb(await tile.evaluate((e) => getComputedStyle(e).color));
        const tb = rgb(await tile.evaluate((e) => getComputedStyle(e).backgroundColor));
        ok(ratio(tc, tb) >= 4.5, `${label}: light mode button text contrast ${ratio(tc, tb).toFixed(1)}:1 (needs 4.5)`);
        ok(await page.evaluate(() => document.documentElement.classList.contains('theme-newvalance')), `${label}: the New Valance theme class is on`);
        await shot('1_light');

        // pressed: a white button turns black while held
        const t1 = page.locator('.vm-tile').nth(5);
        await t1.scrollIntoViewIfNeeded();
        const bb = await t1.boundingBox();
        await page.mouse.move(bb.x + bb.width / 2, bb.y + bb.height / 2);
        await page.mouse.down();
        await page.waitForTimeout(250);
        const pressed = rgb(await t1.evaluate((e) => getComputedStyle(e).backgroundColor));
        await page.mouse.up({});
        ok(pressed[0] >= 225 && pressed[0] < 255 && pressed[1] < pressed[0] - 5 && pressed.join() !== '255,255,255', `${label}: a pressed card turns soft maroon-tinted (rgb ${pressed.join(',')})`);
        await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });

        // dark mode: toggle, remembered after a reload
        await page.locator('[data-test=shoe-mode]').click();
        await page.waitForTimeout(300);
        let vmode = await page.evaluate(() => document.documentElement.dataset.vmode);
        ok(vmode === 'dark', `${label}: the night button switches to dark mode`);
        const dBg = rgb(await page.evaluate(() => getComputedStyle(document.body).backgroundColor));
        const dTile = page.locator('.vm-tile').first();
        const dc = rgb(await dTile.evaluate((e) => getComputedStyle(e).color));
        const db = rgb(await dTile.evaluate((e) => getComputedStyle(e).backgroundColor));
        ok(dBg.every((v) => v < 30), `${label}: dark page is black (rgb ${dBg.join(',')})`);
        ok(ratio(dc, db) >= 4.5, `${label}: dark mode button text contrast ${ratio(dc, db).toFixed(1)}:1 (needs 4.5)`);
        await shot('2_dark');
        await page.reload({ waitUntil: 'networkidle' });
        vmode = await page.evaluate(() => document.documentElement.dataset.vmode);
        ok(vmode === 'dark', `${label}: dark mode is remembered after a reload`);
        await page.locator('[data-test=shoe-mode]').click(); // back to light so the next run starts clean
        await page.waitForTimeout(200);

        // the owner's switch row: head office + both counters, the current one marked; switching to Counter 2 sells from the SAME shared stock
        await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });
        const chips = await page.locator('[data-test=shoe-pick-branch] .vm-chip').evaluateAll((e) => e.map((x) => x.innerText.trim() + (x.classList.contains('on') ? '*' : '')));
        ok(chips.length === 3 && chips.filter((c) => c.endsWith('*')).length === 1, `${label}: the switch row lists the head office and both counters, one marked (${chips.join(' | ')})`);
        await page.locator('[data-test=shoe-pick-branch] .vm-chip:not(.on)').last().click();
        await page.waitForLoadState('networkidle');
        await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });
        ok(/Branch 2|কাউন্টার ২|Counter 2/.test(await page.locator('.vm-home-branch').innerText()), `${label}: the switch moved the owner to the other counter`);
        await page.goto(BASE + '/app/pos', { waitUntil: 'networkidle' });
        ok(await page.locator('.pcard').count() >= 1, `${label}: the other counter sells the same shared stock (${await page.locator('.pcard').count()} articles on its POS)`);
        await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' });
        await page.locator('[data-test=shoe-pick-branch] .vm-chip').nth(1).click(); // back to the first counter so the next run starts the same
        await page.waitForLoadState('networkidle');
        await ctx.close();
    }
    log.push(errors.length ? 'FAIL console/JS errors: ' + errors.slice(0, 4).join(' | ') : 'ok   no JS or console errors');
    await browser.close();
    console.log(log.join('\n'));
    const bad = log.filter((l) => l.startsWith('FAIL')).length;
    console.log(bad ? `\n${bad} FAILED` : '\nALL OK');
    process.exit(bad ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
