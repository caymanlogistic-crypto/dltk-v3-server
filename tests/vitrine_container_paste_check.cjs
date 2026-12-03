'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = path.join(__dirname,'../app/local-admin/public/assets');
const read = name => fs.readFileSync(path.join(assets,name),'utf8');

function checkClipboardIntent() {
  const editor=read('vitrine-editor.js');
  const helpers=editor.slice(editor.indexOf('  const normalizeContainer'),editor.indexOf('  function isUnloadingCell'));
  const html='<table><tr><td>QACU1411000</td></tr><tr><td>QACU1411015</td></tr></table>';
  const table={
    rows:[{cells:[{}]},{cells:[{}]}],
    classList:{contains:()=>false},
  };
  const {containersInText,clipboardCellOptions}=vm.runInNewContext(helpers+'\n({containersInText,clipboardCellOptions})',{
    isActiveTripGrid:true,
    DOMParser:class {
      parseFromString(value,type) {
        assert.equal(value,html);
        assert.equal(type,'text/html');
        return {querySelectorAll:()=>[table]};
      }
    },
  });
  assert.deepEqual(Array.from(containersInText('qacu-1411000, QACU 141101 5, QACU1411016')),['QACU1411000','QACU1411015']);
  assert.equal(containersInText('123456 QACU1411016').length,0);
  const target={dataset:{column:'H'},matches:selector=>selector==='td'};
  assert.equal(clipboardCellOptions(target).containerCell,true);
  assert.equal(clipboardCellOptions(target).copiedRange,false);
  assert.equal(clipboardCellOptions(target,html).copiedRange,true);
  assert.equal(clipboardCellOptions(target,'',true).copiedRange,true);
  assert.equal(clipboardCellOptions({dataset:{column:'J'}},html).containerCell,false);
  const menu=read('vitrine-clipboard-menu.js');
  const pasteValue=vm.runInNewContext(menu.slice(menu.indexOf('  function pasteValue('),menu.indexOf('    const data = new DataTransfer();',menu.indexOf('  function pasteValue(')))+'\n}\npasteValue',{
    tripGrid:true,gridCell:'td',textField:'input',
    window:{VitrineGrid:{
      clipboardCellOptions,
      pasteText(cell,value,options) {
        assert.equal(cell,target);
        assert.equal(value,'QACU1411000\nQACU1411015');
        assert.equal(options.copiedRange,true);
        return 'queued';
      },
    }},
  });
  assert.equal(pasteValue(target,'QACU1411000\nQACU1411015',html),'queued');
}

async function checkSeries() {
  const targetDay='2026-12-03', gap='-2026120301', tail='-2026120302';
  const makeRow=(row,draft=false,delivered=false)=>{
    const element={
      dataset:{rowNumber:row},
      hasAttribute:name=>name==='data-trip-draft' ? draft : name==='data-trip-day-slot' ? draft : name==='data-trip-delivered' && delivered,
      querySelector:()=>cell,
    };
    const cell={
      dataset:{row,column:'H',revision:'0',base:'base'},
      classList:{contains:()=>false},
      matches:()=>false,
      closest:name=>name==='[data-trip-draft]' && draft ? element : null,
    };
    return element;
  };
  const records=new Map([
    ['7713',makeRow('7713')],
    ['7714',makeRow('7714')],
    ['7715',makeRow('7715',false,true)],
    [gap,makeRow(gap,true)],
    [tail,makeRow(tail,true)],
  ]);
  const writes=[],refreshes=[],history=[];
  const window={
    VitrineGrid:{
      rangeBusy:()=>false,editing:()=>false,fieldColorStatus:()=>'',
      applyRangeSave:()=>{},rememberCreatedTripRows:()=>{},
      rememberRange:entry=>history.push(entry),
    },
    VitrineGridScope:{url:()=>'/api/vitrine/cell',currentTripView:'main'},
    VitrineRange:{
      cellText:()=>'',pasted:()=>{},
      destination(){assert.fail('Plain container series must not use a normal range destination');},
    },
    VitrineRows:{
      dayPasteRows(anchor,count,insert) {
        assert.equal(insert,true);
        assert.ok(count>=1);
        return {day:targetDay,keys:[gap,tail]};
      },
      readRangeRows:async keys=>keys.map(key=>records.get(key)),
      trackRowWrite:()=>{},resolveCell:cell=>cell,invalidateRangeRows:()=>{},reportHiddenPastedRows:()=>{},
      refreshManifest:async options=>refreshes.push(Array.from(options.filledDrafts)),
    },
    fetch:async (_url,request)=>{
      const body=JSON.parse(request.body);
      writes.push(body);
      const createdRows=Object.fromEntries(body.cells.filter(cell=>cell.row<0).map((cell,index)=>[cell.row,8000+index]));
      return {ok:true,json:async()=>({createdRows,cells:body.cells.map(({row,column})=>({row,column,result:{revision:1,baseHash:'saved'}}))})};
    },
  };
  vm.runInNewContext(read('vitrine-range-paste.js'),{
    window,document:{querySelector:()=>({content:'csrf'}),body:{dataset:{workspaceTable:'vyvoz'}}},
    crypto:{randomUUID:()=>String(writes.length)},TextEncoder,
  });
  const values=[[{value:'QACU1411000'}],[{value:'QACU1411015'}]];
  const paste=id=>window.VitrineRangePaste.paste(records.get(id).querySelector(),values,{containerSeries:true});
  await paste('7713');
  assert.equal(writes[0].insertAfter,7713);
  assert.deepEqual(writes[0].cells.map(cell=>cell.row),[7713,Number(gap)]);
  assert.deepEqual(refreshes[0],[]);
  await paste(gap);
  assert.equal(writes[1].insertAfter,Number(gap));
  assert.equal(writes[1].pasteDay,targetDay);
  assert.deepEqual(writes[1].cells.map(cell=>cell.row),[Number(gap),Number(tail)]);
  assert.ok(writes[1].cells.every(cell=>cell.column==='H'));
  assert.deepEqual(refreshes[1],[gap]);
  assert.deepEqual(Array.from(history[1].cells,cell=>cell.row),[8000,8001]);
  await paste('7715');
  assert.equal(writes.length,3);
  assert.equal(writes[2].insertAfter,7715);
  assert.deepEqual(writes[2].cells.map(cell=>cell.row),[7715,Number(gap)]);
}

checkClipboardIntent();
checkSeries().then(()=>console.log('Container clipboard and series checks passed')).catch(error=>{
  console.error(error);
  process.exitCode=1;
});
