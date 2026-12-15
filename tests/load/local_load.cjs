// Load and load-balancing test without k6 — LOCAL ONLY (it writes sales into the server's database, so point it at the QA database).
//
//   start one or more app instances (php -S is single-threaded, so each port is one "server"):
//     cd public && DB_DATABASE=zaylotix_qa APP_DEBUG=false php -S 127.0.0.1:8765 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
//     (and the same on 8766, 8767, 8768)
//   node tests/load/local_load.cjs --bases=http://127.0.0.1:8765,http://127.0.0.1:8766 --phone=... --password=... --users=10 --seconds=60
//
// Every request goes to the next instance in turn (what a load balancer does), with the one session cookie from the login — so it also proves a
// session made on one instance is accepted by the others. It reads the main screens and rings sales of one test article it creates, then checks
// that the article's stock fell by exactly the pairs in the bills that succeeded (no lost or double updates under load).
const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;
const BASES = arg('bases', 'http://127.0.0.1:8765').split(',');
if (!BASES.every((b) => /^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?$/.test(b))) throw new Error('REFUSING: local servers only');
const USERS = Number(arg('users', '10'));
const SECONDS = Number(arg('seconds', '60'));
const PATHS = arg('paths', '/app/home,/app/pos,/app/stock,/app/sales-history,/app/customers').split(',');

let turn = 0;
const next = () => BASES[turn++ % BASES.length];
const stats = new Map();
const note = (name, ms, status) => {
    const s = stats.get(name) || { ms: [], codes: {} };
    s.ms.push(ms);
    s.codes[status] = (s.codes[status] || 0) + 1;
    stats.set(name, s);
};

function jar() {
    const c = new Map();
    return {
        take(res) { for (const l of res.headers.getSetCookie()) { const [kv] = l.split(';'); const i = kv.indexOf('='); c.set(kv.slice(0, i), kv.slice(i + 1)); } },
        header: () => [...c].map(([k, v]) => `${k}=${v}`).join('; '),
        xsrf: () => decodeURIComponent(c.get('XSRF-TOKEN') || ''),
    };
}

async function call(j, name, path, { method = 'GET', body, base = next() } = {}) {
    const t = performance.now();
    let res;
    try {
        res = await fetch(base + path, {
            method, redirect: 'manual', signal: AbortSignal.timeout(60000),
            headers: { Cookie: j.header(), Accept: body ? 'application/json' : 'text/html', 'X-XSRF-TOKEN': j.xsrf(), ...(body ? { 'Content-Type': 'application/json' } : {}) },
            body: body ? JSON.stringify(body) : undefined,
        });
    } catch (e) {
        note(name, performance.now() - t, 'network:' + e.name);
        return null;
    }
    j.take(res);
    const text = await res.text();
    note(name, performance.now() - t, res.status);
    return { status: res.status, text };
}

(async () => {
    const j = jar();
    await call(j, 'login page', '/login', { base: BASES[0] });
    const login = await call(j, 'login', '/login', { method: 'POST', body: { login: arg('phone', ''), password: arg('password', '') }, base: BASES[0] });
    if (!login || login.status >= 400) throw new Error('login failed: ' + (login && login.status));
    for (const b of BASES) {
        const r = await call(j, 'session on every instance', '/app/pos', { base: b });
        if (r.status !== 200) throw new Error(`instance ${b} does not accept the session (${r.status})`);
    }

    const name = 'LOADTEST ' + Date.now();
    const made = await call(j, 'create article', '/app/pos/quick-item', { method: 'POST', body: { name, price: 10, qty: 100000 } });
    if (!made || made.status !== 200) throw new Error('could not create the test article: ' + (made && made.status));
    const productId = JSON.parse(made.text).product.id;

    const end = Date.now() + SECONDS * 1000;
    let sold = 0;
    const invoices = [];
    await Promise.all(Array.from({ length: USERS }, async (_, u) => {
        for (let i = u; Date.now() < end; i++) {
            if (i % 5 === 4) {
                const r = await call(j, 'checkout', '/app/pos/checkout', { method: 'POST', body: { items: [{ product_id: productId, qty: 1 }], payments: [{ method: 'cash', amount: 10 }] } });
                if (r && r.status === 200) {
                    sold++;
                    try { const s = JSON.parse(r.text); invoices.push(s.sale?.invoice_no ?? s.invoice_no); } catch { /* counted by stock below */ }
                }
            } else {
                await call(j, PATHS[i % PATHS.length], PATHS[i % PATHS.length]);
            }
        }
    }));

    const page = await call(j, 'stock check', '/app/pos', {});
    const m = page.text.match(/data-page="([^"]*)"/);
    const props = m ? JSON.parse(m[1].replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&')).props : null;
    const row = props?.products?.find((p) => p.id === productId);

    const pct = (a, q) => Math.round(a.slice().sort((x, y) => x - y)[Math.min(a.length - 1, Math.floor(a.length * q))]);
    let total = 0, bad = 0;
    console.log(`instances=${BASES.length} users=${USERS} seconds=${SECONDS}`);
    for (const [k, s] of stats) {
        total += s.ms.length;
        bad += Object.entries(s.codes).filter(([c]) => !/^(200|204|302|429)$/.test(c)).reduce((n, [, v]) => n + v, 0);
        console.log(`${k.padEnd(28)} n=${String(s.ms.length).padStart(5)} p50=${String(pct(s.ms, 0.5)).padStart(6)}ms p95=${String(pct(s.ms, 0.95)).padStart(6)}ms max=${String(pct(s.ms, 1)).padStart(6)}ms ${JSON.stringify(s.codes)}`);
    }
    console.log(`requests=${total} (${(total / SECONDS).toFixed(1)}/s) errors=${bad}`);
    console.log(`sales ok=${sold}, unique invoice numbers=${new Set(invoices.filter(Boolean)).size}/${invoices.filter(Boolean).length}, stock now=${row ? row.stock : 'not in the catalogue page'} expected=${100000 - sold}`);
    process.exit(bad || (row && Number(row.stock) !== 100000 - sold) ? 1 : 0);
})();
