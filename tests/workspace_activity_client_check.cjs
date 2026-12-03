'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/workspace-activity.js'),'utf8');
const epoch = 1800000000000;
const packets = [], timers = new Map(), storage = new Map();
let now = 0, nextTimer = 0;

function open({table,section,session='test-session'}) {
  const viewEvents = new Map(), documentEvents = new Map();
  const tableNode = {checkVisibility:()=>true};
  let legacyTable = null;
  const legacyRoot = {querySelectorAll:()=>legacyTable ? [legacyTable] : []};
  let onLegacyChange;
  let visible = true;
  const window = {
    addEventListener:(type,callback)=>viewEvents.set(type,callback),
    setTimeout(callback,delay) {
      timers.set(++nextTimer,{when:now+delay,callback});
      return nextTimer;
    },
    clearTimeout:id=>timers.delete(id),
  };
  window.top = window;
  const document = {
    body:{dataset:{workspaceSection:section}},
    getElementById:id=>section && id==='ws-content' ? legacyRoot : null,
    querySelector(selector) {
      if (selector === 'meta[name="csrf-token"]') return {content:'test-csrf'};
      if (selector === 'meta[name="workspace-activity-clock"]') {
        return {content:epoch+now,dataset:{session}};
      }
      if (table && selector.startsWith('.vitrine-table')) return tableNode;
      return null;
    },
    get visibilityState() {return visible ? 'visible' : 'hidden';},
    hasFocus:()=>visible,
    addEventListener:(type,callback)=>documentEvents.set(type,callback),
  };
  vm.runInNewContext(source,{
    window,document,Date:{now:()=>epoch+now},
    performance:{now:()=>1,getEntriesByType:()=>[{responseStart:1}]},
    MutationObserver:class {
      constructor(callback) {this.callback = callback;}
      observe(target) {
        assert.equal(target,legacyRoot);
        onLegacyChange = this.callback;
      }
    },
    sessionStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value),
      removeItem:key=>storage.delete(key)},
    fetch:async (url,options)=>{
      assert.equal(url,'/api/workspace/activity-sample');
      assert.equal(options.headers['X-CSRF-Token'],'test-csrf');
      packets.push({when:now,body:JSON.parse(options.body)});
      return {ok:true,status:204};
    },
  });
  return {
    replaceLegacyTable(present=true) {
      legacyTable = present ? {...tableNode} : null;
      onLegacyChange?.();
    },
    visibility(value) {
      visible = value;
      documentEvents.get('visibilitychange')();
    },
    event(type,fields={}) {viewEvents.get(type)({type,isTrusted:true,...fields});},
    close() {
      viewEvents.get('pagehide')();
      timers.clear();
    },
  };
}

async function advance(until) {
  while (timers.size) {
    const [id,timer] = [...timers].reduce((first,item)=>item[1].when < first[1].when ? item : first);
    if (timer.when > until) break;
    timers.delete(id);
    now = timer.when;
    timer.callback();
    for (let i=0;i<5;i++) await Promise.resolve();
  }
  now = until;
}

function seconds(packet) {
  const reading = [], active = [];
  for (const [minute,readingMask,activeMask] of packet.body.minutes) {
    for (let i=0;i<60;i++) {
      const bit = 1n << BigInt(i), relative = minute+i-epoch/1000;
      if (BigInt('0x'+activeMask) & bit) active.push(relative);
      if (BigInt('0x'+readingMask) & bit) reading.push(relative);
    }
  }
  return {reading,active};
}

(async()=>{
  const table = open({table:true});
  await advance(10400);
  table.event('wheel');
  await advance(16200);
  table.visibility(false);
  await advance(72100);
  assert.equal(packets.length,1);
  assert.deepEqual(seconds(packets[0]),{reading:[0,1,2,3,4,5,6,7,8,9,13,14,15,16],active:[10,11,12]});

  table.visibility(true);
  table.event('input',{isTrusted:false});
  await advance(78400);
  table.event('pointerdown');
  await advance(78700);
  table.close();
  assert.equal(packets.length,1);

  const report = open({table:false});
  await advance(120100);
  assert.equal(packets.length,2);
  assert.ok(packets[1].when-packets[0].when>=60000);
  assert.deepEqual(seconds(packets[1]),{reading:[],active:[78]});

  report.event('keydown');
  await advance(121100);
  report.close();
  open({table:false,session:'another-session'});
  await advance(200000);
  assert.equal(packets.length,2);

  const history = open({section:'history',session:'legacy-history'});
  await advance(210000);
  history.replaceLegacyTable();
  await advance(240000);
  history.replaceLegacyTable(false);
  history.replaceLegacyTable();
  await advance(270100);
  assert.equal(packets.length,3);
  assert.deepEqual(seconds(packets[2]),{reading:Array.from({length:60},(_,i)=>210+i),active:[]});
  history.replaceLegacyTable();
  await advance(340000);
  history.close();
  assert.equal(packets.length,3);

  for (const section of ['reports','catalogs','activity']) {
    const count = packets.length;
    const page = open({section,session:section});
    await advance(now+500);
    page.replaceLegacyTable();
    await advance(now+2100);
    page.close();
    assert.equal(packets.length-count,section==='activity' ? 0 : 1);
  }
  console.log('Workspace activity sampling and delivery checks passed.');
})().catch(error=>{console.error(error);process.exitCode=1;});
