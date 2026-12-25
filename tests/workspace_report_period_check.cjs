// Run with node tests/workspace_report_period_check.cjs.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname,'../app/local-admin/public/assets/workspace-report-period.js'),'utf8');
const memory = new Map();
let user = '17';
const sandbox = {
  window:{},URLSearchParams,
  document:{querySelector:()=>({content:user})},
  localStorage:{getItem:key=>memory.get(key),setItem:(key,value)=>memory.set(key,value)}
};
vm.runInNewContext(source,sandbox);
const period = sandbox.window.WorkspaceReportPeriod;

function restore(search='',scope='analytics') {
  const params = new URLSearchParams(search);
  period.restore(params,scope);
  return params.toString();
}
const expected = new URLSearchParams('date=2026-12-22&analyticsPeriod=custom&analyticsTo=2026-12-23');
period.remember(new URLSearchParams('report=carriers&trip=52&'+expected),'analytics');
assert.equal(restore('report=clients'),'report=clients&'+expected);
assert.equal(restore('date=2026-12-24'),'date=2026-12-24');
assert.equal(restore('period=week'),'period=week');
assert.equal(restore('','activity'),'');
user = '21';
assert.equal(restore(),'');
user = '17';
period.normalize(expected,{date:'2026-12-18',analyticsPeriod:'week',from:'2026-12-14',to:'2026-12-20'});
assert.equal(expected.toString(),'date=2026-12-18');
period.remember(expected,'analytics');
assert.equal(restore(),'date=2026-12-18');
const transfer = new URLSearchParams('date=2026-12-25&analyticsPeriod=quarter&analyticsFrom=2026-10-01&analyticsTo=2026-12-25');
period.remember(transfer,'analytics');
assert.equal(restore(),transfer.toString());
period.normalize(transfer,{date:'2026-10-01',to:'2026-12-25',analyticsPeriod:'custom'});
assert.equal(transfer.toString(),'date=2026-10-01&analyticsPeriod=custom&analyticsTo=2026-12-25');
period.remember(new URLSearchParams('date=2026-02-29'),'analytics');
assert.equal(restore(),'');
sandbox.localStorage.getItem = sandbox.localStorage.setItem = ()=>{throw Error('Storage disabled')};
assert.equal(restore('report=carriers'),'report=carriers');
period.remember(expected,'analytics');
console.log('Report period URL, account-specific memory and explicit date precedence passed.');
