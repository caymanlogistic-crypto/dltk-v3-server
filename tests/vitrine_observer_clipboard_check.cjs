'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

const script=fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-grid-range.js'),'utf8');
const selector='data-dltk-clipboard-observer';
function makeParser(carry={},markup={}) {
  const marker=source=>({getAttribute:()=>source && JSON.stringify(source)});
  class DOMParser {
    parseFromString(html) {
      return {querySelector(query) {
        if (query==='span['+selector+']' && markup.single) return marker(markup.single);
        if (query==='table.dltk-clipboard-range' && markup.range) {
          return {rows:markup.range.map(cells=>({cells:cells.map(marker)}))};
        }
        return null;
      }};
    }
  }
  const listen=()=>{};
  const document={
    body:{dataset:{workspaceTable:'vyvoz'}},
    querySelector:()=>({closest:()=>null,setAttribute:listen,addEventListener:listen}),
    addEventListener:listen,
  };
  const window={fetch(){},requestAnimationFrame(){},cancelAnimationFrame(){},addEventListener:listen,
    VitrineGrid:{},VitrineRows:{},VitrineGridScope:{currentTripView:''},
    VitrineViewLifecycle:{register:mount=>mount({carry})}};
  vm.runInNewContext(script,{window,document,DOMParser});
  return (...args)=>JSON.parse(JSON.stringify(window.VitrineRange.parse(...args)));
}

function checkOrderedPartyClipboard(partyColumn,operatorColumn) {
  const parties='Example A · Example B · Example C · Example D';
  const operators='Operator A · — · Operator B · Operator A';
  const first={table:'vyvoz',row:30,column:partyColumn,value:parties,revision:0,baseHash:'1'.repeat(64)};
  const latest={...first,row:31};
  const edo={...latest,column:operatorColumn,value:operators};
  const legacy={...latest,value:'Historical free text\nSecond line'};
  const html='<span '+selector+'=""></span>';
  const old={clipboard:{values:[[{value:parties,source:first}]],text:parties,linkedCopyId:'old'}};
  assert.deepEqual(makeParser(old,{single:latest})(parties,false,{html}),[[{value:parties,source:latest}]]);
  assert.deepEqual(makeParser()(legacy.value.replace('\n','\r\n'),false,{copiedCell:JSON.stringify(legacy)}),
    [[{value:legacy.value,source:legacy}]]);
  assert.deepEqual(makeParser()('Unrelated text',false,{copiedCell:JSON.stringify(legacy)}),[[{value:'Unrelated text'}]]);

  const pairedText=parties+'\t'+operators;
  const oldRange={clipboard:{values:[[{value:parties,source:first},{value:operators,source:{...edo,row:30}}]],
    text:pairedText,linkedCopyId:'old'}};
  assert.deepEqual(makeParser(oldRange,{range:[[latest,edo]]})(pairedText,false,{html}),
    [[{value:parties,source:latest},{value:operators,source:edo}]]);
  assert.deepEqual(makeParser(oldRange)(pairedText,false,{html:''}),[[{value:parties},{value:operators}]]);
}
checkOrderedPartyClipboard('AG','DP');
checkOrderedPartyClipboard('AE','AF');

const editor=fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-editor.js'),'utf8');
const rememberPasteSource=editor.slice(editor.indexOf('  function rememberPaste('),editor.indexOf('  function updatePreviousUndo('));
const pasteUndo=[];
const rememberPaste=vm.runInNewContext(rememberPasteSource+'\nrememberPaste',{pasteUndo,isTripExpenseCopy:()=>false});
const ordinaryCell={dataset:{column:'A'}};
rememberPaste({cell:ordinaryCell,value:'Before'},{revision:2,baseHash:'hash'},null);
rememberPaste({cell:{dataset:{column:'AE'}}},{revision:3,tripConsignees:['Example A']},null);
rememberPaste({cell:{dataset:{column:'AG'}}},{revision:4,tripObservers:['Example B']},null);
assert.equal(pasteUndo[0].blocked,false,'Ordinary directory paste can be undone without the trip module');
assert.equal(pasteUndo[0].value,'Before');
assert.equal(pasteUndo[0].revision,2);
assert.equal(pasteUndo[1].blocked,true);
assert.equal(pasteUndo[2].blocked,true);
console.log('Ordered party clipboard keeps AE/AF and AG/DP provenance and ordinary directory Undo.');
