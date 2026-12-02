// node pos-cards.js [--phone=01864987754 --password=qa1234 --q=LS-10001] [--shots=dir] — LOCAL QA only (MariaDB footwear demo "Baby Park").
// The selling screen's product cards at every screen width a shop uses — a 320px phone to a 1920px desktop: the colour/size card
// (the worksheet a shoe shop sells from) must never push its size table, its quantity stepper or its Add button out of sight sideways,
// no card may spill out of its grid, and the page itself must not scroll sideways.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01864987754'); const password = arg('password', 'qa1234'); const q = arg('q', 'LS-10001'); const shots = arg('shots', '');
const SIZES = [[320, 640], [360, 740], [390, 844], [430, 932], [768, 1024], [1024, 768], [1180, 820], [1280, 800], [1366, 768], [1440, 900], [1920, 1080]];
(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const bad = []; const rows = [];
    for (const [w, h] of SIZES) {
        const ctx = await browser.newContext({ viewport: { width: w, height: h }, serviceWorkers: 'block', hasTouch: w < 800, isMobile: w < 500 });
        const p = await ctx.newPage();
        await login(p, phone, password);
        await p.goto(BASE + '/app/pos', { waitUntil: 'networkidle' });
        await p.locator('input').first().fill(q);
        await p.waitForTimeout(900);
        const m = await p.evaluate(() => {
            const card = document.querySelector('.pcard-wide') || document.querySelector('.pcard');
            if (!card) return { none: true };
            const cr = card.getBoundingClientRect();
            const grid = card.closest('.pgrid')?.getBoundingClientRect();
            const sc = card.querySelector('.vscroll');
            const addBtns = [...card.querySelectorAll('.vscroll tbody tr td:last-child button')];
            const cut = addBtns.filter((b) => { const r = b.getBoundingClientRect(); const s = sc.getBoundingClientRect(); return r.right > s.right + 1 || r.left < s.left - 1; }).length;
            return {
                cardW: Math.round(cr.width), gridW: grid ? Math.round(grid.width) : null, wide: card.classList.contains('pcard-wide'),
                scrollOverflow: sc ? sc.scrollWidth - sc.clientWidth : 0, addButtons: addBtns.length, addCut: cut,
                pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                cardOut: grid ? Math.round(Math.max(0, cr.right - grid.right)) : 0,
            };
        });
        rows.push({ w, ...m });
        if (shots) await p.screenshot({ path: `${shots}/c_${w}.png` });
        if (m.none) bad.push(`${w}px: no card`);
        else {
            if (m.scrollOverflow > 1) bad.push(`${w}px: the size table overflows its card by ${m.scrollOverflow}px (card ${m.cardW}px)`);
            if (m.addCut) bad.push(`${w}px: ${m.addCut} of ${m.addButtons} Add buttons are cut off`);
            if (m.pageOverflow > 1) bad.push(`${w}px: the page scrolls sideways by ${m.pageOverflow}px`);
            if (m.cardOut > 1) bad.push(`${w}px: the card spills ${m.cardOut}px out of its grid`);
        }
        await ctx.close();
    }
    for (const r of rows) console.log(JSON.stringify(r));
    console.log(bad.length ? 'FAIL\n  ' + bad.join('\n  ') : 'PASS no card overflows at any of ' + SIZES.length + ' screen widths');
    await browser.close();
    process.exit(bad.length ? 1 : 0);
})();
