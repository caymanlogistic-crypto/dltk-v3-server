'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

const document={activeElement:null};
class Element {
  constructor() {
    this.isConnected=true;
    this.hidden=false;
    this.attributes=new Map();
    this.children=[];
    this.handlers=new Map();
  }
  addEventListener(type,handler) { this.handlers.set(type,handler); }
  setAttribute(name,value) { this.attributes.set(name,value); }
  removeAttribute(name) { this.attributes.delete(name); }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children=children; }
  get childElementCount() { return this.children.length; }
  focus() { document.activeElement=this; }
  matches() { return true; }
  emit(type,overrides={}) {
    let prevented=false;
    this.handlers.get(type)({preventDefault:()=>{ prevented=true; },...overrides});
    return prevented;
  }
}
const title=new Element();
const body=new Element();
const container=new Element();
const status=new Element();
const results=new Element();
const field=new Element();
const events=new Element();
const more=new Element();
const close=new Element();
const dialog=new Element();
dialog.open=false;
dialog.querySelector=selector=>({
  h2:title,
  '[data-cell-history-body]':body,
  '[data-cell-history-container]':container,
  '[data-cell-history-status]':status,
  '[data-cell-history-results]':results,
  '[data-cell-history-field]':field,
  '[data-cell-history-events]':events,
  '[data-cell-history-more]':more,
  '[data-cell-history-close]':close
})[selector];
dialog.showModal=()=>{ dialog.open=true; close.focus(); };
document.querySelector=()=>dialog;
document.createElement=()=>new Element();

const requests=[];
const inspected=[];
const window={
  fetch:(url,options)=>new Promise(resolve=>requests.push({url,options,resolve})),
  VitrineRange:{focusKeepingSelection(cell){ inspected.push(cell); cell.focus(); }},
};
const context={window,document,Intl,Date,URLSearchParams,AbortController,location:{search:'?tripView=main'}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-trip-cell-history.js'),'utf8'),context);

const cell=new Element();
cell.dataset={row:'48001',column:'N',label:'Слот'};
const event={createdAt:'2026-12-11T11:00:00Z',actorName:'Учебный менеджер',field:'Слот',beforeValue:'',afterValue:'Новый слот'};
const settle=()=>new Promise(resolve=>setImmediate(resolve));
function respond(request,nextCursor=null) {
  request.resolve({ok:true,json:async()=>({composite:false,container:'QACS1090001',events:[event],nextCursor})});
}
function checkTab(shift,expected) {
  assert.equal(dialog.emit('keydown',{key:'Tab',shiftKey:shift}),true);
  assert.equal(document.activeElement,expected);
}

(async()=>{
  window.VitrineTripCellHistory.open(cell);
  assert.equal(title.textContent,'История ячейки · N «Слот»');
  assert.equal(document.activeElement,close);
  assert.equal(more.hidden,true);
  checkTab(false,body);
  checkTab(true,close);
  respond(requests[0],'100');
  await settle();
  assert.equal(more.hidden,false);
  assert.equal(events.childElementCount,1);
  checkTab(false,body);
  assert.equal(dialog.emit('keydown',{key:'Tab',shiftKey:false}),false,'Normal tab order includes the page button');
  more.focus();
  assert.equal(dialog.emit('keydown',{key:'Tab',shiftKey:false}),false,'More advances to Close normally');
  more.emit('click');
  more.emit('click');
  assert.equal(requests.length,2,'A second activation cannot repeat an in-flight request');
  assert.equal(more.attributes.get('aria-disabled'),'true');
  assert.equal(document.activeElement,more,'Paging keeps its button focused while loading');
  assert.match(requests[1].url,/before=100/);
  respond(requests[1]);
  await settle();
  assert.equal(more.hidden,true);
  assert.equal(document.activeElement,close,'Completed paging focuses Close before removing More');
  assert.equal(more.attributes.has('aria-disabled'),false);
  assert.equal(events.childElementCount,2);
  dialog.open=false;
  dialog.emit('close');
  assert.equal(document.activeElement,cell);
  assert.deepEqual(inspected,[cell,cell],'Opening and closing the popup preserve grid selection');
  console.log('Trip cell history keyboard and paging passed');
})().catch(error=>{ console.error(error); process.exitCode=1; });
