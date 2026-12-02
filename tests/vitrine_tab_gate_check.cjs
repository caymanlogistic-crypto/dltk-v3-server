const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = name => fs.readFileSync(path.join(__dirname, '../app/local-admin/public/assets', name), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
const key = 'a'.repeat(64);

function lockManager() {
  const held = new Set();
  return {
    held,
    async request(name, options, callback) {
      assert.equal(options.ifAvailable, true);
      assert.equal(options.mode, 'exclusive');
      if (held.has(name)) return callback(null);
      held.add(name);
      try { return await callback({name}); }
      finally { held.delete(name); }
    }
  };
}

function events(target = {}) {
  const listeners = new Map();
  target.addEventListener = (name, callback) => {
    if (!listeners.has(name)) listeners.set(name, []);
    listeners.get(name).push(callback);
  };
  target.emit = (name, data) => {
    for (const callback of listeners.get(name) || []) {
      callback(data);
      if (data?.stopped) break;
    }
  };
  target.dispatchEvent = event => target.emit(event.type, event);
  return target;
}

function page(locks, settings = {}) {
  const shell = {hidden:true, inert:true, hasAttribute: () => Boolean(settings.embedded)};
  const heading = {};
  const retry = events();
  const skip = {hidden:true};
  const description = {};
  const message = {hidden:true, querySelector: name => name.includes('retry') ? retry : description};
  const startup = {content:{querySelectorAll:() => [
    {dataset:{src:'/assets/editor.js'}}, {dataset:{src:'/assets/workspace-live.js'}}
  ]}};
  const state = {loaded:[], marks:[], requests:0, reloads:0, status:204, stopped:0, removed:0, closed:0};
  const panel = {hidden:false, inert:false};
  const dialog = {remove: () => { state.removed++; }};
  const popover = {matches: () => true, hidePopover: () => { state.closed++; }};
  const document = events({
    body:{children:[shell, message, panel]},
    querySelectorAll: selector => settings.externalUI ? (selector==='dialog[open]' ? [dialog] : [popover]) : [],
    querySelector(selector) {
      const meta = {
        'meta[name="vitrine-tab-key"]': settings.key ?? key,
        'meta[name="csrf-token"]': settings.csrf ?? 'csrf',
        'meta[name="app-base-path"]': '/dltk-v3'
      };
      if (Object.hasOwn(meta, selector)) return {content:meta[selector]};
      return {
        '[data-vitrine-tab-workspace]': shell,
        '[data-vitrine-tab-skip]': settings.legacy ? null : skip,
        '[data-vitrine-tab-message]': message
      }[selector];
    },
    getElementById: name => name === 'vitrine-tab-message-title' ? heading : startup,
    createElement: () => ({}),
    head: {append(script) {
      assert.equal(script.async, false);
      state.loaded.push(script.src);
      if (!settings.pendingAssets && script.src !== settings.pendingAsset) {
        queueMicrotask(script.src === settings.failedAsset ? script.onerror : script.onload);
      }
    }}
  });
  let sessionListener;
  const window = events({isSecureContext:!settings.insecure,
    frameElement:settings.frame ? {closest:() => settings.realFrame ? {} : null} : null});
  window.parent = settings.frame || window;
  if (settings.initialLive) window.WorkspaceLive = {stop:() => state.stopped++};
  const context = {
    window, document, navigator:{locks}, URL,
    location:{href:settings.legacy ? 'https://example.test/dltk-v3/workspace?section=catalogs'
      : 'https://example.test/dltk-v3/vitrine?table=vyvoz&q=SYNTH',
    reload:() => state.reloads++, replace:url => { state.replacement = url.toString(); }},
    performance:{mark(name) {
      if (settings.failedStart) throw new Error('startup failed');
      state.marks.push(name);
    }},
    fetch(url, options) {
      assert.equal(url, '/dltk-v3/api/vitrine/tab-session');
      assert.equal(options.headers['X-CSRF-Token'], settings.csrf ?? 'csrf');
      state.requests++;
      return settings.pendingSession || Promise.resolve({status:state.status});
    },
    BroadcastChannel:class {
      addEventListener(name, callback) { sessionListener = callback; }
      close() {}
    }
  };
  vm.runInNewContext(assets('vitrine-tab-gate.js'), context);
  return {state, window, shell, heading, retry, message, skip, panel,
    receiveSessionChange:() => sessionListener()};
}

function live(settings = {}) {
  const state = {active:true, tickets:0, sockets:0};
  const parent = {};
  const window = events({parent, DltkPaths:{path: path => path}, VitrineTabGate:{
    active: () => state.active, usesParentLive: () => Boolean(settings.embedded)
  }});
  const document = events({querySelector: () => ({content:'csrf'}),
    querySelectorAll: () => [], documentElement:{dataset:{}}});
  parent.WorkspaceLive = {cursor:123, subscribe(fn) {
    state.relay = fn;
    return () => { state.relay = null; };
  }};
  const context = {
    window, document, setInterval: () => 1, setTimeout: () => 1,
    clearInterval() {}, clearTimeout() {},
    CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } },
    WebSocket: class { static OPEN = 1; static CONNECTING = 0; constructor() { state.sockets++; } },
    fetch: async path => {
      assert.equal(path, '/api/workspace/ws-ticket');
      state.tickets++;
      return {ok:true, json: () => settings.pendingTicket};
    }
  };
  vm.runInNewContext(assets('workspace-live.js'), context);
  return {state, window};
}

async function check() {
  const locks = lockManager();
  const primary = page(locks);
  const duplicate = page(locks);
  const otherAccount = page(locks, {key:'b'.repeat(64)});
  await flush();
  assert.deepEqual(primary.state.loaded, ['/assets/editor.js', '/assets/workspace-live.js']);
  assert.deepEqual(primary.state.marks, ['vitrine-tab-acquired', 'vitrine-tab-ready']);
  assert.equal(primary.shell.inert, false);
  assert.match(duplicate.heading.textContent, /другой вкладке/);
  assert.deepEqual([duplicate.shell.hidden, duplicate.state.loaded.length, duplicate.state.requests], [true,0,0]);
  assert.equal(otherAccount.shell.inert, false);

  const embedded = page(locks, {frame:primary.window, realFrame:true, embedded:true});
  const detached = page(locks, {embedded:true});
  const foreignFrame = page(locks, {frame:primary.window, realFrame:false, embedded:true});
  const changedFrame = page(locks, {frame:primary.window, realFrame:true, embedded:true, csrf:'another'});
  await flush();
  assert.equal(embedded.window.VitrineTabGate.usesParentLive(), true);
  assert.equal(embedded.shell.inert, false);
  assert.equal(embedded.state.requests, 0);
  for (const inactive of [detached, foreignFrame, changedFrame]) assert.equal(inactive.state.loaded.length, 0);

  let stopped = 0;
  primary.window.WorkspaceLive = {stop:() => stopped++};
  primary.window.emit('pagehide');
  await flush();
  assert.equal(stopped, 1);
  assert.equal(embedded.window.VitrineTabGate.active(), false);
  assert.equal(duplicate.state.loaded.length, 0);
  duplicate.retry.emit('click');
  assert.equal(duplicate.state.reloads, 1);
  primary.window.emit('pageshow', {persisted:true});
  assert.equal(primary.state.reloads, 1);
  assert.equal(primary.shell.hidden, true);

  const renewed = page(locks, {externalUI:true, initialLive:true});
  await flush();
  assert.equal(renewed.shell.inert, false);
  renewed.state.status = 403;
  renewed.receiveSessionChange();
  await flush();
  assert.equal(renewed.window.VitrineTabGate.active(), false);
  assert.match(renewed.heading.textContent, /Сеанс/);
  assert.equal(renewed.state.replacement, 'https://example.test/dltk-v3/vitrine?table=vyvoz&q=SYNTH&tabIssue=session-changed');
  assert.deepEqual([renewed.state.removed, renewed.state.closed, renewed.state.stopped], [1,1,1]);
  assert.equal(renewed.panel.inert, true);
  assert.equal(renewed.panel.hidden, true);
  assert.equal(locks.held.has('dltk-vitrine:' + key), true);
  renewed.window.emit('pagehide');
  await flush();
  assert.equal(locks.held.has('dltk-vitrine:' + key), false);

  for (const legacy of [false, true]) {
    const shared = lockManager();
    const first = page(shared, {legacy});
    const second = page(shared, {legacy:!legacy});
    await flush();
    assert.equal(first.shell.inert, false);
    assert.equal(second.state.loaded.length, 0);
    assert.match(second.heading.textContent, /другой вкладке/);
    first.window.emit('pagehide');
    await flush();
    second.retry.emit('click');
    const retried = page(shared, {legacy:!legacy});
    await flush();
    assert.equal(second.state.reloads, 1);
    assert.equal(retried.shell.inert, false);
  }

  const badAssets = page(locks, {failedAsset:'/assets/editor.js', pendingAsset:'/assets/workspace-live.js', initialLive:true});
  await flush();
  assert.match(badAssets.heading.textContent, /загрузить/);
  assert.equal(badAssets.state.stopped, 1);
  assert.equal(badAssets.shell.inert, true);
  assert.match(badAssets.state.replacement, /tabIssue=startup-failed$/);
  assert.equal(locks.held.has('dltk-vitrine:' + key), true);
  const duringRetirement = page(locks, {legacy:true});
  await flush();
  assert.equal(duringRetirement.state.loaded.length, 0);
  assert.match(duringRetirement.heading.textContent, /другой вкладке/);
  let editorShortcut = false;
  badAssets.window.addEventListener('keydown', () => { editorShortcut = true; });
  badAssets.window.emit('keydown', {stopImmediatePropagation() {this.stopped = true;}});
  assert.equal(editorShortcut, false);
  badAssets.window.emit('pagehide');
  await flush();
  assert.equal(locks.held.has('dltk-vitrine:' + key), false);
  const afterRetirement = page(locks, {legacy:true});
  await flush();
  assert.equal(afterRetirement.shell.inert, false);
  afterRetirement.window.emit('pagehide');
  await flush();

  const failedStart = page(locks, {failedStart:true});
  await flush();
  assert.match(failedStart.heading.textContent, /загрузить/);
  assert.deepEqual(failedStart.state.loaded, []);
  assert.equal(locks.held.has('dltk-vitrine:' + key), true);
  failedStart.window.emit('pagehide');
  await flush();
  assert.equal(locks.held.has('dltk-vitrine:' + key), false);

  for (const disabled of [page(undefined), page(locks,{insecure:true}),
    page({request:() => Promise.reject(new Error('denied'))}), page(locks,{key:''})]) {
    await flush();
    assert.equal(disabled.shell.hidden, true);
    assert.deepEqual(disabled.state.loaded, []);
    assert.match(disabled.heading.textContent, /недоступна/);
  }

  const race = page(locks, {pendingAssets:true});
  await flush();
  assert.equal(race.state.loaded.length, 2);
  assert.equal(race.shell.inert, true);
  race.window.emit('pagehide');
  await flush();
  assert.equal(locks.held.has('dltk-vitrine:' + key), false);
  const next = page(locks);
  await flush();
  assert.equal(next.shell.inert, false);
  next.window.emit('pagehide');
  await flush();
  let grant;
  const obsolete = page({request:(_, options, callback) => { grant = callback; return Promise.resolve(); }});
  obsolete.window.emit('pagehide');
  await grant({name:'dltk-vitrine:' + key});
  assert.deepEqual(obsolete.state.loaded, []);

  let ticket;
  const departingLive = live({pendingTicket:new Promise(resolve => { ticket = resolve; })});
  await flush();
  assert.equal(departingLive.state.tickets, 1);
  departingLive.state.active = false;
  departingLive.window.emit('pagehide');
  ticket({url:'ws://example.test', cursor:0});
  await flush();
  departingLive.window.emit('pageshow', {persisted:true});
  assert.deepEqual([departingLive.state.tickets, departingLive.state.sockets], [1,0]);

  const borrowerLive = live({embedded:true});
  let received;
  borrowerLive.window.addEventListener('workspace:event', event => { received = event.detail; });
  borrowerLive.state.relay({event:'catalog.changed'});
  assert.equal(received.event, 'catalog.changed');
  assert.deepEqual([borrowerLive.state.tickets, borrowerLive.state.sockets], [0,0]);
  borrowerLive.window.emit('pagehide');
  assert.equal(borrowerLive.state.relay, null);

  console.log('Vitrine tab gate checks passed.');
}

check().catch(error => { console.error(error); process.exitCode = 1; });
