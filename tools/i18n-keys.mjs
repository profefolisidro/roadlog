#!/usr/bin/env node
// Collects the UI translation keys from backend/static/index.html and writes
// backend/static/lang/en-keys.json as {"keys":[...], "plural":[...]}.
//
//   node tools/i18n-keys.mjs            write en-keys.json
//   node tools/i18n-keys.mjs --check    also report missing / unused keys for every
//                                       backend/static/lang/<code>.json; exits 1 if a key is missing
//   node tools/i18n-keys.mjs --file X   scan another file and print the keys (writes nothing)
//
// Keys are the English texts. t('…'), t("…"), t(`…`) (without ${}) and tn(n,'one','other') are found;
// for tn the key is the "other" (plural) text and it is listed under "plural" as well, because its
// translation may be an object keyed by Intl.PluralRules categories (one/few/many/other).
// No dependencies.
import { readFileSync, writeFileSync, readdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const langDir = join(root, 'backend/static/lang');
const args = process.argv.slice(2);
const fileArg = args.includes('--file') ? args[args.indexOf('--file') + 1] : null;
const src = readFileSync(fileArg ? resolve(fileArg) : join(root, 'backend/static/index.html'), 'utf8');

// Values that are stored in English and shown through t(variable): they are keys even though no
// literal t('…') call contains them. Keep in sync with DEFAULT_CATS / the fuel types in index.html.
const KNOWN = [
  // built-in expense categories (also handlers.DefaultExpenseCategories)
  'Insurance', 'Service', 'Repair', 'Tires', 'Car Wash', 'Parking', 'Tolls', 'Tax', 'Purchase', 'Sale', 'Other',
  // fuel types of a vehicle / saved station
  'Petrol', 'Diesel', 'LPG', 'CNG', 'Electric', 'Hybrid', 'Plugin Hybrid',
  // energy rows of the "Where the money goes" card (with 'Fuel' and the categories above)
  'Fuel', 'Charging',
];

const lineOf = (i) => src.slice(0, i).split('\n').length;
const isId = (c) => !!c && /[\w$.]/.test(c);

// Reads a string literal starting at i. It may be written as \' … \' when the call sits inside
// another string (e.g. an onclick="…" built in JS); then one level of escaping belongs to the outer
// string and is removed first. Returns {value, end}, {template:true}, or null for a non-literal.
function readLiteral(i) {
  while (/\s/.test(src[i])) i++;
  const outer = src[i] === '\\';
  // next(): the next character as the inner JS code sees it, plus the source index after it
  const next = (k) => (outer && src[k] === '\\' ? [src[k + 1], k + 2] : [src[k], k + 1]);
  let [q, j] = next(i);
  if (outer && src[i + 1] === '\\') return null;
  if (!['\'', '"', '`'].includes(q)) return null;
  let out = '';
  for (;;) {
    if (j >= src.length) return null;
    let [c, k] = next(j);
    if (c === q) return { value: out, end: k };
    if (q === '`' && c === '$' && next(k)[0] === '{') return { template: true };
    if (c === '\\') {
      const [e, k2] = next(k);
      if (e === 'u' || e === 'x') {
        let hex = '', kk = k2;
        const len = e === 'x' ? 2 : 4;
        if (e === 'u' && next(kk)[0] === '{') { kk = next(kk)[1]; for (;;) { const [h, n2] = next(kk); kk = n2; if (h === '}') break; hex += h; } }
        else for (let x = 0; x < len; x++) { const [h, n2] = next(kk); hex += h; kk = n2; }
        out += String.fromCodePoint(parseInt(hex, 16)); j = kk; continue;
      }
      const map = { n: '\n', t: '\t', r: '\r', b: '\b', f: '\f', v: '\v', 0: '\0' };
      out += map[e] ?? e; j = k2; continue;
    }
    out += c; j = k;
  }
}

// Skips one argument expression (balanced brackets, strings) and returns the index of the ',' or ')'.
function skipArg(i) {
  let depth = 0;
  for (; i < src.length; i++) {
    const c = src[i];
    if (c === '\'' || c === '"' || c === '`') {
      const q = c; i++;
      while (i < src.length && src[i] !== q) { if (src[i] === '\\') i++; i++; }
      continue;
    }
    if ('([{'.includes(c)) depth++;
    else if (')]}'.includes(c)) { if (depth === 0) return i; depth--; }
    else if (c === ',' && depth === 0) return i;
  }
  return i;
}
const expectComma = (i) => { while (/\s/.test(src[i])) i++; return src[i] === ',' ? i + 1 : -1; };

const keys = new Set(KNOWN), plural = new Set(), problems = [], dynamic = [];
const re = /\b(tn|t)\(/g;
let m;
while ((m = re.exec(src))) {
  if (isId(src[m.index - 1])) continue; // foo.t( / alert( / $t(
  if (/function\s+$/.test(src.slice(Math.max(0, m.index - 12), m.index))) continue; // the definitions
  const at = m.index + m[0].length, line = lineOf(m.index);
  if (m[1] === 't') {
    const lit = readLiteral(at);
    if (lit && lit.template) problems.push(`line ${line}: t(\`…\${}\`) - use t('… {name} …',{name:…}) instead`);
    else if (lit) keys.add(lit.value);
    else dynamic.push(`line ${line}: t(${src.slice(at, at + 30).split(/[)\n]/)[0]}…)`);
  } else {
    const a = expectComma(skipArg(at));
    const one = a > 0 ? readLiteral(a) : null;
    const b = one && one.value !== undefined ? expectComma(one.end) : -1;
    const other = b > 0 ? readLiteral(b) : null;
    if (!other || other.value === undefined) problems.push(`line ${line}: tn() needs literal 'one' and 'other' texts`);
    else { keys.add(other.value); plural.add(other.value); }
  }
}

const sorted = (s) => [...s].sort((a, b) => (a < b ? -1 : a > b ? 1 : 0));
const result = { keys: sorted(keys), plural: sorted(plural) };

if (problems.length) { console.error('Calls the tool cannot read:\n  ' + problems.join('\n  ')); }
if (fileArg) {
  console.log(JSON.stringify(result, null, 1));
  if (dynamic.length) console.log('t() with a variable (fine only for known data values):\n  ' + dynamic.join('\n  '));
  process.exit(problems.length ? 1 : 0);
}

writeFileSync(join(langDir, 'en-keys.json'), JSON.stringify(result, null, 1) + '\n');
console.log(`en-keys.json: ${result.keys.length} keys, ${result.plural.length} plural`);
if (dynamic.length) console.log(`${dynamic.length} t() calls with a variable (data such as categories / fuel types; known values are listed in KNOWN)`);

if (args.includes('--check')) {
  let missingTotal = 0;
  for (const f of readdirSync(langDir).filter((f) => /^[a-z]{2}\.json$/.test(f)).sort()) {
    let dict;
    try { dict = JSON.parse(readFileSync(join(langDir, f), 'utf8')); } catch (e) { console.log(`${f}: invalid JSON (${e.message})`); missingTotal++; continue; }
    const missing = result.keys.filter((k) => {
      const v = dict[k];
      if (typeof v === 'string') return v === '';
      if (v && typeof v === 'object') return !plural.has(k) || typeof v.other !== 'string';
      return true;
    });
    const unused = Object.keys(dict).filter((k) => !keys.has(k));
    missingTotal += missing.length;
    console.log(`${f}: ${result.keys.length - missing.length}/${result.keys.length} translated, ${missing.length} missing, ${unused.length} unused`);
    if (args.includes('--verbose') || missing.length <= 20) missing.forEach((k) => console.log('  missing: ' + JSON.stringify(k)));
    else console.log(`  (${missing.length} missing keys; --verbose lists them)`);
    unused.forEach((k) => console.log('  unused:  ' + JSON.stringify(k)));
  }
  if (problems.length || missingTotal) process.exit(1);
}
if (problems.length) process.exit(1);
