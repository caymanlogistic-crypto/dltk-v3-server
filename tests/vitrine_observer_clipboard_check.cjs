'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

const script=fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-grid-range.js'),'utf8');
const selector='data-dltk-clipboard-observer';
const observers='Example A · Example B · Example C · Example D';
const operators='Operator A · — · Operator B · Operator A';
const first={table:'vyvoz',row:30,column:'AG',value:observers,revision:0,baseHash:'1'.repeat(64)};
const latest={...first,row:31};
const edo={...latest,column:'DP',value:operators};
const legacy={...latest,value:'Historical free text\nSecond line'};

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

const html='<span '+selector+'=""></span>';
const old={clipboard:{values:[[{value:observers,source:first}]],text:observers,linkedCopyId:'old'}};
assert.deepEqual(makeParser(old,{single:latest})(observers,false,{html}),[[{value:observers,source:latest}]]);
assert.deepEqual(makeParser()(legacy.value.replace('\n','\r\n'),false,{copiedCell:JSON.stringify(legacy)}),
  [[{value:legacy.value,source:legacy}]]);
assert.deepEqual(makeParser()('Unrelated text',false,{copiedCell:JSON.stringify(legacy)}),[[{value:'Unrelated text'}]]);

const pairedText=observers+'\t'+operators;
const oldRange={clipboard:{values:[[{value:observers,source:first},{value:operators,source:{...edo,row:30}}]],
  text:pairedText,linkedCopyId:'old'}};
assert.deepEqual(makeParser(oldRange,{range:[[latest,edo]]})(pairedText,false,{html}),
  [[{value:observers,source:latest},{value:operators,source:edo}]]);
assert.deepEqual(makeParser(oldRange)(pairedText,false,{html:''}),[[{value:observers},{value:operators}]]);
console.log('Observer clipboard keeps the verified source for a single cell, legacy multiline text and paired AG/DP ranges.');
