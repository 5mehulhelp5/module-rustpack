// Behaviour of the pagebuilder_on_open edit: the edited Page Builder field module itself is run
// (from a built bundle or an edited source file) against a mock page: the field's element, the
// browser's IntersectionObserver, the stage's events. Nothing of the module is rewritten here.
// usage: node dev/pb-on-open-sim.js <file holding the edited Magento_PageBuilder/js/form/element/wysiwyg>
//        node dev/pb-on-open-sim.js --stock <the stock file>   (harness check: stock builds at load)
'use strict';
const fs = require('fs');
const stock = process.argv[2] === '--stock';
const file = process.argv[stock ? 3 : 2];
const ID = 'Magento_PageBuilder/js/form/element/wysiwyg';
const END = 'destroy:function(){this.pageBuilder&&this.pageBuilder.destroy();this._super();}});});';
let src = fs.readFileSync(file, 'utf8');
if (!src.startsWith('define([')) {
  const a = src.indexOf('define("' + ID + '",'), b = src.indexOf(END, a);
  if (a < 0 || b < 0) throw new Error('module not found in ' + file);
  src = src.slice(a, b + END.length);
}
const obs = v => { const subs = []; const f = function (x) { if (!arguments.length) return v; v = x; subs.slice().forEach(s => s(x)); }; f.subs = subs;
  f.subscribe = s => { subs.push(s); return { dispose: () => { const i = subs.indexOf(s); if (i >= 0) subs.splice(i, 1); } }; }; return f; };
const tick = () => new Promise(r => setTimeout(r, 15));

// One page: the module's dependencies and the browser objects the edit may use.
// io: 'ok' | 'absent' | 'throws' | 'observe-throws'; async: 'ok' | 'throws'
function page(opt) {
  const P = { builds: 0, toggles: 0, observers: [], roots: new Map(), handlers: {}, proto: null };
  const events = { on: (n, f) => { (P.handlers[n] = P.handlers[n] || []).push(f); }, trigger: (n, a) => { if (/:toggleFullscreen$/.test(n)) P.toggles++; (P.handlers[n] || []).forEach(f => f(a)); } };
  const $ = () => ({ parent: () => [{}], parents: () => [] });
  $.Deferred = () => ({ resolve() {} });
  $.when = () => ({ done() {} });
  $.async = (data, fn) => {
    if (data.selector) return; // the stage's own node, stock
    if (opt.async === 'throws') throw new Error('async');
    let r = P.roots.get(data.component); if (!r) P.roots.set(data.component, r = { fns: [], nodes: [] });
    r.fns.push(fn); r.nodes.forEach(n => fn(n));
  };
  const _ = { delay: () => {}, defer: () => {} };
  function PageBuilder() { this.id = 'pb' + (++P.builds); this.config = {}; this.isFullScreen = () => false; this.destroy = () => {}; }
  const base = {
    initialize() { this.initObservable(); return this; },
    initObservable() { return this; },
    observe(names) { names.split(' ').forEach(n => { this[n] = obs(this[n]); }); return this; },
    destroy() {}
  };
  const Wysiwyg = { extend(proto) {
    P.proto = proto;
    function C(cfg) { Object.assign(this, JSON.parse(JSON.stringify(proto.defaults)), cfg); this.initialize(); }
    C.prototype = Object.create(base);
    Object.keys(proto).forEach(k => {
      if (typeof proto[k] !== 'function') return;
      C.prototype[k] = function () { const was = this._super; this._super = (base[k] || function () {}).bind(this); try { return proto[k].apply(this, arguments); } finally { this._super = was; } };
    });
    return C;
  } };
  class IO {
    constructor(cb, o) { if (opt.io === 'throws') throw new Error('io'); this.cb = cb; this.opts = o; this.nodes = []; this.live = true; P.observers.push(this); }
    observe(n) { if (opt.io === 'observe-throws') throw new Error('observe'); this.nodes.push(n); }
    disconnect() { this.live = false; this.nodes = []; }
  }
  const sandbox = { IntersectionObserver: opt.io === 'absent' ? undefined : IO, setTimeout, clearTimeout };
  let made;
  const define = (a, b, c) => { const f = typeof a === 'string' ? c : b; made = f($, _, Wysiwyg, s => s, events, { disableNode() {} }, PageBuilder, () => {}); };
  new Function('define', 'window', ...Object.keys(sandbox), src)(define, sandbox, ...Object.values(sandbox));
  P.field = cfgData => new made({ name: 'f.f.content.desc', ns: 'f', parentName: 'f.f.content', initialValue: '<p>x</p>', wysiwygConfigData: cfgData,
    source: { d: {}, get(k) { return this.d[k]; }, set(k, v) { this.d[k] = v; } } });
  P.draw = c => { const n = { nodeType: 1 }; let r = P.roots.get(c); if (!r) P.roots.set(c, r = { fns: [], nodes: [] }); r.nodes.push(n); r.fns.forEach(f => f(n)); return n; };
  // what the browser reports for the watched nodes: near = within the observer's margin
  P.report = near => P.observers.filter(o => o.live && o.nodes.length).forEach(o => o.cb(o.nodes.map(n => ({ target: n, isIntersecting: near }))));
  P.ready = c => events.trigger('stage:' + c.pageBuilder.id + ':readyAfter');
  P.edit = c => c.pageBuilderEditButtonClick(c, { currentTarget: {} });
  return P;
}
const PREVIEW = { pagebuilder_button: true, pagebuilder_content_snapshot: true };

(async () => {
  const out = [];
  const say = (what, ok) => out.push([what, !!ok]);
  let p, c;

  if (stock) {
    p = page({ io: 'ok', async: 'ok' }); c = p.field(PREVIEW);
    say('stock: built at load, loading', p.builds === 1 && c.loading() === true && p.observers.length === 0);
    p.edit(c); say('stock: Edit opens at once', p.toggles === 1);
    console.log(JSON.stringify(out)); process.exit(out.every(x => x[1]) ? 0 : 1);
  }

  p = page({ io: 'ok', async: 'ok' }); c = p.field(PREVIEW); await tick();
  say('element absent (section never opened): not built, not loading', p.builds === 0 && !c.loading() && !c.isComponentInitialized());
  say('one observer on the viewport, one screen above and below', p.observers.length === 1 && p.observers[0].opts.rootMargin === '100% 0px 100% 0px' && !p.observers[0].opts.root);
  p.draw(c); p.report(false); await tick();
  say('element drawn far away: watched, not built', p.builds === 0 && p.observers[0].nodes.length === 1);
  p.report(true); await tick();
  say('seen: built once, watching ended', p.builds === 1 && c.loading() === true && !p.observers[0].live);
  p.observers[0].cb([{ isIntersecting: true }]); p.draw(c); p.report(true); await tick();
  say('seen again, drawn again: still once', p.builds === 1 && p.observers.length === 1);
  p.edit(c); p.edit(c); await tick();
  say('Edit while the stage is loading: waits', p.toggles === 0 && p.builds === 1);
  p.ready(c); say('stage ready: not opened inside the ready event', p.toggles === 0); await tick();
  say('then opens once', p.toggles === 1 && c.loading() === false && c.loading.subs.length === 0);
  p.edit(c); say('Edit on a ready stage: opens at once', p.toggles === 2 && p.builds === 1);

  p = page({ io: 'ok', async: 'ok' }); c = p.field(PREVIEW); p.draw(c); p.report(false); await tick();
  p.edit(c);
  say('Edit before seen: built once, open waits for the stage', p.builds === 1 && p.toggles === 0);
  p.report(true); p.ready(c); await tick();
  say('then opens once, seen later builds nothing', p.builds === 1 && p.toggles === 1);

  p = page({ io: 'ok', async: 'ok' }); c = p.field(PREVIEW); p.draw(c); p.report(true); await tick();
  say('element on screen at load: built on the first report', p.builds === 1);

  p = page({ io: 'ok', async: 'ok' }); c = p.field({ pagebuilder_button: false, pagebuilder_content_snapshot: false });
  say('no button, no preview: also waits to be seen', p.builds === 0 && p.observers.length === 1);
  p.draw(c); p.report(true); say('and is built when seen', p.builds === 1);

  p = page({ io: 'ok', async: 'ok' }); c = p.field({ pagebuilder_button: true, pagebuilder_content_snapshot: false }); p.draw(c); await tick();
  say('button only (stock builds nothing at load): no observer', p.builds === 0 && p.observers.length === 0 && p.roots.get(c).fns.length === 0);
  p.edit(c); say('button only: Edit builds and opens at once, as stock', p.builds === 1 && p.toggles === 1);

  for (const [name, o] of [['no IntersectionObserver', { io: 'absent', async: 'ok' }], ['IntersectionObserver throws', { io: 'throws', async: 'ok' }], ['$.async throws', { io: 'ok', async: 'throws' }]]) {
    p = page(o); c = p.field(PREVIEW);
    say(name + ': built at load as stock', p.builds === 1 && c.loading() === true);
    p.edit(c); say(name + ': Edit opens at once as stock', p.toggles === 1 && p.builds === 1);
  }
  p = page({ io: 'observe-throws', async: 'ok' }); c = p.field(PREVIEW);
  say('observe throws: nothing built before the element exists', p.builds === 0);
  p.draw(c); say('observe throws: built at once', p.builds === 1);

  p = page({ io: 'ok', async: 'ok' }); c = p.field(PREVIEW); p.draw(c);
  p.observers[0].cb(null); say('a report the code cannot read: built at once', p.builds === 1);

  p = page({ io: 'ok', async: 'ok' }); c = p.field(PREVIEW); p.draw(c); p.report(true); c.loading.subscribe = () => { throw new Error('subscribe'); };
  p.edit(c); say('the wait cannot be set up: Edit opens at once as stock', p.toggles === 1);

  say('no method added for validate, save or submit', !Object.keys(p.proto).some(k => /validate|save|submit/i.test(k)));
  say('methods are the stock ones', Object.keys(p.proto).join() === 'defaults,initialize,initObservable,pageBuilderEditButtonClick,initPageBuilder,disableDomObserver,toggleFocusableElements,determineIfWithinModal,onOverlayKeyDown,toggleFullScreen,initPageBuilderListeners,destroy');

  out.forEach(x => console.log((x[1] ? 'ok   ' : 'FAIL ') + x[0]));
  console.log(out.filter(x => x[1]).length + ' of ' + out.length + ' passed');
  process.exit(out.every(x => x[1]) ? 0 : 1);
})();
