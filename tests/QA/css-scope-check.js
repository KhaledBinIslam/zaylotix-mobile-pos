// node tests/QA/css-scope-check.js --old=DIR_OF_OLD_COMPILED_CSS [--new=public/build/assets]
//
// Proof that the New Valance styles cannot change any other shop: compares the compiled CSS BEFORE the work (a directory of the old *.css files, e.g. copied
// from a clean checkout's public/build/assets) with the compiled CSS now, rule by rule (file names are hashed and chunks move, so rules are compared by
// content: at-rule path + selector + declarations).
//   1. every OLD rule must still exist, identical, in the new CSS            -> "no existing rule's value changed or went missing"
//   2. every ADDED rule must be inside the New Valance scope:
//        • all its selectors contain `theme-newvalance` (the layout-root class that only a shoe_quick shop has), or
//        • all its selectors are Vue-scoped to a New Valance component (`[data-v-…]`), which only exist inside the new pages' own markup
//      anything else is a violation (a global rule that could touch another shop).
// Exit code 1 on any violation.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import postcss from 'postcss';
const __dirname = path.dirname(fileURLToPath(import.meta.url));

const arg = (n, d) => (process.argv.find((a) => a.startsWith('--' + n + '=')) || '').split('=').slice(1).join('=') || d;
const OLD = arg('old', '');
const NEW = arg('new', path.resolve(__dirname, '../../public/build/assets'));
if (!OLD) { console.error('give --old=DIR'); process.exit(2); }

function rulesOf(dir) {
    const out = new Map(); // key -> { count, selectors, file }
    for (const f of fs.readdirSync(dir).filter((x) => x.endsWith('.css'))) {
        const root = postcss.parse(fs.readFileSync(path.join(dir, f), 'utf8'));
        root.walkRules((rule) => {
            if (rule.parent && rule.parent.type === 'atrule' && /keyframes$/i.test(rule.parent.name)) return;
            const at = [];
            for (let p = rule.parent; p && p.type === 'atrule'; p = p.parent) at.unshift(`@${p.name} ${p.params}`);
            const decls = [];
            rule.walkDecls((d) => decls.push(`${d.prop}:${d.value.replace(/\s+/g, ' ').trim()}${d.important ? '!important' : ''}`));
            const key = `${at.join(' > ')} | ${rule.selector.replace(/\s+/g, ' ').trim()} | ${decls.join(';')}`;
            const e = out.get(key) || { count: 0, selector: rule.selector, file: f };
            e.count++;
            out.set(key, e);
        });
        root.walkAtRules(/keyframes$/i, (a) => {
            const key = `@${a.name} ${a.params} | ${a.nodes.map((n) => n.toString().replace(/\s+/g, ' ')).join('')}`;
            const e = out.get(key) || { count: 0, selector: '@keyframes', file: f };
            e.count++;
            out.set(key, e);
        });
    }
    return out;
}

const oldRules = rulesOf(OLD);
const newRules = rulesOf(NEW);
let missing = 0;
for (const [k, v] of oldRules) {
    const n = newRules.get(k);
    if (!n || n.count < v.count) { missing++; if (missing <= 15) console.log('CHANGED/MISSING OLD RULE: ' + k.slice(0, 220)); }
}
let scoped = 0, vueScoped = 0, violations = 0, keyframes = 0;
for (const [k, v] of newRules) {
    const o = oldRules.get(k);
    const added = v.count - (o ? o.count : 0);
    if (added <= 0) continue;
    const sels = String(v.selector).split(',').map((s) => s.trim());
    if (v.selector === '@keyframes') { keyframes++; if (!/vm|valance|dkpulse/i.test(k)) { violations++; console.log('VIOLATION (keyframes): ' + k.slice(0, 160)); } continue; }
    if (sels.every((s) => s.includes('theme-newvalance'))) scoped += added;
    else if (sels.every((s) => /\[data-v-[0-9a-f]+\]/.test(s))) vueScoped += added;
    else { violations++; if (violations <= 20) console.log('VIOLATION (global rule added): ' + k.slice(0, 220) + '   [' + v.file + ']'); }
}
console.log(`old rules: ${oldRules.size} · new rules: ${newRules.size}`);
console.log(`old rules changed or missing: ${missing}`);
console.log(`added rules inside .theme-newvalance: ${scoped} · added Vue-scoped rules (new components only): ${vueScoped} · added keyframes: ${keyframes} · violations: ${violations}`);
process.exit(missing || violations ? 1 : 0);
