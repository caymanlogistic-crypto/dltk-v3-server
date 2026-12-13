'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = path.join(__dirname,'../app/local-admin/public/assets');
const origin = 'http://127.0.0.1:35465';
const expense = 'terminal-expenses', settlement = 'counterparty-settlements';
const address = (view, search = 'QAZU73510') =>
  origin+'/vitrine?table=vyvoz&tripView='+(view || 'main')+'&q='+search;
const read = name => fs.readFileSync(path.join(assets,name),'utf8');

function checkDayJumpLifecycle() {
  const trigger = {};
  const callbacks = {};
  let closed = 0;
  vm.runInNewContext(read('vitrine-day-jump.js'), {
    document: {querySelector: () => trigger},
    window: {
      VitrineRows: {},
      VitrineCalendar: {attachTrigger(button) {
        assert.equal(button,trigger);
        return {close() {closed++;}};
      }},
      VitrineViewLifecycle: {register(start) {
        start({beforeLeave: fn => {callbacks.beforeLeave=fn;}, cleanup: fn => {callbacks.cleanup=fn;}});
      }},
    },
  });
  callbacks.beforeLeave();
  assert.equal(closed,1);
  callbacks.cleanup();
  assert.equal(closed,2);
}

function manifestForScope(window, location, history, document, scope, fieldValue, initialQuery,options={}) {
  // Run the production response handler while the next view's server fragment is held.
  const rowsSource=read('vitrine-rows.js');
  const start=rowsSource.indexOf('async function refreshManifest(');
  const end=rowsSource.indexOf('\n  async function refreshAfterViewRollback(',start);
  assert.ok(start>=0 && end>start);
  const search={get value(){return fieldValue();}};
  const fetch=options.fetch??(async()=>({ok:true,json:async()=>({rowIds:[],columnFilters:{}})}));
  const pending=new Map(),loaded=new Map(),positions=new Map(),cache=new Map(),dayRefills=new Map(),localDateEdits=new Set();
  const dateLayout=null,tripDraftBody=null,tripGrid=true,tripFilterKey=()=>'',captureViewport=()=>({top:0}),rememberLiveViewport=()=>null;
  const viewportTop=()=>0,setCounts=()=>{},render=async()=>{},preparingView=false;
  const rowsToReload=new Map(),rowRangesToReload=new Map(),manifestEditorOpen=()=>false;
  const terminalPickupFilter=options.pickupFilter;
  const onlyDepotTrips=()=>terminalPickupFilter?.dataset.terminalPickupFilter==='depot';
  let requestedSearch=initialQuery,appliedSearch=requestedSearch,appliedTripFilter='',appliedColumnFilters='{}';
  const internationalRegister=false;
  let noTripFilter='',ids=options.initialRows??[],manifestToday,refreshTask,manifestRead,manifestDeferred,manifestWriteEpoch=0;
  ids.forEach((id,index)=>{positions.set(String(id),index);cache.set(id,{id});});
  let rowsReloadGeneration=0,loadedReloadGeneration=0,refreshAgain=false,keepAbsoluteTop=false;
  let keepLiveWindow=false,fullReloadGeneration=0;
  let manifestVersion=0,generation=0,navigationGeneration=0,navigation,first,last,viewportPlan,pendingRestoration;
  return eval(rowsSource.slice(start,end)+`\n({
    apply(query){const replacePendingRead=query!==requestedSearch;requestedSearch=query;return refreshManifest({replacePendingRead});},
    refresh: refreshManifest,
    cached:()=>[...cache.keys()],
    applied:()=>appliedSearch,
    syncSearchHistory:typeof syncSearchHistory==='function' ? syncSearchHistory : ()=>{},
  })`);
}

function deferred() {
  let resolve,reject;
  const promise = new Promise((ok,fail) => {resolve=ok;reject=fail;});
  return {promise,resolve,reject};
}
const beat = () => new Promise(resolve => setImmediate(resolve));
async function waitFor(test) {
  for (let n=0;n<40;n++) {
    if (test()) return;
    await beat();
  }
  assert.fail('Navigation did not settle');
}

async function checkSupersededSelection() {
  const requests=[],addresses=[];
  let filterChanges=0;
  const pickupFilter={dataset:{terminalPickupFilter:'depot'},dispatchEvent(event){
    assert.equal(event.type,'vitrine:terminal-pickup-filter-changed');
    filterChanges++;
  }};
  let text='initial';
  const location={href:address('',text)};
  const manifest=manifestForScope({VitrineGridScope:{url:(_path,{search})=>address('',search)}},location,{
    replaceState(_state,_title,url){location.href=url.href;addresses.push(url.searchParams.get('q'));},
  },{body:{hasAttribute:()=>false}},null,()=>text,text,{
    initialRows:[42,43],pickupFilter,
    fetch:(url,{signal})=>new Promise((resolve,reject)=>{
      requests.push({url,signal,resolve});
      signal.addEventListener('abort',()=>reject(signal.reason),{once:true});
    }),
  });
  text='outdated';
  const first=manifest.apply(text);
  text='current';
  const second=manifest.apply(text);
  await waitFor(()=>requests.length===2);
  assert.equal(requests[0].signal.aborted,true);
  assert.match(requests[1].url,/q=current/);
  requests[1].resolve({ok:true,json:async()=>({rowIds:[43],columnFilters:{}})});
  await Promise.all([first,second]);
  assert.deepEqual(addresses,['current']);
  assert.equal(manifest.applied(),'current');
  assert.deepEqual(manifest.cached(),[43]);

  const older=manifest.refresh({filtersChanged:true,replacePendingRead:true});
  const newer=manifest.refresh({filtersChanged:true,replacePendingRead:true});
  await waitFor(()=>requests.length===4);
  assert.equal(requests[2].signal.aborted,true);
  requests[3].resolve({ok:true,json:async()=>({rowIds:[43],columnFilters:{B:{mode:'equals',value:'Example'}}})});
  await Promise.all([older,newer]);
  assert.deepEqual(addresses,['current']);
  assert.deepEqual(manifest.cached(),[43]);

  const pickupChanged=manifest.refresh({filtersChanged:true});
  await waitFor(()=>requests.length===5);
  requests[4].resolve({ok:true,json:async()=>({rowIds:[42,43],columnFilters:{},terminalPickupFilter:'all'})});
  await pickupChanged;
  assert.equal(pickupFilter.dataset.terminalPickupFilter,'all');
  assert.equal(filterChanges,1);
}

async function checkFilterSaveAndRefreshAreSeparate() {
  const source=read('vitrine-column-filters.js');
  const start=source.indexOf('async function save('),end=source.indexOf('  function position(',start);
  assert.ok(start>=0&&end>start);
  const controls=[{disabled:false}],reports=[],refreshes=[],conditions=[];
  const rowRead=deferred();
  const reset={disabled:false,hidden:false};
  let closed=0,focused=0,postCount=0;
  class Element {focus(){focused++;}}
  const field=new Element();
  const editor={field,panel:{contains:node=>node===field,querySelectorAll:()=>controls}};
  const run=vm.runInNewContext(source.slice(start,end)+'; ({save,isSaving:()=>saving})',{
    editor,saving:false,latestSavedFilter:0,reset,triggers:[],csrf:'fixture',scope:{},HTMLElement:Element,
    document:{activeElement:field},layer:{querySelectorAll:()=>[]},endpoint:()=>'/filters',
    close:()=>closed++,sync:state=>conditions.push(state),report:message=>reports.push(message),
    fetch:async()=>{
      postCount++;
      return postCount===1 ? {ok:true,json:async()=>({columnFilters:{B:[]}})} :
        {ok:false,json:async()=>({error:{message:'Не удалось сохранить условие.'}})};
    },
    window:{VitrineRows:{refreshManifest:options=>{refreshes.push({...options});return rowRead.promise;}}},
  });
  await run.save({column:'B',filter:null});
  assert.equal(closed,1);
  assert.equal(run.isSaving(),false);
  assert.equal(reset.disabled,false);
  assert.equal(conditions.length,1);
  assert.deepEqual(refreshes,[{filtersChanged:true,replacePendingRead:true}]);
  await run.save({column:'E',filter:null});
  assert.equal(postCount,2);
  assert.equal(closed,1);
  assert.equal(controls[0].disabled,false);
  assert.equal(focused,1);
  assert.deepEqual(reports,['Не удалось сохранить условие.']);
  rowRead.resolve();
}

function fixture(initial = address('')) {
  const calls = new Map(), pendingWindows = new Map(), pendingFragments = new Map(), notices = [], focus = [];
  const pathName = selector => selector.startsWith('[data-trip-view-link]');
  const documentEvents = new Map(), windowEvents = new Map(), meta = [];
  const documentLoads = [], tasks = new Map(), requests = [], bindings = new Map(), refreshes = [];
  const searchSelector='.vitrine-catalog-search input[type="search"]';
  const clipboardRead = deferred(), pasted = [];
  const initialSession='fixture-session';
  let identity={userId:1,session:initialSession};
  let activeMain, focused, pointer = 0, sequence = 0, serverRows = [1], application, transitions=0;
  let tabActive = true, mounts = 0, retireAfterCheck = false;
  let holdNextGo=false;
  let entries = [{url:initial,state:null}];
  function schedule(callback) { tasks.set(++sequence,callback);return sequence; }
  function clear(id) {tasks.delete(id);}
  function tick() {
    for (const [id,callback] of [...tasks]) {
      clear(id);
      callback(123);
    }
  }

  function listen(events,type,fn) {
    const list=events.get(type) ?? [];
    list.push(fn);
    events.set(type,list);
  }
  const fire = (events,type,value) => events.get(type)?.forEach(listener => listener(value));
  const location = {
    origin, pathname:'/vitrine',
    get href() {return entries[pointer].url;},
    assign(url) {documentLoads.push(String(url));},
    reload() {documentLoads.push(location.href);},
  };
  function link(view, selected = false) {
    return {
      dataset:{tripViewLink:view}, href:address(view),
      closest:selector => selector==='#workspace' ? activeMain : null,
      hasAttribute:() => false, matches:() => selected,
      focus:() => {focused=view;focus.push(view);},
    };
  }
  function page(view, query) {
    const scroll={scrollLeft:0,scrollTop:0};
    const root={
      view, query, replaceWith:other => {activeMain=other;scroll.scrollLeft=0;scroll.scrollTop=0;},
      contains:element => Boolean(element && view===''),
      querySelector:selector => pathName(selector) ? link(view,true)
        : selector==='.vitrine-table-scroll' ? scroll : selector==='.vitrine-table' ? {} :
          selector===searchSelector ? root.field : null,
    };
    return root;
  }
  const initialParams=new URL(initial).searchParams;
  activeMain=page(initialParams.get('tripView')?.replace(/^main$/,'') ?? '',initialParams.get('q') ?? '');
  const nav = {setAttribute(){},removeAttribute(){}};
  const document = {
    activeElement:null, documentElement:{dataset:{},classList:{add(){},remove(){}}},
    body:{dataset:{workspaceTable:'vyvoz',workspaceUser:'1'},hasAttribute:()=>false},
    getElementById:id => id==='workspace-view-session' ? {content:initialSession} : activeMain,
    head:{querySelectorAll:() => meta,append(){}},
    querySelector:selector => pathName(selector) ? {closest:() => nav}
      : selector==='.vitrine-table-scroll' ? {clientHeight:620} : activeMain.querySelector(selector),
    addEventListener:(type,fn) => listen(documentEvents,type,fn),
    startViewTransition(apply) {
      transitions++;
      const updated=Promise.resolve(application?.promise).then(apply);
      return {ready:updated,updateCallbackDone:updated,finished:updated,skipTransition(){}};
    },
  };
  const window = {
    addEventListener:(type,fn) => listen(windowEvents,type,fn),
    dispatchEvent(event) {
      if (event.type==='vitrine:view-mounted') mounts++;
      fire(windowEvents,event.type,event);
    },
    matchMedia:() => ({matches:false}),
    PlanexNotifications:{show:notice => notices.push(notice.message)},
    WorkspaceLive:{cursor:0},
    VitrineTabGate:{active() {
      if (retireAfterCheck) {
        retireAfterCheck=false;
        queueMicrotask(() => {tabActive=false;});
      }
      return tabActive;
    }},
    fetch:(url,{signal}) => new Promise((resolve,reject) => signal.addEventListener('abort',()=>reject(signal.reason),{once:true})),
    requestAnimationFrame:schedule,cancelAnimationFrame:clear,setTimeout:schedule,clearTimeout:clear,
  };
  class Parser {
    parseFromString(text) {
      const [,view,query]=text.match(/SSR:([^<]*)<q>([^<]*)/);
      return {getElementById:() => page(view,query),head:{querySelector:() => ({}),querySelectorAll:() => []}};
    }
  }
  const history = {
    get state() {return entries[pointer].state;},
    replaceState(state,unused,url) {entries[pointer]={state,url:String(url)};},
    pushState(state,unused,url) {entries=entries.slice(0,pointer+1);entries.push({state,url:String(url)});pointer++;},
    go(delta) {
      if (holdNextGo) {holdNextGo=false;return;}
      pointer+=delta;
      window.dispatchEvent({type:'popstate',state:this.state});
    },
  };
  async function fetch(url) {
    requests.push(String(url));
    const params=new URL(url).searchParams;
    const view=params.get('tripView');
    calls.set(view,(calls.get(view) ?? 0)+1);
    if (pendingFragments.has(view)) await pendingFragments.get(view).promise;
    return {
      ok:true,headers:{get:() => 'application/json'},
      json:async () => ({version:1,view:view==='main' ? '' : view,cursor:0,...identity,head:'<head></head>',
        workspace:'SSR:'+(view==='main' ? '' : view)+'<q>'+(params.get('q') ?? '')+'</q>'}),
    };
  }
  const context=vm.createContext({
    window,document,history,location,fetch,URL,AbortController,AbortSignal,DOMException,DOMParser:Parser,
    navigator:{clipboard:{readText:() => clipboardRead.promise}},
    CustomEvent:class {constructor(type){this.type=type;}},
    Set,Map,Promise,Object,
  });
  vm.runInContext(read('vitrine-view-lifecycle.js'),context);
  window.VitrineViewLifecycle.register(scope => {
    window.VitrineGridScope={url(path,{search}) {
      const url=new URL(path,location.href);
      url.searchParams.set('q',search);
      return url.href;
    },viewUrl(href,from) {
      const url=new URL(href);
      const query=new URL(from).searchParams.get('q');
      if (query) url.searchParams.set('q',query); else url.searchParams.delete('q');
      return url;
    }};
    const mounted=activeMain;
    const current=mounted.view;
    const manifest=manifestForScope(window,location,history,document,scope,()=>mounted.field?.value ?? mounted.query,mounted.query);
    bindings.set(current,scope);
    window.VitrineRows={ready:() => pendingWindows.get(current)?.promise ?? Promise.resolve(),finishViewMount(){},manifest,
      syncSearchHistory:manifest.syncSearchHistory,
      async refreshAfterViewRollback() {return this.refreshManifest({reloadRows:true,keepViewport:true});},
      async refreshManifest(options) {refreshes.push({current,options,rows:serverRows});},resolveCell:cell=>cell,
    };
    window.VitrineGrid={editing:()=>false,rangeBusy:()=>false,pasteText:(anchor,text)=>pasted.push({current,anchor,text})};
    window.VitrineRange={clipboardText:()=>''};
  },['VitrineGridScope','VitrineRows']);
  vm.runInContext(read('vitrine-row-clipboard.js'),context);
  vm.runInContext(read('vitrine-view-switch.js'),context);
  return {
    active:() => activeMain.view, original:activeMain, main:() => activeMain,
    location,history,calls,notices,focus,focused:() => focused,
    entries:() => entries.map(({url}) => new URL(url).searchParams.get('tripView')),
    pendingWindows,pendingFragments,requests,documentLoads,bindings,refreshes,tick,clipboardRead,pasted,
    focusOriginal(name = 'original cell') {document.activeElement={focus:()=>focus.push(name)};},
    typeSearch(value) {activeMain.field={value};},
    applySearch(value) {return window.VitrineRows.manifest.apply(value);},
    appliedSearch() {return window.VitrineRows.manifest.applied();},
    holdApplication() {return application=deferred();},
    holdNextHistoryGo() {holdNextGo=true;},
    get transitions() {return transitions;},
    get mounts() {return mounts;},
    retireTab() {tabActive=false;},
    retireAfterGateCheck() {retireAfterCheck=true;},
    paste(anchor) {return window.VitrineRowClipboard.paste(anchor,false);},
    peerRows(rows) {serverRows=rows;window.WorkspaceLive.cursor++;},
    get busy() {return window.VitrineViewLifecycle.busy;},
    authenticate(userId,session) {identity={userId,session};},
    click(view, options = {}) {
      const targetLink=link(view,activeMain.view===view);
      const event={
        target:{closest:() => targetLink},type:'click',button:0,defaultPrevented:false,
        preventDefault(){this.defaultPrevented=true;},
        ...options,
      };
      fire(documentEvents,'click',event);
      return event;
    },
  };
}

async function checkRetiredTab() {
  const delayed = fixture();
  const fragment = deferred();
  delayed.pendingFragments.set(expense,fragment);
  delayed.click(expense);
  await waitFor(() => delayed.requests.length===1);
  delayed.retireTab();
  fragment.resolve();
  await beat();
  delayed.click(settlement);
  await beat();
  assert.equal(delayed.main(),delayed.original);
  assert.equal(delayed.location.href,address(''));
  assert.equal(delayed.mounts,0);
  assert.equal(delayed.requests.length,1);
  assert.equal(delayed.transitions,0);
  assert.deepEqual(delayed.notices,[]);
  assert.deepEqual(delayed.refreshes,[]);

  const preparing = fixture();
  const windowReady = deferred();
  preparing.pendingWindows.set(expense,windowReady);
  preparing.click(expense);
  await waitFor(() => preparing.active()===expense);
  preparing.retireTab();
  windowReady.resolve();
  await waitFor(() => preparing.bindings.get(expense).signal.aborted);
  assert.ok(preparing.bindings.get('').signal.aborted);
  assert.equal(preparing.location.href,address(''));
  assert.equal(preparing.mounts,0);
  assert.equal(preparing.requests.length,1);
  assert.deepEqual(preparing.notices,[]);
  assert.deepEqual(preparing.refreshes,[]);
}

async function checkRetiredTabBeforeReconciliation() {
  const ui = fixture();
  const windowReady = deferred();
  ui.pendingWindows.set(expense,windowReady);
  ui.click(expense);
  await waitFor(() => ui.active()===expense);
  ui.peerRows([1,2]);
  ui.retireAfterGateCheck();
  windowReady.resolve();
  await waitFor(() => ui.bindings.get(expense).signal.aborted);
  assert.equal(ui.mounts,0);
  assert.equal(ui.location.href,address(''));
  assert.deepEqual(ui.entries(),['main']);
  assert.deepEqual(ui.notices,[]);
  assert.deepEqual(ui.refreshes,[]);
  assert.equal(ui.requests.length,1);
}

async function rollbackRefreshAfterCancelledRequest() {
  const rowsSource=read('vitrine-rows.js');
  const start=rowsSource.indexOf('async function refreshAfterViewRollback()');
  const end=rowsSource.indexOf('\n  let tripDateFrame',start);
  assert.ok(start>=0 && end>start);
  const window={fetch:(url,{signal}) => new Promise((resolve,reject) => signal.addEventListener('abort',()=>reject(signal.reason),{once:true}))};
  const calls=[];
  const context=vm.createContext({window,URL,AbortController,AbortSignal,DOMException,calls});
  vm.runInContext(read('vitrine-view-lifecycle.js'),context);
  vm.runInContext(`
    let restored, restart, rejectMount=true;
    window.VitrineViewLifecycle.register(scope => {
      if (scope.url) {
        if (rejectMount) throw new Error('Synchronous mount failure');
        return;
      }
      function refreshManifest(options) {
        calls.push({options,coalesced:refreshTask!==null});
      }
      let refreshTask=scope.request('/api/workspace/manifest').finally(()=>{refreshTask=null;});
      ${rowsSource.slice(start,end)}
      restored=refreshAfterViewRollback;
      restart=()=>{refreshTask=scope.request('/api/workspace/manifest').finally(()=>{refreshTask=null;});};
    });
  `,context);
  const lifecycle=window.VitrineViewLifecycle;
  assert.throws(()=>lifecycle.stage(address(expense),()=>{},()=>{}),/Synchronous mount failure/);
  await vm.runInContext('restored()',context);
  assert.equal(calls.length,1);
  assert.equal(calls[0].coalesced,false);
  assert.equal(calls[0].options.reloadRows,true);
  assert.equal(calls[0].options.keepViewport,true);

  const pending=vm.runInContext('rejectMount=false; restart(); restored()',context);
  lifecycle.stage(address(expense),()=>{},()=>{}).commit();
  await pending;
  assert.equal(calls.length,1);
}

(async () => {
  {
    const ui=fixture();
    const response=deferred();
    ui.pendingFragments.set(expense,response);
    ui.click(expense);
    ui.click(settlement);
    await waitFor(() => ui.location.href===address(settlement));
    response.resolve();
    await beat();
    assert.equal(ui.active(),settlement);
    assert.deepEqual(ui.entries(),['main',settlement]);
    assert.deepEqual(ui.focus,[settlement]);
    assert.equal(ui.click(expense,{ctrlKey:true}).defaultPrevented,false);
  }
  {
    const ui=fixture();
    const window=deferred();
    ui.pendingWindows.set(expense,window);
    ui.click(expense);
    await waitFor(() => ui.active()===expense);
    assert.equal(ui.location.href,address(''));
    assert.equal(ui.focused(),undefined);
    ui.click(settlement);
    await waitFor(() => ui.location.href===address(settlement));
    window.resolve();
    await beat();
    assert.equal(ui.active(),settlement);
    assert.deepEqual(ui.entries(),['main',settlement]);
    assert.deepEqual(ui.focus,[settlement]);
  }
  {
    const ui=fixture();
    ui.history.replaceState(ui.history.state,'',address('','FIRST'));
    ui.click(settlement);
    await waitFor(() => ui.location.href===address(settlement,'FIRST'));
    const window=deferred();
    ui.pendingWindows.set(expense,window);
    ui.click(expense);
    await waitFor(() => ui.active()===expense);
    ui.history.go(-1);
    await waitFor(() => ui.active()==='' && ui.location.href===address('','FIRST'));
    window.resolve();
    await beat();
    assert.deepEqual(ui.entries(),['main',settlement]);
    ui.history.go(1);
    await waitFor(() => ui.active()===settlement && ui.location.href===address(settlement,'FIRST'));
  }
  {
    const ui=fixture();
    const window=deferred();
    ui.pendingWindows.set(expense,window);
    const scroll=ui.original.querySelector('.vitrine-table-scroll');
    scroll.scrollLeft=213;
    scroll.scrollTop=1855;
    ui.focusOriginal();
    const scope=ui.bindings.get('');
    let rendered=0,saved=0;
    scope.frame(() => rendered++);
    scope.delay(() => saved++,100);
    ui.peerRows([1,2]);
    const priorRead=scope.request('/api/workspace/manifest').catch(error=>error.name);
    ui.click(expense);
    await waitFor(() => ui.active()===expense);
    ui.tick();
    assert.equal(rendered,0);
    assert.equal(saved,0);
    window.reject(Error('Не удалось загрузить вид'));
    await waitFor(() => ui.notices.includes('Не удалось загрузить вид'));
    assert.equal(ui.main(),ui.original);
    assert.equal(ui.location.href,address(''));
    assert.deepEqual(ui.entries(),['main']);
    assert.deepEqual(ui.focus,['original cell']);
    assert.deepEqual([scroll.scrollLeft,scroll.scrollTop],[213,1855]);
    ui.tick();
    ui.tick();
    assert.equal(rendered,1);
    assert.equal(saved,1);
    assert.equal(await priorRead,'AbortError');
    assert.deepEqual(ui.refreshes.map(result=>[result.current,...result.rows]),[['',1,2]]);
  }
  {
    const ui=fixture();
    const clipboard=deferred();
    const writing=ui.bindings.get('').perform(() => clipboard.promise);
    assert.equal(ui.busy,true);
    ui.click(expense);
    assert.deepEqual(ui.requests,[]);
    clipboard.resolve();
    await writing;
    assert.equal(ui.busy,false);
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense));
  }
  {
    const ui=fixture();
    const gate=ui.holdApplication();
    const failed=deferred();
    ui.pendingWindows.set(expense,failed);
    const scroll=ui.original.querySelector('.vitrine-table-scroll');
    scroll.scrollLeft=213;
    scroll.scrollTop=1855;
    ui.focusOriginal('before animation');
    ui.click(expense);
    await waitFor(() => ui.transitions===1);
    scroll.scrollLeft=291;
    scroll.scrollTop=2111;
    ui.focusOriginal('latest selected cell');
    gate.resolve();
    await waitFor(() => ui.active()===expense);
    failed.reject(Error('Late view failed'));
    await waitFor(() => ui.notices.includes('Late view failed'));
    assert.deepEqual([scroll.scrollLeft,scroll.scrollTop],[291,2111]);
    assert.deepEqual(ui.focus,['latest selected cell']);
  }
  {
    const ui=fixture();
    ui.typeSearch('PENDING');
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense,'PENDING'));
    ui.history.go(-1);
    await waitFor(() => ui.active()==='');
    assert.equal(ui.location.href,address('','PENDING'));
    assert.equal(new URL(ui.requests.at(-1)).searchParams.get('q'),'PENDING');
  }
  for (const outgoingView of [expense,'']) {
    const ui=fixture();
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense));
    if (outgoingView==='') {
      ui.click('');
      await waitFor(() => ui.location.href===address(''));
    }
    const outgoing=ui.main();
    const depth=ui.history.state.vitrineViewIndex;
    ui.typeSearch('MOUNTED');
    await ui.applySearch('MOUNTED');
    assert.equal(ui.location.href,address(outgoingView,'MOUNTED'));

    ui.typeSearch('OUTGOING');
    const incoming=deferred();
    ui.pendingFragments.set('main',incoming);
    ui.history.go(-depth);
    assert.equal(ui.main(),outgoing);
    await ui.applySearch('OUTGOING');
    assert.equal(ui.location.href,address(''));
    incoming.resolve();
    await waitFor(() => ui.main()!==outgoing);
    assert.equal(ui.main().query,new URL(ui.location.href).searchParams.get('q'));

    ui.history.go(depth);
    await waitFor(() => ui.main().query==='MOUNTED');
    assert.equal(ui.location.href,address(outgoingView,'MOUNTED'));
  }
  {
    const ui=fixture();
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense));
    ui.typeSearch('OUTGOING');
    const incoming=deferred();
    ui.pendingFragments.set('main',incoming);
    ui.history.go(-1);
    ui.click(settlement);
    await waitFor(() => ui.location.href===address(settlement,'OUTGOING'));
    incoming.resolve();
    ui.history.go(-1);
    await waitFor(() => ui.active()==='');
    assert.equal(ui.location.href,address(''));
    assert.equal(ui.main().query,'QAZU73510');
  }
  {
    const ui=fixture();
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense));
    const outgoing=ui.main();
    ui.history.replaceState({...ui.history.state,marker:'keep'},'',address(expense)+'&extra=keep');
    const incoming=deferred();
    ui.pendingFragments.set('main',incoming);
    ui.typeSearch('OUTGOING');
    ui.history.go(-1);
    await ui.applySearch('OUTGOING');
    assert.equal(ui.appliedSearch(),'OUTGOING');
    assert.equal(ui.location.href,address(''));
    ui.typeSearch('UNAPPLIED');
    incoming.reject(Error('Main fragment failed'));
    await waitFor(() => ui.notices.includes('Main fragment failed'));
    assert.equal(ui.main(),outgoing);
    assert.equal(ui.main().field.value,'UNAPPLIED');
    assert.equal(ui.location.href,address(expense,'OUTGOING')+'&extra=keep');
    assert.equal(ui.history.state.marker,'keep');
    const reloaded=fixture(ui.location.href);
    assert.equal(reloaded.main().query,'OUTGOING');
  }
  {
    const ui=fixture();
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense));
    ui.click(settlement);
    await waitFor(() => ui.location.href===address(settlement));
    const failed=deferred();
    ui.pendingFragments.set(expense,failed);
    ui.history.go(-1);
    ui.holdNextHistoryGo();
    failed.reject(Error('Expenses fragment failed'));
    await waitFor(() => ui.notices.includes('Expenses fragment failed'));
    ui.history.go(-1);
    await waitFor(() => ui.active()==='');
    assert.equal(ui.location.href,address(''));
  }
  {
    const ui=fixture();
    const oldPaste=ui.paste('old cell');
    ui.click(expense);
    await waitFor(() => ui.location.href===address(expense));
    ui.clipboardRead.resolve('synthetic text');
    await oldPaste;
    assert.deepEqual(ui.pasted,[]);
    await ui.paste('current cell');
    assert.deepEqual(ui.pasted,[{current:expense,anchor:'current cell',text:'synthetic text'}]);
  }
  for (const initial of [origin+'/vitrine',origin+'/vitrine?table=vyvoz&q=DEFAULT',origin+'/vitrine?tripView='+expense]) {
    const ui=fixture(initial);
    ui.click(settlement);
    await waitFor(() => ui.active()===settlement && ui.location.href!==initial);
    ui.history.go(-1);
    const expected=new URL(initial).searchParams.get('tripView') || 'main';
    await waitFor(() => ui.active()===(expected==='main' ? '' : expected));
    const request=new URL(ui.requests.at(-1));
    assert.equal(request.searchParams.get('table'),'vyvoz');
    assert.equal(request.searchParams.get('tripView'),expected);
    assert.equal(ui.location.href,initial);
    assert.deepEqual(ui.documentLoads,[]);
  }
  for (const [userId,session] of [[2,'fixture-session'],[1,'other-session']]) {
    const ui=fixture();
    ui.authenticate(userId,session);
    ui.click(expense);
    await waitFor(() => ui.documentLoads.length);
    assert.equal(ui.main(),ui.original);
    assert.deepEqual(ui.documentLoads,[address(expense)]);
    assert.deepEqual(ui.entries(),['main']);
  }
  await rollbackRefreshAfterCancelledRequest();
  await checkSupersededSelection();
  await checkFilterSaveAndRefreshAreSeparate();
  checkDayJumpLifecycle();
  await checkRetiredTab();
  await checkRetiredTabBeforeReconciliation();
  console.log('OK: latest view, native links, history defaults, rollback tasks and account/session changes.');
})().catch(error => {console.error(error);process.exitCode=1;});
