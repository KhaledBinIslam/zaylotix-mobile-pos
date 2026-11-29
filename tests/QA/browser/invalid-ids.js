// node invalid-ids.js [--phone=...] — every GET page that takes an id, opened with an id that does not exist
// (deleted record, mistyped link, stale bookmark). Expected: a branded 404 page — never a 500, a blank screen or a leaked trace.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const { BASE, ROOT, login, probe } = require('./lib');

const arg = (n, d) => (process.argv.find((a) => a.startsWith(`--${n}=`)) || '').split('=').slice(1).join('=') || d;
const phone = arg('phone', '01900000099');

const routes = JSON.parse(execFileSync('php', ['artisan', 'route:list', '--json'], { cwd: ROOT, env: { ...process.env, DB_DATABASE: 'zaylotix_qa' }, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const skip = /logout|download|export|\.pdf|\.csv|stream|rate\/|catalog|\/c\/|webhook|callback|public/i;
const urls = routes.filter((r) => r.method.split('|').includes('GET') && r.uri.startsWith('app/') && r.uri.includes('{') && !skip.test(r.uri))
    .map((r) => '/' + r.uri.replace(/\{[^}]+\?\}/g, '').replace(/\{[^}]+\}/g, '999999')).sort();

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    await login(page, phone, 'qa1234');
    const rows = [];
    for (const u of urls) rows.push(await probe(page, u));
    const bad = rows.filter((r) => r.problems.length || r.status >= 500 || (r.status !== 404 && r.status !== 403 && r.status !== 200 && r.status !== 302));
    const byStatus = rows.reduce((m, r) => ((m[r.status] = (m[r.status] || 0) + 1), m), {});
    console.log(`\ninvalid-id pages: ${rows.length} opened; statuses ${JSON.stringify(byStatus)}; ${bad.length} problem(s)`);
    for (const r of bad) console.log(`  ${r.url.padEnd(52)} ${r.status}  ${r.problems.join(' | ').slice(0, 120)}  "${(r.text || '').slice(0, 50)}"`);
    const soft = rows.filter((r) => r.status === 200 && !r.problems.length);
    if (soft.length) console.log(`  answered 200 for an id that does not exist (page shows empty/“not found” content): ${soft.length}: ` + soft.map((r) => r.url).slice(0, 8).join(', '));
    await browser.close();
})();
