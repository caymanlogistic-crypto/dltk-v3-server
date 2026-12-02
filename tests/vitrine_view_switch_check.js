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

function fixture() {
  const calls = new Map(), pendingWindows = new Map(), pendingFragments = new Map(), notices = [], focus = [];
  const pathName = selector => selector.startsWith('[data-trip-view-link]');
  const documentEvents = new Map(), windowEvents = new Map(), meta = [];
  let activeMain, focused, pointer = 0;
  let entries = [{url:address(''),state:null}];

  function listen(events,type,fn) {
    const list=events.get(type) ?? [];
    list.push(fn);
    events.set(type,list);
  }
  const fire = (events,type,value) => events.get(type)?.forEach(listener => listener(value));
  const location = {
    origin, pathname:'/vitrine',
    get href() {return entries[pointer].url;},
  };
  function link(view, selected = false) {
    return {
      dataset:{tripViewLink:view}, href:address(view),
      closest:selector => selector==='#workspace' ? activeMain : null,
      hasAttribute:() => false, matches:() => selected,
      focus:() => {focused=view;focus.push(view);},
    };
  }
  function page(view) {
    return {
      view, replaceWith:other => {activeMain=other;},
      contains:() => false,
      querySelector:selector => pathName(selector) ? link(view,true) : selector==='.vitrine-table' ? {} : null,
    };
  }
  activeMain=page('');
  const nav = {setAttribute(){},removeAttribute(){}};
  const document = {
    activeElement:null, documentElement:{dataset:{}},
    getElementById:() => activeMain,
    head:{querySelectorAll:() => meta,append(){}},
    querySelector:selector => pathName(selector) ? {closest:() => nav}
      : selector==='.vitrine-table-scroll' ? {clientHeight:620} : null,
    addEventListener:(type,fn) => listen(documentEvents,type,fn),
    startViewTransition(apply) {
      const updated=Promise.resolve().then(apply);
      return {ready:updated,updateCallbackDone:updated,finished:updated,skipTransition(){}};
    },
  };
  const window = {
    addEventListener:(type,fn) => listen(windowEvents,type,fn),
    dispatchEvent:event => fire(windowEvents,event.type,event),
    matchMedia:() => ({matches:false}),
    PlanexNotifications:{show:notice => notices.push(notice.message)},
    WorkspaceLive:{cursor:0},
  };
  class Parser {
    parseFromString(text) {
      const [,view]=text.match(/SSR:([^<]*)/);
      return {getElementById:() => page(view),head:{querySelector:() => ({}),querySelectorAll:() => []}};
    }
  }
  const history = {
    get state() {return entries[pointer].state;},
    replaceState(state,unused,url) {entries[pointer]={state,url:String(url)};},
    pushState(state,unused,url) {entries=entries.slice(0,pointer+1);entries.push({state,url:String(url)});pointer++;},
    go(delta) {pointer+=delta;window.dispatchEvent({type:'popstate',state:this.state});},
  };
  async function fetch(url) {
    const view=new URL(url).searchParams.get('tripView');
    calls.set(view,(calls.get(view) ?? 0)+1);
    if (pendingFragments.has(view)) await pendingFragments.get(view).promise;
    return {
      ok:true,headers:{get:() => 'application/json'},
      json:async () => ({version:1,view:view==='main' ? '' : view,cursor:0,head:'<head></head>',workspace:'SSR:'+(view==='main' ? '' : view)}),
    };
  }
  const context=vm.createContext({
    window,document,history,location,fetch,URL,AbortController,AbortSignal,DOMException,DOMParser:Parser,
    CustomEvent:class {constructor(type){this.type=type;}},
    Set,Map,Promise,Object,
  });
  vm.runInContext(read('vitrine-view-lifecycle.js'),context);
  window.VitrineViewLifecycle.register(scope => {
    window.VitrineGridScope={viewUrl(href,from) {
      const url=new URL(href);
      url.searchParams.set('q',new URL(from).searchParams.get('q'));
      return url;
    }};
    const current=activeMain.view;
    window.VitrineRows={ready:() => pendingWindows.get(current)?.promise ?? Promise.resolve(),finishViewMount(){}};
  },['VitrineGridScope','VitrineRows']);
  vm.runInContext(read('vitrine-view-switch.js'),context);
  return {
    active:() => activeMain.view, original:activeMain, main:() => activeMain,
    location,history,calls,notices,focus,focused:() => focused,
    entries:() => entries.map(({url}) => new URL(url).searchParams.get('tripView')),
    pendingWindows,pendingFragments,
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
    ui.click(expense);
    await waitFor(() => ui.active()===expense);
    window.reject(Error('Не удалось загрузить вид'));
    await waitFor(() => ui.notices.includes('Не удалось загрузить вид'));
    assert.equal(ui.main(),ui.original);
    assert.equal(ui.location.href,address(''));
    assert.deepEqual(ui.entries(),['main']);
    assert.deepEqual(ui.focus,[]);
  }
  console.log('OK: last response, last mounted view, Back/Forward, failed mount and native new-tab links.');
})().catch(error => {console.error(error);process.exitCode=1;});
