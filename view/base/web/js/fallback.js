/**
 * Storeframe_Rustpack browser fallback. A plain head script placed directly after require.js, one per
 * page (the Page Builder stage iframe is its own page and gets its own copy). Admin and storefront.
 *
 * A bundle's ids load as single files again when:
 *  - 404: the bundle fails to load (its scripterror is swallowed);
 *  - a:   the bundle loaded but delivered fewer named defines than it lists;
 *  - b:   ids fetched through the bundle still have no code after 1,500 ms without a break while
 *         no RequireJS script is pending. A single file counts as pending for up to 8 s from its
 *         own request, so one that hangs blocks it no longer. A bundle whose request neither
 *         loaded nor failed counts as pending for up to 30 s (a slow or stalled line: giving up
 *         means fetching every id as its own file over that same line), so a bundle that never
 *         arrives recovers after 30 + 1.5 s. A bundle given up this way may still arrive and run
 *         later: its define() calls are then dropped, the page stays on the single files.
 * "No code yet" is `fetched && !inited`; a module that is inited but not defined only waits for its
 * dependencies (mixin targets, text! XHRs, domReady!) and is never touched.
 *  - f:   a script RequireJS did not load calls define() without a name; it is passed on under a
 *         private name and required once, so RequireJS cannot bind it to the next module that
 *         loads (nothing is unbundled; console line and events list only, never posted).
 * Every recovery is one event: console.warn, and in the admin a POST to the error counter
 * (admin session + form key). The Page Builder stage iframe is sandboxed (opaque origin, no
 * same-origin requests), so it hands its events to the parent page, which posts them.
 * Uses RequireJS 2.3.7 internals (context.registry, Module.fetch); the module only adds this file
 * when the served require.js matches the hash recorded at build time.
 * Templates in a bundle (text!…, rustpack 0.4.0 template pack) recover through the text plugin.
 * Browser guard (storefront; the page gets `g`): when other code on the page brings its own
 * `bundles` map or replaces the RequireJS loader, the bundles not yet started are given up and
 * their ids load as single files. Checked at start, after every require.config() call and once
 * more when the document is parsed. One console line; nothing of the other code is touched.
 * Paint first (switch rustpack/admin/paint_first): bundles start only after the page's first paint.
 * Prerender (switch rustpack/admin/prerender; the page gets `pr` only then). One Speculation Rules
 * block per page: the address the form's Back button goes to (written by the server as inert JSON
 * behind the button; used only when the page has exactly one), prepared at once, and same-origin
 * admin links, prepared on hover (the browser's own limit applies). Nothing with Save-Data, without
 * browser support, in a frame, or while this page itself is still a hidden prerender. The server
 * refuses what must not be prepared (empty 409). A page that was prepared earlier and is shown now
 * fetches its grids' rows once more; while hidden it sends no counter event.
 * Also: the idle prefetch of the next deploy's bundles (build flag idle_prefetch).
 */
(function () {
    'use strict';
    var d = window.__rustpack, r = window.requirejs;
    if (!d || !d.bundles || !r || !r.s || !r.s.contexts || !r.s.contexts._) {
        return;
    }
    var STALL_MS = 1500, PENDING_MS = 8000, BUNDLE_MS = 30000, TICK_MS = 250, MAX_POST_IDS = 400;
    var st = window.__rustpackFallback = { errors: 0, swallowed: 0, refetched: 0, restarted: 0, dropped: 0, msg: null, events: [] };
    var map = d.bundles, paths = d.paths || {}, bids = Object.keys(map);
    var done = {}, unbundled = {}, delivered = {}, nodes = {}, started = {}, settled = {}, since = {}, timer = null;
    var singles = {}, singleSeq = 0; // open single-file requests: seq -> request time
    var own = Object.prototype.hasOwnProperty;
    bids.forEach(function (bid) { delivered[bid] = {}; });

    function bundleOf(url) {
        for (var i = 0; i < bids.length; i++) {
            if (url.indexOf('/' + bids[i] + '.') >= 0) {
                return bids[i];
            }
        }
        return null;
    }

    function bundleWith(id) {
        for (var i = 0; i < bids.length; i++) {
            if (map[bids[i]].indexOf(id) >= 0) {
                return bids[i];
            }
        }
        return null;
    }

    function fail(e) {
        st.msg = String(e && e.message).slice(0, 160);
    }

    /** Code never arrived: fetched through this bundle, not inited, not defined, no error. */
    function waiting(context, id, bid) {
        var m = context.registry[id];
        return !!(m && m.fetched && !m.inited && !m.error && !own.call(context.defined, id)
            && m.map && bundleOf(String(m.map.url || '')) === bid);
    }

    /**
     * Re-point every id of the bundle to its own file (require.config cannot remove a bundles entry).
     * require.config also re-makes the module map of every module not yet inited, so the waiting ids
     * must be collected before this call. Ids in `keep` are left as they are (the browser guard:
     * ids that another bundles map lists stay with it).
     */
    function unbundle(bid, keep) {
        if (unbundled[bid]) {
            return;
        }
        unbundled[bid] = true;
        var p = {}, b = {}, plugin = [];
        map[bid].forEach(function (id) {
            if (keep && own.call(keep, id)) {
                return;
            }
            if (id.indexOf('!') >= 0) {
                // a template (text!…): a paths alias cannot point at a plugin resource; mapped to
                // the empty bundle name, RequireJS hands it back to the text plugin
                plugin.push(id);
                return;
            }
            p['__rpfb/' + id] = paths[id] || id;
            b['__rpfb/' + id] = [id];
        });
        if (plugin.length) {
            b[''] = plugin;
        }
        r.config({ paths: p, bundles: b });
    }

    /** Fetch a waiting id again as a single file (URL taken after unbundle()). */
    function refetch(context, id) {
        var m = context.registry[id];
        m.map.url = context.nameToUrl(id);
        m.fetched = false;
        m.fetch();
        st.refetched++;
    }

    /** Undefine and require again: used for the id whose script node was the bundle's. */
    function restart(context, id) {
        if (own.call(context.defined, id)) {
            return;
        }
        r.undef(id);
        context.makeRequire(null, { skipMap: true })([id]);
        st.restarted++;
    }

    var sandboxed = window.parent !== window && String(window.origin) === 'null';

    /** POST one event to the admin error counter with this page's admin session and form key. */
    function post(ctx, trigger, bid, ids) {
        if (document.prerendering) {
            // a page prepared ahead of the click posts nothing while hidden; shown, it posts its event then
            document.addEventListener('prerenderingchange', function () { post(ctx, trigger, bid, ids); }, { once: true });
            return;
        }
        var fk = window.FORM_KEY ? String(window.FORM_KEY) : '';
        if (!d.report || !ctx || !fk || typeof window.fetch !== 'function' || typeof window.URLSearchParams !== 'function') {
            return;
        }
        try {
            var body = new URLSearchParams();
            body.append('form_key', fk);
            body.append('ctx', ctx);
            body.append('bundle', bid);
            body.append('trigger', trigger);
            ids.slice(0, MAX_POST_IDS).forEach(function (id) { body.append('ids[]', id); });
            window.fetch(d.report + (d.report.indexOf('?') >= 0 ? '&' : '?') + 'isAjax=true', {
                method: 'POST', credentials: 'same-origin', body: body, keepalive: true,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).catch(function () { /* the console line stays */ });
        } catch (e) {
            fail(e);
        }
    }

    /** An event that needs no recovery: console line and events list only, never posted. */
    function note(trigger, bid, ids) {
        st.events.push({ t: Math.round(window.performance ? performance.now() : 0), trigger: trigger, bundle: bid, ids: ids.slice(0, 50), n: ids.length });
        try {
            window.console && console.warn && console.warn('rustpack fallback: ' + JSON.stringify({ trigger: trigger, bundle: bid, ids: ids }));
        } catch (e) { /* no console */ }
    }

    function report(trigger, bid, ids) {
        note(trigger, bid, ids);
        if (sandboxed) {
            try {
                window.parent.postMessage({ rustpackFallback: { ctx: d.ctx, trigger: trigger, bundle: bid, ids: ids.slice(0, MAX_POST_IDS) } }, '*');
            } catch (e) {
                fail(e);
            }
            return;
        }
        post(d.ctx, trigger, bid, ids);
    }

    // Events of this page's own iframes (the sandboxed Page Builder stage). The stage renders
    // editor-authored content, so a message is untrusted input that this page re-sends with its
    // admin session: accepted only from an iframe found in this DOM (identity, the origin is "null"),
    // with exactly the fixed keys, a known trigger, this page's context, a bundle and ids from this
    // page's own manifest copy; at most RELAY_MAX distinct events per page load, identical ones once.
    // Nothing from a message is written to the DOM or logged.
    var RELAY_MAX = 20, relayed = 0, relayedKeys = {}, ID_RE = /^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9_.-]+)*!)?[A-Za-z0-9_][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9_.-]+)*$/;
    var relayIds = d.relay || {};
    function allowedIds(bid) {
        return own.call(map, bid) ? map[bid] : (own.call(relayIds, bid) && Array.isArray(relayIds[bid]) ? relayIds[bid] : null);
    }
    function relayable(m) {
        if (!m || typeof m !== 'object' || Object.keys(m).sort().join(',') !== 'bundle,ctx,ids,trigger') {
            return false;
        }
        var ids = typeof m.bundle === 'string' ? allowedIds(m.bundle) : null;
        if (['a', 'b', '404'].indexOf(m.trigger) < 0 || m.ctx !== d.ctx || !ids
            || !Array.isArray(m.ids) || m.ids.length > MAX_POST_IDS) {
            return false;
        }
        return m.ids.every(function (id) {
            return typeof id === 'string' && ID_RE.test(id) && id.indexOf('..') < 0 && ids.indexOf(id) >= 0;
        });
    }
    if (!sandboxed && window.addEventListener) {
        window.addEventListener('message', function (e) {
            var m = e && e.data && typeof e.data === 'object' ? e.data.rustpackFallback : null;
            if (!m || !e.source || e.source === window) {
                return;
            }
            var frames = document.getElementsByTagName('iframe'), mine = false;
            for (var i = 0; i < frames.length && !mine; i++) {
                mine = frames[i].contentWindow === e.source;
            }
            if (!mine || !relayable(m) || relayed >= RELAY_MAX) {
                return;
            }
            var key = m.trigger + '|' + m.bundle + '|' + m.ids.slice().sort().join(',');
            if (relayedKeys[key]) {
                return;
            }
            relayedKeys[key] = true;
            relayed++;
            post(d.ctx, m.trigger, m.bundle, m.ids.slice());
        }, false);
    }

    /** 404: the bundle failed; restart the id that started the load, refetch the other waiting ids. */
    function recover404(context, bid, starter) {
        if (done[bid]) {
            return;
        }
        done[bid] = '404';
        st.errors++;
        var ids = [];
        try {
            ids = map[bid].filter(function (id) { return id !== starter && waiting(context, id, bid); });
            unbundle(bid);
            ids.forEach(function (id) { refetch(context, id); });
            if (starter && !own.call(context.defined, starter)) {
                restart(context, starter);
                ids.unshift(starter);
            }
        } catch (e) {
            fail(e);
        }
        report('404', bid, ids);
    }

    /** a: runs on the bundle node's load, before RequireJS's own listener (which would define a missing starter as empty). */
    function onBundleLoad(context, bid, starter) {
        if (done[bid]) {
            return;
        }
        var got = delivered[bid], missing = map[bid].filter(function (id) { return !got[id]; });
        if (!missing.length) {
            return;
        }
        done[bid] = 'a';
        st.errors++;
        try {
            var startOver = false;
            var stuck = missing.filter(function (id) { return waiting(context, id, bid); });
            unbundle(bid);
            stuck.forEach(function (id) {
                if (id === starter) {
                    startOver = true;
                } else {
                    refetch(context, id);
                }
            });
            if (startOver) {
                restart(context, starter);
            }
        } catch (e) {
            fail(e);
        }
        report('a', bid, missing);
    }

    /**
     * b: the bundle neither loaded nor failed; detach its node so a late load or error changes nothing.
     * The request itself cannot be cancelled (a script node that was started runs even when removed),
     * so the define wrapper below drops what a bundle marked 'b' still delivers.
     */
    function onStall(context, bid, ids) {
        if (done[bid]) {
            return;
        }
        done[bid] = 'b';
        st.errors++;
        try {
            var stuck = ids.filter(function (id) { return waiting(context, id, bid); }), n = nodes[bid];
            if (n && n.removeEventListener) {
                n.removeEventListener('load', context.onScriptLoad, false);
                n.removeEventListener('error', context.onScriptError, false);
            }
            unbundle(bid);
            stuck.forEach(function (id) { refetch(context, id); });
        } catch (e) {
            fail(e);
        }
        report('b', bid, ids);
    }

    // Which named defines each bundle actually delivered (the bundle's own script is document.currentScript;
    // its bundle is looked up once per script, not once per define). A bundle that arrives after the
    // stall watcher gave it up delivers nothing: its ids are single files by then, RequireJS's load
    // listener is off its node, and its defines would stay in RequireJS's queue until the next single
    // file's load, where the first require() made while they are taken in meets that file's own
    // anonymous define ("Mismatched anonymous define() module") and the page stops.
    // A define() without a name from a script RequireJS did not load (no data-requiremodule: a plain
    // <script> tag, inline code) is bound by RequireJS to whatever load finishes next, so that module
    // gets the other script's code and the page's components never start. Such a call is passed on
    // under a private name and that name is required once: nothing is bound to the wrong module and
    // the other script's factory runs, as it would without RequireJS. Its arguments are unchanged.
    var origDefine = window.define, lastScript = null, lastBid = null, foreignSeq = 0;
    if (typeof origDefine === 'function') {
        var trackedDefine = function (name) {
            var foreign = null;
            try {
                var cs = document.currentScript, bid = null;
                // only while RequireJS loads with its own loader (as installed here): a replaced
                // loader may add script nodes without data-requiremodule and complete them itself
                if (typeof name !== 'string' && cs && typeof cs.hasAttribute === 'function'
                    && !cs.hasAttribute('data-requiremodule') && typeof r === 'function'
                    && r.load === myLoad && r.s.contexts._.load === firstContextLoad) {
                    foreign = '__rpforeign/' + (++foreignSeq);
                    note('f', foreign, cs.src ? [String(cs.src).slice(0, 200)] : []);
                }
            } catch (e) {
                foreign = null;
                fail(e);
            }
            if (foreign) {
                var args = [foreign];
                for (var i = 0; i < arguments.length; i++) {
                    args.push(arguments[i]);
                }
                var result = origDefine.apply(this, args);
                // started on RequireJS's next tick, with whatever configuration is applied by then
                r([foreign]);
                return result;
            }
            try {
                cs = document.currentScript;
                bid = null;
                if (cs) {
                    if (cs !== lastScript) {
                        lastScript = cs;
                        lastBid = cs.src ? bundleOf(cs.src) : null;
                    }
                    bid = lastBid;
                }
                if (bid && done[bid] === 'b') {
                    st.dropped++;
                    return undefined;
                }
                if (bid && typeof name === 'string') {
                    delivered[bid][name] = true;
                }
            } catch (e) {
                fail(e);
            }
            return origDefine.apply(this, arguments);
        };
        for (var k in origDefine) {
            if (own.call(origDefine, k)) {
                trackedDefine[k] = origDefine[k];
            }
        }
        window.define = trackedDefine;
    }

    // Bundle nodes: our load listener goes on before RequireJS adds its own (req.load calls createNode first).
    var origCreate = r.createNode;
    r.createNode = function (config, moduleName, url) {
        var node = origCreate.apply(this, arguments), bid = bundleOf(String(url || ''));
        if (bid && node && node.addEventListener) {
            node.addEventListener('load', function () {
                var c = r.s.contexts[node.getAttribute('data-requirecontext') || '_'];
                if (c) {
                    onBundleLoad(c, bid, moduleName);
                }
            }, false);
        }
        return node;
    };

    // Paint first (switch rustpack/admin/paint_first; the page gets d.pf only then). A bundle that
    // is already in the HTTP cache or preloaded would otherwise run before the browser has shown
    // the page's own server-rendered content. So a bundle's script node is created only after the
    // first contentful paint; the download itself is not held (preload links). One rule for every
    // page, no page names. Not held: in a frame (a hidden helper frame never paints), when the browser
    // cannot report paints, when the tab is hidden (nothing is painted there), and after HOLD_MS
    // from the first held bundle (failsafe for a page that paints nothing by itself). Single files are never held. RequireJS
    // ignores what load() returns, and a held bundle has not started for the stall watcher.
    var HOLD_MS = 1000, held = [], shown = !d.pf;
    function show(why) {
        if (shown) {
            return;
        }
        shown = true;
        st.paint = why;
        var q = held;
        held = [];
        q.forEach(function (go) {
            try {
                go();
            } catch (e) {
                fail(e);
            }
        });
    }
    if (!shown) {
        try {
            var PO = window.PerformanceObserver, types = PO && PO.supportedEntryTypes;
            if (window.top !== window) {
                show('frame');
            } else if (document.visibilityState === 'hidden' || typeof PO !== 'function' || !types || types.indexOf('paint') < 0) {
                show('not held');
            } else {
                var po = new PO(function (list) {
                    if (list.getEntriesByName('first-contentful-paint').length) {
                        po.disconnect();
                        show('painted');
                    }
                });
                po.observe({ type: 'paint', buffered: true });
                document.addEventListener('visibilitychange', function () {
                    if (document.visibilityState === 'hidden') {
                        show('hidden');
                    }
                }, false);
            }
        } catch (e) {
            fail(e);
            show('not held');
        }
    }

    var origLoad = r.load;
    function load(self, context, moduleName, url) {
        var node = origLoad.call(self, context, moduleName, url), bid = bundleOf(url || '');
        if (node && node.addEventListener) {
            if (bid) {
                nodes[bid] = node;
                started[bid] = started[bid] || Date.now();
                var landed = function () { settled[bid] = true; };
                node.addEventListener('load', landed, false);
                node.addEventListener('error', landed, false);
                node.addEventListener('error', function () { recover404(context, bid, moduleName); }, false);
                watch();
            } else {
                var seq = ++singleSeq, settle = function () { delete singles[seq]; };
                singles[seq] = Date.now();
                node.addEventListener('load', settle, false);
                node.addEventListener('error', settle, false);
            }
        }
        return node;
    }
    r.load = function (context, moduleName, url) {
        var self = this;
        if (!shown && bundleOf(url || '')) {
            if (!held.length) {
                window.setTimeout(function () { show('timeout'); }, HOLD_MS);
            }
            held.push(function () { load(self, context, moduleName, url); });
            return undefined;
        }
        return load(self, context, moduleName, url);
    };

    var prev = r.onError;
    r.onError = function (e) {
        var id = e && e.requireType === 'scripterror' && e.requireModules && e.requireModules[0];
        var ev = e && e.originalError, n = ev && (ev.currentTarget || ev.target);
        var bid = id && (n && n.src ? bundleOf(String(n.src)) : bundleWith(id));
        if (bid) {
            st.swallowed++;
            recover404(r.s.contexts._, bid, id);
            return;
        }
        return prev.apply(this, arguments);
    };

    // Browser guard (the page gets d.g on the storefront). Other code on the page may load scripts
    // its own way: a `bundles` map of its own, or a replaced loader (require.load, or the context's
    // load). The server cannot see what an external script does, and a page from a cache never
    // reaches the server, so this is checked here: now (this script runs before requirejs-config.js),
    // after every require.config() call, and once more when the document is parsed. No names:
    // "not ours" is any bundles key rustpack did not write, and any loader that is not the one
    // this script installed. On the first detection every bundle that has not started is given up
    // (its ids load as single files; ids the other map lists are left to it), one console line is
    // written, and nothing of the other code is changed. A bundle already loading is left to finish.
    var guardOn = !!d.g, guarded = false, inGuard = false, myLoad = r.load, contextLoad = null;
    var firstContextLoad = r.s.contexts._.load;
    function guardCheck(when) {
        if (!guardOn || guarded || inGuard) {
            return;
        }
        var c = r.s.contexts._, all = (c && c.config && c.config.bundles) || {}, foreign = [], why = null;
        for (var key in all) {
            if (own.call(all, key) && !own.call(map, key) && key !== '' && key.indexOf('__rpfb/') !== 0) {
                foreign.push(key);
            }
        }
        if (foreign.length) {
            why = 'bundles';
        } else if (r.load !== myLoad || (c && c.load !== contextLoad)) {
            why = 'loader';
        }
        if (!why) {
            return;
        }
        guarded = true;
        inGuard = true;
        var keep = {}, given = [];
        try {
            foreign.forEach(function (k) {
                (Array.isArray(all[k]) ? all[k] : []).forEach(function (id) { keep[id] = true; });
            });
            bids.forEach(function (bid) {
                if (!started[bid] && !done[bid] && !unbundled[bid]) {
                    unbundle(bid, keep);
                    given.push(bid);
                }
            });
        } catch (e) {
            fail(e);
        }
        inGuard = false;
        st.guard = { why: why, when: when, bundles: given, foreign: foreign.slice(0, 20) };
        try {
            window.console && console.warn && console.warn('rustpack guard: ' + JSON.stringify(st.guard));
        } catch (e) { /* no console */ }
    }
    if (guardOn) {
        try {
            contextLoad = r.s.contexts._.load;
            var origConfig = r.config;
            r.config = function () {
                var out = origConfig.apply(this, arguments);
                try {
                    guardCheck('config');
                } catch (e) {
                    fail(e);
                }
                return out;
            };
            guardCheck('start');
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () { guardCheck('ready'); }, false);
            } else {
                window.setTimeout(function () { guardCheck('ready'); }, 0);
            }
        } catch (e) {
            fail(e);
        }
    }

    // b: stall watcher, per page (this window's RequireJS). Runs only while a bundle is loading or
    // ids still wait on one; each bundle has its own 1.5 s clock. A bundle request still in flight
    // holds the clock for BUNDLE_MS, a single file for PENDING_MS.
    function tick() {
        var context = r.s.contexts._, now = Date.now(), active = false, quiet = true;
        for (var seq in singles) {
            if (own.call(singles, seq)) {
                if (now - singles[seq] < PENDING_MS) {
                    quiet = false;
                } else {
                    delete singles[seq];
                }
            }
        }
        bids.forEach(function (bid) {
            if (started[bid] && !settled[bid] && !done[bid]) {
                active = true;
                if (now - started[bid] < BUNDLE_MS) {
                    quiet = false;
                }
            }
        });
        bids.forEach(function (bid) {
            var w = started[bid] && !done[bid] ? map[bid].filter(function (id) { return waiting(context, id, bid); }) : [];
            if (!w.length) {
                delete since[bid];
                return;
            }
            active = true;
            if (!quiet) {
                delete since[bid];
            } else if (!own.call(since, bid)) {
                since[bid] = now;
            } else if (now - since[bid] >= STALL_MS) {
                delete since[bid];
                onStall(context, bid, w);
            }
        });
        if (!active) {
            window.clearInterval(timer);
            timer = null;
        }
    }
    function watch() {
        if (timer === null) {
            timer = window.setInterval(tick, TICK_MS);
        }
    }

    // Idle prefetch (build flag idle_prefetch; the page gets d.v and d.h only then). When the tab is
    // idle, read this context's small per-deploy index file (bundle names only, never the manifest),
    // bypassing the HTTP cache because its name stays the same. When the deploy version differs,
    // fetch the new core and the bundles of this page's own manifest keys at low priority, under
    // the new deploy's static URL, so the next page load finds them in the HTTP cache. Nothing is
    // executed, no script node is created (the recovery above never sees these requests) and
    // nothing is reported. Top window only; not on Save-Data.
    var FIRST_MS = 30000, EVERY_MS = 900000, MIN_GAP_MS = 300000, NAME_RE = /^[A-Za-z0-9_][A-Za-z0-9_.-]*$/;
    var lastCheck = 0, prefetched = {};
    function prefetchCheck() {
        var c = r.s.contexts._, base = String((c && c.config && c.config.baseUrl) || ''), ver = /\/version\d+\//;
        if (!ver.test(base) || document.visibilityState === 'hidden' || Date.now() - lastCheck < MIN_GAP_MS) {
            return;
        }
        lastCheck = Date.now();
        window.fetch(base + 'rustpack/index.json', { cache: 'no-store', credentials: 'same-origin', priority: 'low' })
            .then(function (q) { return q.ok ? q.json() : null; })
            .then(function (x) {
                var v = x && x.format === 1 && typeof x.deployed_version === 'string' ? x.deployed_version : '';
                if (!/^\d+$/.test(v) || v === String(d.v) || prefetched[v] || !x.handles || typeof x.handles !== 'object') {
                    return;
                }
                prefetched[v] = true;
                var names = [x.core].concat(d.h.map(function (h) { return own.call(x.handles, h) ? x.handles[h] : null; }));
                var next = base.replace(ver, '/version' + v + '/'), chain = Promise.resolve();
                names.forEach(function (n) {
                    if (typeof n !== 'string' || !NAME_RE.test(n) || n.indexOf('..') >= 0) {
                        return;
                    }
                    var u = String(c.nameToUrl('rustpack/' + n));
                    if (u.indexOf(base) !== 0) {
                        return;
                    }
                    chain = chain.then(function () {
                        return window.fetch(next + u.slice(base.length), { credentials: 'same-origin', priority: 'low' })
                            .then(function (q) { return q.arrayBuffer(); });
                    }).catch(function () { /* the next page loads it itself */ });
                });
            })
            .catch(function () { /* no index (older build or network): nothing to do */ });
    }
    function prefetchSoon() {
        var go = function () {
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(prefetchCheck, { timeout: 10000 });
            } else {
                prefetchCheck();
            }
        };
        window.setTimeout(go, FIRST_MS);
        window.setInterval(go, EVERY_MS);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') {
                go();
            }
        }, false);
    }
    if (d.v && Array.isArray(d.h) && window.top === window && typeof window.fetch === 'function' && typeof window.Promise === 'function'
        && !(navigator.connection && navigator.connection.saveData)) {
        try {
            if (document.readyState === 'complete') {
                prefetchSoon();
            } else {
                window.addEventListener('load', prefetchSoon, false);
            }
        } catch (e) {
            fail(e);
        }
    }

    // Prerender (switch rustpack/admin/prerender; the page gets d.pr only then). One Speculation
    // Rules block per page: the address the form's Back button goes to (written by the server as
    // inert JSON behind the button; used only when the page has exactly one), prepared at once,
    // and same-origin admin links, prepared on hover (the browser's own limit applies). Nothing
    // with Save-Data, without browser support, in a frame, or while this page itself is still a
    // hidden prerender. The server refuses what must not be prepared (empty 409). A link that
    // opens elsewhere (target other than _self) is left out; target="_self" is a normal link.
    var GRID_PROVIDER = 'Magento_Ui/js/grid/provider', wasPrerendered = document.prerendering === true;
    function whenShown(fn) {
        if (document.prerendering) {
            document.addEventListener('prerenderingchange', fn, { once: true });
        } else {
            fn();
        }
    }
    function speculate() {
        var conn = window.navigator && window.navigator.connection, S = window.HTMLScriptElement;
        if ((conn && conn.saveData) || !S || typeof S.supports !== 'function' || !S.supports('speculationrules')) {
            return;
        }
        var rep = new window.URL(d.report, window.location.href), cut = rep.pathname.indexOf('/rustpack/report/');
        var prefix = cut > 0 ? rep.pathname.slice(0, cut) : '';
        if (rep.origin !== window.location.origin || !/^(?:\/[A-Za-z0-9_-]+)+$/.test(prefix)) {
            return;
        }
        var rules = [{ source: 'document', eagerness: 'moderate', where: { and: [
            { href_matches: prefix + '/*' },
            { not: { selector_matches: '[href^="#"], [target]:not([target="_self" i]), [download], [onclick], [data-post]' } }
        ] } }];
        var urls = [], marks = document.querySelectorAll('script[data-rustpack="back"]');
        for (var i = 0; i < marks.length; i++) {
            try {
                var b = new window.URL(JSON.parse(marks[i].textContent), window.location.href);
                if (b.origin === window.location.origin && b.pathname.indexOf(prefix + '/') === 0
                    && b.href !== window.location.href && urls.indexOf(b.href) < 0) {
                    urls.push(b.href);
                }
            } catch (e) { /* not an address: no prediction from this mark */ }
        }
        if (urls.length === 1) {
            rules.unshift({ source: 'list', urls: urls, eagerness: 'immediate' });
        }
        var s = document.createElement('script'), n = document.querySelector('script[nonce]');
        s.type = 'speculationrules';
        if (n && n.nonce) {
            s.nonce = n.nonce;
        }
        s.textContent = JSON.stringify({ prerender: rules });
        document.head.appendChild(s);
        st.prerender = urls.length === 1 ? 'back' : 'hover';
    }
    // A page that was prepared earlier and is shown now: its grids fetch their rows once more.
    function refreshGrids() {
        if (!r.defined('uiRegistry')) {
            return; // no UI component on this page: nothing to refresh, and no module is loaded for it
        }
        r(['uiRegistry'], function (registry) {
            try {
                registry.filter(function (item) {
                    return item && item.component === GRID_PROVIDER && typeof item.reload === 'function';
                }).forEach(function (p) {
                    if (p.firstLoad === false) {
                        p.reload({ refresh: true });
                    }
                });
            } catch (e) {
                fail(e);
            }
        });
    }
    function prerender() {
        var go = function () { whenShown(function () { try { speculate(); } catch (e) { fail(e); } }); };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', go, false);
        } else {
            go();
        }
        if (wasPrerendered) {
            document.addEventListener('prerenderingchange', function () { try { refreshGrids(); } catch (e) { fail(e); } }, { once: true });
        }
    }
    if (d.pr && d.report && !sandboxed && window.top === window) {
        try {
            prerender();
        } catch (e) {
            fail(e);
        }
    }
}());
