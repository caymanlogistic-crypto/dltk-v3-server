const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-page-navigation.js'),'utf8');
const base = '/dltk-v3';
const origin = 'https://dltk.test';
const cookie = 'qa_trip_viewport';
const account = 29;
const flush = () => new Promise(resolve => setImmediate(resolve));
const terminals = '/vitrine?catalog=entries&id=12';
const tariff = terminals + '&tariffs=1';
const discounts = '/vitrine?catalog=terminal-discounts&id=12';

function page({gated=false, bootstrap=false, entry='/vitrine?table=vyvoz', local=new Map(), firstCookie='',
  terminal=null, session=new Map(), gateActive=true}={}) {
  const handlers = {};
  const attributes = new Set();
  const redirects = [];
  const state = {writes:0, cookie:firstCookie};
  const document = {
    currentScript:{hasAttribute:name => name === (gated ? 'data-await-tab' : 'data-await-page')},
    documentElement:{
      setAttribute:name => attributes.add(name),
      removeAttribute:name => attributes.delete(name),
      hasAttribute:name => attributes.has(name),
    },
    get cookie() { return state.cookie; },
    set cookie(value) {
      state.writes++;
      assert.match(value,/; Path=\/dltk-v3\/; SameSite=Strict; Max-Age=15552000; Secure$/);
      state.cookie = value.split(';')[0];
    },
    querySelector(selector) {
      if (selector.includes('app-base-path')) return {content:base};
      if (selector.includes('vitrine-terminal-navigation')) return terminal;
      return {content:String(account),dataset:{viewportCookie:cookie},
        hasAttribute:name => name==='data-initialize-trip' && bootstrap};
    },
    addEventListener(name,fn) { handlers[name]=fn; },
  };
  const window = {
    innerHeight:960,
    addEventListener(name,fn) { handlers[name]=fn; },
    dispatchEvent(event) { handlers[event.type]?.(event); },
    VitrineTabGate:{active:()=>gateActive},
    sessionStorage:{setItem:(key,value)=>session.set(key,value),getItem:key=>session.get(key),removeItem:key=>session.delete(key)},
    navigation:{},
  };
  const location = new URL(origin+base+entry);
  location.replace = href => redirects.push(href);
  vm.runInNewContext(source,{URL,Event,document,window,location,localStorage:{getItem:key => local.get(key)}});
  return {api:window.VitrinePageNavigation,handlers,redirects,state,window};
}

function link(doc,href,options={}) {
  const anchor = {href,target:options.target,hasAttribute:name => Boolean(options[name])};
  doc.handlers.click({button:0,target:{closest:() => anchor},...options});
  return new URL(anchor.href);
}

function terminalTransitions() {
  const session = new Map();
  const meta = (view,hash='opaque-session') => ({content:'12',dataset:{view,session:hash}});
  const activation = (from,entry,navigationType='push') => ({
    from:{id:'outgoing',url:origin+base+from},
    entry:{id:'incoming',url:origin+base+entry},
    navigationType,
  });
  const departure = page({entry:terminals,gated:true,terminal:meta('main'),session});
  const move = activation(terminals,tariff);
  assert.equal(departure.api.prepareTerminalTransition(move),false,'a pending source cannot supply a frame');
  departure.api.reveal();
  for (const invalid of [discounts.replace('12','13'), tariff+'&id=12', tariff+'&quickCatalog=E',
    tariff+'&tabIssue=startup-failed', terminals+'&q=QA', '/vitrine?table=vyvoz']) {
    assert.equal(departure.api.prepareTerminalTransition(activation(terminals,invalid)),false,invalid);
  }
  const goesOutside = activation(terminals,tariff);
  goesOutside.entry.url = 'https://outside.test'+base+tariff;
  assert.equal(departure.api.prepareTerminalTransition(goesOutside),false);
  const inactive = page({entry:terminals,terminal:meta('main'),session,gateActive:false});
  inactive.api.reveal();
  assert.equal(inactive.api.prepareTerminalTransition(move),false,'an inactive tab cannot supply a frame');

  function arriving(transition, entry, terminal, {restored=false}={}) {
    const doc = page({entry,gated:true,terminal,session});
    doc.window.navigation.activation = transition;
    doc.handlers.pageshow?.({persisted:restored});
    let skipped = 0;
    doc.handlers.pagereveal({viewTransition:{skipTransition(){skipped++;}}});
    return {doc,skipped};
  }

  for (const [source,sourceView,target,targetView] of [
    [terminals,'main',tariff,'tariffs'],
    [tariff,'tariffs',discounts,'discounts'],
    [discounts,'discounts',terminals,'main'],
    [discounts,'discounts',tariff,'tariffs'],
  ]) {
    const doc = page({entry:source,terminal:meta(sourceView),session});
    doc.api.reveal();
    const next = activation(source,target);
    assert.equal(doc.api.prepareTerminalTransition(next),true);
    const arrival = arriving({...next,entry:{...next.entry,id:'allocated-on-commit'}},target,meta(targetView));
    assert.equal(arrival.skipped,0);
    assert.equal(arrival.doc.api.awaiting(),true,'keep the old frame until the replacement finishes startup');
    assert.equal(session.size,0,'consume a matching handoff only once');
  }

  for (const [targetMeta,options] of [[meta('tariffs','changed-user'),{}],[null,{}],[meta('tariffs'),{restored:true}]]) {
    assert.equal(departure.api.prepareTerminalTransition(move),true);
    assert.equal(arriving(move,tariff,targetMeta,options).skipped,1);
  }
  assert.equal(departure.api.prepareTerminalTransition(move),true);
  const unrelated = {...move,entry:{...move.entry,url:move.entry.url+'&q=other'}};
  assert.equal(arriving(unrelated,tariff,meta('tariffs')).skipped,1);
  const history = activation(terminals,tariff,'traverse');
  assert.equal(departure.api.prepareTerminalTransition(history),true);
  assert.equal(arriving(history,tariff,meta('tariffs')).skipped,0);
  assert.equal(departure.api.prepareTerminalTransition(history),true);
  assert.equal(arriving({...history,entry:{...history.entry,id:'other-entry'}},tariff,meta('tariffs')).skipped,1);
  assert.equal(arriving(activation('/login','/vitrine?table=vyvoz&from=login'),'/vitrine?table=vyvoz&from=login',null).skipped,0);
}

async function check() {
  terminalTransitions();
  const view = 'terminal-expenses';
  const settled = 'counterparty-settlements';
  const preference = new Map([
    [JSON.stringify(['vitrine.last-trip-view',base,String(account)]),JSON.stringify(view)],
    [JSON.stringify(['vitrine.last-trip-view',base,'55']),JSON.stringify(settled)],
    [JSON.stringify(['vitrine.position',base,String(account),view,false]), JSON.stringify({top:8320})],
    [JSON.stringify(['vitrine.position.v2',base,String(account),view,false]),
      JSON.stringify({top:1280,left:24,row:'44',day:'2026-12-03',offset:3})],
    [JSON.stringify(['vitrine.position.v2',base,String(account),'international',false]),
      JSON.stringify({top:960,left:72,row:'55',day:'2026-11-18',offset:4})],
  ]);
  const doc = page({local:preference,gated:true});
  const target = new URL(origin+base+'/vitrine?table=vyvoz&from=login&viewport=960');
  assert.equal(doc.api.prepareTrip(target,account,cookie),true);
  assert.equal(target.searchParams.get('tripView'),view);
  assert.equal(target.searchParams.get('from'),'login');
  assert.equal(doc.state.writes,1);
  const data = JSON.parse(decodeURIComponent(doc.state.cookie.split('=')[1]));
  assert.equal(data.account,account);
  assert.deepEqual(data.views[view],{top:1280,left:24,offset:3,units:30,row:'44',day:'2026-12-03'});
  const arrival = page({local:preference,bootstrap:true,firstCookie:doc.state.cookie,entry:target.href.slice((origin+base).length)});
  assert.equal(arrival.redirects.length,0);
  const direct = page({local:preference,bootstrap:true});
  assert.equal(direct.redirects.length,1);
  assert.equal(new URL(direct.redirects[0]).searchParams.get('tripView'),view);
  const search = page({local:preference,bootstrap:true,entry:'/vitrine?table=vyvoz&tripView='+view+'&q=QA'});
  assert.equal(search.redirects.length,0,'a saved position with the same view needs no document navigation');
  assert.equal(search.api.importedTripViewport,true);

  const bare = origin+base+'/vitrine?table=vyvoz';
  assert.equal(link(doc,bare).searchParams.get('tripView'),view);
  for (const modifier of [{ctrlKey:true},{metaKey:true},{shiftKey:true},{button:1},{target:'_blank'},{download:true}]) {
    assert.equal(link(doc,bare,modifier).href,bare);
  }
  for (const suffix of ['&q=QA','&archive=1','&tripView=main','&tripView='+settled,'&quickCatalog=K']) {
    assert.equal(link(doc,bare+suffix).href,bare+suffix);
  }
  const catalog = origin+base+'/vitrine?catalog=clients';
  assert.equal(link(doc,catalog).href,catalog);
  const outside = new URL('https://outside.test'+base+'/vitrine?table=vyvoz');
  assert.equal(doc.api.prepareTrip(outside,account,cookie),false);
  assert.equal(outside.searchParams.has('tripView'),false);
  const nextAccount = new URL(bare);
  doc.api.prepareTrip(nextAccount,55,cookie);
  assert.equal(nextAccount.searchParams.get('tripView'),settled);
  assert.equal(doc.state.writes,1);
  const international = new URL(origin+base+'/vitrine?table=international&from=login');
  assert.equal(doc.api.prepareTrip(international,account,cookie),true);
  assert.equal(international.searchParams.has('tripView'),false);
  const both = JSON.parse(decodeURIComponent(doc.state.cookie.split('=')[1])).views;
  assert.deepEqual(both[view],data.views[view]);
  assert.deepEqual(both.international,{top:960,left:72,offset:4,units:30,row:'55',day:'2026-11-18'});
  assert.equal(doc.api.prepareTrip(international,55,cookie),false,'The next user cannot inherit the saved position');

  let settle;
  doc.api.waitFor(new Promise(resolve => { settle=resolve; }));
  doc.api.ready();
  assert.equal(doc.api.awaiting(),true);
  let revealed=0;
  doc.window.addEventListener('vitrine-document-revealed',()=>revealed++);
  settle();
  await flush();
  assert.equal(doc.api.awaiting(),false);
  doc.api.reveal();
  assert.equal(revealed,1,'focus may be assigned once the document is ready');
  const readOnly = page();
  readOnly.api.waitFor(Promise.reject(new Error('initial data error')));
  readOnly.handlers.DOMContentLoaded();
  await flush();
  assert.equal(readOnly.api.awaiting(),false);
  const withMissingGate = page({gated:true});
  withMissingGate.handlers.error({target:{hasAttribute:() => false}});
  assert.equal(withMissingGate.api.awaiting(),true);
  withMissingGate.handlers.error({target:{hasAttribute:name => name==='data-vitrine-gate-script'}});
  assert.equal(withMissingGate.api.awaiting(),false);
  console.log('Vitrine page navigation checks passed.');
}

check().catch(error => { console.error(error); process.exitCode=1; });
