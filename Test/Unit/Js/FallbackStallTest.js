/**
 * Standalone check of the stall watcher (trigger b) in view/base/web/js/fallback.js (plain node, no
 * packages, no browser): the script runs in a vm context with a stand-in window, a stand-in
 * RequireJS and a clock the test moves, so the watcher's own tick runs (the other harnesses stub
 * setInterval away).
 *   node app/code/Storeframe/Rustpack/Test/Unit/Js/FallbackStallTest.js
 * Exit code 0 when every case passes, 1 otherwise.
 */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const source = fs.readFileSync(process.env.FALLBACK_JS || path.join(__dirname, '../../../view/base/web/js/fallback.js'), 'utf8');

let checks = 0, failures = 0;
function check(name, expected, actual) {
    checks++;
    const e = JSON.stringify(expected), a = JSON.stringify(actual);
    if (e !== a) {
        failures++;
        console.error('FAIL ' + name + '\n  expected ' + e + '\n  actual   ' + a);
    }
}

const BASE = 'https://shop.test/static/version1/frontend/Acme/store/en_US/';
const CORE_ID = 'rustpack/core.aaaa', PAGE_ID = 'rustpack/page_one.bbbb';
const CORE_IDS = ['jquery', 'underscore', 'mage/a'], PAGE_IDS = ['one/a', 'one/b'];
const TICK = 250;

/**
 * A page with two bundles. The clock starts at 1,000,000 ms; p.advance(ms) moves it in 250 ms
 * steps and runs the watcher's interval at each step, as the browser would.
 */
function page() {
    const p = { now: 1000000, t0: 1000000, interval: null, configs: [], warnings: [], fetched: [], undefs: [], required: [], defines: [], rjsLoads: [], rjsErrors: [], nodes: {} };
    const data = { bundles: {}, paths: {}, ctx: 'frontend/Acme/store/en_US' };
    data.bundles[CORE_ID] = CORE_IDS.slice();
    data.bundles[PAGE_ID] = PAGE_IDS.slice();
    function node(url) {
        return {
            src: url || '', listeners: {},
            addEventListener: function (t, fn) { (this.listeners[t] = this.listeners[t] || []).push(fn); },
            removeEventListener: function (t, fn) { this.listeners[t] = (this.listeners[t] || []).filter(function (f) { return f !== fn; }); },
            getAttribute: function () { return '_'; },
            fire: function (t) { const n = this; (n.listeners[t] || []).slice().forEach(function (fn) { fn({ type: t, currentTarget: n, target: n }); }); }
        };
    }
    const context = { registry: {}, defined: {}, config: { baseUrl: BASE, bundles: {}, paths: {} } };
    Object.keys(data.bundles).forEach(function (k) { context.config.bundles[k] = data.bundles[k]; });
    context.load = function (id, url) { return requirejs.load(context, id, url); };
    context.nameToUrl = function (id) { return BASE + id + '.js'; };
    context.makeRequire = function () { return function (ids) { p.required.push.apply(p.required, ids); }; };
    context.onScriptLoad = function (e) { p.rjsLoads.push(e.currentTarget.src.slice(BASE.length)); };
    context.onScriptError = function (e) { p.rjsErrors.push(e.currentTarget.src.slice(BASE.length)); };
    const requirejs = {
        s: { contexts: { _: context } },
        createNode: function (config, moduleName, url) { return node(url); },
        // as RequireJS: the node is made through createNode, then RequireJS adds its own listeners
        load: function (ctx, moduleName, url) {
            const n = requirejs.createNode(ctx.config, moduleName, url);
            n.addEventListener('load', ctx.onScriptLoad, false);
            n.addEventListener('error', ctx.onScriptError, false);
            p.nodes[url.slice(BASE.length).replace(/\.js$/, '')] = n;
            return n;
        },
        onError: function () {},
        undef: function (id) { p.undefs.push(id); },
        config: function (cfg) { p.configs.push(cfg); return requirejs; }
    };
    const define = function (name) { p.defines.push(typeof name === 'string' ? name : '(anonymous)'); };
    define.amd = { jQuery: true };
    const win = {
        __rustpack: data, requirejs: requirejs, define: define, origin: 'https://shop.test',
        console: { warn: function (m) { p.warnings.push(String(m)); } },
        addEventListener: function () {},
        setInterval: function (fn) { p.interval = fn; return 7; },
        clearInterval: function () { p.interval = null; },
        setTimeout: function () { return 1; },
        document: {
            readyState: 'loading', currentScript: null, visibilityState: 'visible',
            addEventListener: function () {}, getElementsByTagName: function () { return []; }
        },
        navigator: {},
        Date: { now: function () { return p.now; } },
        JSON: JSON, Object: Object, Array: Array, String: String, Math: Math, Promise: Promise
    };
    win.window = win;
    win.top = win;
    win.parent = win;
    vm.runInNewContext(source, win);
    p.win = win;
    p.st = win.__rustpackFallback;
    /** RequireJS asks for a bundle because `starter` is needed; every id in `ids` waits on it (fetched, no code yet). */
    p.start = function (bid, starter, ids) {
        ids.forEach(function (id) {
            context.registry[id] = {
                fetched: true, inited: false, map: { id: id, url: BASE + bid + '.js' },
                fetch: function () { this.fetched = true; p.fetched.push(this.map.url.slice(BASE.length)); }
            };
        });
        win.requirejs.load(context, starter, BASE + bid + '.js');
        return p.nodes[bid];
    };
    /** RequireJS asks for a single file. */
    p.single = function (id) { win.requirejs.load(context, id, BASE + id + '.js'); return p.nodes[id]; };
    /** A script runs: its define() calls, then its load event. `took`: RequireJS took the named ids in (inited). */
    p.run = function (n, names, took) {
        win.document.currentScript = n;
        names.forEach(function (name) {
            if (name === null) {
                win.define([], function () {});
            } else {
                win.define(name, [], function () {});
            }
        });
        win.document.currentScript = null;
        (took || []).forEach(function (id) { context.registry[id].inited = true; });
        n.fire('load');
    };
    p.advance = function (ms) {
        for (let i = 0; i < ms / TICK; i++) {
            p.now += TICK;
            if (p.interval) {
                p.interval();
            }
        }
    };
    p.at = function () { return p.now - p.t0; };
    p.triggers = function () { return p.st.events.map(function (e) { return e.trigger + ' ' + e.bundle + ' ' + e.n; }); };
    /** Ids re-pointed to their own file, from the config calls. */
    p.released = function () {
        const ids = [];
        p.configs.forEach(function (cfg) {
            Object.keys(cfg.bundles || {}).forEach(function (k) { ids.push.apply(ids, cfg.bundles[k]); });
        });
        return ids.sort();
    };
    /** Advance until the first event or `max` ms; returns the time of the event, or null. */
    p.until = function (max) {
        while (p.at() < max) {
            p.advance(TICK);
            if (p.st.events.length) {
                return p.at();
            }
        }
        return null;
    };
    return p;
}

// --- a bundle still in flight is not given up at the old 8 + 1.5 s, nor at 20 s; arriving then, it is used as usual
(function () {
    const p = page(), n = p.start(CORE_ID, 'jquery', CORE_IDS);
    check('in flight: the watcher runs', true, typeof p.interval === 'function');
    p.advance(12000);
    check('in flight 12 s: no event, nothing released, nothing refetched', [[], [], []], [p.triggers(), p.released(), p.fetched]);
    p.advance(8000);
    check('in flight 20 s: still no event', [[], []], [p.triggers(), p.fetched]);
    check('in flight 20 s: RequireJS still listens on the bundle node', [1, 1], [n.listeners.load.indexOf(p.win.requirejs.s.contexts._.onScriptLoad) >= 0 ? 1 : 0, n.listeners.error.indexOf(p.win.requirejs.s.contexts._.onScriptError) >= 0 ? 1 : 0]);
    p.run(n, CORE_IDS, CORE_IDS);
    check('arrives at 20 s: every define reaches RequireJS, its load listener runs', [CORE_IDS, [CORE_ID + '.js'], 0], [p.defines, p.rjsLoads, p.st.dropped]);
    p.advance(5000);
    check('arrives at 20 s: no event afterwards, the watcher stopped', [[], null], [p.triggers(), p.interval]);
}());

// --- an error event (404, blocked) recovers at once
(function () {
    const p = page(), n = p.start(CORE_ID, 'jquery', CORE_IDS);
    p.advance(3000);
    n.fire('error');
    check('error event: one 404 event at once', [['404 ' + CORE_ID + ' 3'], 3000], [p.triggers(), p.at()]);
    check('error event: every id of the bundle is its own file again', CORE_IDS.slice().sort(), p.released());
    check('error event: the waiting ids are fetched as single files, the starter is required again', [['underscore.js', 'mage/a.js'], ['jquery'], ['jquery']], [p.fetched, p.undefs, p.required]);
    p.advance(40000);
    check('error event: nothing more later', 1, p.st.events.length);
}());

// --- a request that never answers: given up at the bundle bound (30 s) plus the quiet time (1.5 s)
(function () {
    const p = page(), n = p.start(CORE_ID, 'jquery', CORE_IDS), c = p.win.requirejs.s.contexts._;
    p.advance(30000);
    check('hung: nothing at 30 s', [], p.triggers());
    check('hung: recovers at 31.5 s', 31500, p.until(60000));
    check('hung: one b event with the three waiting ids', ['b ' + CORE_ID + ' 3'], p.triggers());
    check('hung: every id released and refetched as a single file', [CORE_IDS.slice().sort(), ['jquery.js', 'underscore.js', 'mage/a.js']], [p.released(), p.fetched]);
    check('hung: RequireJS no longer listens on the bundle node', [false, false], [n.listeners.load.indexOf(c.onScriptLoad) >= 0, n.listeners.error.indexOf(c.onScriptError) >= 0]);
    check('hung: one console line', 1, p.warnings.filter(function (w) { return w.indexOf('rustpack fallback') === 0; }).length);

    // --- the bundle given up arrives after all: it must change nothing
    p.single('jquery');
    p.advance(8500);
    p.run(n, CORE_IDS, []);
    check('late bundle: none of its defines reaches RequireJS', [[], 3], [p.defines, p.st.dropped]);
    check('late bundle: RequireJS does not complete a load for it', [], p.rjsLoads);
    p.run(p.nodes.jquery, [null], []);
    check('late bundle: the single file that lands next is defined as usual', [['(anonymous)'], ['jquery.js']], [p.defines, p.rjsLoads]);
    p.win.document.currentScript = { src: BASE + 'other/lib.js' };
    p.win.define('other/named', [], function () {});
    p.win.document.currentScript = null;
    check('late bundle: a named define of another script still passes', ['(anonymous)', 'other/named'], p.defines);
    n.fire('error');
    p.advance(10000);
    check('late bundle: no second event, no error passed to RequireJS', [1, [], 3], [p.st.events.length, p.rjsErrors, p.st.refetched]);
}());

// --- one bundle given up does not touch the other bundle's defines
(function () {
    const p = page(), core = p.start(CORE_ID, 'jquery', CORE_IDS);
    p.advance(2000);
    const pg = p.start(PAGE_ID, 'one/a', PAGE_IDS);
    p.run(pg, PAGE_IDS, PAGE_IDS);
    check('two bundles: the fast page bundle is used', [PAGE_IDS, []], [p.defines, p.triggers()]);
    check('two bundles: the held core recovers at its own 31.5 s', [31500, ['b ' + CORE_ID + ' 3']], [p.until(60000), p.triggers()]);
    p.run(core, CORE_IDS, []);
    check('two bundles: only the late core is dropped', [PAGE_IDS, 3], [p.defines, p.st.dropped]);
}());

// --- a bundle that loaded but left ids without code
(function () {
    // a: fewer named defines than listed, seen at the load event
    let p = page(), n = p.start(CORE_ID, 'jquery', CORE_IDS);
    p.advance(1000);
    p.run(n, ['jquery', 'underscore'], ['jquery', 'underscore']);
    check('incomplete: one a event at the load, naming the missing id', [['a ' + CORE_ID + ' 1'], 1000, ['mage/a.js']], [p.triggers(), p.at(), p.fetched]);
    check('incomplete: its delivered defines reached RequireJS', ['jquery', 'underscore'], p.defines);

    // b: every define delivered, yet ids still have no code: recovers after the quiet time, not after the bundle bound
    p = page();
    n = p.start(CORE_ID, 'jquery', CORE_IDS);
    p.advance(1000);
    p.run(n, CORE_IDS, ['jquery']);
    check('settled, ids missing: no event at the load', [], p.triggers());
    const at = p.until(60000);
    check('settled, ids missing: one b event after the quiet time (1.5 s, within two ticks)', [true, ['b ' + CORE_ID + ' 2'], ['underscore.js', 'mage/a.js']], [at >= 2500 && at <= 3000, p.triggers(), p.fetched]);

    // a single file in flight holds the clock for 8 s from its own request, as before
    p = page();
    n = p.start(CORE_ID, 'jquery', CORE_IDS);
    p.advance(1000);
    p.single('other/slow');
    p.run(n, CORE_IDS, ['jquery']);
    p.advance(7500);
    check('settled, single file in flight: held for 8 s', [], p.triggers());
    const at2 = p.until(60000);
    check('settled, single file hung: recovers 8 + 1.5 s after that file was asked for', [true, ['b ' + CORE_ID + ' 2']], [at2 >= 10500 && at2 <= 11000, p.triggers()]);
}());

console.log((checks - failures) + ' of ' + checks + ' checks passed');
process.exit(failures ? 1 : 0);
