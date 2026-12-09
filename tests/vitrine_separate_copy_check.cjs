'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const input = [
  ['11',['09.12.26','Учебный склад','protected']],
  ['12',['10.12.26','Учебный склад','protected']],
  ['13',['11.12.26','Другой склад','protected']],
  ['14',['12.12.26','Удалённый склад','protected']],
];
const columns = ['F','K','R'];
const rowKeys = input.map(([key])=>key);
const events = new Map(), writes=[], reads=[];
let active=null, hit=null;
const rect={left:0,top:0,right:600,bottom:400};
const scroll={getBoundingClientRect:()=>rect};
const table={
  closest:()=>scroll, contains:()=>true, querySelector:selector=>selector==='.is-current-cell' ? active : null,
  querySelectorAll:selector=>selector.includes('data-no-copy') ? [{dataset:{column:'R'}}] : [],
  setAttribute(){}, addEventListener(type,receive){events.set('table:'+type,receive);},
  classList:{contains:()=>false}, tHead:{getBoundingClientRect:()=>({bottom:40})},
};
const records=new Map(input.map(([rowKey,values])=>{
  const row={dataset:{rowNumber:rowKey}};
  const cells=new Map(columns.map((column,index)=>{
    const cell={dataset:{row:rowKey,column,revision:'0'},textContent:values[index],
      closest:selector=>selector==='tr' ? row : selector.startsWith('td[') ? cell : null,
      querySelector:()=>null,hasAttribute:()=>false,setAttribute(){}};
    return [column,cell];
  }));
  row.querySelector=selector=>cells.get(selector.match(/"([A-Z]+)"/)?.[1]);
  return [rowKey,{row,cells}];
}));
const body={dataset:{workspaceTable:'vyvoz'},hasAttribute:()=>false,closest:()=>null};
const document={body,elementFromPoint:()=>hit,querySelector:selector=>selector==='.vitrine-table' ? table : null,
  createElement:()=>({insertRow:()=>({insertCell:()=>({})}),outerHTML:'<table></table>'}),
  addEventListener(type,receive){events.set(type,receive);}};
const window={
  fetch(){},requestAnimationFrame(){},cancelAnimationFrame(){},getSelection:()=>({isCollapsed:true}),
  addEventListener(type,receive){events.set('window:'+type,receive);},
  VitrineRows:{rangeRows:()=>rowKeys,visibleColumns:()=>columns,
    cachedRangeRows:keys=>keys.map(key=>key==='14' ? undefined : records.get(key).row),
    readRangeRows:async keys=>{reads.push(keys);return keys.map(key=>records.get(key).row);}},
  VitrineGrid:{editing:()=>false,rangeBusy:()=>false,tripSelection:()=>active?.dataset,select(cell){
    active=cell;events.get('window:vitrine-cell-selected')();
  }},
  VitrineGridScope:{currentTripView:'',baseHash:()=>''},
  PlanexNotifications:{show(){}},
};
const context=vm.createContext({window,document,Promise,navigator:{clipboard:{writeText:async text=>writes.push(text)}}});
const source=path.join(__dirname,'../app/local-admin/public/assets/vitrine-grid-range.js');
vm.runInContext(readFileSync(source,'utf8'),context);

function send(key,target,options={}) {
  const event={target,button:0,pointerId:1,buttons:1,clientX:120,clientY:100,
    preventDefault(){this.defaultPrevented=true;},stopPropagation(){},...options};
  events.get(key)(event);
  return event;
}
const cell=(row,column)=>records.get(row).cells.get(column);
function click(target,options) {
  send('table:pointerdown',target,options);
  send('window:pointerup',target,{buttons:0});
}
function drag(from,to,options) {
  send('table:pointerdown',from,options);
  hit=to;
  send('window:pointermove',to,options);
  send('window:pointerup',to,{buttons:0});
}
async function copy() {
  const data={};
  const event={clipboardData:{setData(type,value){data[type]=value;}},preventDefault(){this.defaultPrevented=true;}};
  await window.VitrineRange.copy(active,event);
  return {data,prevented:event.defaultPrevented};
}

(async()=>{
  click(cell('11','K'));
  click(cell('12','K'),{ctrlKey:true});
  click(cell('13','F'),{metaKey:true});
  assert.deepEqual((await copy()).data,{'text/plain':'Учебный склад\r\nУчебный склад\r\n11.12.26'});
  click(cell('12','K'),{ctrlKey:true});
  assert.deepEqual((await copy()).data,{'text/plain':'Учебный склад\r\n11.12.26'});
  assert.equal(send('keydown',active,{key:'Delete'}).defaultPrevented,true);
  assert.deepEqual([...window.VitrineRange.addresses(active).columns],['K'],'Ordinary paste does not target unrelated cells');
  send('keydown',active,{key:'Escape'});

  drag(cell('11','F'),cell('12','K'),{ctrlKey:true});
  click(cell('12','K'),{metaKey:true});
  assert.deepEqual((await copy()).data,{'text/plain':'09.12.26\r\nУчебный склад\r\n10.12.26'});
  drag(cell('12','K'),cell('14','R'),{metaKey:true});
  assert.equal((await copy()).prevented,true);
  assert.deepEqual(reads.map(keys=>[...keys]),[['11','12','13','14']]);
  assert.deepEqual(writes,['09.12.26\r\nУчебный склад\r\n10.12.26\r\nУчебный склад\r\nДругой склад\r\nУдалённый склад']);
  send('keydown',active,{key:'Escape'});
  click(cell('11','F'));
  click(cell('13','F'),{shiftKey:true});
  assert.equal((await copy()).data['text/plain'],'09.12.26\r\n10.12.26\r\n11.12.26');
  console.log('PASS additive click, toggle, drag, overlap, offscreen text copy, protected columns and ordinary Shift copy');
})().catch(error=>{console.error(error);process.exitCode=1;});
