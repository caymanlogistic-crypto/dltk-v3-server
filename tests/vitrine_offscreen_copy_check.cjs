'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = path.join(__dirname,'../app/local-admin/public/assets');
const values = new Map([['10','first'],['11','middle'],['-12',''],['12','last']]);
const rowKeys = [...values.keys()];
const events = new Map();
const pendingCopies = [];
const clipboard = [];
const target = {closest:()=>null,matches:()=>false};
const table = {...target,closest:()=>target,querySelector:()=>null,querySelectorAll:()=>[],setAttribute(){},
  addEventListener(type,receive){events.set('table:'+type,receive);}};
const body = {...target,dataset:{workspaceTable:'vyvoz'},hasAttribute:()=>false};
const document = {body,querySelector:selector=>selector==='.vitrine-table' ? table : null,
  addEventListener(type,receive){events.set(type,receive);}};
const records = new Map(rowKeys.map(key=>{
  const row = {dataset:{rowNumber:key}};
  const cell = {dataset:{row:key,column:'H',revision:'0'},textContent:values.get(key),
    closest:selector=>selector==='tr' ? row : selector.startsWith('td[') ? cell : null,
    querySelector:()=>null,hasAttribute:()=>false};
  row.querySelector=()=>cell;
  return [key,row];
}));
let anchor = {row:'10',column:'H'};
let textSelected = false;
const window = {
  fetch(){},requestAnimationFrame(){},cancelAnimationFrame(){},addEventListener(){},
  getSelection:()=>({isCollapsed:!textSelected}),
  VitrineRows:{rangeRows:()=>rowKeys,visibleColumns:()=>['H'],
    cachedRangeRows:keys=>keys.map(key=>key==='12' ? records.get(key) : undefined),
    readRangeRows:async keys=>keys.map(key=>records.get(key)),revealRangeEnd:async()=>{}},
  VitrineGrid:{editing:()=>false,rangeBusy:()=>false,tripSelection:()=>anchor},
  VitrineGridScope:{currentTripView:'',baseHash:()=>''},
};
const context = vm.createContext({window,document,Promise,navigator:{clipboard:{writeText:async text=>clipboard.push(text)}}});
vm.runInContext(readFileSync(path.join(assets,'vitrine-grid-range.js'),'utf8'),context);
const copyHandler = readFileSync(path.join(assets,'vitrine-editor.js'),'utf8').split("  on(document,'copy', event => {")[1]
  .split("  on(document,'paste', event => {")[0];
vm.runInContext(`const on=(...args)=>document.addEventListener(...args.slice(1));
  const active=false, isTripGrid=true, clipboardRowContext=()=>false, eventCell=()=>null;
  const report=message=>{throw new Error(message)};
  on(document,'copy', event => {${copyHandler}`,context);

function send(type, node, options={}) {
  const event={target:node,button:0,clipboardData:{},preventDefault(){this.defaultPrevented=true;},
    stopPropagation(){},...options};
  events.get(type)(event);
  return event;
}

const range = window.VitrineRange;
window.VitrineRange = {...range,copy(...args){
  const result=range.copy(...args);
  pendingCopies.push(result);
  return result;
}};

(async()=>{
  const last = records.get('12').querySelector();
  assert.equal(send('table:pointerdown',last,{shiftKey:true}).defaultPrevented,true);
  assert.equal(send('copy',body).defaultPrevented,true);
  await Promise.all(pendingCopies.splice(0));
  assert.deepEqual(clipboard,['first\r\nmiddle\r\n\r\nlast']);

  send('keydown',body,{key:'Escape'});
  assert.equal(send('copy',body).defaultPrevented,undefined);
  anchor = {row:'12',column:'H'};
  assert.equal(send('keydown',body,{key:'ArrowUp',shiftKey:true}).defaultPrevented,true);
  textSelected = true;
  assert.equal(send('copy',body).defaultPrevented,undefined,'Native text selection keeps its clipboard behavior');
  textSelected = false;
  assert.equal(send('copy',body).defaultPrevented,true);
  await Promise.all(pendingCopies.splice(0));
  assert.deepEqual(clipboard,['first\r\nmiddle\r\n\r\nlast','\r\nlast']);
  console.log('PASS Shift selection and native copy with the anchor outside the mounted rows');
})().catch(error=>{console.error(error);process.exitCode=1;});
