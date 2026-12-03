'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const fetch = scope?.request ?? window.fetch.bind(window);
  const dialog=document.getElementById('trip-transport-dialog');
  if (!dialog) return;
  const form=dialog.querySelector('form');
  const save=form.querySelector('button[type="submit"]');
  const cancel=dialog.querySelector('[data-transport-cancel]');
  const copyData=dialog.querySelector('[data-transport-copy-data]');
  const status=dialog.querySelector('[data-transport-status]');
  const fleetStatus=dialog.querySelector('[data-transport-fleet-status]');
  const fields=dialog.querySelector('[data-transport-fields]');
  const carrierLock=dialog.querySelector('[data-transport-carrier-delivered]');
  const driverGroup=dialog.querySelector('[data-transport-driver]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const text=(label,value='')=>({value,label});
  const emptyFleet={tractors:[],trailers:[]};
  let active;

  function notify(message) {
    window.PlanexNotifications.show({tone:'danger',message});
  }
  async function readResult(response) {
    const result=await response.json();
    if (!response.ok || result.error) throw Object.assign(new Error(result.error?.message || 'Не удалось получить данные рейса.'),{code:result.error?.code});
    return result;
  }
  function picker(key,label,options,initial,vehicle=false) {
    const wrap=dialog.querySelector('[data-transport-'+key+']');
    const title=document.createElement('label');
    const control=window.VitrineSelect.create(options,initial,{searchable:true,showLabels:true,floating:true,
      ...(vehicle ? {searchKey:window.VitrineSelect.vehicleSearchKey} : {})});
    title.className='field-label';
    title.textContent=label;
    title.htmlFor=control.field.id='vitrine-transport-'+key;
    wrap.replaceChildren(title,control.element);
    return control;
  }
  function update(state) {
    const carrierLocked=window.VitrineTripDelivered?.lockedRow(state.origin.closest('tr'));
    state.carrier.field.disabled=state.saving || Boolean(carrierLocked);
    carrierLock.hidden=!carrierLocked;
    const carrierKey=state.carrier.resolveValue();
    const tractorKey=state.tractor.resolveValue();
    const trailerKey=state.trailer.resolveValue();
    const driverKey=state.driver ? state.driver.resolveValue() : '';
    const tractor=state.fleet.tractors.find(option=>option.value===tractorKey);
    const trailer=state.fleet.trailers.find(option=>option.value===trailerKey);
    const transport=[carrierKey,tractorKey,trailerKey];
    state.transportChanged=Boolean(state.initial && transport.some((value,index)=>value!==state.initial.transport[index]));
    state.driverChanged=Boolean(state.initial && driverKey!==state.initial.driver);
    const validTransport=carrierKey!==null && carrierKey===state.carrierId && (tractorKey==='' || Boolean(tractor))
      && (trailerKey==='' || Boolean(tractor && trailer)) && (!state.transportChanged || carrierKey!=='legacy');
    const validDriver=driverKey!==null && (!state.driverChanged || driverKey!=='legacy');
    state.ready=(state.transportChanged || state.driverChanged) && validTransport && validDriver;
    save.disabled=state.saving || !state.ready;
    const useSavedTransport=!state.transportChanged && (carrierKey==='legacy' || state.legacyVehicle);
    state.preview=validTransport && validDriver && (carrierKey || driverKey || useSavedTransport) ? {
      ...(!useSavedTransport ? {transport:{carrierId:Number(carrierKey),tractor:tractorKey,trailer:trailerKey}} : {}),
      ...(state.driver && driverKey!=='legacy' ? {driverId:Number(driverKey)} : {}),
    } : null;
    copyData.disabled=state.saving || !state.preview || !window.VitrineTripDetails;
    state.tractor.field.disabled=state.saving || !state.fleet.tractors.length;
    state.trailer.field.disabled=state.saving || !state.fleet.trailers.length;
    if (state.driver) state.driver.field.disabled=state.saving;
  }
  function showFleet(state,tractor='',trailer='',initial=false) {
    const carrier=state.carrier.resolveValue();
    const fleet=state.data.fleets[carrier] ?? emptyFleet;
    state.carrierId=carrier;
    state.fleet=fleet;
    state.tractor.field.value=state.trailer.field.value='';
    state.tractor.replaceOptions([text('Выберите тягач'),...fleet.tractors],tractor);
    state.trailer.replaceOptions([text('Без полуприцепа'),...fleet.trailers],state.tractor.resolveValue() ? trailer : '');
    state.legacyVehicle=initial && state.data.vehicle
      && (state.tractor.resolveValue()!==tractor || state.trailer.resolveValue()!==trailer);
    const warnings=[];
    if (state.legacyVehicle) warnings.push('Сейчас в рейсе: '+state.data.vehicle+'.');
    if (carrier && carrier!=='legacy' && !fleet.tractors.length) warnings.push('У перевозчика нет тягачей в справочнике.');
    fleetStatus.textContent=warnings.join(' ');
    fleetStatus.hidden=!warnings.length;
    update(state);
  }

  async function open(origin,firstCharacter=null) {
    if (!origin || active || window.VitrineGrid.editing()) return;
    if (window.VitrineTripDelivered?.blocked(origin)) return;
    const state={origin,request:new AbortController(),saving:false};
    const signal=state.request.signal;
    const number=Number(origin.dataset.row);
    active=state;
    window.VitrineGrid.select(origin);
    fields.hidden=true;
    status.hidden=false;
    status.textContent='Загрузка…';
    save.disabled=true;
    copyData.disabled=true;
    dialog.showModal();
    try {
      const url=window.VitrineGridScope.url('/api/vitrine/rows',{tripTransportRow:number});
      const data=await readResult(await fetch(url,{signal,cache:'no-store'}));
      if (signal.aborted) return;
      const carriers=[text('Без перевозчика'),...data.carriers];
      const initial=data.carrierId || (data.carrierLabel ? 'legacy' : '');
      if (initial==='legacy') carriers.splice(1,0,text(data.carrierLabel,'legacy'));
      state.data=data;
      state.carrier=picker('carrier','Перевозчик',carriers,initial);
      state.tractor=picker('tractor','Тягач',[], '',true);
      state.trailer=picker('trailer','Полуприцеп',[], '',true);
      driverGroup.hidden=!data.drivers;
      if (data.drivers) {
        const drivers=[text('Без водителя'),...data.drivers];
        const driverId=data.driverId || (data.driverLabel ? 'legacy' : '');
        if (driverId==='legacy') drivers.splice(1,0,text(data.driverLabel,'legacy'));
        state.driver=picker('driver','Водитель',drivers,driverId);
      }
      state.carrier.field.addEventListener('change',()=>{
        const next=state.carrier.resolveValue();
        if (next===null || next===state.carrierId) return;
        const sameAsOriginal=next===initial;
        showFleet(state,sameAsOriginal ? data.tractor : state.tractor.resolveValue(),
          sameAsOriginal ? data.trailer : state.trailer.resolveValue(),sameAsOriginal);
      });
      state.tractor.field.addEventListener('change',()=>{
        if (state.tractor.resolveValue()==='') state.trailer.field.value='';
      });
      for (const control of [state.carrier,state.tractor,state.trailer,state.driver].filter(Boolean)) {
        control.field.addEventListener('input',()=>update(state));
        control.field.addEventListener('change',()=>update(state));
      }
      fields.hidden=false;
      status.hidden=true;
      showFleet(state,data.tractor,data.trailer,true);
      state.initial={transport:[initial,state.tractor.resolveValue(),state.trailer.resolveValue()],
        driver:state.driver?.resolveValue() ?? ''};
      update(state);
      const first=[state.carrier,state.tractor,state.trailer,state.driver].find(control=>control && !control.field.disabled);
      (first?.field ?? cancel).focus();
      if (firstCharacter!==null && first===state.carrier) {
        first.field.value=firstCharacter;
        first.field.dispatchEvent(new Event('input',{bubbles:true}));
      }
    } catch (error) {
      if (signal.aborted) return;
      status.textContent='Не удалось загрузить транспорт рейса.';
      notify(error.message);
    }
  }

  window.VitrineTripTransport=Object.freeze({open});
  scope?.on(window,'vitrine-trip-delivered-changed',event=>{
    if (active?.carrier && active.origin.dataset.row===event.detail.row) update(active);
  });

  copyData.addEventListener('click',()=>{
    active.showDetails=true;
    dialog.close();
  });

  form.addEventListener('submit',async event=>{
    event.preventDefault();
    const state=active;
    if (!state?.ready || state.saving) return;
    const origin=state.origin;
    const draft=origin.closest('[data-trip-draft]');
    const {baseHash,vehicleRevision,carrierRevision,driverRevision}=state.data;
    const payload={action:'saveTripTransport',row:Number(origin.dataset.row),baseHash,transportChanged:state.transportChanged,
      ...(state.transportChanged ? {vehicleRevision,carrierRevision,carrierId:Number(state.carrier.resolveValue()),
        tractor:state.tractor.resolveValue(),trailer:state.trailer.resolveValue()} : {}),
      ...(state.driverChanged ? {driverRevision,driverId:Number(state.driver.resolveValue())} : {}),
      ...(draft?.dataset.tripDraftAnchor ? {draftAnchor:Number(draft.dataset.tripDraftAnchor)} : {}),
      ...(draft?.hasAttribute('data-trip-day-slot') ? {draftDaySlot:true} : {})};
    const signature=JSON.stringify(payload);
    if (state.signature!==signature) {
      state.signature=signature;
      state.requestId=crypto.randomUUID();
    }
    const returnFocus=document.activeElement;
    state.saving=true;
    state.carrier.field.disabled=cancel.disabled=true;
    update(state);
    form.setAttribute('aria-busy','true');
    let result;
    let cancelled=false;
    try {
      const url=window.VitrineGridScope.url('/api/vitrine/cell');
      const options={method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({...payload,requestId:state.requestId})};
      const write=(window.VitrineTripDelivered?.write(fetch,url,options) ?? fetch(url,options)).then(readResult);
      const rowChange=write.then(value=>Boolean(value.createdRow || value.carrierChanged),()=>false);
      for (const field of ['o','s','p']) window.VitrineRows.trackRowWrite(state.requestId+'.'+field,rowChange);
      result=await write;
      if (!result.createdRow) {
        for (const patch of result.patches) window.VitrineRows.patch(patch);
        if (typeof result.fleetDocumentValue==='string') {
          window.VitrineRows.applyFleetDocuments(origin.dataset.row,result.fleetDocumentValue,payload.driverId===0);
        }
      }
      dialog.close();
      if (result.createdRow) {
        window.VitrineGrid.rememberCreatedTripRows({[origin.dataset.row]:result.createdRow});
        await window.VitrineRows.refreshManifest({keepViewport:true,filledDrafts:[origin.dataset.row]});
      } else if (result.carrierChanged) await window.VitrineRows.refreshManifest({keepViewport:true});
    } catch (error) {
      cancelled=Boolean(window.VitrineTripDelivered?.cancelled(error));
      if (!cancelled) {
        if (error.code==='trip_delivered_locked') window.PlanexNotifications.show({tone:'info',message:error.message});
        else notify(result ? 'Рейс сохранён. Обновите таблицу.' : error.message);
      }
    } finally {
      state.saving=false;
      state.carrier.field.disabled=cancel.disabled=false;
      form.removeAttribute('aria-busy');
      if (dialog.open) {
        update(state);
        if (cancelled && returnFocus?.isConnected && !returnFocus.disabled) returnFocus.focus({preventScroll:true});
      }
    }
  });
  cancel.addEventListener('click',()=>dialog.close());
  dialog.addEventListener('cancel',event=>{if (active?.saving) event.preventDefault();});
  dialog.addEventListener('close',()=>{
    const state=active;
    active=null;
    if (!state) return;
    if (state.showDetails) {
      state.showDetails=false;
      window.VitrineTripDetails.open(state.origin,{
        preview:state.preview,
        onClose:()=>{
          active=state;
          dialog.showModal();
        },
      });
    } else {
      state.request.abort();
    }
  });
}, ['VitrineTripTransport']);
