'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const fetch = scope?.request ?? window.fetch.bind(window);
  const dialog=document.getElementById('trip-transport-dialog');
  if (!dialog) return;
  const form=dialog.querySelector('form');
  const addDialog=document.getElementById('trip-transport-add-dialog');
  const addForm=addDialog.querySelector('form');
  const addVehicle=addDialog.querySelector('[data-transport-add-vehicle]');
  const addDriver=addDialog.querySelector('[data-transport-add-driver]');
  const addSave=addForm.querySelector('button[type=submit]');
  const addCancel=addForm.querySelector('[data-transport-add-cancel]');
  const addTitles={tractor:'Добавить тягач',trailer:'Добавить полуприцеп',driver:'Добавить водителя'};
  let addition;
  const save=form.querySelector('button[type="submit"]');
  const cancel=dialog.querySelector('[data-transport-cancel]');
  const copyData=dialog.querySelector('[data-transport-copy-data]');
  const clearAssignment=dialog.querySelector('[data-transport-clear-assignment]');
  const clearExpense=dialog.querySelector('[data-transport-clear-expense]');
  const status=dialog.querySelector('[data-transport-status]');
  const fleetStatus=dialog.querySelector('[data-transport-fleet-status]');
  const saveError=dialog.querySelector('[data-transport-error]');
  const addError=addDialog.querySelector('[data-transport-add-error]');
  const fields=dialog.querySelector('[data-transport-fields]');
  const carrierLock=dialog.querySelector('[data-transport-carrier-delivered]');
  const driverGroup=dialog.querySelector('[data-transport-driver-row]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const restrictDates=document.querySelector('meta[name="workspace-date-restrictions"]')?.content!=='off';
  const driverCalendars=Array.from(addDriver.querySelectorAll('[data-calendar-kind]'),field=>{
    const kind=field.dataset.calendarKind;
    window.VitrineCompactInput.documentDate.bind(field);
    const max=restrictDates && ['birth-date','passport-issued'].includes(kind) ? window.VitrineCalendar.todayKey() : '9999-12-31';
    return window.VitrineCalendar.attach(addDialog,field,{kind,min:restrictDates ? '1900-01-01' : '1000-01-01',max});
  });
  for (const phone of addDriver.querySelectorAll('input[type="tel"]')) window.VitrineCompactInput.phone.bind(phone);
  const passportNumber=addForm.elements.namedItem('G');
  window.VitrineCompactInput.passportNumber.bind(passportNumber);
  window.VitrineCompactInput.passportDepartment.bind(addForm.elements.namedItem('J'));
  const text=(label,value='')=>({value,label});
  const emptyFleet={tractors:[],trailers:[]};
  let active;

  function explainOrder(warning) {
    return warning?.showModal && window.VitrineTripDelivered?.tripOrderHint(warning.message);
  }
  function showError(field,message) {
    field.textContent=message;
    field.hidden=false;
  }
  function assignmentWarning(state,carrierKey) {
    if (carrierKey!==state.originalCarrier) return {message:'Изменение перевозчика ещё не сохранено.',showModal:true};
    if (!carrierKey) return (state.data.clearAssignmentToken || state.data.clearAssignmentExpenseToken) ?
      {message:'Для нового назначения сначала выберите перевозчика и сохраните расход в столбце Y.',showModal:false} :
      {message:'Перевозчик пока не назначен.',showModal:true};
    return state.data.expenseSaved ? null :
      {message:'Сначала сохраните расход в столбце Y.',showModal:false};
  }
  async function readResult(response) {
    const result=await response.json();
    if (!response.ok || result.error) throw Object.assign(new Error(result.error?.message || 'Не удалось получить данные рейса.'),
      {code:result.error?.code,field:result.error?.details?.field});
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
    if (addTitles[key]) {
      const pickerRow=document.createElement('div');
      pickerRow.className='vitrine-transport-picker';
      const trigger=document.createElement('button');
      trigger.type='button';
      trigger.className='btn btn-secondary';
      trigger.textContent='+';
      trigger.title=addTitles[key];
      trigger.setAttribute('aria-label',addTitles[key]);
      trigger.setAttribute('aria-haspopup','dialog');
      trigger.addEventListener('click',()=>openAddition(key,trigger));
      pickerRow.append(control.element,trigger);
      wrap.append(pickerRow);
      control.addButton=trigger;
    }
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
    const savedCarrier=state.originalCarrier;
    state.assignmentWarning=assignmentWarning(state,carrierKey);
    const assignmentsLocked=Boolean(state.assignmentWarning);
    const transport=[carrierKey,tractorKey,trailerKey];
    state.transportChanged=Boolean(state.initial && transport.some((value,index)=>value!==state.initial.transport[index]));
    state.driverChanged=Boolean(state.initial && driverKey!==state.initial.driver);
    const validTransport=carrierKey!==null && carrierKey===state.carrierId && (tractorKey==='' || Boolean(tractor))
      && (trailerKey==='' || Boolean(tractor && trailer)) && (!state.transportChanged || carrierKey!=='legacy');
    const validDriver=driverKey!==null && (!state.driverChanged || (!assignmentsLocked && driverKey!=='legacy'));
    const canSaveTransport=state.transportChanged && (!assignmentsLocked || carrierKey!==savedCarrier);
    state.fieldStatuses={};
    for (const [column,identity] of [['S',carrierKey],['P',driverKey]]) {
      const entry=state.colors[column];
      if (!entry) continue;
      const initial=identity===entry.initialIdentity ? entry.initialStatus : '';
      if (identity!==null && identity!==entry.identity) {
        entry.identity=identity;
        entry.picker.replaceOptions(entry.options(),initial);
      }
      const disabled=state.saving || !identity || (column==='S' && Boolean(carrierLocked));
      const field=entry.picker.field;
      field.disabled=disabled;
      const code=entry.picker.resolveValue();
      const fill=identity ? entry.colorFor(code) : '';
      if (fill && field.dataset.displayColor!==fill) window.VitrineDisplay?.paint(field,fill);
      if (!fill && Object.hasOwn(field.dataset,'displayColor')) {
        delete field.dataset.displayColor;
        field.style.removeProperty('--vitrine-swatch-fill');
        field.style.removeProperty('--vitrine-swatch-ink');
      }
      if (!disabled && code!==null && code!==initial) state.fieldStatuses[column]=code;
    }
    state.ready=(canSaveTransport || state.driverChanged || Object.keys(state.fieldStatuses).length>0) && validTransport && validDriver;
    save.disabled=state.saving || !state.ready;
    clearAssignment.hidden=!state.data.clearAssignmentToken || Boolean(carrierLocked);
    clearAssignment.disabled=state.saving || state.transportChanged || state.driverChanged || Object.keys(state.fieldStatuses).length>0;
    clearExpense.hidden=!state.data.clearAssignmentExpenseToken || Boolean(carrierLocked);
    clearExpense.disabled=clearAssignment.disabled;
    const useSavedTransport=!state.transportChanged && (carrierKey==='legacy' || state.legacyVehicle);
    state.preview=validTransport && validDriver && (carrierKey || driverKey || useSavedTransport) ? {
      ...(!useSavedTransport ? {transport:{carrierId:Number(carrierKey),tractor:tractorKey,trailer:trailerKey}} : {}),
      ...(state.driver && driverKey!=='legacy' ? {driverId:Number(driverKey)} : {}),
    } : null;
    copyData.disabled=state.saving || !state.preview || !window.VitrineTripDetails;
    state.tractor.field.disabled=state.saving || assignmentsLocked || !state.fleet.tractors.length;
    state.trailer.field.disabled=state.saving || assignmentsLocked || !state.fleet.trailers.length;
    const hasCarrier=Boolean(carrierKey && carrierKey!=='legacy' && carrierKey===state.carrierId);
    state.tractor.addButton.disabled=state.trailer.addButton.disabled=state.saving || assignmentsLocked || !hasCarrier;
    if (state.driver) state.driver.field.disabled=state.driver.addButton.disabled=state.saving || assignmentsLocked;
    const warnings=[];
    if (assignmentsLocked) warnings.push(state.assignmentWarning.message);
    if (state.legacyVehicle) warnings.push('Сейчас в рейсе: '+state.data.vehicle+'.');
    if (hasCarrier && !state.fleet.tractors.length) warnings.push('У перевозчика нет тягачей в справочнике.');
    fleetStatus.textContent=warnings.join(' ');
    fleetStatus.hidden=!warnings.length;
  }
  fields.addEventListener('pointerdown',event=>{
    if (event.button===0 && active?.assignmentWarning &&
      event.target.closest('[data-transport-tractor],[data-transport-trailer],[data-transport-driver]')) {
      event.preventDefault();
      explainOrder(active.assignmentWarning);
    }
  },true);

  function attachStatus(state,field,identity) {
    const cell=state.origin.parentElement.querySelector('td[data-column="'+field+'"]');
    if (!cell) return;
    const color=window.VitrineGrid.colorStatusControl(cell,{
      selected:state.data.fieldStatuses?.[field] ?? '',
      inTransport:true,
    });
    if (!color) return;
    state.colors[field]={...color,identity,initialIdentity:identity};
    const slot=dialog.querySelector('[data-transport-party-status="'+field+'"]');
    slot.replaceChildren(color.group);
    slot.hidden=false;
    color.picker.field.addEventListener('change',()=>update(state));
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
    update(state);
  }

  function openAddition(kind,trigger) {
    const state=active;
    if (!state || trigger.disabled || addition) return;
    const driver=kind==='driver';
    addForm.reset();
    addError.hidden=true;
    addDialog.classList.toggle('is-driver-add',driver);
    addDialog.querySelector('[data-transport-add-title]').textContent=addTitles[kind];
    const carrierId=state.carrier.resolveValue();
    addDialog.querySelector('[data-transport-add-carrier]').textContent=
      state.data.carriers.find(option=>option.value===carrierId)?.label ?? '';
    for (const [group,hidden] of [[addVehicle,driver],[addDriver,!driver]]) {
      group.hidden=hidden;
      for (const input of group.querySelectorAll('input')) input.disabled=hidden;
    }
    addition={state,kind,trigger,carrierId,busy:false};
    addDialog.showModal();
    (driver ? addDriver : addVehicle).querySelector('input').focus();
  }

  addForm.addEventListener('submit',async event=>{
    event.preventDefault();
    if (!addition || addition.busy) return;
    const context=addition;
    const {state,kind,carrierId}=context;
    const input=Object.fromEntries(new FormData(addForm));
    const payload={action:'addTripTransportOption',row:Number(state.origin.dataset.row),kind,
      ...(kind==='driver' ? {driver:input} : {carrierId:Number(carrierId),vehicle:input})};
    const focused=document.activeElement;
    addError.hidden=true;
    context.busy=addSave.disabled=addCancel.disabled=true;
    try {
      const response=await fetch(window.VitrineGridScope.url('/api/vitrine/cell'),{
        method:'POST',credentials:'same-origin',signal:state.request.signal,
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(payload)
      });
      const result=await readResult(response);
      if (kind==='driver') {
        state.driverOptions.push(result.option);
        state.driver.replaceOptions(state.driverOptions,result.option.value);
        update(state);
      } else {
        state.data.fleets[carrierId]=result.fleet;
        showFleet(state,kind==='tractor' ? result.option.value : state.tractor.resolveValue(),
          kind==='trailer' ? result.option.value : state.trailer.resolveValue());
      }
      addDialog.close();
      window.PlanexNotifications.show({tone:'success',message:kind==='driver' ? 'Водитель добавлен.' : 'Транспорт добавлен.'});
    } catch (error) {
      let explained=false;
      if (error.code==='trip_transport_expense_required') {
        state.data.expenseSaved=false;
        update(state);
        explained=explainOrder(state.assignmentWarning);
      }
      if (!explained && !state.request.signal.aborted) {
        showError(addError,error.message);
        if (kind==='driver' && error.code==='invalid_documents' && error.field===passportNumber.name) {
          passportNumber.focus();
        }
      }
    } finally {
      context.busy=addSave.disabled=addCancel.disabled=false;
      if (addDialog.open && addForm.contains(focused) && !addForm.contains(document.activeElement)) {
        focused.focus({preventScroll:true});
      }
    }
  });
  addCancel.addEventListener('click',()=>addDialog.close());
  addDialog.addEventListener('cancel',event=>{if (addition?.busy) event.preventDefault();});
  addDialog.addEventListener('close',()=>{
    for (const picker of driverCalendars) picker?.close();
    const trigger=addition?.trigger;
    addition=null;
    if (trigger?.isConnected && !trigger.disabled) trigger.focus({preventScroll:true});
  });

  async function open(origin,firstCharacter=null) {
    if (!origin || active || window.VitrineGrid.editing()) return;
    if (window.VitrineTripDelivered?.blocked(origin)) return;
    const state={origin,request:new AbortController(),saving:false,colors:{}};
    const signal=state.request.signal;
    const number=Number(origin.dataset.row);
    active=state;
    window.VitrineGrid.select(origin);
    fields.hidden=true;
    saveError.hidden=true;
    status.hidden=false;
    status.textContent='Загрузка…';
    save.disabled=true;
    copyData.disabled=true;
    clearAssignment.hidden=true;
    clearExpense.hidden=true;
    dialog.showModal();
    try {
      const url=window.VitrineGridScope.url('/api/vitrine/rows',{tripTransportRow:number});
      const data=await readResult(await fetch(url,{signal,cache:'no-store'}));
      if (signal.aborted) return;
      const carriers=[text('Без перевозчика'),...data.carriers];
      const initial=data.carrierId || (data.carrierLabel ? 'legacy' : '');
      if (initial==='legacy') carriers.splice(1,0,text(data.carrierLabel,'legacy'));
      state.data=data;
      state.originalCarrier=initial;
      for (const slot of fields.querySelectorAll('[data-transport-party-status]')) slot.hidden=true;
      state.carrier=picker('carrier','Перевозчик',carriers,initial);
      attachStatus(state,'S',initial);
      state.tractor=picker('tractor','Тягач',[], '',true);
      state.trailer=picker('trailer','Полуприцеп',[], '',true);
      driverGroup.hidden=!data.drivers;
      if (data.drivers) {
        const drivers=[text('Без водителя'),...data.drivers];
        const driverId=data.driverId || (data.driverLabel ? 'legacy' : '');
        if (driverId==='legacy') drivers.splice(1,0,text(data.driverLabel,'legacy'));
        state.driver=picker('driver','Водитель',drivers,driverId);
        state.driverOptions=drivers;
        attachStatus(state,'P',driverId);
      }
      state.carrier.field.addEventListener('change',()=>{
        const next=state.carrier.resolveValue();
        if (next===null || next===state.carrierId) return;
        const sameAsOriginal=next===initial;
        if (state.driver && !sameAsOriginal) state.driver.replaceOptions(state.driverOptions,state.initial.driver);
        showFleet(state,data.tractor,data.trailer,sameAsOriginal);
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
      const first=[...(origin.dataset.column==='P' ? [state.driver] : []),state.carrier,state.tractor,state.trailer,state.driver]
        .find(control=>control && !control.field.disabled);
      (first?.field ?? cancel).focus();
      if (firstCharacter!==null && first===state.carrier) {
        first.field.value=firstCharacter;
        first.field.dispatchEvent(new Event('input',{bubbles:true}));
      }
      if (!data.clearAssignmentToken && !data.clearAssignmentExpenseToken && state.assignmentWarning && ['O','P'].includes(origin.dataset.column)) {
        explainOrder(state.assignmentWarning);
      }
    } catch (error) {
      if (signal.aborted) return;
      status.hidden=true;
      showError(saveError,error.message || 'Не удалось загрузить транспорт рейса.');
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

  form.addEventListener('submit',event=>{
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
      ...(Object.keys(state.fieldStatuses).length ? {fieldStatuses:state.fieldStatuses,carrierRevision,driverRevision} : {}),
      ...(draft?.dataset.tripDraftAnchor ? {draftAnchor:Number(draft.dataset.tripDraftAnchor)} : {}),
      ...(draft?.hasAttribute('data-trip-day-slot') ? {draftDaySlot:true} : {}),
      ...(draft?.hasAttribute('data-trip-transit-draft') ? {draftTransit:true} : {})};
    submit(state,payload);
  });

  clearAssignment.addEventListener('click',()=>{
    const state=active;
    if (!state?.data?.clearAssignmentToken || clearAssignment.disabled) return;
    submit(state,{action:'clearCancelledTripTransport',row:Number(state.origin.dataset.row),rowToken:state.data.clearAssignmentToken});
  });

  clearExpense.addEventListener('click',()=>{
    const state=active;
    if (!state?.data?.clearAssignmentExpenseToken || clearExpense.disabled) return;
    submit(state,{action:'clearTripTransportAndExpense',row:Number(state.origin.dataset.row),rowToken:state.data.clearAssignmentExpenseToken});
  });

  async function submit(state,payload) {
    const origin=state.origin;
    const clearingExpense=payload.action==='clearTripTransportAndExpense';
    const clearing=clearingExpense || payload.action==='clearCancelledTripTransport';
    const signature=JSON.stringify(payload);
    if (state.signature!==signature) {
      state.signature=signature;
      state.requestId=crypto.randomUUID();
    }
    const returnFocus=document.activeElement;
    const inlineExpenseHint=Boolean(state.originalCarrier) && state.carrier.resolveValue()===state.originalCarrier;
    saveError.hidden=true;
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
      const write=(window.VitrineTripDelivered?.write(fetch,url,options,{inlineExpenseHint}) ?? fetch(url,options)).then(readResult);
      const rowChange=write.then(value=>clearing || Boolean(value.createdRow || value.carrierChanged),()=>false);
      if (clearing) window.VitrineRows.trackRowWrite(state.requestId+(clearingExpense ? '.s' : ''),rowChange);
      else for (const field of ['o','s','p']) window.VitrineRows.trackRowWrite(state.requestId+'.'+field,rowChange);
      result=await write;
      if (!result.createdRow) {
        for (const patch of result.patches) window.VitrineRows.patch(patch);
        if (typeof result.fleetDocumentValue==='string') {
          window.VitrineRows.applyFleetDocuments(origin.dataset.row,result.fleetDocumentValue,clearing || payload.driverId===0);
        }
      }
      dialog.close();
      const expenseReset=window.VitrineTripDelivered?.notifyCarrierExpenseReset(result.patches.map(patch=>patch.carrierExpenseReset));
      if (result.createdRow) {
        window.VitrineGrid.rememberCreatedTripRows({[origin.dataset.row]:result.createdRow});
        await window.VitrineRows.refreshManifest({keepViewport:true,filledDrafts:[origin.dataset.row]});
      } else if (clearing) {
        await window.VitrineRows.refreshManifest({keepViewport:true,rowIds:[payload.row]});
        if (!expenseReset) window.PlanexNotifications.show({tone:'success',message:clearingExpense ?
          'Перевозчик, машина и водитель сняты.' : 'Машина и водитель сняты с рейса.'});
      } else if (result.carrierChanged) await window.VitrineRows.refreshManifest({keepViewport:true});
    } catch (error) {
      cancelled=Boolean(window.VitrineTripDelivered?.cancelled(error));
      const expenseMissing=error.code==='trip_transport_expense_required';
      if (expenseMissing) state.data.expenseSaved=false;
      if (!cancelled && !error.tripOrderExplained && !(expenseMissing && inlineExpenseHint && dialog.open)) {
        const message=result ? 'Рейс сохранён. Обновите таблицу.' : error.message;
        if (clearing) window.PlanexNotifications.show({tone:'danger',message});
        else if (dialog.open) showError(saveError,message);
        else window.VitrineTripDelivered?.tripError(message);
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
  }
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
