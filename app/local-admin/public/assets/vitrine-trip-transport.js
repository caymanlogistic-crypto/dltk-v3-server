'use strict';
(() => {
  const dialog=document.getElementById('trip-transport-dialog');
  if (!dialog) return;
  const form=dialog.querySelector('form');
  const save=form.querySelector('button[type="submit"]');
  const cancel=dialog.querySelector('[data-transport-cancel]');
  const status=dialog.querySelector('[data-transport-status]');
  const fleetStatus=dialog.querySelector('[data-transport-fleet-status]');
  const fields=dialog.querySelector('[data-transport-fields]');
  const summary=dialog.querySelector('[data-transport-summary]');
  const selection=dialog.querySelector('[data-transport-selection]');
  const container=dialog.querySelector('[data-transport-container]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const text=(label,value='')=>({value,label});
  const emptyFleet={tractors:[],trailers:[]};
  let active;

  function notify(message) {
    window.PlanexNotifications.show({tone:'danger',message});
  }
  async function readResult(response) {
    const result=await response.json();
    if (!response.ok || result.error) throw new Error(result.error?.message || 'Не удалось получить данные рейса.');
    return result;
  }
  function picker(key,label,options,initial,vehicle=false) {
    const wrap=dialog.querySelector('[data-transport-'+key+']');
    const title=document.createElement('label');
    const control=window.VitrineSelect.create(options,initial,{searchable:true,showLabels:true,
      ...(vehicle ? {searchKey:window.VitrineSelect.vehicleSearchKey} : {})});
    title.className='field-label';
    title.textContent=label;
    title.htmlFor=control.field.id='vitrine-transport-'+key;
    wrap.replaceChildren(title,control.element);
    return control;
  }
  function update(state) {
    const current=state.carrier.resolveValue();
    const tractor=state.fleet.tractors.find(option=>option.value===state.tractor.resolveValue());
    const trailerKey=state.trailer.resolveValue();
    const trailer=state.fleet.trailers.find(option=>option.value===trailerKey);
    selection.textContent=tractor ? [tractor.plate,trailer?.plate].filter(Boolean).join(' / ') : '—';
    state.ready=Boolean(current && current===state.carrierId && tractor && (trailerKey==='' || trailer));
    save.disabled=state.saving || !state.ready;
    state.tractor.field.disabled=state.saving || !state.fleet.tractors.length;
    state.trailer.field.disabled=state.saving || !state.fleet.trailers.length;
  }
  function showFleet(state,tractor='',trailer='',initial=false) {
    const carrier=state.carrier.resolveValue();
    const fleet=state.data.fleets[carrier] ?? emptyFleet;
    state.carrierId=carrier;
    state.fleet=fleet;
    state.tractor.field.value=state.trailer.field.value='';
    state.tractor.replaceOptions([text('Выберите тягач'),...fleet.tractors],tractor);
    state.trailer.replaceOptions([text('Без полуприцепа'),...fleet.trailers],trailer);
    const legacy=initial && state.data.vehicle
      && (state.tractor.resolveValue()!==tractor || state.trailer.resolveValue()!==trailer);
    const warnings=[];
    if (legacy) warnings.push('Сейчас в рейсе: '+state.data.vehicle+'.');
    if (carrier && carrier!=='legacy' && !fleet.tractors.length) warnings.push('У перевозчика нет тягачей в справочнике.');
    fleetStatus.textContent=warnings.join(' ');
    fleetStatus.hidden=!warnings.length;
    update(state);
  }

  document.addEventListener('click',async event=>{
    const button=event.target.closest('[data-trip-transport-button]');
    if (!button || dialog.open || window.VitrineGrid.editing()) return;
    const origin=button.closest('td');
    const state={origin,request:new AbortController(),saving:false};
    const signal=state.request.signal;
    const number=Number(origin.dataset.row);
    active=state;
    window.VitrineGrid.select(origin);
    fields.hidden=summary.hidden=container.hidden=true;
    status.hidden=false;
    status.textContent='Загрузка…';
    save.disabled=true;
    dialog.showModal();
    try {
      const url=window.VitrineGridScope.url('/api/vitrine/rows',{tripTransportRow:number});
      const data=await readResult(await fetch(url,{signal,cache:'no-store'}));
      if (signal.aborted) return;
      const carriers=[text('Выберите перевозчика'),...data.carriers];
      const initial=data.carrierId || (data.carrierLabel ? 'legacy' : '');
      if (initial==='legacy') carriers.splice(1,0,text(data.carrierLabel,'legacy'));
      state.data=data;
      state.carrier=picker('carrier','Перевозчик',carriers,initial);
      state.tractor=picker('tractor','Тягач',[], '',true);
      state.trailer=picker('trailer','Полуприцеп',[], '',true);
      state.carrier.field.addEventListener('change',()=>{
        if (state.carrier.resolveValue()!==state.carrierId) showFleet(state);
        else update(state);
      });
      for (const control of [state.carrier,state.tractor,state.trailer]) {
        control.field.addEventListener('input',()=>update(state));
        control.field.addEventListener('change',()=>update(state));
      }
      container.textContent=data.container;
      container.hidden=!data.container;
      fields.hidden=summary.hidden=false;
      status.hidden=true;
      showFleet(state,data.tractor,data.trailer,true);
      state.carrier.field.focus();
    } catch (error) {
      if (signal.aborted) return;
      status.textContent='Не удалось загрузить транспорт рейса.';
      notify(error.message);
    }
  });

  form.addEventListener('submit',async event=>{
    event.preventDefault();
    const state=active;
    if (!state?.ready || state.saving) return;
    const origin=state.origin;
    const draft=origin.closest('[data-trip-draft]');
    const {baseHash,vehicleRevision,carrierRevision}=state.data;
    const payload={action:'saveTripTransport',row:Number(origin.dataset.row),baseHash,vehicleRevision,carrierRevision,
      carrierId:Number(state.carrier.resolveValue()),tractor:state.tractor.resolveValue(),trailer:state.trailer.resolveValue(),
      ...(draft?.dataset.tripDraftAnchor ? {draftAnchor:Number(draft.dataset.tripDraftAnchor)} : {})};
    const signature=JSON.stringify(payload);
    if (state.signature!==signature) {
      state.signature=signature;
      state.requestId=crypto.randomUUID();
    }
    state.saving=true;
    state.carrier.field.disabled=cancel.disabled=true;
    update(state);
    form.setAttribute('aria-busy','true');
    let result;
    try {
      const write=fetch(window.VitrineGridScope.url('/api/vitrine/cell'),{method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({...payload,requestId:state.requestId})}).then(readResult);
      window.VitrineRows.trackRowWrite(state.requestId+'.o',write.then(value=>Boolean(value.createdRow),()=>false));
      window.VitrineRows.trackRowWrite(state.requestId+'.s',write.then(value=>Boolean(value.carrierChanged),()=>false));
      result=await write;
      if (!result.createdRow) window.VitrineGrid.applyRangeSave(window.VitrineRows.resolveCell(origin) || origin,result);
      dialog.close();
      if (result.createdRow) {
        await window.VitrineRows.refreshManifest({focus:{row:result.createdRow,column:'O',origin},filledDrafts:[origin.dataset.row]});
      } else if (result.carrierChanged) await window.VitrineRows.refreshManifest({keepViewport:true});
    } catch (error) {
      notify(result ? 'Рейс сохранён. Обновите таблицу.' : error.message);
    } finally {
      state.saving=false;
      state.carrier.field.disabled=cancel.disabled=false;
      form.removeAttribute('aria-busy');
      if (dialog.open) {
        update(state);
        save.focus();
      }
    }
  });
  cancel.addEventListener('click',()=>dialog.close());
  dialog.addEventListener('cancel',event=>{if (active?.saving) event.preventDefault();});
  dialog.addEventListener('close',()=>{
    active?.request.abort();
    active?.origin.focus({preventScroll:true});
    active=null;
  });
})();
