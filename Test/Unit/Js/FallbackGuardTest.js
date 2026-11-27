/**
 * Standalone check of the browser guard in view/base/web/js/fallback.js (plain node, no packages,
 * no browser): the script runs in a vm context with a stand-in window and a stand-in RequireJS
 * whose config() keeps a `bundles` map the way RequireJS does.
 *   node app/code/Storeframe/Rustpack/Test/Unit/Js/FallbackGuardTest.js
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

const BASE = 'https://shop.test/static/version1/frontend/Acme/store/en_US/';
const CORE_ID = 'rustpack/core.aaaa', PAGE_ID = 'rustpack/page_one.bbbb';
const CORE = BASE + CORE_ID + '.js';

/**
 * A page. opts.guard: the page got `g` (storefront); opts.before: bundles other code put into
 * `var require` before RequireJS started; opts.ready: the document is already parsed;
 * opts.report: an admin page (error counter address, form key, fetch); opts.prerendering: the
 * page is a hidden prerender.
 */
function page(opts) {
    opts = opts || {};
    const p = { timeouts: [], loads: [], configs: [], warnings: [], docListeners: {}, fetches: [] };
    const data = { bundles: {}, paths: {}, ctx: 'frontend/Acme/store/en_US' };
    data.bundles[CORE_ID] = ['jquery', 'underscore'];
    data.bundles[PAGE_ID] = ['one/a', 'one/b', 'text!one/t.html'];
    if (opts.guard) {
        data.g = 1;
    }
    if (opts.report) {
        data.report = 'https://shop.test/admin/rustpack/report/index/key/abc/';
    }
    function node() {
        return { listeners: {}, addEventListener: function (t, fn) { (this.listeners[t] = this.listeners[t] || []).push(fn); }, getAttribute: function () { return '_'; } };
    }
    const context = { registry: {}, defined: {}, config: { baseUrl: BASE, bundles: {}, paths: {} } };
    Object.keys(data.bundles).forEach(function (k) { context.config.bundles[k] = data.bundles[k]; });
    Object.keys(opts.before || {}).forEach(function (k) { context.config.bundles[k] = opts.before[k]; });
    context.load = function (id, url) { return requirejs.load(context, id, url); };
    context.nameToUrl = function (id) { return BASE + id + '.js'; };
    context.makeRequire = function () { return function () {}; };
    const requirejs = {
        s: { contexts: { _: context } },
        createNode: function () { return node(); },
        load: function (ctx, moduleName, url) { const n = node(); p.loads.push({ id: moduleName, url: url, node: n }); return n; },
        onError: function () {},
        undef: function () {},
        config: function (cfg) {
            p.configs.push(cfg);
            ['bundles', 'paths'].forEach(function (part) {
                Object.keys(cfg[part] || {}).forEach(function (k) { context.config[part][k] = cfg[part][k]; });
            });
            return requirejs;
        }
    };
    p.nativeConfig = requirejs.config;
    const win = {
        __rustpack: data,
        requirejs: requirejs,
        define: function () {},
        origin: 'https://shop.test',
        console: { warn: function (m) { p.warnings.push(String(m)); } },
        addEventListener: function () {},
        setInterval: function () { return 1; },
        clearInterval: function () {},
        setTimeout: function (fn) { p.timeouts.push(fn); return p.timeouts.length; },
        document: {
            readyState: opts.ready ? 'interactive' : 'loading', currentScript: null, visibilityState: 'visible',
            addEventListener: function (t, fn) { (p.docListeners[t] = p.docListeners[t] || []).push(fn); },
            getElementsByTagName: function () { return []; }
        },
        navigator: {},
        Date: Date, JSON: JSON, Object: Object, Array: Array, String: String, Math: Math, Promise: Promise
    };
    if (opts.report) {
        win.FORM_KEY = 'fk123';
        win.URLSearchParams = URLSearchParams;
        win.fetch = function (url, init) { p.fetches.push({ url: url, init: init }); return Promise.resolve({ ok: true }); };
    }
    win.document.prerendering = !!opts.prerendering;
    win.window = win;
    win.top = win;
    win.parent = win;
    vm.runInNewContext(source, win);
    p.win = win;
    p.r = requirejs;
    p.context = context;
    p.st = win.__rustpackFallback;
    /** The document is parsed. */
    p.parsed = function () { (p.docListeners.DOMContentLoaded || []).forEach(function (fn) { fn(); }); };
    /** Ids rustpack re-pointed to their own file, from the config calls it made. */
    p.released = function () {
        const ids = [];
        p.configs.forEach(function (cfg) {
            Object.keys(cfg.bundles || {}).forEach(function (k) {
                if (k === '' || k.indexOf('__rpfb/') === 0) {
                    ids.push.apply(ids, cfg.bundles[k]);
                }
            });
        });
        return ids.sort();
    };
    return p;
}
const ALL = ['jquery', 'one/a', 'one/b', 'text!one/t.html', 'underscore'];

// --- no `g` (the admin, and any page before this change): nothing is wrapped, nothing is checked
(function () {
    const p = page({ before: { 'other/build': ['jquery'] } });
    check('no g: require.config is the original function', true, p.r.config === p.nativeConfig);
    p.r.load = function () {};
    p.r.config({ bundles: { 'other/more': ['x'] } });
    p.parsed();
    check('no g: no guard state', undefined, p.st.guard);
    check('no g: nothing released, no console line', [[], []], [p.released(), p.warnings]);
}());

// --- `g`, a page where nothing interferes: checked at start, after config calls and when parsed; nothing happens
(function () {
    const p = page({ guard: true });
    check('clean: require.config is wrapped', false, p.r.config === p.nativeConfig);
    check('clean: the wrapper returns what RequireJS returns', true, p.r.config({ paths: { a: 'b' }, map: { '*': { x: 'y' } } }) === p.r);
    p.r.config({ config: { mixins: { 'one/a': { 'two/mixin': true } } } });
    p.parsed();
    check('clean: no detection', undefined, p.st.guard);
    check('clean: nothing released, no console line', [[], []], [p.released(), p.warnings]);
    check('clean: both config calls reached RequireJS', 2, p.configs.length);
}());

// --- `g`, another bundles map was already in `var require`: found at start, before requirejs-config.js
(function () {
    const p = page({ guard: true, before: { 'other/build': ['lib/x'] } });
    check('start: detected', { why: 'bundles', when: 'start', bundles: [CORE_ID, PAGE_ID], foreign: ['other/build'] }, p.st.guard);
    check('start: every rustpack id loads as a single file again', ALL, p.released());
    check('start: one console line', 1, p.warnings.length);
    check('start: the line says what was seen', true, p.warnings[0].indexOf('rustpack guard: {"why":"bundles","when":"start"') === 0);
    check('start: the other map is untouched', ['lib/x'], p.context.config.bundles['other/build']);
    check('start: no fallback event counted', [0, 0], [p.st.errors, p.st.events.length]);
    p.r.config({ bundles: { 'other/more': ['lib/y'] } });
    p.parsed();
    check('start: reported once', 1, p.warnings.length);
}());

// --- `g`, the shape of a page-specific build loaded by an external script behind fallback.js:
//     it keeps the native loader under another name and adds its own bundles and deps through require.config
(function () {
    const p = page({ guard: true });
    check('external build: nothing at start', undefined, p.st.guard);
    p.r._load = p.r.load;
    p.r.config({ bundles: { 'other/build0': ['jquery', 'lib/x'], 'other/build1': ['lib/y'] }, deps: ['lib/x'] });
    check('external build: detected after its config call', { why: 'bundles', when: 'config', bundles: [CORE_ID, PAGE_ID], foreign: ['other/build0', 'other/build1'] }, p.st.guard);
    check('external build: rustpack ids load as single files, except the id the other map lists', ['one/a', 'one/b', 'text!one/t.html', 'underscore'], p.released());
    check('external build: the other map is untouched', [['jquery', 'lib/x'], ['lib/y']], [p.context.config.bundles['other/build0'], p.context.config.bundles['other/build1']]);
    check('external build: its config call reached RequireJS unchanged', { bundles: { 'other/build0': ['jquery', 'lib/x'], 'other/build1': ['lib/y'] }, deps: ['lib/x'] }, p.configs[0]);
    check('external build: one console line', 1, p.warnings.length);
    p.r.load = function () {};
    p.r.config({ paths: { later: 'x' } });
    p.parsed();
    check('external build: reported once', 1, p.warnings.length);
}());

// --- `g`, the loader is replaced without any bundles map: seen at the next config call
(function () {
    const p = page({ guard: true });
    p.r.load = function () {};
    check('loader: not seen before something is checked', undefined, p.st.guard);
    p.r.config({ paths: { a: 'b' } });
    check('loader: detected', { why: 'loader', when: 'config', bundles: [CORE_ID, PAGE_ID], foreign: [] }, p.st.guard);
    check('loader: every rustpack id released', ALL, p.released());
}());

// --- `g`, the loader is replaced and no config call follows: seen when the document is parsed
(function () {
    const p = page({ guard: true });
    p.context.load = function () {};
    p.parsed();
    check('context loader: detected when parsed', { why: 'loader', when: 'ready', bundles: [CORE_ID, PAGE_ID], foreign: [] }, p.st.guard);
}());

// --- `g`, fallback.js itself runs after the document was parsed: the second check still runs
(function () {
    const p = page({ guard: true, ready: true });
    p.r.load = function () {};
    p.timeouts.forEach(function (fn) { fn(); });
    check('late script: detected', 'ready', p.st.guard && p.st.guard.when);
}());

// --- `g`, a bundle that is already loading is left to finish; only the others are given up
(function () {
    const p = page({ guard: true });
    p.r.load(p.context, 'jquery', CORE);
    p.r.config({ bundles: { 'other/build': ['lib/x'] } });
    check('started bundle: only the page bundle is given up', [PAGE_ID], p.st.guard.bundles);
    check('started bundle: core ids stay with their bundle', ['one/a', 'one/b', 'text!one/t.html'], p.released());
}());

// --- `g`, rustpack's own recovery calls require.config too: that is not interference
(function () {
    const p = page({ guard: true });
    p.r.load(p.context, 'jquery', CORE);
    p.r.onError({ requireType: 'scripterror', requireModules: ['jquery'], originalError: { target: { src: CORE } } });
    check('own recovery: the 404 event is counted', ['404', CORE_ID], [p.st.events[0].trigger, p.st.events[0].bundle]);
    check('own recovery: its config call went through the wrapper', true, p.configs.length === 1 && Object.keys(p.configs[0].bundles).every(function (k) { return k.indexOf('__rpfb/') === 0; }));
    p.r.config({ paths: { a: 'b' } });
    p.parsed();
    check('own recovery: no guard detection', undefined, p.st.guard);
}());

// --- the admin error counter and a page prepared ahead of the click (prerender): a hidden page
//     posts nothing; when it is shown it posts its event then; never shown, never posted
(function () {
    function event(p) {
        p.r.load(p.context, 'jquery', CORE);
        p.r.onError({ requireType: 'scripterror', requireModules: ['jquery'], originalError: { target: { src: CORE } } });
    }
    function shown(p) {
        p.win.document.prerendering = false;
        const list = p.docListeners.prerenderingchange || [];
        p.docListeners.prerenderingchange = [];
        list.forEach(function (fn) { fn(); });
    }
    let p = page({ report: true });
    event(p);
    check('counter, normal page: one POST at once', [1, 'POST', '404', CORE_ID], [p.fetches.length, p.fetches[0].init.method,
        p.fetches[0].init.body.get('trigger'), p.fetches[0].init.body.get('bundle')]);
    check('counter, normal page: nothing waits for a prerender', undefined, p.docListeners.prerenderingchange);

    p = page({ report: true, prerendering: true });
    event(p);
    check('counter, hidden prerender: the event is counted in the page', ['404', CORE_ID], [p.st.events[0].trigger, p.st.events[0].bundle]);
    check('counter, hidden prerender: no POST', 0, p.fetches.length);
    shown(p);
    check('counter, shown: that one POST', [1, 'https://shop.test/admin/rustpack/report/index/key/abc/?isAjax=true', '404', CORE_ID, 'fk123'],
        [p.fetches.length, p.fetches[0].url, p.fetches[0].init.body.get('trigger'), p.fetches[0].init.body.get('bundle'), p.fetches[0].init.body.get('form_key')]);
    shown(p);
    check('counter, shown: once', 1, p.fetches.length);

    p = page({ report: true, prerendering: true });
    event(p);
    check('counter, never shown: no POST', 0, p.fetches.length);
}());

console.log((checks - failures) + ' of ' + checks + ' checks passed');
process.exit(failures === 0 ? 0 : 1);
