'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets=path.join(__dirname,'../app/local-admin/public/assets');
const terminal='Учебная точка';
const profile={B:'Учебный адрес',C:'Телефон +7 (000) 000-00-84',D:'Въезд через ворота 3.\nКоординаты: 55, 37'};
const details={stock:'Учебный сток',comment:'Комментарий <дежурному>',release:'REL84',validUntil:'10.12.26'};
const expected=[
  'Терминал сдачи: '+terminal,'Сток сдачи: Учебный сток','Комментарий: Комментарий <дежурному>',
  'Релиз сдачи: REL84','Действует до: 10.12.26','Статус сдачи: Учебный статус',profile.B,profile.C,profile.D,
].join('\n');

function mount(view='',offscreen=false) {
  const handlers=new Map();
  const writes=[];
  const row={dataset:{rowNumber:'1',dropoffDetails:JSON.stringify(details)},hasAttribute:name=>name==='data-dropoff-details'};
  const display={dataset:{},get textContent(){return source.textContent;}};
  const source={
    dataset:{row:'1',column:'M',revision:'2',catalogId:'5',referenceId:'6'},
    parentElement:row,textContent:terminal,protected:false,setAttribute(){},
    closest(selector){return selector==='tr' ? row : selector.startsWith('td[') ? this : null;},
    querySelector:selector=>selector==='[data-trip-dropoff-value]' ? display : null,
    hasAttribute(name){return name==='data-no-copy' && this.protected;},
  };
  const adjacent={...source,dataset:{row:'1',column:'N',revision:'0'},textContent:'Учебная заявка',querySelector:()=>null};
  let active=source;
  row.querySelector=selector=>selector.includes('"M"') ? source : adjacent;
  const table={
    closest:()=>null,querySelector:selector=>selector==='.is-current-cell' ? active : null,
    querySelectorAll:()=>[],setAttribute(){},addEventListener(type,receive){handlers.set('table:'+type,receive);},
  };
  const escape=value=>value.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;');
  const document={
    body:{dataset:{workspaceTable:'vyvoz'},hasAttribute:()=>false},
    getElementById:()=>({content:JSON.stringify({[terminal.toLocaleLowerCase('ru')]:profile})}),
    querySelector:selector=>selector==='.vitrine-table' ? table : null,
    createElement(tag){
      if (tag==='br') return {outerHTML:'<br>'};
      const children=[],attributes=new Map();
      return {className:'',textContent:'',classList:{add(){}},insertRow:()=>({insertCell:()=>({})}),
        setAttribute:(name,value)=>attributes.set(name,value),append:value=>children.push(typeof value==='string' ? escape(value) : value.outerHTML),
        get outerHTML(){return `<${tag} class="${this.className}"${[...attributes].map(([key,value])=>` ${key}="${escape(value)}"`).join('')}>${children.join('')||escape(this.textContent)}</${tag}>`;},
      };
    },
    addEventListener(type,receive){handlers.set('document:'+type,receive);},
  };
  class Parser {
    parseFromString(html) {
      return {querySelector:selector=>{
        if (selector.startsWith('.')) return html.includes(selector.slice(1)) ? {} : null;
        const attribute=html.match(/data-dltk-clipboard-dropoff="([^"]+)"/);
        return attribute ? {getAttribute:()=>attribute[1]} : null;
      }};
    }
  }
  class ClipboardItem {
    constructor(formats){this.formats=formats;}
  }
  const window={fetch(){},requestAnimationFrame(){},cancelAnimationFrame(){},addEventListener(type,receive){handlers.set('window:'+type,receive);},
    VitrineGrid:{fieldColorStatusLabel:()=> 'Учебный статус',editing:()=>false,rangeBusy:()=>false,select(cell){active=cell;}},
    PlanexNotifications:{show(){}},
    VitrineGridScope:{currentTripView:view,baseHash:()=> 'base-hash'},
    VitrineRows:{rangeRows:()=>['1'],visibleColumns:()=>['M','N'],cachedRangeRows:()=>[offscreen ? undefined : row],readRangeRows:async()=>[row]},
    ClipboardItem,
  };
  const navigator={clipboard:{async write([item]) {
    writes.push(Object.fromEntries(await Promise.all(
      Object.entries(item.formats).map(async([type,blob])=>[type,await (await blob).text()])
    )));
  }}};
  const context=vm.createContext({window,document,DOMParser:Parser,crypto:{randomUUID:()=> 'proof-id'},navigator,Promise,ClipboardItem,Blob,DOMException});
  for (const script of ['vitrine-dropoff.js','vitrine-grid-range.js']) {
    vm.runInContext(readFileSync(path.join(assets,script),'utf8'),context);
  }
  async function copy(wholeRows=false) {
    const data={};
    await window.VitrineRange.copy(active,{preventDefault(){},clipboardData:{clearData(){},setData:(type,value)=>{data[type]=value;}}},wholeRows,['1']);
    return data;
  }
  function click(target,ctrlKey=false) {
    handlers.get('table:pointerdown')({target,button:0,pointerId:1,ctrlKey,preventDefault(){},stopPropagation(){}});
    handlers.get('window:pointerup')({pointerId:1});
  }
  return {source,adjacent,display,window,handlers,copy,click,writes};
}

(async()=>{
  const {source,adjacent,display,window,handlers,copy,click}=mount();
  window.VitrineDropoff.update(source,{dropoffDetails:{stock:'0',release:''}});
  assert.equal(display.dataset.dropoffRelease,'0','Stock alone stays visible when its value is zero');
  window.VitrineDropoff.update(source,{dropoffDetails:{stock:'',release:'REL84'}});
  assert.equal(display.dataset.dropoffRelease,'REL84');
  window.VitrineDropoff.update(source,{dropoffDetails:{}});
  assert.equal(display.dataset.dropoffRelease,undefined);
  window.VitrineDropoff.update(source,{dropoffDetails:details});
  assert.equal(display.dataset.dropoffRelease,'Учебный сток · REL84');
  const copied=await copy();
  const provenance={html:copied['text/html'],copiedCell:copied['application/x-dltk-cell']};
  const reference=JSON.parse(provenance.copiedCell);
  assert.equal(copied['text/plain'],expected);
  assert.equal(copied['text/plain'],window.VitrineDropoff.copyText(source));
  assert.equal(reference.value,terminal);
  assert.equal(reference.revision,2);
  assert.match(provenance.html,/<br>Координаты: 55, 37/);
  assert.match(provenance.html,/<br>Комментарий: Комментарий &lt;дежурному>/);
  assert.equal(copied['application/x-dltk-range'],undefined);
  const parse=(state,options)=>JSON.stringify(state.VitrineRange.parse(copied['text/plain'],false,options));
  assert.equal(parse(window,provenance),JSON.stringify([[{value:terminal,source:reference}]]));
  assert.equal(parse(mount().window,provenance),JSON.stringify([[{value:terminal,source:reference}]]));
  assert.equal(parse(mount().window,{html:provenance.html}),JSON.stringify([[{value:terminal}]]));
  handlers.get('table:pointerdown')({target:{closest:selector=>selector.startsWith('td[') ? adjacent : null},
    button:0,shiftKey:true,preventDefault(){},stopPropagation(){}});
  assert.equal((await copy())['text/plain'],terminal+'\tУчебная заявка');
  assert.equal((await copy(true))['text/plain'],terminal+'\tУчебная заявка');
  window.VitrineRange.clearSelection();
  click(source);
  click(adjacent,true);
  assert.deepEqual(await copy(),{'text/plain':terminal+'\r\nУчебная заявка'});
  adjacent.textContent='';
  assert.deepEqual(await copy(),{'text/plain':terminal},'A second selected empty cell keeps the separate-list format');
  click(adjacent,true);
  assert.deepEqual(await copy(),copied,'One selected M copies the same full text and provenance as a normal click');
  assert.equal(parse(window,provenance),JSON.stringify([[{value:terminal,source:reference}]]));
  click(source);
  adjacent.protected=true;
  click(adjacent,true);
  assert.deepEqual(await copy(),copied,'Protected positions do not prevent single M copying');
  adjacent.protected=false;
  window.VitrineRange.clearSelection();
  click(source);
  source.textContent='';
  assert.equal((await copy())['text/plain'],'');
  source.textContent=terminal;
  source.protected=true;
  assert.deepEqual(await copy(),{});
  assert.equal((await mount('counterparty-settlements').copy())['text/plain'],terminal);

  const offscreen=mount('',true);
  offscreen.click(offscreen.source);
  offscreen.click(offscreen.adjacent,true);
  offscreen.click(offscreen.adjacent,true);
  assert.deepEqual(await offscreen.copy(),{});
  assert.deepEqual(offscreen.writes.at(-1),{'text/plain':expected,'text/html':provenance.html});
  assert.equal(parse(offscreen.window,{html:provenance.html}),JSON.stringify([[{value:terminal,source:reference}]]));
  console.log('PASS M plain and rich text, single-cell provenance after Ctrl toggle, range shape, empty and protected cells');
})().catch(error=>{console.error(error);process.exitCode=1;});
