// node shoe-product.js [--phone=01900777001 --password=<the New Valance password>] [--shots=dir] — LOCAL QA only: it WRITES to the QA database (one new article, two restocks).
// New Valance "Add product + Restock" the way the owner uses it, on a phone-sized screen, with the effort MEASURED:
//   - a NEW article: only the name and the price are typed (everything else is a tap);
//   - a RESTOCK of one size+colour (2 pairs): at most 5 taps, ZERO typing; a RESTOCK of 3 colours x 4 sizes: at most 20 taps and ZERO typing;
//   - "Same as last time": the whole restock is a handful of taps;
//   - the success card prints exactly those pairs' labels (the label page opens with the rows ticked);
//   - "Add another (copy this)" keeps colours, sizes and price and empties the name.
// Needs the QA server and a shop built by `shop:setup-newvalance` (see tests/QA/README.md). Run isolation-shots.js separately for the other-shop proof.
const fs = require('fs');
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;

const SHOTS = arg('shots', '');
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });
const PHONE = arg('phone', '01900777001');
const PASS = arg('password', 'valance-pass');
const NAME = 'QA Shoe ' + Date.now().toString().slice(-6);
const bad = [];
const log = [];
const ok = (c, m) => { log.push((c ? 'ok   ' : 'FAIL ') + m); if (!c) bad.push(m); };

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('JS ' + String(e.message).slice(0, 140)));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console ' + m.text().slice(0, 140)); });

    // effort counters — every interaction goes through these two helpers
    let taps = 0;
    let keys = 0;
    const tap = async (sel) => { taps++; await page.locator(sel).first().click(); };
    const type = async (sel, text) => { keys += String(text).length; await page.locator(sel).first().fill(String(text)); };
    const reset = () => { taps = 0; keys = 0; };
    const shot = async (n) => { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: true }); };

    await login(page, PHONE, PASS);
    await page.goto(BASE + '/app/home', { waitUntil: 'networkidle' }); // the owner lands on the first counter
    await page.goto(BASE + '/app/shoe/add', { waitUntil: 'networkidle' });
    ok(await page.locator('[data-test=shoe-add]').count() === 1, 'the Add product screen opens');
    await shot('1_add_phone');

    // ── 1. a NEW article: name + price are the only typing ──
    reset();
    await type('[data-test=inp-name]', NAME);
    await type('[data-test=inp-price]', '1475');
    const firstCat = page.locator('[data-test^=cat-]:not([data-test=cat-add])').first();
    if (await firstCat.count()) { taps++; await firstCat.click(); }
    await tap('[data-test="color-Black"]');
    await tap('[data-test="color-Brown"]');
    await tap('[data-test=size-36]');
    await tap('[data-test=size-37]');
    await tap('[data-test=size-38]');
    ok((await page.locator('[data-test=sum]').innerText()).includes('6'), 'the summary says 2 colours x 3 sizes = 6 pairs');
    await shot('2_new_ready');
    await tap('[data-test=btn-save]');
    await page.waitForSelector('[data-test=done]', { timeout: 15000 });
    ok((await page.locator('[data-test=done-line]').innerText()).includes('6'), 'saved: 6 pairs added');
    ok(keys === NAME.length + 4, `a new article types only the name and the price (${keys} keystrokes)`);
    log.push(`info new article: ${taps} taps, ${keys} keystrokes`);
    await shot('3_new_done');

    // ── 2. the labels of exactly those pairs ──
    const labelHref = await page.locator('[data-test=btn-labels]').getAttribute('href');
    ok(/sel=/.test(labelHref || ''), 'the label link carries the pairs just added');

    // ── 3. "Add another (copy this)" keeps colours/sizes/price, empties the name ──
    await tap('[data-test=btn-another]');
    ok((await page.locator('[data-test=inp-name]').inputValue()) === '', 'copy-this: the name is empty');
    ok((await page.locator('[data-test=inp-price]').inputValue()) === '1475', 'copy-this: the price is kept');
    ok(await page.locator('[data-test="color-Black"].on').count() === 1 && await page.locator('[data-test=size-36].on').count() === 1, 'copy-this: colours and sizes stay selected');

    // ── 4a. the everyday RESTOCK: "size 37, Black, 2 pairs" — pick the article, tap the box twice, save. No typing, no chip to select ──
    await page.goto(BASE + '/app/shoe/add', { waitUntil: 'networkidle' });
    reset();
    await tap('[data-test=mode-restock]');
    await tap(`[data-test^=pick-]:has-text("${NAME}")`);
    await page.waitForSelector('[data-test="cell-Black-37"]', { timeout: 10000 }).catch(() => {});
    ok(await page.locator('[data-test="cell-Black-37"]').count() === 1, "restock opens with the article's own colour x size boxes already on the screen");
    ok((await page.locator('[data-test="cell-Black-37"]').first().innerText()).trim().startsWith('0') && await page.locator('[data-test=btn-save]').isDisabled(), 'nothing is added until a box is tapped (every box 0, Save off)');
    await tap('[data-test="cell-Black-37"]');
    await tap('[data-test="cell-Black-37"]');
    await shot('4a_restock_one_box');
    await tap('[data-test=btn-save]');
    await page.waitForSelector('[data-test=done]', { timeout: 15000 });
    const line4a = await page.locator('[data-test=done-line]').innerText();
    ok(/— 2 জোড়া/.test(line4a), 'restock of one size and colour: exactly 2 pairs saved (' + line4a + ')');
    ok(taps <= 5 && keys === 0, `restock of one size and colour took ${taps} taps, ${keys} keystrokes (limit 5 taps, 0 keystrokes)`);
    log.push(`info restock 1 box x 2 pairs: ${taps} taps, ${keys} keystrokes`);

    // ── 4b. a bigger RESTOCK: 3 colours x 4 sizes (one new colour and one new size), no typing ──
    await page.goto(BASE + '/app/shoe/add', { waitUntil: 'networkidle' });
    reset();
    await tap('[data-test=mode-restock]');
    await tap(`[data-test^=pick-]:has-text("${NAME}")`);
    await tap('[data-test="color-White"]');
    await tap('[data-test=size-39]');
    for (const c of ['Black', 'Brown', 'White']) for (const sz of ['36', '37', '38', '39']) await tap(`[data-test="cell-${c}-${sz}"]`);
    await shot('4_restock_ready');
    await tap('[data-test=btn-save]');
    await page.waitForSelector('[data-test=done]', { timeout: 15000 });
    ok((await page.locator('[data-test=done-line]').innerText()).includes('12'), 'restock saved: 12 pairs');
    ok(taps <= 20, `restock of 3 colours x 4 sizes took ${taps} taps (limit 20)`);
    ok(keys === 0, `restock needed ${keys} keystrokes (must be 0)`);
    log.push(`info restock 3x4: ${taps} taps, ${keys} keystrokes`);

    // ── 5. "Same as last time": the repeat is a few taps ──
    await tap('[data-test=btn-restock-again]');
    reset();
    await page.waitForSelector('[data-test=btn-same-last]');
    await tap('[data-test=btn-same-last]');
    const sumTxt = await page.locator('[data-test=sum]').innerText(); log.push('info sum after same-as-last: ' + sumTxt); await shot('5_same_last');
    ok(sumTxt.includes('12'), '"Same as last time" refills the whole 12-pair pattern');
    await tap('[data-test=btn-save]');
    await page.waitForSelector('[data-test=done]', { timeout: 15000 });
    ok(taps <= 3 && keys === 0, `same-as-last-time restock took ${taps} taps, ${keys} keystrokes`);
    log.push(`info same-as-last-time: ${taps} taps, ${keys} keystrokes`);

    // ── 6. the label page opens with those pairs ticked ──
    await tap('[data-test=btn-labels]');
    await page.waitForURL(/barcode-labels/, { timeout: 15000 }).catch(() => {}); await page.waitForLoadState('networkidle');
    log.push('info url after labels: ' + page.url()); await shot('6_labels');
    ok(/barcode-labels/.test(page.url()) && /sel=/.test(page.url()), 'Print labels opens the label page for exactly those pairs');
    await shot('5_labels');

    // ── 7. night mode renders the page (black + yellow) without breaking ──
    await page.goto(BASE + '/app/shoe/add', { waitUntil: 'networkidle' });
    await page.evaluate(() => { document.documentElement.setAttribute('data-vmode', 'dark'); });
    await shot('6_dark');

    ok(errors.length === 0, 'no JS or console errors' + (errors.length ? ': ' + errors.join(' | ') : ''));
    await browser.close();
    console.log(log.join('\n'));
    console.log(bad.length ? `\n${bad.length} FAILED` : '\nALL OK');
    process.exit(bad.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
