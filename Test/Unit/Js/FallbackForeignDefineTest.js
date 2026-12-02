/**
 * Standalone check of the foreign anonymous define handling in view/base/web/js/fallback.js (plain
 * node, no packages, no browser): a script RequireJS did not load (no data-requiremodule) calls
 * define() without a name. RequireJS would bind that call to whatever load finishes next; the
 * fallback passes it on under a private name and requires that name once.
 *   node app/code/Storeframe/Rustpack/Test/Unit/Js/FallbackForeignDefineTest.js
 * Exit code 0 when every case passes, 1 otherwise.
 */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const source = fs.readFileSync(path.join(__dirname, '../../../view/base/web/js/fallback.js'), 'utf8');

let checks = 0, failures = 0;
function check(name, expected, actual) {
    checks++;
    const e = JSON.stringify(expected), a = JSON.stringify(actual);
    if (e !== a) {
        failures++;
        console.error('FAIL ' + name + '\n  expected ' + e + '\n  actual   ' + a);
    }
}

const BASE = 'https://shop.test/static/version1/adminhtml/Acme/admin/en_US/';

/** A script node: `attrs` are its attributes; `src` its address. */
function script(src, attrs) {
    attrs = attrs || {};
    return {
        src: src,
        hasAttribute: function (n) { return Object.prototype.hasOwnProperty.call(attrs, n); },
        getAttribute: function (n) { return Object.prototype.hasOwnProperty.call(attrs, n) ? attrs[n] : null; }
    };
}

/** A page with the fallback loaded; RequireJS is a stand-in that records define and require calls. */
function page() {
    const p = { defines: [], requires: [], warnings: [] };
    const context = { registry: {}, defined: {}, config: { baseUrl: BASE, bundles: {}, paths: {} } };
    context.load = function () {};
    context.nameToUrl = function (id) { return BASE + id + '.js'; };
    context.makeRequire = function () { return function () {}; };
    const requirejs = function (deps) { p.requires.push(deps); };
    requirejs.s = { contexts: { _: context } };
    requirejs.createNode = function () { return { addEventListener: function () {}, getAttribute: function () { return '_'; } }; };
    requirejs.load = function () { return {}; };
    requirejs.onError = function () {};
    requirejs.undef = function () {};
    requirejs.config = function () { return requirejs; };
    const define = function () { p.defines.push(Array.prototype.slice.call(arguments)); };
    define.amd = { jQuery: true };
    const win = {
        __rustpack: { bundles: { 'rustpack/core.aaaa': ['mage/backend/bootstrap', 'globalNavigation'] }, paths: {}, ctx: 'adminhtml/Acme/admin/en_US' },
        requirejs: requirejs,
        define: define,
        origin: 'https://shop.test',
        console: { warn: function (m) { p.warnings.push(String(m)); } },
        addEventListener: function () {},
        setInterval: function () { return 1; },
        clearInterval: function () {},
        setTimeout: function () { return 1; },
        document: {
            readyState: 'loading', currentScript: null, visibilityState: 'visible',
            addEventListener: function () {},
            getElementsByTagName: function () { return []; }
        },
        navigator: {},
        Date: Date, JSON: JSON, Object: Object, Array: Array, String: String, Math: Math, Promise: Promise
    };
    win.window = win;
    win.top = win;
    win.parent = win;
    vm.runInNewContext(source, win);
    p.win = win;
    p.st = win.__rustpackFallback;
    /** Runs `fn` as if `node` were the script being executed. */
    p.run = function (node, fn) {
        win.document.currentScript = node;
        try { fn(win.define); } finally { win.document.currentScript = null; }
    };
    p.fEvents = function () { return p.st.events.filter(function (e) { return e.trigger === 'f'; }); };
    return p;
}

function factory() { return 'lib'; }

// --- a plain <script> (no data-requiremodule) calls define(factory): private name, required once
(function () {
    const p = page();
    p.run(script('https://shop.test/static/version1/adminhtml/Acme/admin/en_US/Vendor_Grid/js/lib.js'), function (define) {
        define(factory);
    });
    check('foreign: passed on under a private name', ['__rpforeign/1'], p.defines.map(function (a) { return a[0]; }));
    check('foreign: same factory', true, p.defines[0][1] === factory);
    check('foreign: required once', [['__rpforeign/1']], p.requires);
    check('foreign: one f event', 1, p.fEvents().length);
    check('foreign: one console line', 1, p.warnings.filter(function (w) { return w.indexOf('"f"') >= 0; }).length);
})();

// --- foreign define with dependencies keeps them
(function () {
    const p = page();
    p.run(script('https://cdn.test/lib.js'), function (define) {
        define(['jquery'], factory);
    });
    check('deps: name prepended, deps and factory kept', ['__rpforeign/1', ['jquery'], true],
        [p.defines[0][0], p.defines[0][1], p.defines[0][2] === factory]);
})();

// --- two foreign defines get their own names
(function () {
    const p = page();
    p.run(script('https://cdn.test/a.js'), function (define) { define(factory); });
    p.run(script('https://cdn.test/b.js'), function (define) { define(factory); });
    check('two: own names', ['__rpforeign/1', '__rpforeign/2'], p.defines.map(function (a) { return a[0]; }));
    check('two: both required', [['__rpforeign/1'], ['__rpforeign/2']], p.requires);
})();

// --- an anonymous define from a file RequireJS loaded is left alone
(function () {
    const p = page();
    p.run(script(BASE + 'Magento_Ui/js/x.js', { 'data-requiremodule': 'Magento_Ui/js/x', 'data-requirecontext': '_' }), function (define) {
        define(factory);
    });
    check('requirejs file: unchanged', [[factory]], p.defines);
    check('requirejs file: nothing required', [], p.requires);
    check('requirejs file: no event', 0, p.fEvents().length);
})();

// --- a named define from a plain script is left alone
(function () {
    const p = page();
    p.run(script('https://cdn.test/named.js'), function (define) {
        define('named/lib', factory);
    });
    check('named: unchanged', ['named/lib'], p.defines.map(function (a) { return a[0]; }));
    check('named: nothing required', [], p.requires);
    check('named: no event', 0, p.fEvents().length);
})();

// --- no currentScript (define from a callback): no evidence, unchanged
(function () {
    const p = page();
    p.win.document.currentScript = null;
    p.win.define(factory);
    check('no script: unchanged', [[factory]], p.defines);
    check('no script: nothing required', [], p.requires);
})();

// --- inline script (no src): handled, empty ids
(function () {
    const p = page();
    p.run(script(''), function (define) { define(factory); });
    check('inline: private name', '__rpforeign/1', p.defines[0][0]);
    check('inline: event without ids', [], p.fEvents()[0].ids);
})();

// --- return value is define's own
(function () {
    const p = page();
    let out;
    p.run(script('https://cdn.test/r.js'), function (define) { out = define(factory); });
    check('return: undefined like define', undefined, out);
})();

// --- another loader replaced RequireJS's: left alone
(function () {
    const p = page();
    p.win.requirejs.load = function () { return {}; };
    p.run(script('https://cdn.test/l.js'), function (define) { define(factory); });
    check('replaced loader: unchanged', [[factory]], p.defines);
    check('replaced loader: nothing required', [], p.requires);
})();

// --- reading currentScript throws: old path, unchanged
(function () {
    const p = page();
    Object.defineProperty(p.win.document, 'currentScript', { get: function () { throw new Error('x'); }, configurable: true });
    p.win.define(factory);
    check('throw: unchanged', [[factory]], p.defines);
})();

console.log(checks + ' checks, ' + failures + ' failed');
process.exit(failures ? 1 : 0);
