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

function page({gated=false, bootstrap=false, entry='/vitrine?table=vyvoz', local=new Map(), firstCookie=''}={}) {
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
      return {content:String(account),dataset:{viewportCookie:cookie},
        hasAttribute:name => name==='data-initialize-trip' && bootstrap};
    },
    addEventListener(name,fn) { handlers[name]=fn; },
  };
  const window = {innerHeight:960,addEventListener(name,fn) { handlers[name]=fn; }};
  const location = new URL(origin+base+entry);
  location.replace = href => redirects.push(href);
  vm.runInNewContext(source,{URL,document,window,location,localStorage:{getItem:key => local.get(key)}});
  return {api:window.VitrinePageNavigation,handlers,redirects,state};
}

function link(doc,href,options={}) {
  const anchor = {href,target:options.target,hasAttribute:name => Boolean(options[name])};
  doc.handlers.click({button:0,target:{closest:() => anchor},...options});
  return new URL(anchor.href);
}

async function check() {
  const view = 'terminal-expenses';
  const settled = 'counterparty-settlements';
  const preference = new Map([
    [JSON.stringify(['vitrine.last-trip-view',base,String(account)]),JSON.stringify(view)],
    [JSON.stringify(['vitrine.last-trip-view',base,'55']),JSON.stringify(settled)],
    [JSON.stringify(['vitrine.position',base,String(account),view,false]),
      JSON.stringify({top:1280,left:24,row:'44',day:'2026-12-03',offset:3})],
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

  let settle;
  doc.api.waitFor(new Promise(resolve => { settle=resolve; }));
  doc.api.ready();
  assert.equal(doc.api.awaiting(),true);
  settle();
  await flush();
  assert.equal(doc.api.awaiting(),false);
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
