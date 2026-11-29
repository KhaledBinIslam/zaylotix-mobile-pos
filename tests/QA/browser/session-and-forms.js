// node session-and-forms.js — expired session, logged-out access, and invalid form input, in a real browser (QA shop: Baby Park).
const { chromium } = require('playwright');
const { BASE, login } = require('./lib');

const out = [];
const check = (name, ok, detail = '') => { out.push({ name, ok }); console.log((ok ? '  PASS ' : '  FAIL ') + name + (detail ? '  — ' + detail : '')); };
const toastText = (page) => page.evaluate(() => { const e = document.getElementById('toast'); if (!e) return ''; const st = getComputedStyle(e); return st.display !== 'none' && parseFloat(st.opacity) > 0.1 ? e.innerText.trim() : ''; });
async function seeToast(page, ms) { const end = Date.now() + ms; while (Date.now() < end) { const t = await toastText(page).catch(() => ''); if (t) return t; await page.waitForTimeout(100); } return ''; }

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });

    console.log('\n== logged out');
    {
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        const page = await ctx.newPage();
        let redirects = 0;
        page.on('response', (r) => { if (r.status() >= 300 && r.status() < 400) redirects++; });
        await page.goto(BASE + '/app/accounts', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(800);
        check('a private page with no session lands on the login page', /\/login/.test(page.url()), page.url().replace(BASE, ''));
        check('...in a single redirect, no loop', redirects <= 2, redirects + ' redirect(s)');
        const blank = ((await page.evaluate(() => document.body.innerText)) || '').trim().length < 15;
        check('...and the login page is not blank', !blank);
        await ctx.close();
    }

    console.log('\n== session expires while a page is open');
    {
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        const page = await ctx.newPage();
        await login(page, '01864987754', 'qa1234');
        await page.goto(BASE + '/app/expenses', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(700);
        await page.locator('button.btn').first().click();
        await page.locator('input[type=number]').last().fill('77');
        await ctx.clearCookies();                       // the session dies server-side / in the browser
        await page.locator('button.btn:not(.ghost)').last().click();
        await page.waitForTimeout(2500);
        const banner = await page.evaluate(() => /মেয়াদ|session|সেশন|login|লগইন/i.test(document.body.innerText));
        const kept = await page.locator('input[type=number]').last().inputValue().catch(() => null);
        check('the person is told the session expired (not a silent nothing)', banner || /\/login/.test(page.url()), page.url().replace(BASE, ''));
        check('the typed amount is not thrown away while that message is up', kept === '77' || /\/login/.test(page.url()), 'value=' + kept);
        await ctx.close();
    }

    console.log('\n== invalid form input (server-side validation shown beside the field, data kept)');
    {
        const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        const page = await ctx.newPage();
        await login(page, '01864987754', 'qa1234');

        // expense: empty amount, then a negative one
        await page.goto(BASE + '/app/expenses', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(700);
        await page.locator('button.btn').first().click();
        await page.locator('input').nth(1).fill('keep this memo').catch(() => {});
        await page.locator('button.btn:not(.ghost)').last().click();
        await page.waitForTimeout(1800);
        let sheetOpen = await page.locator('input[type=number]').last().isVisible().catch(() => false);
        const errText = await page.evaluate(() => { const f = document.querySelector('input[type=number]:last-of-type')?.closest('.field'); return f ? f.innerText.replace(/s+/g, ' ').trim().slice(0, 100) : ''; });
        check('expense with an empty amount: form stays open', sheetOpen);
        check('...and a validation message is shown next to the amount field', errText.length > 12, errText || 'NONE');
        await page.locator('input[type=number]').last().fill('-50');
        await page.locator('button.btn:not(.ghost)').last().click();
        await page.waitForTimeout(1800);
        sheetOpen = await page.locator('input[type=number]').last().isVisible().catch(() => false);
        check('expense with a negative amount is refused and the form stays open', sheetOpen);

        // customer: invalid phone number
        await page.goto(BASE + '/app/customers', { waitUntil: 'domcontentloaded' });
        await page.waitForTimeout(800);
        const addBtn = page.locator('button.btn.ghost.sm').first();
        if (await addBtn.isVisible().catch(() => false)) {
            await addBtn.click();
            await page.waitForTimeout(500);
            const inputs = page.locator('input:visible');
            const n = await inputs.count();
            if (n >= 2) {
                await inputs.nth(0).fill('Keep Me');
                await inputs.nth(1).fill('12');
                await page.locator('button.btn:not(.ghost):visible').last().click();
                await page.waitForTimeout(1800);
                const stillThere = await page.locator('input:visible').first().inputValue().catch(() => '');
                const phoneField = await page.evaluate(() => { const i = [...document.querySelectorAll('input')].filter((e) => e.offsetParent !== null)[1]; return i ? i.closest('.field').innerText.replace(/s+/g, ' ').trim().slice(0, 110) : ''; });
                check('customer with an invalid phone: refused, the name typed is kept', stillThere === 'Keep Me', 'value=' + stillThere);
                check('...and the phone field says what is wrong', phoneField.length > 12, phoneField || 'NONE');
            }
        }
        await ctx.close();
    }

    const fails = out.filter((o) => !o.ok).length;
    console.log(`\n${out.length - fails}/${out.length} passed, ${fails} failed`);
    await browser.close();
})();
