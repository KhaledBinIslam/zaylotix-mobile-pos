// node restaurant-menu.js --slug=<catalog_slug> [--shots=dir] — LOCAL QA only. The menu management screen and ordering with sizes / add-ons / notes, as a person would do it:
//  owner edits a dish (prep time, station, sizes, add-ons) -> cashier opens a new order and picks the size + add-on -> the cart shows the choice and the right price
//  -> the customer does the same on the QR menu -> the kitchen screen shows the choices and the note.
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');
const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const slug = arg('slug', ''); const shots = arg('shots', ''); const DISH = 'চিকেন বার্গার'; // the demo restaurant's chicken burger (cards show the Bengali name)
const out = []; const ok = (name, pass, note = '') => out.push(`${pass ? 'PASS' : 'FAIL'} ${name}${note ? ' — ' + note : ''}`);
(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });
    const p = await ctx.newPage(); const errs = []; p.on('pageerror', (e) => errs.push(String(e).slice(0, 120)));
    await login(p, '01800000501', '123456');

    // 1. menu management
    await p.goto(`${BASE}/app/restaurant/menu`, { waitUntil: 'networkidle' });
    const cards = await p.locator('.mm-card').count();
    ok('menu screen shows the dishes as cards', cards > 30, cards + ' cards');
    await p.locator('.mm-search').fill('Chicken Burger');
    await p.waitForTimeout(300);
    await p.locator('.mm-card', { hasText: DISH }).first().locator('.mm-edit').click();
    await p.waitForTimeout(500);
    await p.locator('.mm-form input[type=number]').nth(1).fill('12'); // prep minutes (price is the first number input)
    await p.locator('.mm-form select').nth(1).selectOption('kitchen');
    // sizes and add-ons
    await p.locator('.mm-sec', { hasText: 'সাইজ' }).locator('button', { hasText: 'সাইজ যোগ' }).click();
    await p.locator('.mm-sec', { hasText: 'সাইজ' }).locator('.mm-row input').nth(0).fill('Regular');
    await p.locator('.mm-sec', { hasText: 'সাইজ' }).locator('.mm-row input').nth(1).fill('160');
    await p.locator('.mm-sec', { hasText: 'সাইজ' }).locator('button', { hasText: 'সাইজ যোগ' }).click();
    await p.locator('.mm-sec', { hasText: 'সাইজ' }).locator('.mm-row').nth(1).locator('input').nth(0).fill('Large');
    await p.locator('.mm-sec', { hasText: 'সাইজ' }).locator('.mm-row').nth(1).locator('input').nth(1).fill('240');
    await p.locator('.mm-sec', { hasText: 'অ্যাড-অন' }).locator('button', { hasText: 'অ্যাড-অন যোগ' }).click();
    await p.locator('.mm-sec', { hasText: 'অ্যাড-অন' }).locator('.mm-row input').nth(0).fill('Extra cheese');
    await p.locator('.mm-sec', { hasText: 'অ্যাড-অন' }).locator('.mm-row input').nth(1).fill('20');
    if (shots) await p.screenshot({ path: shots + '/m1_menu_edit.png' });
    await p.locator('.mm-form .btn', { hasText: 'সেভ' }).click();
    await p.waitForTimeout(1500);
    const saved = await p.locator('.mm-card', { hasText: DISH }).first().innerText();
    ok('the saved dish shows its sizes, add-ons and prep time', /Regular \/ Large/.test(saved) && /12/.test(saved), saved.replace(/\s+/g, ' ').slice(0, 90));
    if (shots) await p.screenshot({ path: shots + '/m2_menu_cards.png' });

    // 2. cashier: new order, choose Large + Extra cheese
    await p.goto(`${BASE}/app/restaurant/tables`, { waitUntil: 'networkidle' });
    await p.locator('button', { hasText: 'নতুন অর্ডার' }).first().click();
    await p.waitForURL(/restaurant\/orders\/\d+/, { timeout: 15000 });
    await p.waitForTimeout(1500);
    await p.locator('.pcard', { hasText: DISH }).first().locator('.pcard-main').click();
    await p.waitForSelector('.opt-sheet', { timeout: 8000 });
    await p.locator('.opt-sheet label', { hasText: 'Large' }).locator('input').check();
    await p.locator('.opt-sheet label', { hasText: 'Extra cheese' }).locator('input').check();
    await p.locator('.opt-sheet input[type=text]').fill('no onion');
    if (shots) await p.screenshot({ path: shots + '/m3_options_sheet.png' });
    const addLabel = await p.locator('.opt-sheet .btn').innerText();
    await p.locator('.opt-sheet .btn').click();
    await p.waitForTimeout(2000);
    const cart = await p.locator('.cart-line').first().innerText();
    ok('the cashier\'s cart shows the size, add-on and the price 260 (240 + 20)', /Large/.test(cart) && /Extra cheese/.test(cart) && /260/.test(cart), cart.replace(/\s+/g, ' ').slice(0, 100));
    ok('the chooser offered the add-to-order button', /অর্ডারে যোগ/.test(addLabel));
    // note on a plain line + plus button repeats the exact line
    await p.locator('.cart-line .qbtn', { hasText: '＋' }).first().click();
    await p.waitForTimeout(1800);
    const qty = await p.locator('.cart-line .qn').first().innerText();
    ok('the plus button repeats the same choice (quantity 2)', qty.trim() === '2', 'qty ' + qty);
    if (shots) await p.screenshot({ path: shots + '/m4_order_cart.png' });

    // 3. customer on the QR menu
    const c = await (await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' })).newPage();
    await c.goto(`${BASE}/menu/${slug}`, { waitUntil: 'networkidle' });
    await c.selectOption('select', { index: 9 });
    await c.locator('.mb-card', { hasText: DISH }).first().locator('.mb-add').click();
    await c.waitForSelector('.sheet', { timeout: 6000 });
    await c.locator('.orow', { hasText: 'Regular' }).locator('input').check();
    await c.locator('.orow', { hasText: 'Extra cheese' }).locator('input').check();
    if (shots) await c.screenshot({ path: shots + '/m5_customer_options.png' });
    await c.locator('.sheet .btn').click();
    await c.locator('.bar').click();
    const line = await c.locator('.sheet .line').first().innerText();
    ok('the customer cart shows the size and add-on at 180', /Regular/.test(line) && /Extra cheese/.test(line) && /180/.test(line), line.replace(/\s+/g, ' ').slice(0, 80));
    await c.locator('.sheet .btn', { hasText: 'অর্ডার পাঠান' }).click();
    await c.waitForSelector('.done', { timeout: 8000 });
    ok('the customer order was sent', true);

    // 4. kitchen
    await p.goto(`${BASE}/app/kds`, { waitUntil: 'networkidle' });
    const kds = await p.evaluate(() => document.body.innerText);
    ok('the kitchen sees the sizes/add-ons and the note', /Large \+ Extra cheese/.test(kds) && /no onion/.test(kds) && /Regular \+ Extra cheese/.test(kds));
    ok('no uncaught JS errors', errs.length === 0, errs[0] || '');
    console.log(out.join('\n'));
    await browser.close();
})();
