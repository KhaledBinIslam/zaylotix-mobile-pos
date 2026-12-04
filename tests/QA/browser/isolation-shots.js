// node isolation-shots.js --out=DIR            take the screenshot set (login, then the main screens at phone 390 and laptop 1366) of the shops given
// node isolation-shots.js --compare=A --with=B  compare two sets byte for byte (PNG hashes) and list every difference
//
// LOCAL QA only (see lib.js). Proves that new work for one shop changes nothing for OTHER shops: take the set BEFORE the work and AFTER it,
// then compare. The browser clock is frozen and the animations are off so an identical page gives identical bytes; the only things masked are the
// "last updated hh:mm:ss" live stamp of the Daily Khata and the notification bell's relative times, which are clock text by nature.
// Shops: --shops=name:phone:password,name:phone:password   (default: the Roxie demo and the restaurant demo of the local QA database)
// It READS only: it opens pages, never writes (no checkout, no form is submitted).
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');

const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;
const SHOPS = arg('shops', 'roxie:01855425651:123456,restaurant:01800000501:123456').split(',').map((s) => s.split(':'));
const PAGES = [['home', '/app/home'], ['pos', '/app/pos'], ['more', '/app/more'], ['khata', '/app/daily-khata?range=month']];
const SIZES = [['phone', 390, 844], ['laptop', 1366, 820]];
const FROZEN = new Date('2026-12-04T10:00:00+06:00');

const sha = (buf) => crypto.createHash('sha256').update(buf).digest('hex');

async function take(out) {
    fs.mkdirSync(out, { recursive: true });
    const browser = await chromium.launch({ channel: 'chrome', headless: true, args: ['--disable-gpu', '--force-color-profile=srgb', '--disable-lcd-text', '--font-render-hinting=none', '--disable-smooth-scrolling', '--disable-partial-raster'] });
    const manifest = {};
    for (const [shop, phone, password] of SHOPS) {
        for (const [sizeName, w, h] of SIZES) {
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 800, isMobile: w < 500, serviceWorkers: 'block', reducedMotion: 'reduce', locale: 'en-GB', timezoneId: 'Asia/Dhaka' });
            const page = await ctx.newPage();
            await login(page, phone, password);
            await page.clock.install({ time: FROZEN });
            for (const [name, url] of PAGES) {
                await page.goto(BASE + url, { waitUntil: 'networkidle' });
                await page.addStyleTag({ content: '*{animation:none!important;transition:none!important;caret-color:transparent!important}' });
                // wait for fonts and images, and turn the minute counters the server computes ("2741 মিনিট" = minutes since a table opened) into a
                // fixed word: they are clock text by nature and would differ between two takes made a minute apart
                await page.evaluate(async () => {
                    await document.fonts.ready;
                    await Promise.all([...document.images].map((i) => (i.complete ? 1 : new Promise((r) => { i.onload = i.onerror = r; }))));
                    const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
                    for (let n = w.nextNode(); n; n = w.nextNode()) n.nodeValue = n.nodeValue.replace(/\d+\s*মিনিট/g, 'N মিনিট').replace(/\d+\s*(min|mins|minutes)\b/gi, 'N min').replace(/(সংস্করণ:\s*)[0-9a-f]{8}/g, '$1VERSION'); // the footer shows the build hash, which changes with every build
                });
                await page.waitForTimeout(800);
                const key = `${shop}_${sizeName}_${name}`;
                const png = await page.screenshot({ fullPage: true, animations: 'disabled', mask: [page.locator('.ch-live'), page.locator('[data-test=notif-time]')], maskColor: '#ff00ff' });
                fs.writeFileSync(path.join(out, key + '.png'), png);
                // also the DOM text + the CSS variables the page resolves: a colour that moved by one value would show here even if a screenshot hid it
                const dom = await page.evaluate(() => ({
                    htmlClass: document.documentElement.className.replace(/nprogress-busy/g, '').trim(),
                    rootClass: (document.querySelector('#app') || document.body).firstElementChild?.className || '',
                    vars: Object.fromEntries(['--bg', '--panel', '--ink', '--gold', '--gold2', '--green', '--rose', '--line', '--mut'].map((v) => [v, getComputedStyle(document.documentElement).getPropertyValue(v).trim()])),
                    text: document.body.innerText.replace(/\d{2}:\d{2}:\d{2}/g, 'hh:mm:ss'),
                }));
                fs.writeFileSync(path.join(out, key + '.json'), JSON.stringify(dom, null, 1));
                manifest[key] = { png: sha(png), dom: sha(JSON.stringify(dom)), bytes: png.length };
            }
            await ctx.close();
        }
    }
    await browser.close();
    fs.writeFileSync(path.join(out, 'manifest.json'), JSON.stringify(manifest, null, 1));
    console.log(`took ${Object.keys(manifest).length} screenshots into ${out}`);
}

function compare(a, b) {
    const A = JSON.parse(fs.readFileSync(path.join(a, 'manifest.json'), 'utf8'));
    const B = JSON.parse(fs.readFileSync(path.join(b, 'manifest.json'), 'utf8'));
    let bad = 0;
    for (const k of Object.keys(A)) {
        const same = B[k] && A[k].png === B[k].png;
        const sameDom = B[k] && A[k].dom === B[k].dom;
        console.log(`${same && sameDom ? 'identical' : 'DIFFERENT'}  ${k}${same ? '' : ' (pixels differ)'}${sameDom ? '' : ' (text/css-variables differ)'}`);
        if (!(same && sameDom)) bad++;
    }
    for (const k of Object.keys(B)) if (!A[k]) { console.log('only in second set: ' + k); bad++; }
    console.log(bad ? `\n${bad} DIFFERENCE(S)` : `\nALL ${Object.keys(A).length} IDENTICAL (pixels, text and CSS variables)`);
    process.exit(bad ? 1 : 0);
}

if (arg('compare', '')) compare(arg('compare', ''), arg('with', ''));
else take(arg('out', 'shots')).catch((e) => { console.error(e); process.exit(1); });
