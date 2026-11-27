/**
 * Standalone check of the prerender section in view/base/web/js/fallback.js (plain node, no
 * packages, no browser): the script runs in a vm context with a stand-in window, document and
 * RequireJS. Covers the Speculation Rules block (switch rustpack/admin/prerender, the page gets
 * `pr`) and the grid refresh of a page that was prepared earlier and is shown now.
 *   node app/code/Storeframe/Rustpack/Test/Unit/Js/FallbackPrerenderTest.js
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

const ORIGIN = 'https://shop.test', HERE = ORIGIN + '/admin/catalog/product/edit/id/1/key/abc/';
const LIST = ORIGIN + '/admin/catalog/product/index/key/def/';
const PROVIDER = 'Magento_Ui/js/grid/provider';
const HOVER = { source: 'document', eagerness: 'moderate', where: { and: [
    { href_matches: '/admin/*' },
    { not: { selector_matches: '[href^="#"], [target]:not([target="_self" i]), [download], [onclick], [data-post]' } }
] } };
const BACK = { source: 'list', urls: [LIST], eagerness: 'immediate' };

/**
 * A page. opts.pr: the page got `pr` (default true); opts.marks: the JSON text of each Back mark;
 * opts.readyState; opts.prerendering: this page is itself a hidden prerender; opts.saveData;
 * opts.supports: what HTMLScriptElement.supports answers (false, or 'none' for no such function);
 * opts.frame; opts.sandboxed; opts.nonce; opts.report; opts.throwing: reading the marks throws.
 */
function page(opts) {
    opts = opts || {};
    const p = { inserted: [], docListeners: {}, requires: [] };
    const data = {
        bundles: { 'rustpack/core.aaaa': ['jquery'] }, paths: {}, ctx: 'adminhtml/Acme/backend/en_US',
        report: opts.report === undefined ? ORIGIN + '/admin/rustpack/report/index/key/abc/' : opts.report, relay: {}
    };
    if (opts.pr !== false) {
        data.pr = 1;
    }
    if (opts.report === null) {
        delete data.report;
    }
    const requirejs = function (deps, callback) { p.requires.push({ deps: deps, callback: callback }); };
    requirejs.s = { contexts: { _: { registry: {}, defined: {}, config: { baseUrl: '' } } } };
    requirejs.defined = function (id) { return id === 'uiRegistry' && opts.registry !== false; };
    requirejs.createNode = function () { return {}; };
    requirejs.load = function () { return {}; };
    requirejs.onError = function () {};
    requirejs.config = function () {};
    const doc = {
        readyState: opts.readyState || 'interactive', currentScript: null, visibilityState: opts.prerendering ? 'hidden' : 'visible',
        prerendering: !!opts.prerendering,
        addEventListener: function (type, fn, o) { (p.docListeners[type] = p.docListeners[type] || []).push({ fn: fn, once: !!(o && o.once) }); },
        getElementsByTagName: function () { return []; },
        querySelectorAll: function (selector) {
            if (opts.throwing) {
                throw new Error('document not readable');
            }
            return selector === 'script[data-rustpack="back"]' ? (opts.marks || []).map(function (text) { return { textContent: text }; }) : [];
        },
        querySelector: function (selector) { return selector === 'script[nonce]' && opts.nonce ? { nonce: opts.nonce } : null; },
        createElement: function (tag) { return { tag: tag }; },
        head: { appendChild: function (node) { p.inserted.push(node); } }
    };
    const win = {
        __rustpack: data,
        requirejs: requirejs,
        define: function () {},
        FORM_KEY: 'fk123',
        URL: URL,
        location: { href: opts.here || HERE, origin: ORIGIN },
        origin: opts.sandboxed ? 'null' : ORIGIN,
        console: { warn: function () {} },
        addEventListener: function () {},
        setInterval: function () { return 1; },
        clearInterval: function () {},
        setTimeout: function () { return 0; },
        document: doc,
        navigator: opts.saveData ? { connection: { saveData: true } } : {},
        Date: Date, JSON: JSON, Object: Object, Array: Array, String: String, Math: Math, Promise: Promise
    };
    if (opts.supports !== 'none') {
        win.HTMLScriptElement = { supports: function (type) { return opts.supports === false ? false : type === 'speculationrules'; } };
    }
    win.window = win;
    win.top = opts.frame ? {} : win;
    win.parent = opts.frame || opts.sandboxed ? {} : win;
    vm.runInNewContext(source, win);
    p.win = win;
    p.doc = doc;
    p.st = win.__rustpackFallback;
    /** A document event; listeners added with `once` are removed. */
    p.fire = function (type) {
        const list = p.docListeners[type] || [];
        p.docListeners[type] = list.filter(function (l) { return !l.once; });
        list.forEach(function (l) { l.fn({ type: type }); });
    };
    /** The hidden prerender is shown. */
    p.activate = function () {
        doc.prerendering = false;
        doc.visibilityState = 'visible';
        p.fire('prerenderingchange');
    };
    /** The rules of the one inserted block. */
    p.rules = function () { return p.inserted.length === 1 ? JSON.parse(p.inserted[0].textContent).prerender : null; };
    return p;
}

// --- no `pr` (switch off, and every page before this change): nothing inserted, nothing listened for
(function () {
    const p = page({ pr: false, marks: [JSON.stringify(LIST)] });
    check('off: no document listener', [undefined, undefined], [p.docListeners.DOMContentLoaded, p.docListeners.prerenderingchange]);
    p.fire('DOMContentLoaded');
    p.fire('prerenderingchange');
    check('off: no script inserted', 0, p.inserted.length);
    check('off: no state', undefined, p.st.prerender);
    check('off: nothing required', 0, p.requires.length);
}());

// --- one Back mark: the Back address at once, plus the hover rule
(function () {
    const p = page({ marks: [JSON.stringify(LIST)] });
    check('back: one script inserted', 1, p.inserted.length);
    check('back: it is a speculation rules script', ['script', 'speculationrules'], [p.inserted[0].tag, p.inserted[0].type]);
    check('back: only prerender rules', ['prerender'], Object.keys(JSON.parse(p.inserted[0].textContent)));
    check('back: the list rule with that address, then the hover rule', [BACK, HOVER], p.rules());
    check('back: state', 'back', p.st.prerender);
    check('back: no nonce when the page has none', false, 'nonce' in p.inserted[0]);
    check('back: no error', null, p.st.msg);
    p.fire('prerenderingchange');
    check('back: inserted once', 1, p.inserted.length);
    check('back: no grid refresh on a page that was never prerendered', 0, p.requires.length);
}());

// --- no Back mark: the hover rule only
(function () {
    const p = page();
    check('no mark: hover rule only', [HOVER], p.rules());
    check('no mark: state', 'hover', p.st.prerender);
}());

// --- the same Back address twice (two buttons to one place) is one prediction
(function () {
    const p = page({ marks: [JSON.stringify(LIST), JSON.stringify(LIST)] });
    check('same address twice: one list entry', [BACK, HOVER], p.rules());
}());

// --- two different Back addresses: no prediction
(function () {
    const p = page({ marks: [JSON.stringify(LIST), JSON.stringify(ORIGIN + '/admin/sales/order/')] });
    check('two different marks: hover rule only', [HOVER], p.rules());
    check('two different marks: state', 'hover', p.st.prerender);
}());

// --- a Back address that must not be predicted
(function () {
    check('other origin: hover only', [HOVER], page({ marks: [JSON.stringify('https://other.test/admin/catalog/product/')] }).rules());
    check('outside the admin prefix: hover only', [HOVER], page({ marks: [JSON.stringify(ORIGIN + '/customer/account/')] }).rules());
    check('a prefix that only starts alike: hover only', [HOVER], page({ marks: [JSON.stringify(ORIGIN + '/administrator/x/')] }).rules());
    check('the page itself: hover only', [HOVER], page({ marks: [JSON.stringify(HERE)] }).rules());
    check('not JSON: hover only', [HOVER], page({ marks: ['{not json'] }).rules());
    check('not an address: hover only', [HOVER], page({ marks: [JSON.stringify('http://')] }).rules());
    check('a relative address under the prefix is resolved', [{ source: 'list', urls: [ORIGIN + '/admin/sales/order/'], eagerness: 'immediate' }, HOVER],
        page({ marks: [JSON.stringify('/admin/sales/order/')] }).rules());
    check('one bad mark and one good mark: the good one', [BACK, HOVER], page({ marks: ['{not json', JSON.stringify(LIST)] }).rules());
}());

// --- nothing at all: Save-Data, no browser support, a frame, the sandboxed stage, no report address
(function () {
    const marks = [JSON.stringify(LIST)];
    check('saveData: none', [0, undefined], [page({ marks: marks, saveData: true }).inserted.length, page({ marks: marks, saveData: true }).st.prerender]);
    check('supports false: none', 0, page({ marks: marks, supports: false }).inserted.length);
    check('no supports function: none', 0, page({ marks: marks, supports: 'none' }).inserted.length);
    check('in a frame: none', 0, page({ marks: marks, frame: true }).inserted.length);
    check('sandboxed frame: none', 0, page({ marks: marks, sandboxed: true }).inserted.length);
    check('no report address: none', 0, page({ marks: marks, report: null }).inserted.length);
    check('report address on another origin: none', 0, page({ marks: marks, report: 'https://other.test/admin/rustpack/report/index/' }).inserted.length);
    check('report address without an admin prefix: none', 0, page({ marks: marks, report: ORIGIN + '/rustpack/report/index/' }).inserted.length);
    check('report address of another shape: none', 0, page({ marks: marks, report: ORIGIN + '/admin/other/index/' }).inserted.length);
    check('none of these is an error', null, page({ marks: marks, saveData: true }).st.msg);
}());

// --- the document is still being parsed: the marks are read when it is parsed
(function () {
    const p = page({ marks: [JSON.stringify(LIST)], readyState: 'loading' });
    check('loading: nothing yet', 0, p.inserted.length);
    p.fire('DOMContentLoaded');
    check('loading: inserted when parsed', [BACK, HOVER], p.rules());
}());

// --- this page is itself a hidden prerender: nothing until it is shown, then once
(function () {
    const p = page({ marks: [JSON.stringify(LIST)], readyState: 'loading', prerendering: true });
    p.fire('DOMContentLoaded');
    check('hidden prerender: nothing inserted while hidden', 0, p.inserted.length);
    p.activate();
    check('hidden prerender: inserted when shown', [BACK, HOVER], p.rules());
    p.fire('prerenderingchange');
    check('hidden prerender: inserted once', 1, p.inserted.length);
}());
(function () {
    const p = page({ prerendering: true });
    check('hidden prerender, parsed document: nothing while hidden', 0, p.inserted.length);
    p.activate();
    check('hidden prerender, parsed document: inserted when shown', [HOVER], p.rules());
}());

// --- the page's script nonce is copied
(function () {
    const p = page({ marks: [JSON.stringify(LIST)], nonce: 'n0nce' });
    check('nonce copied', 'n0nce', p.inserted[0].nonce);
}());

// --- an exception inside: nothing inserted, the message is kept, nothing escapes
(function () {
    const p = page({ marks: [JSON.stringify(LIST)], throwing: true });
    check('exception: nothing inserted', 0, p.inserted.length);
    check('exception: message kept', 'document not readable', p.st.msg);
    check('exception: no state', undefined, p.st.prerender);
}());

// --- grid refresh: a page that was prepared and is shown now fetches its grids' rows once more
(function () {
    const calls = [];
    function provider(name, firstLoad, component) {
        return { name: name, component: component || PROVIDER, firstLoad: firstLoad, reload: function (o) { calls.push([name, o]); } };
    }
    const items = [
        provider('loaded', false), provider('still loading', true), provider('second loaded', false),
        provider('other component', false, 'Magento_Ui/js/form/provider'),
        { name: 'no reload function', component: PROVIDER, firstLoad: false },
        null
    ];
    const registry = { filter: function (fn) { return items.filter(fn); } };

    const p = page({ prerendering: true });
    check('grid refresh: nothing required while hidden', 0, p.requires.length);
    p.activate();
    check('grid refresh: the UI registry is required once when shown', [['uiRegistry']], p.requires.map(function (q) { return q.deps; }));
    p.requires[0].callback(registry);
    check('grid refresh: one reload per provider that has its rows, past the cache', [['loaded', { refresh: true }], ['second loaded', { refresh: true }]], calls);
    p.fire('prerenderingchange');
    check('grid refresh: once', 1, p.requires.length);
    check('grid refresh: no error', null, p.st.msg);

    const q = page({ prerendering: true });
    q.activate();
    q.requires[0].callback({ filter: function () { throw new Error('registry broken'); } });
    check('grid refresh: an exception is kept, nothing escapes', 'registry broken', q.st.msg);

    const plain = page({ prerendering: true, registry: false });
    plain.activate();
    check('page without a UI component (registry never loaded): nothing required, no error', [0, null], [plain.requires.length, plain.st.msg]);

    const never = page({ marks: [JSON.stringify(LIST)] });
    never.fire('prerenderingchange');
    check('never prerendered: no grid refresh', 0, never.requires.length);

    const off = page({ pr: false, prerendering: true });
    off.activate();
    check('switch off, prerendered by something else: no grid refresh', 0, off.requires.length);
}());

// --- grid rows are not prepared: no pointer listener, one block only
check('no pointer listener on the document', undefined, page({ marks: [JSON.stringify(LIST)] }).docListeners.mouseover);

console.log((checks - failures) + ' of ' + checks + ' checks passed');
process.exit(failures === 0 ? 0 : 1);
