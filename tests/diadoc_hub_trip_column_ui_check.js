'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

class FixtureNode {
  constructor() {
    this.dataset={};
    this.children=[];
  }
  get cells() { return this.children; }
  get textContent() { return this.children.map(child=>child instanceof FixtureNode ? child.textContent : child).join(''); }
  set textContent(value) { this.children=[value]; }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children=children; }
}

const colors=[];
const mockWindow={
  VitrineViewLifecycle:{register(){}},
  VitrineDisplay:{
    paintGroup(cell,group) {
      colors.push(group);
      cell.dataset.displayColor='palette:'+group;
    }
  }
};
const preview=path.join(__dirname,'../app/local-admin/public/assets/vitrine-diadoc-invoice-preview.js');
vm.runInNewContext(fs.readFileSync(preview,'utf8'),{
  window:mockWindow,Node:FixtureNode,document:{createElement:()=>new FixtureNode()}
});

function tripLink(textContent) {
  const attributes=new Map();
  const properties=new Map();
  return {
    textContent,attributes,dataset:{},properties,
    style:{setProperty:(name,value)=>properties.set(name,value)},
    parentElement:{dataset:{},classList:new Set()},
    hasAttribute(name) {
      return name==='data-diadoc-hub-trip-check' ? Object.hasOwn(this.dataset,'diadocHubTripCheck') : attributes.has(name);
    },
    setAttribute(name,value) {
      attributes.set(name,value);
    }
  };
}

for (const [label,color,totalsDiffer,group,announcement] of [
  ['Рейсов 9','different',true,'Красный','Есть расхождение'],
  ['Рейсов 1','matched',false,'Зелёный','Рейсы проверены'],
  ['Рейсов 2','matched',false,'Зелёный','Рейсы проверены'],
  ['НЕТ УСЛУГИ','different',false,'Красный',''],
  ['Нет даты рейса','review',false,'Жёлтый','Требуется проверка'],
  ['Старый период','review',false,'Жёлтый','Требуется проверка']
]) {
  const link=tripLink(label);
  mockWindow.VitrineDiadocPaintHubTripCheck(link,{label,color,totalsDiffer});
  assert.equal(link.textContent,label);
  assert.equal(link.attributes.get('aria-label'),[label,announcement].filter(Boolean).join(' · '));
  assert.equal(link.parentElement.dataset.statusColor,'palette:'+group);
  assert(link.hasAttribute('data-diadoc-hub-trip-check'),'the keyboard focus marker is retained');
  mockWindow.VitrineDiadocMarkRateCheck(link,false,true);
  assert(!link.attributes.has('data-diadoc-invoice-difference'),'opening the card preserves the list color');
}

console.log('Diadoc hub trip palette and focus marker passed.');
