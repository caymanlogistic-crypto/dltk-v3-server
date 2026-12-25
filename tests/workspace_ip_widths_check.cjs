'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

const assets=path.join(__dirname,'../app/local-admin/public/assets');
const load=name=>fs.readFileSync(path.join(assets,name),'utf8');

async function check() {
  const calls=[],errors=[];
  const window={VitrineColumnResize:{attach:(element,options)=>{
    element.commit=options.commit;
    return {update() {}};
  }}};
  const context=vm.createContext({window,URLSearchParams,setTimeout,clearTimeout,ResizeObserver:class {
    constructor(paint) { this.observe=paint; }
  }});
  vm.runInContext(load('workspace-analytics-columns.js'),context);
  const api=async (url,body)=>{
    calls.push({url,body});
    return {widths:{c0:622},defaults:{}};
  };
  const layouts=window.WorkspaceAnalyticsColumns.create(api,e=>errors.push(e));
  const scope='direction=ip&report=monthly-rent-invoices&part=';
  const style={setProperty(key,value){this[key]=value;},removeProperty(key){delete this[key];}};
  const container={clientWidth:1012,style},gutter={offsetWidth:12};
  layouts.attachDivider({scope:scope+'divider',initialWidths:{widths:{c0:622},defaults:{c0:333}},
    container,gutter,editable:true});
  assert.equal(style['--analytics-list-size'],'calc(var(--analytics-panel-space) * 0.5)');
  const wrap={clientWidth:1000,querySelector:()=>null};
  const columns=[{style},{style:{setProperty(){}}}];
  const headers=[{querySelector:()=>null},{querySelector:()=>null}];
  const table={wrap,columns,headers,weights:[1,1],editable:true};
  layouts.attachColumns({...table,scope:scope+'months',initialWidths:{widths:{},defaults:{c0:333}}});
  assert.equal(style['--analytics-column-width'],'25%');
  assert.equal(calls.length,0,'Opening the IP panel must not fetch widths');
  gutter.commit(null);
  for (let width=440;width<=500;width+=10) headers[0].commit(width);
  assert.equal(calls.length,0);
  const saving=layouts.flushWidths();
  assert.equal(saving.scopes.join(','),scope+'divider,'+scope+'months');
  await saving.pending;
  assert.equal(layouts.flushWidths().pending,null);
  assert.equal(calls.length,2);
  assert.equal(calls[0].body.changes.widths.c0,null);
  assert.equal(calls[1].body.changes.widths.c0,622);
  const other='direction=freight&report=summary&part=main';
  layouts.attachColumns({...table,scope:other,editable:false});
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(calls[2].url,'analytics-widths?'+other);
  assert.equal(calls[2].body,undefined);
  assert.equal(style['--analytics-column-width'],'50%');
  assert.deepEqual(errors,[]);

  // The first acknowledgement cannot wipe out another edit made in flight.
  const posts=[];
  const slow=window.WorkspaceAnalyticsColumns.create((url,body)=>new Promise(resolve=>posts.push({body,resolve})),e=>errors.push(e));
  slow.attachColumns({...table,scope:scope+'months',initialWidths:{widths:{},defaults:{}}});
  headers[0].commit(500);
  const first=slow.flushWidths();
  await new Promise(resolve=>setImmediate(resolve));
  headers[0].commit(250);
  const last=slow.flushWidths();
  posts[0].resolve({widths:{c0:622},defaults:{}});
  await first.pending;
  assert.equal(style['--analytics-column-width'],'25%');
  assert.equal(posts[1].body.changes.widths.c0,333);
  posts[1].resolve({widths:{c0:333},defaults:{}});
  await last.pending;
  assert.equal(slow.flushWidths().pending,null);
  assert.deepEqual(errors,[]);

  // Real IP page wiring: refuse to lose a draft on 429 and wait for edits made
  // while the first save is in flight before navigating to the selected month.
  const posted=[],notifications=[],opened=[];
  const root={
    hasAttribute:key=>key==='data-vitrine-ip-reports',
    closest:()=>({dataset:{analyticsWidthScope:'personal'}}),
    querySelector:()=>null,
    querySelectorAll:()=>[grid],
    addEventListener(name,fn){this[name]=fn;}
  };
  const rendered={dataset:{},tHead:{rows:[{cells:headers}]},querySelectorAll:()=>columns};
  columns.forEach(column=>column.dataset={ipColumnWeight:'1'});
  const grid={clientWidth:1000,querySelector:key=>key==='table'?rendered:null,
    dataset:{ipColumnLayout:scope+'months',ipWidths:'{"widths":{},"defaults":{}}'}};
  const pageWindow={...window,addEventListener(){},DltkPaths:{path:x=>x},PlanexNotifications:{show:e=>notifications.push(e)}};
  const pageDoc={body:{dataset:{}},getElementById:()=>root,querySelector:key=>key.startsWith('meta')?{content:'1'}:null};
  const location={hash:'',search:'',assign:href=>opened.push(href)};
  const fetch=async (url,options)=>new Promise(resolve=>posted.push({url,options,resolve}));
  vm.runInNewContext(load('workspace.js'),{window:pageWindow,document:pageDoc,location,URLSearchParams,fetch});
  function monthClick() {
    let prevented=false;
    const link={href:'?month=2026-12',hasAttribute:()=>false};
    root.click({target:{closest:()=>link},button:0,preventDefault(){prevented=true;}});
    assert.ok(prevented);
  }
  const next=()=>new Promise(resolve=>setImmediate(resolve));
  headers[0].commit(510);
  monthClick();
  await next();
  posted[0].resolve({ok:false,status:429,json:async()=>JSON.parse('<html>')});
  await next();
  assert.equal(opened.length,0);
  assert.match(notifications[0].message,/Слишком много запросов/);
  monthClick();
  await next();
  assert.equal(posted[1].options.body,posted[0].options.body);
  headers[0].commit(250);
  posted[1].resolve({ok:true,json:async()=>({widths:{c0:634},defaults:{}})});
  await next();
  assert.equal(opened.length,0);
  assert.equal(JSON.parse(posted[2].options.body).changes.widths.c0,333);
  posted[2].resolve({ok:true,json:async()=>({widths:{c0:333},defaults:{}})});
  await next();
  assert.deepEqual(opened,['?month=2026-12']);

  // The public proxy can send an HTML page on rate limiting or sign-in.
  let request;
  window.WorkspaceAnalytics={create:({api})=>{request=api;return async()=>{};}};
  window.DltkPaths={path:value=>value};
  const document={body:{dataset:{}},getElementById:()=>({dataset:{vitrineAnalytics:''}}),querySelector:key=>key.startsWith('meta') ? {content:''} : null};
  const response={ok:false,status:429,json:async()=>JSON.parse('<!doctype html>')};
  vm.runInNewContext(load('workspace.js'),{window,document,URLSearchParams,location:{search:''},fetch:async()=>response});
  await assert.rejects(request('analytics-widths?'+other),/Слишком много запросов/);
  response.status=401;
  await assert.rejects(request('analytics-widths?'+other),/Войдите в систему/);
  response.json=async()=>({error:{code:'forbidden',message:'Нет доступа'}});
  await assert.rejects(request('analytics-widths?'+other),{code:'forbidden',message:'Нет доступа'});
}

check().catch(failure=>{console.error(failure);process.exitCode=1;});
