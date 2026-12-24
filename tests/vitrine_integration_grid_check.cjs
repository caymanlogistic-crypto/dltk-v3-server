'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Element extends EventTarget {
  constructor() {
    super();
    this.attributes = new Map();
    this.dataset = {};
    this.isConnected = true;
  }
  setAttribute(name,value) { this.attributes.set(name,value); }
  getAttribute(name) { return this.attributes.get(name); }
  removeAttribute(name) { this.attributes.delete(name); }
}

const unchecked = 'Проверка ещё не проводилась.';
const lastCheck = {outcome:'ok',message:'Telegram подтвердил данные бота.'};
const checked = lastCheck.message+' 03.12.2026 10:00 МСК';
const provider = {version:1,enabled:true,saved:{apiUrl:true},canCheck:true,lastCheck:null,checkText:unchecked};
const items = new Map(['toggle','save','check','cancel','status'].map(name=>[name,new Element()]));
items.get('toggle').setAttribute('aria-pressed','true');
items.get('status').textContent = unchecked;
const eye = new Element();
const field = Object.assign(new Element(),{
  type:'password',placeholder:'Сохранён',dataset:{integrationKey:'apiUrl',integrationKeyLabel:'Адрес OData'},
  parentElement:{querySelector:()=>eye},
  focus() { document.activeElement = field; },
});
const row = Object.assign(new Element(),{
  dataset:{integrationProvider:'onec-live',integrationTitle:'1С ДЛТК (Боевая)',integrationVersion:'1'},
  querySelector:selector=>items.get(selector.slice(18,-1)),
  querySelectorAll:()=>[field],
  contains(element) { return element===field; },
});
const table = Object.assign(new Element(),{querySelectorAll:()=>[row]});
const form = new Element();
const document = Object.assign(new Element(),{
  querySelector:selector=>selector.endsWith('.vitrine-table') ? table : {content:''},
  getElementById:()=>form,
  activeElement:null,body:new Element(),
});
const browser = new Element();
const requests = [], refreshes = [];
let manifest = [1,2,3], fail = false, finishRefresh;
const notices = [];
browser.PlanexNotifications = {show(notice) { notices.push(notice); }};
browser.fetch = async (_,options)=>{
  const body = JSON.parse(options.body);
  requests.push(body.action);
  if (fail) {
    field.value = '';
    field.dispatchEvent(new Event('input'));
    document.activeElement = document.body;
    return {ok:false,json:async()=>({error:{message:'Проверьте формат ключей.'}})};
  }
  if (body.action==='check') Object.assign(provider,{lastCheck,checkText:checked});
  if (body.action==='save') Object.assign(provider,{lastCheck:null,checkText:unchecked,version:provider.version+1});
  if (body.action==='toggle') Object.assign(provider,{enabled:body.enabled,version:provider.version+1});
  return {ok:true,json:async()=>({settings:{...provider}})};
};
browser.VitrineRows = {
  refreshManifest(options) {
    refreshes.push({...options});
    return new Promise(resolve=>{
      finishRefresh=()=>{
        // Stand in for a live query whose result includes only rows with the unchecked status.
        manifest = provider.checkText===unchecked ? [1,2,3] : [2,3];
        resolve();
      };
    });
  },
};
const asset = path.join(__dirname,'..','app','local-admin','public','assets','vitrine-integrations.js');
vm.runInNewContext(fs.readFileSync(asset,'utf8'),{document,window:browser,AbortController});

const click = name=>items.get(name).dispatchEvent(new Event('click'));
const submit = ()=>form.dispatchEvent(new Event('submit',{cancelable:true}));
const next = ()=>new Promise(setImmediate);

(async ()=>{
  table.closest = selector=>selector.includes('[data-integration-provider="onec-live"] .auth-password-toggle') ? eye : null;
  for (const key of ['Enter',' ']) {
    let propagationStopped = false;
    const keydown = new Event('keydown',{cancelable:true});
    Object.defineProperties(keydown,{
      key:{value:key},
      stopPropagation:{value:()=>{ propagationStopped = true; }},
    });
    table.dispatchEvent(keydown);
    assert.equal(propagationStopped,true,'The live 1C reveal button keeps its keyboard activation in the integration grid');
    assert.equal(keydown.defaultPrevented,false,'The reveal button uses the native button action');
  }

  click('check');
  await next();
  assert.equal(items.get('status').textContent,checked,JSON.stringify(notices));
  assert.deepEqual(refreshes,[{keepViewport:true,filtersChanged:true}]);
  assert.equal(items.get('check').disabled,true);
  finishRefresh();
  await next();
  assert.deepEqual(manifest,[2,3]);

  click('toggle');
  await next();
  assert.equal(refreshes.length,1);

  field.value = 'Synthetic replacement';
  field.dispatchEvent(new Event('input'));
  fail = true;
  submit();
  await next();
  assert.equal(refreshes.length,1);
  assert.equal(field.value,'Synthetic replacement');
  assert.equal(document.activeElement,field,'Rejected OData address returns focus to the retained draft');
  assert.equal(items.get('save').disabled,false);
  assert.equal(items.get('cancel').disabled,false);
  assert.equal(items.get('check').disabled,true);

  fail = false;
  submit();
  await next();
  assert.equal(items.get('status').textContent,unchecked);
  assert.equal(refreshes.length,2);
  finishRefresh();
  await next();
  assert.deepEqual(manifest,[1,2,3]);
  assert.deepEqual(requests,['check','toggle','save','save']);
  console.log('Integration grid reconciles changed check results.');
})().catch(error=>{console.error(error);process.exitCode=1;});
