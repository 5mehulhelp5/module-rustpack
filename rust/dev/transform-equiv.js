// Equivalence test of the template_guard transform: the stock `isTmplIgnored` and `template` against the
// ones in a built bundle, over template strings recorded in the browser plus fuzz sets (JSON whitespace,
// module-local names, compile errors and throwing calls for the compile-once fallback).
// usage: node dev/transform-equiv.js <stock mage/utils/template(.min).js> <bundle holding the transformed module> [strings.json ...]
'use strict';
const fs = require('fs');
const vm = require('vm');

const ID = 'mage/utils/template';

/** isTmplIgnored and template of the module source `src` (an anonymous or `ID`-named define), taken out of its factory. */
function extract(src, label) {
  const at = src.indexOf('define("' + ID + '",');
  const from = at >= 0 ? at : src.indexOf('define(');
  const strict = src.indexOf("{'use strict';", from);
  if (from < 0 || strict < 0) throw new Error(label + ': no factory found');
  // the module's own text only: from its define to the next define of the bundle
  const next = src.indexOf('\ndefine("', from + 8);
  const own = src.slice(from, next < 0 ? src.length : next);
  const body = own.replace("{'use strict';", "{'use strict';__out.f=isTmplIgnored;__out.t=function(a,b){return template(a,b);};");
  if (body === own) throw new Error(label + ': no strict prologue');
  const out = {};
  const sandbox = { __out: out, JSON, Object, Function, define: (...a) => { const f = a[a.length - 1]; f({}, { templateSettings: {} }, { u: 1 }, { s: 1 }); } };
  vm.runInNewContext(body.replace(/\(function\(\)\{\n|\n\}\)\.call\(this\);\s*$/g, ''), sandbox);
  if (typeof out.f !== 'function') throw new Error(label + ': isTmplIgnored not found');
  return out;
}

const S = extract(fs.readFileSync(process.argv[2], 'utf8'), 'stock'), E = extract(fs.readFileSync(process.argv[3], 'utf8'), 'bundle');
const stock = S.f, edited = E.f;
if (String(stock) === String(edited)) throw new Error('the bundle holds the stock function: transform not applied');

const recorded = new Set();
for (const f of process.argv.slice(4)) for (const s of JSON.parse(fs.readFileSync(f, 'utf8'))) recorded.add(s);

// JSON.parse skips exactly these four; the others are not JSON whitespace
const ws = ['', ' ', '\t', '\n', '\r', '  \t\n\r ', '\r\n', ' ', '﻿', ' ', ' ', '\v', '\f', '　'];
const heads = ['{', '[', 'n', '"', 't', 'f', '-', '0', '9', '$', ']', '}', 'x', 'N', '{{', '[]', 'null', 'nul', 'nullx', 'true', 'false', '"a"', '1e5', '-0',
  '{"__disableTmpl":true}', '{"a":"${ $.x }"}', '[1,"__disableTmpl"]', '{"__disableTmpl":{"a":1}}', 'null ', '{} ', '[] x', '${ $.provider }', '{${ $.a }}', ''];
const fuzz = [];
for (const w of ws) for (const h of heads) { fuzz.push(w + h); fuzz.push(w + h + w); }
const inputs = [...recorded, ...fuzz, ...[...recorded].slice(0, 2000).map(s => ' \t\n\r' + s)];
const nonStrings = [undefined, null, 0, 1, true, {}, [], ['{}'], [1], { toString: () => '{"__disableTmpl":1}' }, Symbol('s')];
const targets = () => [undefined, {}, { __disableTmpl: true }, { __disableTmpl: { a: 1 } }, [], 'x', { __disableTmpl: 0 }];

const run = (f, a, t) => { try { const v = f(a, t); return { v: typeof v === 'string' ? v : (typeof v === 'function' ? String(v) : v) }; } catch (e) { return { e: e.constructor.name + ':' + String(e.message).slice(0, 60) }; } };
let checked = 0, diff = 0;
const samples = [];
for (const a of [...inputs, ...nonStrings]) {
  for (const t of targets()) {
    const x = run(stock, a, t), y = run(edited, a, t);
    checked++;
    if (!(Object.is(x.v, y.v) && x.e === y.e)) { diff++; if (samples.length < 10) samples.push([String(typeof a === 'symbol' ? 'Symbol' : a).slice(0, 80), x, y]); }
  }
}
// template(tmpl, $): every string twice (the second call takes the cached function), against a $ whose
// every property and call yields a value printing its own path, and against plain data
const proxy = path => new Proxy(function () {}, { get: (t, k) => k === Symbol.toPrimitive ? () => path : (typeof k === 'symbol' ? undefined : proxy(path + '.' + String(k))), apply: (t, th, args) => proxy(path + '(' + args.map(String).join(',') + ')') });
const plain = { provider: 'p', dataScope: 'd', name: 'n', a: { b: 1 }, list: [1, 2], fn: () => 'f' };
const tfuzz = ['${ $.provider }:${ $.dataScope }', '${ utils.u }', '${ stringUtils.s }', '${ _.templateSettings }', '${ typeof tmplSettings }', '${ opener }', '${ typeof template }',
  '${ arguments.length }', '${ typeof render }', '${ tmpl }', '${ eval("1+1") }', '${ ) }', '${ `x` }', '${ $.missing.x }', '${ $.a.b.c.d }', '${ $.fn() }', '${ $.list.length }', 'x\\`y${ $.name }',
  '${ (function(){ throw new Error("t"); })() }', '${ this }', '${ $.name.toUpperCase() }', '${ new.target }', '${ JSON.stringify($.a) }', 'no template', '${ $["provider"] }',
  // names no stock scope holds, a raw backtick, escapes, names of eval's scope, a side effect then a throw
  '${ f }', '${ rpTpl }', '${ rpCompile }', '${ rpt }', '${ t }', '${ e }', 'a`;`b${ $.v }', '`${ $.v }', '${ `${ $.v }` }', '${ "\\u0061" }', '\\${ $.v }', '${ \\u0074mpl }',
  '${ typeof utils }', '${ $ === undefined }', '${ typeof $ }', '${ (() => this)() }', '${ $.inc() }'];
let tcalls = 0, tdiff = 0;
// side effects: a fresh counting $ per call (inc() counts, then throws), the count compared too
const counting = () => { const o = { n: 0, v: 'v' }; o.inc = () => { o.n++; throw new Error('after a side effect'); }; return o; };
for (const a of [...recorded, ...tfuzz]) for (const mk of [() => proxy('$'), () => plain, () => ({}), counting]) for (let rep = 0; rep < 2; rep++) {
  const dx = mk(), dy = mk(), x = run(S.t, a, dx), y = run(E.t, a, dy); tcalls++;
  const same = x.e === y.e && (Object.is(x.v, y.v) || String(x.v) === String(y.v)) && (mk !== counting || dx.n === dy.n);
  if (!same) { tdiff++; if (samples.length < 20) samples.push(['template', a.slice(0, 80), x, y, dx.n, dy.n]); }
}
console.log(JSON.stringify({ recorded: recorded.size, fuzz: fuzz.length, inputs: inputs.length + nonStrings.length, calls: checked, differences: diff, templateCalls: tcalls, templateDifferences: tdiff, samples }));
process.exit(diff === 0 && tdiff === 0 && recorded.size + fuzz.length > 0 ? 0 : 1);
