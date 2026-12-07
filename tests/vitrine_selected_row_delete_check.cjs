'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const listeners = new Map();
const requested = [];
let visible = ['7646','7647','7648','-2026120301'];
const table = {
  closest: () => ({}),
  querySelectorAll: () => [],
  setAttribute() {},
  addEventListener(type, receive) {
    const key=`table:${type}`;
    listeners.set(key,[...(listeners.get(key)??[]),receive]);
  },
};
const document = {
  body:{dataset:{workspaceTable:'vyvoz'},hasAttribute:()=>false},
  querySelector: selector => selector==='.vitrine-table' ? table : null,
  addEventListener(type, receive) { listeners.set(`document:${type}`,receive); },
};
const window = {
  VitrineRows:{rangeRows:()=>visible,visibleColumns:()=>[],rowViewport:()=>null},
  VitrineGrid:{editing:()=>false,rangeBusy:()=>false},
  VitrineGridScope:{currentTripView:''},
  VitrineDirectoryActions:{canDeleteTripRows:true,async deleteRows(keys) { requested.push(Array.from(keys)); }},
  fetch(){}, requestAnimationFrame(){}, cancelAnimationFrame(){}, addEventListener(){},
};
const source = path.join(__dirname,'../app/local-admin/public/assets/vitrine-grid-range.js');
vm.runInNewContext(fs.readFileSync(source,'utf8'),{window,document}, {filename:source});

function rowHeader(number) {
  const row={dataset:{rowNumber:number}};
  const header={closest:selector=>selector==='tr' ? row : selector==='[data-trip-row-selector]' ? header : null};
  return header;
}
function event(target,key,modifiers={}) {
  return {target,key,...modifiers,defaultPrevented:false,
    preventDefault(){this.defaultPrevented=true;},stopImmediatePropagation(){}};
}
function click(target, modifiers) {
  const pointerEvent=event(target,'',modifiers);
  for (const receive of listeners.get('table:click')??[]) receive(pointerEvent);
}
function keydown(target,key,modifiers) {
  const keyboardEvent=event(target,key,modifiers);
  listeners.get('document:keydown')(keyboardEvent);
  return keyboardEvent.defaultPrevented;
}

const first=rowHeader('7646'), third=rowHeader('7648'), draft=rowHeader('-2026120301');
click(first);
click(third,{ctrlKey:true});
assert.equal(keydown(third,'Delete'),true);
assert.deepEqual(requested.at(-1),['7646','7648']);
visible=['7646','7647','-2026120301'];
assert.deepEqual(Array.from(window.VitrineRange.deletionRows(first)),['7646','7648'],
  'A changed filter must not silently reduce the deletion request to the remaining visible rows');

window.VitrineRange.clearRows();
visible=['7646','7647','7648','-2026120301'];
click(first);
click(draft,{shiftKey:true});
assert.equal(keydown(draft,'Delete'),true);
assert.deepEqual(requested.at(-1),visible);
const menuButton={closest:selector=>selector.startsWith('button') ? menuButton : first.closest(selector)};
assert.equal(keydown(menuButton,'Enter'),false,'The row menu button uses native keyboard activation');
assert.equal(keydown(first,'Delete',{ctrlKey:true}),false);
assert.equal(keydown(first,'Escape'),true);

window.VitrineRange.restoreClipboard({view:'',clipboard:null,
  copiedRange:{rowKeys:visible,columns:[],wholeRows:true}});
const cell={closest:selector=>selector.startsWith('td[') ? cell : null};
assert.equal(keydown(cell,'Delete'),false,'Copied-row feedback does not take over ordinary cell deletion');
assert.equal(requested.length,2);
console.log('PASS selected rows use grouped deletion without treating copied rows or cells as selected rows');
