'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');

const script = readFileSync(join(__dirname,'../app/local-admin/public/assets/vitrine-catalog-order.js'),'utf8');
const firstDay='2026-12-10', otherDay='2026-12-11';
const box={top:0,left:0,right:400,bottom:400};

async function drop({selected,sourceDay=firstDay,selectedDay=firstDay,targetDay=firstDay,
  canChangeDay=true,releaseX=40}) {
  const handlers=new Map(), posts=[], notifications=[], attributes=new Set();
  const scroll={
    hasAttribute:name=>name==='data-trip-row-order' || (canChangeDay && name==='data-trip-row-change-day'),
    addEventListener:(type,handler)=>handlers.set(type,handler),
    getBoundingClientRect:()=>box,
    clientWidth:400,clientHeight:400,clientLeft:0,clientTop:0,
    setPointerCapture(){},hasPointerCapture:()=>true,releasePointerCapture(){},
  };
  const rows={
    closest:()=>scroll,addEventListener(){},
    setAttribute:name=>attributes.add(name),removeAttribute:name=>attributes.delete(name),
  };
  const document={
    body:{dataset:{}},addEventListener(){},
    getElementById:name=>name==='vitrine-rows' ? rows : null,
    querySelector:selector=>selector==='meta[name="csrf-token"]' ? {content:'test-csrf'} : null,
  };
  const source={dataset:{rowNumber:'10',tripDate:sourceDay,rowToken:'first'}},
    second={dataset:{rowNumber:'11',tripDate:selectedDay,rowToken:'second'}};
  const handle={closest:()=>source};
  const originalFocus=document.activeElement=handle;
  const window={
    addEventListener(){},setTimeout(){},requestAnimationFrame:()=>1,cancelAnimationFrame(){},
    VitrineGrid:{editing:()=>false},VitrineRange:{rowSelection:()=>selected},
    VitrineRows:{
      rowViewport:()=>box,
      readRangeRows:async()=>[source,second],
      tripDragPlane:()=>({inside:true,target:{day:targetDay,row:12,after:true}}),
      trackRowWrite(){},
    },
    DltkPaths:{path:value=>value},
    PlanexNotifications:{show:notice=>notifications.push(notice)},
    fetch:async(_url,options)=>{
      posts.push(JSON.parse(options.body));
      return {ok:true,json:async()=>({changed:false})};
    },
  };
  vm.runInNewContext(script,{window,document,URLSearchParams,location:{search:''},crypto:{randomUUID:()=> 'move'}});
  const pointer={pointerId:1,button:0,isPrimary:true,clientX:40,clientY:100,
    target:{closest:()=>handle},preventDefault(){}};
  handlers.get('pointerdown')(pointer);
  const moved={...pointer,clientX:releaseX,clientY:140};
  handlers.get('pointermove')(moved);
  handlers.get('pointerup')(moved);
  await window.VitrineRowOrder.settled();
  assert.equal(document.activeElement,originalFocus);
  assert.equal(attributes.has('data-quick-order-saving'),false);
  return {posts,notifications};
}

(async()=>{
  const group=['10','11'];
  for (const [options,message] of [
    [{selected:group},/только на другую дату/],
    [{selected:group,selectedDay:otherDay},/рейсы одного дня/],
    [{selected:group,selectedDay:otherDay,targetDay:otherDay},/рейсы одного дня/],
    [{selected:group,sourceDay:'undated',selectedDay:'undated',targetDay:'undated'},/рейсы одного дня/],
  ]) {
    const result=await drop(options);
    assert.equal(result.posts.length,0);
    assert.equal(result.notifications.length,1);
    assert.equal(result.notifications[0].tone,'info');
    assert.match(result.notifications[0].message,message);
  }
  for (const options of [{},{targetDay:otherDay},{selectedDay:otherDay}]) {
    const result=await drop({selected:group,canChangeDay:false,...options});
    assert.equal(result.posts.length,0);
    assert.equal(result.notifications.length,1);
    assert.equal(result.notifications[0].tone,'info');
    assert.equal(result.notifications[0].message,
      'У вас нет права менять дату рейсов. Для одиночной перестановки снимите групповое выделение.');
  }
  const moved=await drop({selected:group,targetDay:otherDay});
  assert.deepEqual(moved.posts[0].selection,[{row:10,rowToken:'first'},{row:11,rowToken:'second'}]);
  assert.equal(moved.posts[0].sourceDate,firstDay);
  assert.equal(moved.posts[0].date,otherDay);
  assert.equal(moved.notifications.length,0);
  for (const options of [{selected:['10']},{selected:['11','12']},{selected:['10'],canChangeDay:false}]) {
    const single=await drop(options);
    assert.equal(single.posts.length,1);
    assert.equal(single.posts[0].source,10);
    assert.equal(single.posts[0].selection,undefined);
    assert.equal(single.notifications.length,0);
  }
  for (const options of [{selected:['10'],targetDay:otherDay},{selected:group,releaseX:450},{selected:group,targetDay:null}]) {
    const forbidden=await drop({canChangeDay:false,...options});
    assert.equal(forbidden.posts.length,0);
    assert.equal(forbidden.notifications.length,0);
  }
  console.log('Selected and single trip drag requests and notices passed.');
})().catch(error=>{console.error(error);process.exitCode=1;});
