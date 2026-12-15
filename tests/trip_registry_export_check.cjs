'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

let file;
const window={fetch() {}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-table-export.js'),'utf8'),{
  window,Blob,TextEncoder,setTimeout() {},URL:{createObjectURL(blob){file=blob;}},
  document:{querySelector(){return null;},createElement(){return {click(){},remove(){}};},body:{append(){}}},
});
const columns=[
  {field:'H',label:'Номер ктк'},{field:'number',label:'#'},{field:'Y',label:'Ставка'},
  {field:'S',label:'Перевозчик'},{field:'idle-overweight',label:'Простой'},
];
const trips=[
  {row:42,values:{H:'TST0001',G:'hidden',S:'=1+1'},rate:125075},
  {row:90,values:{H:'TST0002',S:'QA & Co'},rate:null},
];
async function contents(){
  return Buffer.from(await file.arrayBuffer()).toString('utf8');
}
(async()=>{
  window.VitrineTableExport.downloadTripRegistry(columns,trips,'Registry','QA');
  const xml=await contents();
  const rows=Array.from(xml.matchAll(/<row [^>]+>(.*?)<\/row>/g),match=>match[1]);
  assert.deepEqual(Array.from(rows[1].matchAll(/<t [^>]+>(.*?)<\/t>/g),m=>m[1]),columns.map(c=>c.label));
  assert.match(rows[2],/TST0001.*<v>1<\/v>.*<v>1250.75<\/v>.*preserve">=1\+1<\/t>/);
  assert.match(rows[3],/TST0002.*<v>2<\/v>.*<c r="C4" s="3"\/>.*QA &amp; Co/);
  assert.match(rows[4],/SUM\(C\$3:INDEX.*<v>1250.75<\/v>/);
  assert.match(rows[2],/COUNT\(Доплаты!A2:B2\)/);
  assert.doesNotMatch(xml,/hidden|NaN|undefined/);
  window.VitrineTableExport.downloadTripRegistry([columns[0]],[trips[1]],'Registry','QA');
  const narrow=await contents();
  assert.match(narrow,/TST0002/);
  assert.doesNotMatch(narrow,/TST0001|Доплаты|Перевозчик|1250.75|sheet2.xml/);
  window.VitrineTableExport.downloadFilledCarrierRegister({
    number:'QA',carrier:'Test',from:'2027-01-01',to:'2027-01-31',
    snapshot:{columns,trips:[{...trips[0],idle:500,overweight:125}]},
  });
  assert.match(await contents(),/<f>SUM\(Доплаты!A2:B2\)<\/f><v>6.25<\/v>/);
  console.log('Trip registry: headings, selected rows, numeric totals, optional charges and invoice snapshot passed.');
})().catch(error=>{console.error(error);process.exitCode=1;});
