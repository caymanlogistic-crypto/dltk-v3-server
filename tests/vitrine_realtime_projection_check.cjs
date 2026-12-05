'use strict';

const assert = require('node:assert/strict');
const {createHash,webcrypto}=require('node:crypto');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

const source=fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-rows.js'),'utf8');
const extract=(start,end)=>source.slice(source.indexOf(start),source.indexOf(end,source.indexOf(start)));
const {readRowIdRanges,rangeContainsRow}=vm.runInNewContext(
  extract('function readRowIdRanges(','  let pendingRestoration=')+'; ({readRowIdRanges,rangeContainsRow})'
);
const ranges=[[10,309],[400,601],[900,900]];
assert.equal(readRowIdRanges(ranges),ranges);
assert.equal(readRowIdRanges([[10,309],[309,601]]),null);
assert.equal(readRowIdRanges([[10,9]]),null);
assert.equal(readRowIdRanges([[0,600]]),null);
assert.equal(readRowIdRanges([[10,600.5]]),null);
for (const row of [10,309,400,601,900]) assert.equal(rangeContainsRow(ranges,row),true);
for (const row of [9,310,399,899,901]) assert.equal(rangeContainsRow(ranges,row),false);

const from='2026-12-03',to='2026-12-04';
const oldSlots={before:[[1,10000]],next:1},newSlots={before:[[0,10000]],next:1};
const projectFor=({search='',slots=oldSlots,active=true}={})=>vm.runInNewContext(
  extract('async function projectTripOrder(','  async function refreshManifest(')+'; projectTripOrder',{
    activeTrips:active,ids:[11,12,13],positions:new Map([['11',0],['12',1],['13',2]]),manifestToday:to,
    window:{VitrineCalendar:{todayKey:()=>to}},crypto:webcrypto,TextEncoder,
    dateLayout:{keyAt:index=>[from,from,to][index],groupSlotProjection:day=>day===from ? slots : null},
    requestedSearch:search,appliedSearch:search,appliedTripFilter:'none',noTripFilter:'none',appliedColumnFilters:'{}',
  });
const signature=input=>createHash('sha256').update(JSON.stringify(input)).digest('hex');
const plain=value=>JSON.parse(JSON.stringify(value));

const dateGroups=fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-trip-date-groups.js'),'utf8');
const dateWindow={};
vm.runInNewContext(dateGroups,{window:dateWindow,document:{getElementById:()=>null}});
const dateLayout=dateWindow.VitrineTripDateGroups.create([],true);
const emptyDay={key:'2026-12-07',label:'7 декабря',count:0,rowId:null};
dateLayout.replace([],[{...emptyDay,slots:{before:[[0,10000]],next:1}}]);
assert.equal(dateLayout.draft('-2026120710000').number,10000);
assert.deepEqual(Array.from(dateLayout.rowKeys,key=>dateLayout.draft(key).label),[10,1,2,3,4,5,6,7,8,9]);
const extended=dateLayout.pasteRows('-2026120710000',12,false);
assert.deepEqual(Array.from(extended.extra.values(),slot=>slot.label),[11,12]);
dateLayout.replace([],[{...emptyDay,slots:{before:[[0,10001],[0,2],[0,10000]],next:3}}]);
assert.equal(dateLayout.draft('-2026120710000').label,1);
assert.equal(dateLayout.draft('-2026120710001').label,10);
assert.equal(dateLayout.draft('-2026120702').label,2);

async function checkOrder() {
  const project=projectFor();
  const order={today:to,after:true,slots:[newSlots,null],
    signature:signature([from,to,[11,12],[13],[12],[13,11],[oldSlots,null],[newSlots,null]])};
  assert.deepEqual(plain(await project({row:11,target:13,order})),{
    before:{[from]:[11,12],[to]:[13]},after:{[from]:[12],[to]:[13,11]},slots:{[from]:newSlots},
  });
  assert.equal(await project({row:11,target:13}),null);
  assert.equal(await project({row:11,target:999,order}),null);
  assert.equal(await project({row:11,target:13,order:{...order,after:false}}),null);
  assert.equal(await project({row:11,target:13,order:{...order,today:from}}),null);
  assert.equal(await projectFor({search:'container'})({row:11,target:13,order}),null);
  assert.equal(await projectFor({active:false})({row:11,target:13,order}),null);
  assert.equal(await projectFor({slots:null})({row:11,target:13,order}),null);

  const same={today:to,after:true,slots:[oldSlots,null],
    signature:signature([from,from,[11,12],null,[12,11],null,[oldSlots,null],[oldSlots,null]])};
  assert.deepEqual(plain(await project({row:11,target:12,order:same})),{
    before:{[from]:[11,12]},after:{[from]:[12,11]},slots:{[from]:oldSlots},
  });
}

async function checkDeferredOrderDelivery() {
  const catalog=fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/vitrine-catalog-order.js'),'utf8')
    .replaceAll('\r\n','\n');
  const start=catalog.indexOf('  if (tripOrder) {\n    const remoteOrders');
  const end=catalog.indexOf("  on(window,'vitrine-rows-updated',animateMoves)",start);
  assert.ok(start>=0 && end>start);
  const handlers=new Map(),reads=[];
  let editing=true;
  const dispatch=(row,order)=>handlers.get('workspace:event')({detail:{event:'trip.row.reordered',data:{tableSlug:'vyvoz',row,order}}});
  vm.runInNewContext(catalog.slice(start,end),{
    tripOrder:true,active:()=>true,ownMoves:new Map(),departure:0,setTimeout,
    document:{hidden:false,querySelector:()=>null},
    window:{VitrineGrid:{editing:()=>editing,rangeBusy:()=>false},PlanexNotifications:{show:error=>assert.fail(error.message)},VitrineRows:{
      projectTripOrder:async move=>move.order??null,
      refreshManifest:async event=>reads.push(event.groups??null),
    }},
    rememberMove:()=>{},on:(_target,type,listener)=>handlers.set(type,listener),
  });
  const settle=()=>new Promise(resolve=>setImmediate(resolve));
  const projection={today:to};
  dispatch(11,projection);
  await settle();
  assert.deepEqual(reads,[]);
  editing=false;
  handlers.get('vitrine-editor-closed')();
  await settle();
  assert.deepEqual(reads,[projection]);

  editing=true;
  dispatch(11);
  dispatch(12,projection);
  editing=false;
  handlers.get('vitrine-editor-closed')();
  await settle();
  assert.deepEqual(reads,[projection,null]);
}

Promise.all([checkOrder(),checkDeferredOrderDelivery()]).then(()=>console.log('Realtime projection checks passed')).catch(error=>{
  console.error(error);
  process.exitCode=1;
});
