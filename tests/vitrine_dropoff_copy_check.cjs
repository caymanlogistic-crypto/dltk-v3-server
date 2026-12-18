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

const htmlIndex=new Map();
const escape=value=>value.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;');
function htmlElement(tag) {
  const children=[],attributes=new Map(),classes=[];
  let contents='';
  const matches=(element,selector)=>{
    const [,name,attribute]=selector.match(/^([a-z]+)?\[([^\]]+)\]$/)??[];
    if (attribute) return (!name || element.tag===name) && element.getAttribute(attribute)!==null;
    const [kind,css]=selector.split('.');
    return (!kind || element.tag===kind) && (!css || element.classList.contains(css));
  };
  const element={tag,nodeName:tag.toUpperCase(),className:'',classList:{add:name=>classes.push(name),contains:name=>element.className.split(' ').includes(name)||classes.includes(name)},
    setAttribute:(name,value)=>attributes.set(name,value),getAttribute:name=>attributes.get(name)??null,
    append:value=>children.push(value),
    insertRow(){const row=htmlElement('tr');children.push(row);return row;},
    insertCell(){const cell=htmlElement('td');children.push(cell);return cell;},
    get rows(){return children;},get cells(){return children;},
    get childNodes(){return children.length ? children.map(child=>typeof child==='string' ? {nodeName:'#text',textContent:child} : child) : [{nodeName:'#text',textContent:contents}];},
    get textContent(){return children.length ? children.map(child=>typeof child==='string' ? child : child.textContent).join('') : contents;},
    set textContent(value){contents=value;children.length=0;},
    querySelectorAll(selector){return children.filter(child=>typeof child!=='string').flatMap(child=>
      [...(matches(child,selector) ? [child] : []),...child.querySelectorAll(selector)]);},
    querySelector(selector){return matches(this,selector) ? this : this.querySelectorAll(selector)[0]??null;},
    get outerHTML(){
      if (tag==='br') return '<br>';
      const className=[this.className,...classes].filter(Boolean).join(' ');
      const html=`<${tag} class="${className}"${[...attributes].map(([key,value])=>` ${key}="${escape(value)}"`).join('')}>${children.map(child=>typeof child==='string' ? escape(child) : child.outerHTML).join('')||escape(contents)}</${tag}>`;
      htmlIndex.set(html,element);
      return html;
    },
  };
  return element;
}

function mount(view='',offscreen=false) {
  const handlers=new Map();
  const writes=[];
  const row={dataset:{rowNumber:'1',dropoffDetails:JSON.stringify(details)},hasAttribute:name=>name==='data-dropoff-details'};
  const display={dataset:{},get textContent(){return source.textContent;}};
  const source={
    dataset:{row:'1',column:'M',revision:'2',catalogId:'5',referenceId:'6',base:'base-hash'},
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
  const document={
    body:{dataset:{workspaceTable:'vyvoz'},hasAttribute:()=>false},
    getElementById:()=>({content:JSON.stringify({[terminal.toLocaleLowerCase('ru')]:profile})}),
    querySelector:selector=>selector==='.vitrine-table' ? table : null,
    createElement:htmlElement,
    addEventListener(type,receive){handlers.set('document:'+type,receive);},
  };
  class Parser {
    parseFromString(html) {
      return {querySelector:selector=>htmlIndex.get(html)?.querySelector(selector)??null};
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
  const navigator={clipboard:{writeText:async text=>writes.push({'text/plain':text}),async write([item]) {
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
  const rectangular=await copy();
  assert.equal(rectangular['text/plain'],'"'+expected+'"\tУчебная заявка');
  assert.match(rectangular['text/html'],/data-dltk-clipboard-dropoff=/);
  assert.match(rectangular['text/html'],/<br>Сток сдачи/);
  const rectangularRaw=JSON.stringify([[{value:terminal,source:reference},{value:'Учебная заявка'}]]);
  const crossTabRect=mount().window.VitrineRange.parse(rectangular['text/plain'],false,{html:rectangular['text/html']});
  assert.equal(JSON.stringify(crossTabRect),rectangularRaw);
  const sameTabRect=window.VitrineRange.parse(rectangular['text/plain'],false,{html:rectangular['text/html']});
  assert.equal(sameTabRect[0][0].value,terminal);
  assert.equal(sameTabRect[0][0].source.value,terminal);
  assert.equal(window.VitrineRange.parse(rectangular['text/plain'],false,{html:''})[0][0].value,expected);
  assert.equal(mount().window.VitrineRange.parse(rectangular['text/plain'].replace('Учебный адрес','Другой адрес'),false,{html:rectangular['text/html']})[0][0].value,expected.replace('Учебный адрес','Другой адрес'));
  assert.equal((await copy(true))['text/plain'],terminal+'\tУчебная заявка');
  window.VitrineRange.clearSelection();
  click(source);
  click(adjacent,true);
  const list=await copy();
  assert.equal(list['text/plain'],expected+'\r\nУчебная заявка');
  assert.match(list['text/html'],/data-dltk-clipboard-dropoff-list/);
  assert.match(list['text/html'],/<br>Сток сдачи/);
  assert.equal(list['application/x-dltk-range'],undefined);
  const listRaw=JSON.stringify([[{value:terminal}],[{value:'Учебная заявка'}]]);
  assert.equal(JSON.stringify(window.VitrineRange.parse(list['text/plain'],false,{html:list['text/html']})),listRaw);
  assert.equal(JSON.stringify(mount().window.VitrineRange.parse(list['text/plain'],false,{html:list['text/html']})),listRaw);
  assert.equal(window.VitrineRange.parse(list['text/plain'],false,{html:''}).length,expected.split('\n').length+1);
  assert.equal(mount().window.VitrineRange.parse(list['text/plain']+'!',false,{html:list['text/html']}).length,expected.split('\n').length+1);
  await window.VitrineRange.copyAsTable(adjacent);
  const aligned=window.VitrineRange.clipboardText(),alignedHtml=window.VitrineRange.clipboardHtml();
  assert.equal(aligned,expected.replaceAll('\n',' ')+'     Учебная заявка');
  assert.match(alignedHtml,/data-dltk-clipboard-dropoff=/);
  assert.match(alignedHtml,/<br>Сток сдачи/);
  assert.equal(JSON.stringify(mount().window.VitrineRange.alignedClipboardValues(aligned,alignedHtml)),JSON.stringify([[{value:terminal},{value:'Учебная заявка'}]]));
  assert.equal(mount().window.VitrineRange.alignedClipboardValues(aligned+'!',alignedHtml),null);
  adjacent.textContent='';
  const listWithEmpty=await copy();
  assert.equal(listWithEmpty['text/plain'],expected,'A second selected empty cell keeps the separate-list format with a full M');
  assert.equal(listWithEmpty['application/x-dltk-range'],undefined);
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

  // The paste budget applies to the actual raw values; dispatch commentary can be much longer.
  const longDisplay=expected+'\n'+('&'.repeat(5900));
  const bulkList=htmlElement('div'),bulkTable=htmlElement('table');
  bulkList.setAttribute('data-dltk-clipboard-dropoff-list','1');
  bulkTable.className='dltk-clipboard-range dltk-clipboard-aligned';
  const listLines=[],tableLines=[];
  for (let index=0;index<40;index++) {
    const container='QARC'+String(index).padStart(7,'0');
    for (const [value,display] of [[container,container],[terminal,longDisplay]]) {
      const item=htmlElement('span');
      item.textContent=display;
      if (value!==display) item.setAttribute('data-dltk-clipboard-dropoff',value);
      if (listLines.length) bulkList.append(htmlElement('br'));
      bulkList.append(item);
      listLines.push(display);
    }
    const row=bulkTable.insertRow();
    row.insertCell().textContent=container;
    const cell=row.insertCell();
    cell.setAttribute('data-dltk-clipboard-dropoff',terminal);
    cell.textContent=longDisplay;
    tableLines.push(container+'     '+longDisplay.replaceAll('\n',' '));
  }
  const bulkListHtml=bulkList.outerHTML,bulkTableHtml=bulkTable.outerHTML;
  assert.ok(bulkListHtml.length>594000 && bulkTableHtml.length>594000,'Escaped dispatch text exceeds the ordinary HTML budget');
  const rawList=mount().window.VitrineRange.formattedDropoffListValues(listLines.join('\r\n'),bulkListHtml);
  assert.equal(rawList.length,80);
  assert.equal(rawList[79][0].value,terminal);
  const rawTable=mount().window.VitrineRange.alignedClipboardValues(tableLines.join('\r\n'),bulkTableHtml);
  assert.equal(rawTable.length,40);
  assert.equal(rawTable[39][1].value,terminal);
  console.log('PASS M plain and rich text, single-cell/link provenance, range and list shape, long dispatch data, empty and protected cells');
})().catch(error=>{console.error(error);process.exitCode=1;});
