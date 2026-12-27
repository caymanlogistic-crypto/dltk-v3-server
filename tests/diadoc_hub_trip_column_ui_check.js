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


const number=new FixtureNode();
number.textContent='№ 25';
assert.equal(mockWindow.VitrineDiadocWorkflowDocument(number,null,false,'Доступен'),number);
for (const state of ["Аннулирован","Обновляется","Ожидает загрузки"]) {
  assert.equal(mockWindow.VitrineDiadocWorkflowDocument(number,null,false,state).textContent,'№ 25\n'+state);
}
for (const [label,group] of [["Подтверждён","Зелёный"],["Не требуется","Зелёный"],["На проверке","Оранжевый"],["Ожидается","Жёлтый"],["—",null]]) {
  const cell=tripLink(label).parentElement;
  mockWindow.VitrineDiadocInvoiceCells({querySelector:selector=>selector.includes('"K"')?cell:{}},{documentStatuses:{register:label}});
  assert.equal(cell.dataset.statusColor,group?'palette:'+group:undefined,label);
}
const renderAmount=(remaining,total=100001)=>{
  const cell=new FixtureNode();
  cell.classList=new Set();
  cell.setAttribute=(name,value)=>cell[name]=value;
  mockWindow.VitrineDiadocInvoiceCells({querySelector:selector=>selector.includes('"L"')?cell:{}},
    {invoiceAmountMinor:total,invoiceBalanceMinor:remaining});
  return cell;
};
const full=renderAmount(0);
assert.equal(full.dataset.statusColor,'palette:Зелёный');
assert.match(full['aria-label'],/Оплачено полностью/);
const partial=renderAmount(43012);
assert.equal(partial.dataset.statusColor,'palette:Оранжевый');
assert.match(partial.textContent.replace(/\s/g,''),/^1000,01₽Остаток430,12₽$/);
for (const missing of [undefined,null,100001,100002,-1,0.2]) {
  const cell=renderAmount(missing);
  assert(!cell.dataset.statusColor && !cell.textContent.includes('Остаток'));
}
console.log('Diadoc invoice status, group, allocation and focus checks passed.');
