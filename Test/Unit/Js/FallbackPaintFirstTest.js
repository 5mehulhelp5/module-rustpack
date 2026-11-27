/**
 * Standalone check of the loading order ("paint first") in view/base/web/js/fallback.js
 * (plain node, no packages, no browser): the script runs in a vm context with a stand-in window,
 * RequireJS, clock and paint observer.
 *   node app/code/Storeframe/Rustpack/Test/Unit/Js/FallbackPaintFirstTest.js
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

const BASE = 'https://shop.test/static/version1/adminhtml/Acme/backend/en_US/';
const CORE = BASE + 'rustpack/core.aaaa.js', PAGE = BASE + 'rustpack/page_one.bbbb.js', SINGLE = BASE + 'mixin/target.js';

/**
 * A page. opts.pf: the page got the switch; opts.observer: 'none' | 'no-paint' | default (reports paints);
 * opts.visibility: document.visibilityState at start; opts.throwObserve: observe() throws.
 */
function page(opts) {
    opts = opts || {};
    const p = { now: 1000, timeouts: [], loads: [], docListeners: {}, observers: [] };
    const data = { bundles: { 'rustpack/core.aaaa': ['jquery'], 'rustpack/page_one.bbbb': ['one/a'] }, paths: {}, ctx: 'adminhtml/Acme/backend/en_US', relay: {} };
    if (opts.pf) {
        data.pf = 1;
    }
    function node() {
        return { listeners: {}, addEventListener: function (t, fn) { (this.listeners[t] = this.listeners[t] || []).push(fn); }, getAttribute: function () { return '_'; } };
    }
    const requirejs = {
        s: { contexts: { _: { registry: {}, defined: {}, config: { baseUrl: BASE } } } },
        createNode: function () { return node(); },
        load: function (context, moduleName, url) { const n = node(); p.loads.push({ self: this, context: context, id: moduleName, url: url, node: n }); return n; },
        onError: function () {},
        config: function () {}
    };
    function Observer(cb) {
        this.cb = cb;
        this.on = false;
        p.observers.push(this);
    }
    Observer.prototype.observe = function (o) {
        if (opts.throwObserve) {
            throw new Error('observe refused');
        }
        this.on = true;
        this.options = o;
    };
    Observer.prototype.disconnect = function () { this.on = false; };
    Observer.supportedEntryTypes = opts.observer === 'no-paint' ? ['resource'] : ['paint', 'resource'];
    const win = {
        __rustpack: data,
        requirejs: requirejs,
        define: function () {},
        origin: 'https://shop.test',
        console: { warn: function () {} },
        addEventListener: function () {},
        setInterval: function () { return 1; },
        clearInterval: function () {},
        setTimeout: function (fn, ms) { p.timeouts.push({ fn: fn, at: p.now + ms }); return p.timeouts.length; },
        document: {
            readyState: 'loading', currentScript: null, visibilityState: opts.visibility || 'visible',
            addEventListener: function (t, fn) { (p.docListeners[t] = p.docListeners[t] || []).push(fn); },
            getElementsByTagName: function () { return []; }
        },
        navigator: {},
        Date: { now: function () { return p.now; } },
        JSON: JSON, Object: Object, Array: Array, String: String, Math: Math, Promise: Promise
    };
    if (opts.observer !== 'none') {
        win.PerformanceObserver = Observer;
    }
    win.window = win;
    win.top = win;
    win.parent = win;
    vm.runInNewContext(source, win);
    p.win = win;
    p.st = win.__rustpackFallback;
    p.context = requirejs.s.contexts._;
    /** RequireJS asks for a file, as context.load does. */
    p.request = function (id, url) { return requirejs.load(p.context, id, url); };
    /** The browser reports paint entries with these names. */
    p.paint = function (names) {
        p.observers.filter(function (o) { return o.on; }).forEach(function (o) {
            o.cb({ getEntriesByName: function (n) { return names.indexOf(n) >= 0 ? [{ name: n }] : []; } });
        });
    };
    p.advance = function (ms) {
        p.now += ms;
        p.timeouts.filter(function (t) { return !t.done && t.at <= p.now; }).forEach(function (t) { t.done = true; t.fn(); });
    };
    p.hide = function () {
        win.document.visibilityState = 'hidden';
        (p.docListeners.visibilitychange || []).forEach(function (fn) { fn(); });
    };
    p.urls = function () { return p.loads.map(function (l) { return l.url; }); };
    return p;
}

// --- switch off (no d.pf): nothing is held, no observer, no timer (today's behaviour)
(function () {
    const p = page();
    const n = p.request('jquery', CORE);
    check('off: bundle starts at once', [CORE], p.urls());
    check('off: load() returns the node', true, n === p.loads[0].node);
    check('off: no paint observer', 0, p.observers.length);
    check('off: no timer', 0, p.timeouts.length);
    check('off: no paint state', undefined, p.st.paint);
}());

// --- on: bundles wait for the first contentful paint; single files never wait
(function () {
    const p = page({ pf: true });
    check('on: observes paints, buffered', { type: 'paint', buffered: true }, p.observers[0].options);
    const self = {};
    check('on: held load returns nothing', undefined, p.win.requirejs.load.call(self, p.context, 'jquery', CORE));
    p.request('one/a', PAGE);
    p.request('mixin/target', SINGLE);
    check('on: only the single file started', [SINGLE], p.urls());
    check('on: one failsafe timer', 1, p.timeouts.length);
    p.paint(['first-paint']);
    check('on: a paint without content releases nothing', [SINGLE], p.urls());
    p.paint(['first-paint', 'first-contentful-paint']);
    check('on: both bundles start after the paint, in request order', [SINGLE, CORE, PAGE], p.urls());
    check('on: same this, context and id as asked', [true, true, 'jquery'], [p.loads[1].self === self, p.loads[1].context === p.context, p.loads[1].id]);
    check('on: the released bundle node gets the recovery listeners', [1, 2], [p.loads[1].node.listeners.load.length, p.loads[1].node.listeners.error.length]);
    check('on: state says painted', 'painted', p.st.paint);
    check('on: observer stopped', false, p.observers[0].on);
    p.request('one/b', PAGE);
    check('on: after the paint a bundle starts at once', 4, p.loads.length);
    p.advance(5000);
    check('on: the late failsafe starts nothing twice', 4, p.loads.length);
    check('on: no error recorded', [0, null], [p.st.errors, p.st.msg]);
}());

// --- failsafe: a page that paints nothing by itself gets its bundles after HOLD_MS
(function () {
    const p = page({ pf: true });
    p.request('jquery', CORE);
    p.advance(999);
    check('failsafe: still held just before the limit', 0, p.loads.length);
    p.advance(1);
    check('failsafe: released at the limit', [CORE], p.urls());
    check('failsafe: state says timeout', 'timeout', p.st.paint);
    p.paint(['first-contentful-paint']);
    check('failsafe: a later paint starts nothing twice', 1, p.loads.length);
}());

// --- hidden tab: nothing is painted there, so nothing is held
(function () {
    const p = page({ pf: true, visibility: 'hidden' });
    p.request('jquery', CORE);
    check('hidden at start: not held', [[CORE], 'not held', 0], [p.urls(), p.st.paint, p.observers.length]);
    const q = page({ pf: true });
    q.request('jquery', CORE);
    q.hide();
    check('hidden while held: released', [[CORE], 'hidden'], [q.urls(), q.st.paint]);
}());

// --- browsers that cannot report paints: not held
['none', 'no-paint'].forEach(function (kind) {
    const p = page({ pf: true, observer: kind });
    p.request('jquery', CORE);
    check('observer ' + kind + ': not held', [[CORE], 'not held', 0], [p.urls(), p.st.paint, p.timeouts.length]);
});

// --- an observer that throws: not held, the message is kept
(function () {
    const p = page({ pf: true, throwObserve: true });
    p.request('jquery', CORE);
    check('observer throws: not held', [[CORE], 'not held', 'observe refused'], [p.urls(), p.st.paint, p.st.msg]);
}());

console.log((checks - failures) + ' of ' + checks + ' checks passed');
process.exit(failures === 0 ? 0 : 1);
