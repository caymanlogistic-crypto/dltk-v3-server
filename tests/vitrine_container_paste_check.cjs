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
  const alignedHtml='<table class="dltk-clipboard-range dltk-clipboard-aligned"></table>';
  const table={
    rows:[{cells:[{}]},{cells:[{}]}],
    classList:{contains:()=>false},
  };
  const {containersInText,clipboardCellOptions}=vm.runInNewContext(helpers+'\n({containersInText,clipboardCellOptions})',{
    isActiveTripGrid:true,
    window:{VitrineRange:{hasAlignedClipboard:source=>source===alignedHtml}},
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
  assert.equal(clipboardCellOptions(target,alignedHtml).copiedRange,false,'Defer the aligned table to bounded validation');
  assert.equal(clipboardCellOptions(target,'',true).copiedRange,true);
  assert.equal(clipboardCellOptions({dataset:{column:'J'}},html).containerCell,false);
  assert.equal(clipboardCellOptions({dataset:{column:'J'}}).literalCell,false);
  assert.equal(clipboardCellOptions({dataset:{column:'AI'}}).literalCell,false);
  assert.equal(clipboardCellOptions({dataset:{column:'AJ'}}).literalCell,true);
  assert.equal(clipboardCellOptions({dataset:{column:'AJ'}},html).copiedRange,true);
  assert.equal(clipboardCellOptions({dataset:{column:'AJ'}},alignedHtml).copiedRange,false);
  const menu=read('vitrine-clipboard-menu.js');
  const pasteValue=vm.runInNewContext(menu.slice(menu.indexOf('  function pasteValue('),menu.indexOf('    const data = new DataTransfer();',menu.indexOf('  function pasteValue(')))+'\n}\npasteValue',{
    selectableOrderRows:true,gridCell:'td',textField:'input',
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

function checkClipboardIdentity() {
  const range=read('vitrine-grid-range.js');
  const linkedCopyDeclaration=range.match(/^\s*const linkedCopyColumns\s*=\s*\[[^\r\n]+\];/m);
  assert.ok(linkedCopyDeclaration, 'Read linked columns from the browser source');
  const mimeId='a-copy-id';
  const values=[[{value:'сдан',source:{row:7700}},{value:'QACU1411000'}]];
  const clipboard={text:'сдан\tQACU1411000',rowCopyId:mimeId,rowColumns:['A','H'],values};
  const helpers=range.slice(range.indexOf('  function matchesClipboard('),range.indexOf('  function isWholeRowText('));
  const observerHelpers=range.slice(range.indexOf('  const observerClipboardAttribute='),range.indexOf('  function rangeHtml('));
  const {copiedRowColumns,parse}=vm.runInNewContext(linkedCopyDeclaration[0]+'\n'+observerHelpers+helpers+'\n({copiedRowColumns,parse})',{
    clipboard,isTripGrid:true,isRangeData:data=>data.values.length>1 || data.values[0].length>1,
    rowClipboardClass:id=>'dltk-clipboard-rows-'+id,
    DOMParser:class {
      parseFromString(html) {
        return {querySelector:selector=>html.includes(selector.split('.').at(-1))};
      }
    },
  });
  assert.equal(copiedRowColumns(clipboard.text),null);
  assert.equal(copiedRowColumns(clipboard.text,{rowCopy:'another-copy-id'}),null);
  assert.equal(copiedRowColumns('different',{rowCopy:mimeId}),null);
  assert.equal(copiedRowColumns(clipboard.text,{rowCopy:mimeId}),clipboard.rowColumns);
  assert.equal(copiedRowColumns(clipboard.text,{html:'<table class="dltk-clipboard-rows-a-copy-id"></table>'}),clipboard.rowColumns);
  assert.equal(parse(clipboard.text)[0][0].source,undefined);
  assert.equal(parse(clipboard.text,true)[0][0].source.row,7700);

  const terminal={value:'Учебный терминал',source:{row:7700,column:'M',revision:2,baseHash:'base',value:'Учебный терминал'}};
  const marker='<span class="dltk-clipboard-linked-current"></span>';
  Object.assign(clipboard,{text:terminal.value,rowColumns:null,linkedCopyId:'current',values:[[terminal]]});
  assert.equal(parse(terminal.value,false,{})[0][0].source,undefined);
  assert.equal(parse(terminal.value,false,{html:marker.replace('current','previous')})[0][0].source,undefined);
  assert.equal(parse(terminal.value,false,{html:marker})[0][0].source,terminal.source);
  assert.equal(parse(terminal.value,false,{copiedCell:JSON.stringify(terminal.source)})[0][0].source,terminal.source);

  const adjacent={value:'Слот 1',source:{row:7700,column:'N'}};
  Object.assign(clipboard,{text:terminal.value+'\t'+adjacent.value,values:[[terminal,adjacent]]});
  assert.equal(parse(clipboard.text,false,{})[0][0].source,undefined);
  assert.equal(parse(clipboard.text,false,{})[0][1].source,adjacent.source);
  assert.equal(parse(clipboard.text,false,{html:marker})[0][0].source,terminal.source);
  for (const column of ['B','M','O','S','W','Y']) {
    const ref={row:7700,column,revision:2,baseHash:'base',value:'Учебный транспорт'};
    Object.assign(clipboard,{text:ref.value,values:[[{value:ref.value,source:ref}]]});
    assert.equal(parse(ref.value,false,{})[0][0].source,undefined);
    assert.equal(parse(ref.value,false,{html:marker})[0][0].source,ref);
    assert.equal(parse(ref.value,false,{copiedCell:JSON.stringify(ref)})[0][0].source,ref);
    assert.equal(parse(ref.value,false,{fromGrid:true})[0][0].source,ref);
  }
}

async function checkAlignedPasteDispatch() {
  const editor=read('vitrine-editor.js');
  const handler=editor.slice(editor.indexOf('  async function pasteText('),
    editor.indexOf("  document.querySelector('.vitrine-table-scroll')?.addEventListener('scroll'"));
  const html='<table class="dltk-clipboard-range dltk-clipboard-aligned"></table>';
  const plain='В пути     QACU1411000';
  const tsv='В пути\tQACU1411000';
  const paired=[[{value:'В пути'},{value:'QACU1411000'}]];
  const containerRows=[[{value:'QACU1411000'}],[{value:'QACU1411015'}]];
  const saved=[],fallbacks=[];
  const pasteText=vm.runInNewContext(handler+'\npasteText',{
    active:null,selectableOrderRows:true,
    window:{
      VitrineRange:{
        containsMany:()=>false,isCopiedRange:()=>false,
        hasAlignedClipboard:source=>source===html,
        alignedClipboardValues:(value,source)=>value===plain && source===html ? paired : null,
        parse(value,wholeRows,provenance){
          fallbacks.push(value);
          assert.equal(provenance.html,'');
          return paired;
        },
      },
      VitrineRangePaste:{paste:async (target,data)=>saved.push({target,data})},
    },
    containersInText:value=>value.split('\n'),
    reportTripChangeError(_target,error){throw error;},
  });
  const container={isConnected:true,dataset:{column:'H'}};
  const literal={isConnected:true,dataset:{column:'AJ'}};
  await pasteText(container,plain,{html,containerCell:true});
  await pasteText(literal,plain,{html,literalCell:true});
  await pasteText(literal,tsv,{html,literalCell:true});
  await pasteText(container,tsv,{html,containerCell:true});
  await pasteText(container,'QACU1411000\nQACU1411015',{html,containerCell:true});
  assert.deepEqual(fallbacks,[tsv,tsv]);
  assert.deepEqual(saved.map(({target,data})=>[target.dataset.column,
    Array.from(data,row=>Array.from(row,cell=>cell.value))]),[
    ['H',[['В пути','QACU1411000']]],
    ['AJ',[['В пути','QACU1411000']]],
    ['AJ',[['В пути','QACU1411000']]],
    ['H',[['В пути','QACU1411000']]],
    ['H',containerRows.map(row=>row.map(cell=>cell.value))],
  ]);
}

async function checkSeries() {
  const targetDay='2026-12-03', gap='-2026120301', tail='-2026120302', extra='-2026120303';
  const makeRow=(row,draft=false,delivered=false)=>{
    const element={
      dataset:{rowNumber:row,...(draft ? {tripDraftAnchor:'7715'} : {})},
      hasAttribute:name=>name==='data-trip-draft' ? draft : name==='data-trip-day-slot' ? draft : name==='data-trip-delivered' && delivered,
      querySelector:selector=>cells[selector?.match(/data-column="([A-Z]+)"/)?.[1]??'H']??null,
    };
    const cells=Object.fromEntries(['H','M'].map(column=>[column,{
      dataset:{row,column,revision:'0',base:'base',...(column==='M' ? {catalogId:'57'} : {})},
      classList:{contains:()=>false},
      hasAttribute:()=>false,
      matches:()=>false,
      closest:name=>name==='[data-trip-draft]' && draft ? element : null,
    }]));
    return element;
  };
  const records=new Map([
    ['7713',makeRow('7713')],
    ['7714',makeRow('7714')],
    ['7715',makeRow('7715',false,true)],
    [gap,makeRow(gap,true)],
    [tail,makeRow(tail,true)],
    [extra,makeRow(extra,true)],
  ]);
  const writes=[],refreshes=[],history=[];
  let dropoffTargetText='';
  const window={
    VitrineGrid:{
      rangeBusy:()=>false,editing:()=>false,fieldColorStatus:()=>'',
      applyRangeSave:()=>{},rememberCreatedTripRows:()=>{},
      rememberRange:entry=>history.push(entry),
    },
    VitrineGridScope:{url:()=>'/api/vitrine/cell',currentTripView:'main',baseHash:cell=>cell.dataset.base},
    VitrineRange:{
      cellText:cell=>cell.dataset.column==='M' ? dropoffTargetText : '',pasted:()=>{},
      destination(anchor,source,keys) {
        return {rowKeys:keys.slice(keys.indexOf(anchor.dataset.row),keys.indexOf(anchor.dataset.row)+source.length),columns:['H']};
      },
    },
    VitrineRows:{
      dayPasteRows(anchor,count,insert) {
        assert.ok(count>=1);
        return {day:targetDay,keys:insert ? [gap,tail,extra] : Array.from(records.keys())};
      },
      readRangeRows:async keys=>keys.map(key=>records.get(key)),
      trackRowWrite:()=>{},resolveCell:cell=>cell,invalidateRangeRows:()=>{},reportHiddenPastedRows:()=>{},
      refreshManifest:async options=>refreshes.push(Array.from(options.filledDrafts)),
    },
    fetch:async (_url,request)=>{
      const body=JSON.parse(request.body);
      writes.push(body);
      const newDrafts=body.insertRows??body.cells.filter(cell=>cell.row<0).map(cell=>cell.row);
      const createdRows=Object.fromEntries(newDrafts.map((row,index)=>[row,8000+index]));
      return {ok:true,json:async()=>({createdRows,cells:body.cells.map(({row,column})=>({row,column,result:{revision:1,baseHash:'saved'}}))})};
    },
  };
  vm.runInNewContext(read('vitrine-range-paste.js'),{
    window,document:{querySelector:()=>({content:'csrf'}),body:{dataset:{workspaceTable:'vyvoz'}}},
    crypto:{randomUUID:()=>String(writes.length)},TextEncoder,
  });
  const values=[[{value:'QACU1411000'}],[{value:'QACU1411015'}]];
  const paste=id=>window.VitrineRangePaste.paste(records.get(id).querySelector(),values);
  await paste('7713');
  assert.equal(writes[0].insertAfter,undefined);
  assert.deepEqual(writes[0].cells.map(cell=>cell.row),[7713,7714]);
  assert.equal(refreshes.length,0);
  await paste(gap);
  assert.equal(writes[1].insertAfter,undefined);
  assert.equal(writes[1].pasteDay,targetDay);
  assert.deepEqual(writes[1].cells.map(cell=>cell.row),[Number(gap),Number(tail)]);
  assert.ok(writes[1].cells.every(cell=>cell.column==='H'));
  assert.deepEqual(refreshes[0],[gap,tail]);
  assert.deepEqual(Array.from(history[1].cells,cell=>cell.row),[8000,8001]);
  await paste('7715');
  assert.equal(writes.length,3);
  assert.equal(writes[2].insertAfter,undefined);
  assert.deepEqual(writes[2].cells.map(cell=>cell.row),[7715,Number(gap)]);
  const rowOptions={columns:['H'],wholeRows:true};
  await window.VitrineRangePaste.paste(records.get('7713').querySelector(),[values[0],[{value:''}]],rowOptions);
  assert.equal(writes[3].insertBefore,7713);
  assert.deepEqual(writes[3].insertRows,[Number(gap),Number(tail)]);
  assert.deepEqual(writes[3].cells.map(cell=>cell.row),[Number(gap)]);
  assert.deepEqual(refreshes[2],[]);
  await window.VitrineRangePaste.paste(records.get(gap).querySelector(),[[{value:''}]],rowOptions);
  assert.equal(writes[4].insertBefore,Number(gap));
  assert.equal(writes[4].insertBeforeDraftAnchor,7715);
  assert.deepEqual(writes[4].insertRows,[Number(tail)]);
  assert.deepEqual(writes[4].cells,[]);

  const linkedDropoff={value:'Учебный терминал',source:{
    row:7714,column:'M',revision:2,baseHash:'source',value:'Учебный терминал',
  }};
  const wholeTrip={columns:['H','M'],wholeRows:true};
  const anchor=records.get('7713').querySelector();
  await window.VitrineRangePaste.paste(anchor,[[values[0][0],linkedDropoff]],wholeTrip);
  assert.deepEqual(writes[5].cells.map(cell=>cell.column),['H','M']);
  assert.deepEqual(writes[5].cells[1].source,linkedDropoff.source);
  dropoffTargetText=linkedDropoff.value;
  await window.VitrineRangePaste.paste(anchor,[[values[0][0],linkedDropoff]],wholeTrip);
  assert.deepEqual(writes[6].cells.map(cell=>cell.column),['H','M']);
  assert.deepEqual(writes[6].cells[1].source,linkedDropoff.source);
  await window.VitrineRangePaste.paste(anchor,[[values[0][0],{value:linkedDropoff.value}]],wholeTrip);
  assert.deepEqual(writes[7].cells.map(cell=>cell.column),['H']);
}

function checkWeightEditorClipboard() {
  const editor=read('vitrine-editor.js');
  const bindStart=editor.indexOf('  function bindWeightEditorPaste(');
  const bindEnd=editor.indexOf('  function fitEditor(',bindStart);
  assert.ok(bindStart>=0 && bindEnd>bindStart);
  assert.match(editor,/if \(cell\.dataset\.compactInput==='decimal-weight'\) bindWeightEditorPaste\(field\)/);
  for (const column of ['J']) {
    const field=new EventTarget();
    field.value='10 000';
    field.setSelectionRange=(start,end)=>assert.equal(start,end);
    const active={field,cell:{dataset:{column,compactInput:'decimal-weight'}}};
    let fit=0;
    const errors=[];
    vm.runInNewContext(editor.slice(bindStart,bindEnd)+'\nbindWeightEditorPaste(active.field)',{
      active,
      window:{},
      fitEditor:()=>fit++,
      report:(message,tone)=>errors.push([message,tone]),
    });
    const paste=(value)=>{
      const event=new Event('paste',{cancelable:true});
      event.clipboardData={getData:type=>{
        assert.equal(type,'text/plain');
        return value;
      }};
      assert.equal(field.dispatchEvent(event),false);
    };
    paste('"Вес 12 500 кг');
    assert.equal(field.value,'12500');
    assert.equal(active.paste.source,null);
    assert.equal(fit,1);
    paste('12 500,5 кг');
    assert.equal(field.value,'125005');
    assert.equal(fit,2);
    paste('кг');
    assert.equal(field.value,'125005');
    assert.equal(errors.length,1);
    paste('20853,925 / 21951,5');
    assert.equal(field.value,'125005');
    assert.equal(errors.length,2);
    active.saving=true;
    paste('50 000 кг');
    assert.equal(field.value,'125005');
    active.saving=false;
    field.value='12 500,5';
    field.dispatchEvent(new Event('input'));
    assert.equal(active.paste,null);
    assert.equal(field.value,'12 500,5');
  }
}

checkWeightEditorClipboard();
checkClipboardIntent();
checkClipboardIdentity();
Promise.all([checkSeries(),checkAlignedPasteDispatch()]).then(()=>console.log('Container clipboard and series checks passed')).catch(error=>{
  console.error(error);
  process.exitCode=1;
});
