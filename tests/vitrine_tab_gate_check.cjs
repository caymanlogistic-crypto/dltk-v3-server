const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = name => fs.readFileSync(path.join(__dirname, '../app/local-admin/public/assets', name), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
const key = 'a'.repeat(64);

function lockManager(beforeRelease = () => {}) {
  const held = new Set();
  const pending = new Map();
  return {
    held,
    async request(name, options, callback) {
      assert.equal(options.mode, 'exclusive');
      if (options.signal?.aborted) throw options.signal.reason;
      if (held.has(name)) {
        if (options.ifAvailable) return callback(null);
        assert.ok(options.signal);
        await new Promise((resolve, reject) => {
          const waiting = pending.get(name) || [];
          pending.set(name, waiting);
          const ready = () => {
            options.signal.removeEventListener('abort',cancel);
            resolve();
          };
          const cancel = () => {
            waiting.splice(waiting.indexOf(ready),1);
            reject(options.signal.reason);
          };
          waiting.push(ready);
          options.signal.addEventListener('abort',cancel,{once:true});
        });
        return this.request(name, options, callback);
      }
      held.add(name);
      try { return await callback({name}); }
      finally {
        await beforeRelease(name);
        held.delete(name);
        pending.get(name)?.shift()?.();
      }
    }
  };
}

function tabStorage(copy) {
  const items = new Map(copy);
  return {
    setItem:(name,value) => items.set(name,value),
    getItem:name => items.get(name) ?? null,
    removeItem:name => items.delete(name),
    clone:() => tabStorage(items),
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
  const shell = {hidden:true, inert:true, hasAttribute: () => Boolean(settings.embedded),
    dataset:{vitrineTabEmbedded:settings.analyticsFrame ? 'analytics' : undefined}};
  const heading = {textContent:'Подключение к Витрине'};
  const retry = events();
  const skip = {hidden:true};
  const description = {};
  const message = {hidden:false, querySelector: name => name.includes('retry') ? retry : description};
  const startup = {content:{querySelectorAll:() => [
    {dataset:{src:'/assets/editor.js'}}, {dataset:{src:'/assets/workspace-live.js'}}
  ]}};
  const state = {loaded:[], marks:[], requests:0, reloads:0, status:204, stopped:0, removed:0, closed:0};
  const chrome = new Set();
  const panel = {hidden:false, inert:false};
  const dialog = {remove: () => { state.removed++; }};
  const popover = {matches: () => true, hidePopover: () => { state.closed++; }};
  const document = events({
    body:{children:[shell, message, panel]},
    documentElement:{setAttribute:name => chrome.add(name),removeAttribute:name => chrome.delete(name)},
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
  const timers = new Map();
  const window = events({isSecureContext:!settings.insecure,
    frameElement:settings.frame ? {closest:selector => {
      if (selector.includes('data-analytics-margin-catalog')) return settings.analyticsDialog?.() ? {} : null;
      return settings.realFrame ? {} : null;
    }} : null,
    sessionStorage:settings.storage ?? tabStorage(),
    navigation:{activation:settings.activation ?? null},
    setTimeout(callback) { const id = Symbol(); timers.set(id,callback); return id; },
    clearTimeout(id) { timers.delete(id); }});
  window.parent = settings.frame || window;
  if (settings.pageTransition) window.VitrinePageNavigation = {
    awaiting:() => true, reveal:() => {}, waitFor:() => {}, ready:() => {},
  };
  if (settings.initialLive) window.WorkspaceLive = {stop:() => state.stopped++};
  const context = {
    window, document, navigator:{locks}, URL, AbortController,
    Event:class { constructor(type) { this.type = type; } },
    location:{href:settings.legacy ? 'https://example.test/dltk-v3/workspace?section=catalogs'
      : 'https://example.test/dltk-v3/vitrine?table=vyvoz&q=SYNTH' + (settings.login ? '&from=login' : ''),
    reload:() => state.reloads++, replace:url => { state.replacement = url.toString(); }},
    performance:{mark(name) {
      if (settings.failedStart) throw new Error('startup failed');
      state.marks.push(name);
    }},
    fetch(url, options) {
      assert.equal(url, '/dltk-v3/api/vitrine/tab-session');
      assert.equal(options.headers['X-CSRF-Token'], settings.csrf ?? 'csrf');
      state.requests++;
      return state.pendingSession || settings.pendingSession || Promise.resolve({status:state.status});
    },
    BroadcastChannel:class {
      addEventListener(name, callback) { sessionListener = callback; }
      close() {}
    }
  };
  vm.runInNewContext(assets('vitrine-tab-gate.js'), context);
  return {state, window, shell, heading, retry, message, skip, panel, chrome,
    expireWait:() => { for (const callback of timers.values()) callback(); },
    receiveSessionChange:() => sessionListener()};
}

async function checkAnalyticsCatalogLock() {
  const locks = lockManager();
  const parent = {};
  const misplaced = page(locks,{analyticsFrame:true,embedded:true,frame:parent,realFrame:true});
  const detached = page(locks,{analyticsFrame:true,embedded:true});
  await flush();
  for (const invalid of [misplaced,detached]) {
    assert.equal(invalid.shell.inert,true);
    assert.equal(invalid.state.requests,0);
  }
  assert.equal(locks.held.size,0);

  let open = true;
  const dialog = {analyticsFrame:true,embedded:true,frame:parent,analyticsDialog:() => open};
  const owner = page(locks);
  const editor = page(locks,dialog);
  await flush();
  assert.equal(owner.window.VitrineTabGate.active(),true);
  assert.equal(editor.window.VitrineTabGate.active(),true);
  assert.equal(editor.window.VitrineTabGate.usesParentLive(),false);
  assert.equal(editor.state.requests,1);
  assert.deepEqual([...locks.held].sort(),['dltk-vitrine-margin-rules:' + key,'dltk-vitrine:' + key]);

  const secondWorkspace = page(locks);
  const secondEditor = page(locks,dialog);
  await flush();
  assert.match(secondWorkspace.heading.textContent,/Витрина уже открыта/);
  assert.match(secondEditor.heading.textContent,/Редактор минимальной маржи уже открыт/);
  assert.equal(secondWorkspace.state.requests,0);
  assert.equal(secondEditor.state.requests,0);

  open = false;
  assert.equal(editor.window.VitrineTabGate.active(),false);
  editor.window.emit('pagehide');
  await flush();
  assert.equal(owner.window.VitrineTabGate.active(),true);
  assert.deepEqual([...locks.held],['dltk-vitrine:' + key]);
  owner.window.emit('pagehide');
  await flush();
  assert.equal(locks.held.size,0);
}

async function checkPassiveChrome() {
  const manager = lockManager();
  let accept;
  const waiting = new Promise(resolve => { accept = resolve; });
  const owner = page(manager,{pageTransition:true,pendingSession:waiting});
  await flush();
  assert.equal(owner.chrome.has('data-vitrine-tab-checking'),true);
  assert.deepEqual([owner.shell.hidden,owner.shell.inert,owner.state.loaded.length],[true,true,0]);
  const duplicate = page(manager,{pageTransition:true});
  await flush();
  assert.equal(duplicate.chrome.has('data-vitrine-tab-checking'),false);
  assert.equal(duplicate.message.hidden,false);
  assert.deepEqual([duplicate.shell.hidden,duplicate.shell.inert,duplicate.state.requests],[true,true,0]);
  accept({status:204});
  await flush();
  assert.equal(owner.chrome.has('data-vitrine-tab-checking'),false);
  assert.deepEqual([owner.shell.hidden,owner.shell.inert],[false,false]);
  owner.window.emit('pagehide');
  await flush();

  const stale = page(manager,{pageTransition:true,pendingSession:Promise.resolve({status:403})});
  await flush();
  assert.equal(stale.chrome.has('data-vitrine-tab-checking'),false);
  assert.deepEqual([stale.shell.hidden,stale.shell.inert,stale.state.loaded.length],[true,true,0]);
  assert.match(stale.state.replacement,/tabIssue=session-changed$/);
  stale.window.emit('pagehide');
}

async function checkHandoff() {
  const activation = (from,to) => ({from:from ? {id:from} : null,entry:{id:to}});
  for (const [legacy, reload] of [[false,false],[true,false],[true,true]]) {
    let release;
    const delay = new Promise(resolve => { release = resolve; });
    const manager = lockManager(() => delay);
    const storage = tabStorage();
    const source = page(manager,{legacy,storage});
    await flush();
    const swap = activation('origin',reload ? 'origin' : 'destination');
    source.window.emit('pageswap',{activation:swap});
    for (const foreignActivation of [activation(null,swap.entry.id),activation('origin','foreign')]) {
      const foreign = page(manager,{legacy:!legacy,login:true,storage:storage.clone(),activation:foreignActivation});
      await flush();
      assert.match(foreign.heading.textContent,/другой вкладке/);
      assert.equal(foreign.state.requests,0);
    }
    const target = page(manager,{legacy:reload ? legacy : !legacy,storage,activation:swap});
    await flush();
    assert.equal(target.message.hidden,true);
    assert.equal(target.shell.hidden,true);
    assert.equal(target.state.requests,0);
    const duplicate = page(manager,{legacy:!legacy});
    await flush();
    assert.match(duplicate.heading.textContent,/другой вкладке/);
    assert.equal(duplicate.state.requests,0);
    source.window.emit('pagehide');
    await flush(); // The old document's promise resolved; the manager has not released its lock.
    assert.equal(target.message.hidden,true);
    assert.equal(target.state.requests,0);
    release();
    await flush();
    assert.equal(target.shell.inert,false);
    assert.equal(target.state.requests,1);
    assert.equal(target.message.hidden,true);
    duplicate.window.emit('pagehide');
    assert.equal(duplicate.message.hidden,true);
    duplicate.window.emit('pageshow',{persisted:true});
    assert.equal(duplicate.state.reloads,1);
    assert.equal(duplicate.state.requests,0);
    target.window.emit('pagehide');
    await flush();
    const retried = page(manager,{legacy:!legacy});
    await flush();
    assert.equal(retried.shell.inert,false);
  }

  const occupied = lockManager();
  const owner = page(occupied);
  await flush();
  const signingIn = page(occupied,{login:true});
  await flush();
  assert.match(signingIn.heading.textContent,/другой вкладке/);
  assert.equal(signingIn.state.requests,0);
  const storage = owner.window.sessionStorage;
  const swap = activation('origin','destination');
  owner.window.emit('pageswap',{activation:swap});
  const timedOut = page(occupied,{storage:storage.clone(),activation:swap});
  assert.equal(timedOut.message.hidden,true);
  timedOut.expireWait();
  await flush();
  assert.match(timedOut.heading.textContent,/другой вкладке/);
  assert.equal(timedOut.state.requests,0);
  const abandoned = page(occupied,{storage,activation:swap});
  abandoned.window.emit('pagehide');
  owner.window.emit('pagehide');
  await flush();
  assert.equal(abandoned.state.requests,0);
  const firstLogin = page(occupied,{login:true});
  await flush();
  assert.equal(firstLogin.shell.inert,false);
  firstLogin.window.emit('pagehide');
  await flush();

  const historyLocks = lockManager();
  const historyStorage = tabStorage();
  const old = page(historyLocks,{storage:historyStorage});
  old.window.emit('pagehide');
  await flush();
  const outgoing = page(historyLocks,{legacy:true,storage:historyStorage});
  await flush();
  const back = activation('legacy','modern');
  outgoing.window.emit('pageswap',{activation:back});
  old.window.navigation.activation = back;
  old.window.emit('pageshow',{persisted:true});
  const reload = activation('modern','modern');
  old.window.emit('pageswap',{activation:reload});
  const reloaded = page(historyLocks,{storage:historyStorage,activation:reload});
  assert.equal(old.state.reloads,1);
  assert.equal(reloaded.message.hidden,true);
  assert.equal(reloaded.state.requests,0);
  outgoing.window.emit('pagehide');
  await flush();
  assert.equal(reloaded.shell.inert,false);
}

function live(settings = {}) {
  const state = {active:true, tickets:0, sockets:0, polls:0};
  const parent = {};
  const window = events({parent, DltkPaths:{path: path => path}, VitrineTabGate:settings.section ? undefined : {
    active: () => state.active, usesParentLive: () => Boolean(settings.embedded)
  }});
  const document = events({hidden:settings.hidden, body:{dataset:{workspaceSection:settings.section}},
    querySelector: name => ({content:name.includes('event-cursor') ? '123' : 'csrf'}),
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
      if (settings.section) {
        assert.equal(path, '/api/workspace/events?after=123');
        state.polls++;
        return {ok:true, json:async () => ({events:[], cursor:123})};
      }
      assert.equal(path, '/api/workspace/ws-ticket');
      state.tickets++;
      return {ok:true, json: () => settings.pendingTicket};
    }
  };
  vm.runInNewContext(assets('workspace-live.js'), context);
  return {state, window, document};
}

async function checkPendingWorkspace(retire) {
  const state = {active:true, requests:[], notices:0};
  const window = events({
    VitrineTabGate:{active: () => state.active},
    DltkPaths:{path: path => path},
    PlanexNotifications:{show: () => { state.notices++; }}
  });
  const node = () => ({append() {}, replaceChildren() {}, hasAttribute: () => false});
  const document = {
    body:{dataset:{workspaceSection:'catalogs'}},
    getElementById:node,
    createElement:node,
    querySelector: name => name.includes('csrf-token') ? {content:'csrf'} : null,
    querySelectorAll:() => []
  };
  let answerBootstrap;
  const first = new Promise(resolve => { answerBootstrap = resolve; });
  const payload = {tables:[], catalogs:[], user:{name:'QA', roles:[]}};
  const context = vm.createContext({window, document, URL, URLSearchParams, DOMException,
    location:{search:'?section=history&section=catalogs'},
    fetch: async path => {
      state.requests.push(path);
      return {ok:true, json: state.requests.length===1 ? () => first : async () => payload};
    }
  });
  vm.runInContext(assets('workspace-catalogs.js'), context);
  vm.runInContext(assets('workspace.js'), context);
  await flush();
  assert.deepEqual(state.requests, ['/api/workspace/bootstrap']);
  state.active = !retire;
  answerBootstrap(payload);
  await flush();
  assert.deepEqual(state.requests, retire ? ['/api/workspace/bootstrap']
    : ['/api/workspace/bootstrap','/api/workspace/bootstrap']);
  assert.equal(state.notices, 0);
}

async function checkPendingGrid(retire, pause = false) {
  const rowsSource = assets('vitrine-rows.js');
  const renderStart = rowsSource.search(/^  async function render\([^)]*\)\s*\{/m);
  const renderEnd = rowsSource.indexOf('  function queue(){', renderStart);
  assert.ok(renderStart>=0 && renderEnd>renderStart);
  const [usable] = rowsSource.match(/^  const usable=.*;$/m);
  const renderSource = rowsSource.slice(renderStart, renderEnd);
  const rowPosition = rowsSource.slice(rowsSource.indexOf('  function setRowPosition('),rowsSource.indexOf('  function setCounts('));
  const rowLabel = rowsSource.slice(rowsSource.indexOf('  function setRowLabel('),rowsSource.indexOf('  function setTripDraftKey('));
  const state = {active:true, paused:false, pages:[], mounted:[], errors:[]};
  let answerFirstPage;
  const firstPage = new Promise(resolve => { answerFirstPage = resolve; });
  const ids = Array.from({length:24}, (_, index) => index+940);
  const positions = new Map(ids.map((id,index) => [String(id),index]));
  const buildRow = id => {
    const header = {firstChild:{textContent:String(id)}, querySelector:() => null};
    const attributes = new Map();
    return {dataset:{rowNumber:String(id)}, querySelector:() => header,
      getAttribute:name => attributes.get(name), setAttribute:(name,value) => attributes.set(name,value)};
  };
  const cache = new Map(ids.map(id => [id,buildRow(id)]));
  const body = {querySelectorAll: () => [], insertBefore(row) { state.mounted.push(row); }};
  const draft = buildRow(-1);
  const laterTrip = buildRow(942);
  const context = {
    scope:{get inactive(){return state.paused;}},
    window:{dispatchEvent() {}, VitrineTabGate:{active:() => state.active}},
    CustomEvent:class {},
    table:{dataset:{}, setAttribute() {}, removeAttribute() {}},
    viewportPlan:null, loadedReloadGeneration:0, mountedReloadGeneration:0,
    windowLength:() => ids.length, windowCovers:() => false, prepared:undefined,
    availableHeight:() => 60, scroll:{scrollTop:0}, height:10,
    compactDateDividers:false, unitOffset:unit=>unit*10, unitAtOffset:position=>Math.floor(position/10),
    first:-1, last:-1, refillMargin:0, bufferBefore:0, bufferAfter:0, compactWindow:false,
    tripGrid:true, dateLayout:null, generation:0, pageSize:6, windowStartPage:0, windowEndPage:0,
    statusCatalogVersion:0, ids, positions, cache, body, draft, laterTrip, removedRows:new Set(),
    top:{parentElement:body}, bottom:{parentElement:body},
    page:async number => { state.pages.push(number); if (number===0) await firstPage; },
    loaded:new Set(), performance:{now: () => 1}, mounts:0, lastScrollTop:0,
    stamp() {}, stampEnd() {}, flashRestoredCells() {}, focusFirstTripRow() {}, paintInsertedTrips() {},
    animateDayRefills() {}, animateTripDateMoves() {}, prune() {},
    report:error => state.errors.push(error)
  };
  const render = vm.runInNewContext([usable,rowPosition,rowLabel,renderSource,
    'setRowPosition(draft,2); setRowPosition(laterTrip,10); render();'].join('\n'), context);
  assert.equal(draft.querySelector().firstChild.textContent.trim(),'');
  assert.equal(laterTrip.querySelector().firstChild.textContent,'3');
  assert.equal(laterTrip.getAttribute('aria-rowindex'),'12');
  assert.deepEqual(state.pages, [0]);
  state.active = !retire;
  state.paused = pause;
  answerFirstPage();
  await render;
  assert.deepEqual(state.errors, []);
  assert.deepEqual(state.pages, retire || pause ? [0] : [0,1]);
  assert.deepEqual(state.mounted.map(row => row.querySelector().firstChild.textContent),
    retire || pause ? [] : ['1','2','3','4','5','6']);
}

async function check() {
  await checkHandoff();
  await checkPassiveChrome();
  const locks = lockManager();
  const primary = page(locks);
  let interactiveOnReady = false;
  primary.window.addEventListener('vitrine-tab-ready', () => { interactiveOnReady = !primary.shell.inert; });
  const duplicate = page(locks);
  const otherAccount = page(locks, {key:'b'.repeat(64)});
  await flush();
  assert.deepEqual(primary.state.loaded, ['/assets/editor.js', '/assets/workspace-live.js']);
  assert.deepEqual(primary.state.marks, ['vitrine-tab-acquired', 'vitrine-tab-ready']);
  assert.equal(interactiveOnReady,true);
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
  duplicate.retry.emit('click', {preventDefault() {}});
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
    second.retry.emit('click', {preventDefault() {}});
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

  const coalesced = page(lockManager(), {initialLive:true});
  await flush();
  let answerOldProbe;
  coalesced.state.pendingSession = new Promise(resolve => { answerOldProbe = resolve; });
  coalesced.window.emit('focus');
  coalesced.receiveSessionChange();
  assert.equal(coalesced.state.requests, 2);
  coalesced.state.pendingSession = null;
  coalesced.state.status = 403;
  answerOldProbe({status:204});
  await flush();
  assert.equal(coalesced.state.requests, 3);
  assert.match(coalesced.state.replacement, /tabIssue=session-changed$/);
  assert.equal(coalesced.state.stopped, 1);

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

  for (const section of ['history','reports']) {
    const readOnly = live({section, hidden:true});
    await flush();
    assert.deepEqual([readOnly.state.polls, readOnly.state.tickets, readOnly.state.sockets], [0,0,0]);
    readOnly.document.hidden = false;
    readOnly.document.emit('visibilitychange');
    await flush();
    assert.deepEqual([readOnly.state.polls, readOnly.state.tickets, readOnly.state.sockets], [1,0,0]);
  }

  for (const retiring of [false,true]) {
    await checkPendingGrid(retiring);
    await checkPendingWorkspace(retiring);
  }
  await checkPendingGrid(false,true);

  await checkAnalyticsCatalogLock();
  console.log('Vitrine tab gate checks passed.');
}

check().catch(error => { console.error(error); process.exitCode = 1; });
