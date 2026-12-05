'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-table-export.js'),'utf8');
const makeColumn = (code,label,attributes=[]) => ({
  dataset:{column:code},
  hasAttribute:name=>attributes.includes(name),
  querySelector:()=>({textContent:label}),
});
const columns = [
  makeColumn('B','Телефон'),
  makeColumn('D','Паспорт',['data-no-export']),
  makeColumn('C','Скрыт',['hidden']),
  makeColumn('A','Водитель'),
  makeColumn('E','Права',['data-no-export']),
];

async function exportSheet(directory) {
  let workbook, click, requestedKeys;
  const body = {hasAttribute:name=>directory && name==='data-vitrine-catalog',append() {}};
  const button = {dataset:{vitrineExport:'Проверка'},addEventListener(_,callback) {click=callback;}};
  const table = {querySelectorAll:selector=>columns.filter(column=>
    (!selector.includes('[hidden]') || !column.hasAttribute('hidden')) &&
    (!selector.includes('[data-no-export]') || !column.hasAttribute('data-no-export')))};
  const document = {
    body,
    querySelector:selector=>selector==='.vitrine-table' ? table : button,
    createElement:()=>({click() {},remove() {}}),
  };
  const data = {A:'Учебный водитель',B:'00123',C:'hidden',D:'protected',E:'protected'};
  const window = {
    fetch() {},
    VitrineRows:{async exportRows(keys) {
      requestedKeys=Array.from(keys);
      return [['7',...keys.map(key=>data[key])]];
    }},
    PlanexNotifications:{show({message}) {throw new Error(message);}},
  };
  vm.runInNewContext(source,{
    window,document,Blob,TextEncoder,setTimeout() {},
    URL:{createObjectURL(blob) {workbook=blob;}},
  });
  await click();
  assert.deepEqual(requestedKeys,['B','A']);
  const bytes = Buffer.from(await workbook.arrayBuffer()).toString('utf8');
  assert.ok(!bytes.includes('protected') && !bytes.includes('Скрыт'));
  return Array.from(bytes.matchAll(/<row r="\d+">([\s\S]*?)<\/row>/g),row=>
    Array.from(row[1].matchAll(/<t xml:space="preserve">([^<]*)<\/t>/g),cell=>cell[1]));
}

(async () => {
  assert.deepEqual(await exportSheet(true),[
    ['Строка','Телефон','Паспорт','Водитель','Права'],
    ['7','00123','','Учебный водитель',''],
  ]);
  assert.deepEqual(await exportSheet(false),[
    ['Строка','Телефон','Водитель'],
    ['7','00123','Учебный водитель'],
  ]);
  console.log('Directory Excel headings, protected cells and trip export compatibility passed.');
})().catch(error=>{console.error(error);process.exitCode=1;});
