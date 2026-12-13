'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const root=document.querySelector('[data-carrier-registers]');
  if (!root) return;
  const q=(name,parent=root)=>parent.querySelector('[data-register-'+name+']');
  const send=scope?.request ?? window.fetch.bind(window);
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const labels={
    prepared:'Сформирован',sent:'Отправлен',received:'Документы получены',mismatch:'Есть расхождения',
    matched:'Сверено',posted:'Разнесено',cancelled:'Отменён',
  };
  const postingUndoInfo='Ctrl+Z в Автовывозе отменяет правки ячеек. Принятый счёт и его разноска сохраняются.';
  const explanations={
    matched:'Совпало',amount:'Разница в суммах',missing:'Рейс не найден в периоде ±14 дней',
    ambiguous:'Подходит несколько рейсов',absent:'Нет строки в полученном реестре',duplicate:'Рейс указан повторно',
    invalid:'Проверьте КТК, дату и суммы',unprovided:'Уточнить сумму по рейсу',
  };
  const money=new Intl.NumberFormat('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});
  const cash=value=>value===null || value===undefined ? '—' : money.format(value/100);
  const date=value=>value?.split('-').reverse().join('.')||'—';
  const moscowTime=new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',day:'2-digit',month:'2-digit',
    year:'numeric',hour:'2-digit',minute:'2-digit'});
  const dateTime=value=>value ? moscowTime.format(new Date(value.slice(0,19).replace(' ','T')+'Z'))+' МСК' : '—';
  const amountValue=value=>value===null || value===undefined ? '' : (value/100).toFixed(2);
  const lists=['list','create','detail','adjustment-detail'];
  const tab=root.dataset.tab;
  const palette=JSON.parse(document.getElementById('vitrine-status-data')?.content || '{}').palette??[];
  const adjustmentColor=palette.find(item=>item.name==='Жёлтый')?.fill;
  const compareForm=q('compare');
  const invoiceFields={invoice:'Номер счёта',invoiceDate:'Дата счёта',total:'Итого по счёту',registerNumber:'Номер нашего реестра'};
  const editedInvoiceFields=new Set();
  const adjustmentDrafts=new Map();
  const paymentDrafts=new Map();
  const manualTripLabels=new Map();
  const tripForm=q('create-form');
  const selectionToolbar=q('selection-toolbar');
  const canPrepare=selectionToolbar.hasAttribute('data-register-preparation');
  const tripPlural=new Intl.PluralRules('ru');
  const dialog=q('dialog');
  let register=null,carrier='',selection=null,source='',draftDirty=false,draftVersion=0,carriers=[],invoiceCarriers=[],invoiceCarrier='';
  let guardingUnload=false,confirmedNavigation=false,manualPending=false;
  let activeView='list',activeRegisterId=null,viewVersion=0,pendingCreate=null;
  let carrierSelect=null,tripCounts={},tripCountPeriod='',tripCountRequest=0,tripCountTimer;
  scope?.cleanup(()=>{
    tripCountRequest++;
    window.clearTimeout(tripCountTimer);
  });

  function isCreating() {
    return pendingCreate?.viewVersion===viewVersion;
  }
  function syncCreateLock() {
    tripForm.inert=q('filters').inert=isCreating();
  }

  function hasUnsavedChanges() {
    if (!q('create').hidden) {
      return tripDraft().some(trip=>trip.selected || trip.idle!=='' || trip.overweight!=='');
    }
    return !q('detail').hidden && (draftDirty || q('upload').elements.document.files.length>0);
  }
  function warnBeforeUnload(event) {
    if (confirmedNavigation || !hasUnsavedChanges()) return;
    event.preventDefault();
    event.returnValue='';
  }
  function syncLeaveGuard() {
    const dirty=hasUnsavedChanges();
    if (dirty===guardingUnload) return;
    guardingUnload=dirty;
    if (dirty) window.addEventListener('beforeunload',warnBeforeUnload);
    else window.removeEventListener('beforeunload',warnBeforeUnload);
  }
  scope?.cleanup(()=>window.removeEventListener('beforeunload',warnBeforeUnload));
  window.addEventListener('pageshow',()=>{confirmedNavigation=false;});

  function node(tag,text='',className='') {
    const element=document.createElement(tag);
    if (text!=='') element.textContent=text;
    if (className) element.className=className;
    return element;
  }
  function button(text,action) {
    const element=node('button',text,'btn btn-secondary');
    element.type='button';
    element.addEventListener('click',action);
    return element;
  }
  function row(values) {
    const tr=node('tr');
    for (const value of values) {
      const cell=node('td');
      if (value instanceof Node) cell.append(value);
      else cell.textContent=value??'';
      tr.append(cell);
    }
    return tr;
  }
  const gridWidths=new Map();
  for (const table of root.querySelectorAll('[data-register-grid]')) {
    const widths=JSON.parse(table.dataset.initialWidths);
    gridWidths.set(table.tBodies[0],widths);
    for (const cell of table.querySelectorAll('[data-column]')) {
      window.VitrineGridLayout.setWidth(cell,widths[cell.dataset.column]);
    }
  }
  function prepareRow(body,tr) {
    const widths=gridWidths.get(body);
    const headers=body.closest('table').tHead.rows[0].cells;
    for (const [index,cell] of [...tr.cells].entries()) {
      const {column}=headers[index].dataset;
      cell.dataset.column=column;
      if (headers[index].classList.contains('registry-ui-number')) cell.classList.add('registry-ui-number');
      window.VitrineGridLayout.setWidth(cell,widths[column]);
    }
    return tr;
  }
  function gridRows(name,rows,emptyText) {
    const body=q(name);
    body.replaceChildren(...rows.map(tr=>prepareRow(body,tr)));
    const empty=q(name+'-empty');
    if (empty) {
      empty.hidden=rows.length!==0;
      if (emptyText) empty.textContent=emptyText;
    }
  }
  function mountSelect(where,options,value,label,onSelect,settings={}) {
    const select=window.VitrineSelect.create(options,value,{searchable:true,showLabels:true,onSelect,...settings});
    select.field.setAttribute('aria-labelledby',label);
    where.replaceChildren(select.element);
    return select;
  }
  function endpoint(params={}) {
    const url=new URL(root.dataset.endpoint,location.href);
    url.searchParams.set('tab',tab);
    for (const [key,value] of Object.entries(params)) url.searchParams.set(key,value);
    return url;
  }
  async function api(action='list',data=null,params={}) {
    const form=data instanceof FormData;
    const options=data===null ? {} : {method:'POST',headers:{'X-CSRF-Token':csrf},body:form ? data : JSON.stringify({action,...data})};
    if (data!==null && !form) options.headers['Content-Type']='application/json';
    const response=await send(endpoint({action,...params}),options);
    const result=await response.json().catch(()=>null);
    if (!response.ok || !result) {
      const error=new Error(result?.error?.message || 'Не удалось сохранить или загрузить реестр.');
      error.details=result?.error?.details;
      throw error;
    }
    return result;
  }
  function notice(message,tone='success') {
    window.PlanexNotifications.show({tone,message});
  }
  function run(action,control=null) {
    if (control?.disabled) return;
    const startedIn=viewVersion;
    const registerNumber=activeView==='detail' ? register?.number : null;
    if (control) control.disabled=true;
    Promise.resolve().then(action).catch(error=>{
      const context=registerNumber && viewVersion!==startedIn ? 'Реестр '+registerNumber+'. ' : '';
      notice(context+error.message,'danger');
    }).finally(()=>{
      if (control) control.disabled=false;
      if (!q('create').hidden) renderSelection();
    });
  }
  function show(view,id=null) {
    const returningToList=view==='list' && activeView!=='list';
    if (view!==activeView || id!==activeRegisterId) {
      activeView=view;
      activeRegisterId=id;
      viewVersion++;
    }
    for (const name of lists) q(name).hidden=name!==view;
    q('list-actions').hidden=view!=='list';
    selectionToolbar.hidden=!canPrepare || !['list','create'].includes(view);
    q('back-from-create').hidden=q('create-submit').hidden=view!=='create';
    q('new').hidden=view!=='list';
    syncCreateLock();
    renderSelection();
    if (returningToList) refreshTripCounts();
    syncLeaveGuard();
    const url=new URL(location.href);
    if (id) {
      url.searchParams.set('tab',tab);
      url.searchParams.set('id',id);
    } else url.searchParams.delete('id');
    if (url.href!==location.href) history.replaceState(history.state,'',url);
  }
  const listBody=q('list-rows');
  const listColumns=listBody.closest('table').dataset.originalColumns.split(',');
  const searchField=q('list-actions').elements.q;
  let latestListRequest=0,lastOpened=null;
  function detailLink(id,label,query='',view=tab) {
    const link=node('a',label,'vitrine-cell-link');
    const url=new URL(root.dataset.registerPage,location.href);
    url.searchParams.set('tab',view);
    const layoutScope=new URL(location.href).searchParams.get('layoutScope');
    if (layoutScope) url.searchParams.set('layoutScope',layoutScope);
    if (query) url.searchParams.set('q',query);
    url.searchParams.set('id',id);
    link.href=url.href;
    link.dataset.registerOpen=id;
    return link;
  }
  function registerRow(item,rowIndex,query) {
    const label=Number(item.adjusted) ? 'Принят с корректировкой' : labels[item.status];
    let values;
    if (tab==='adjustments') {
      values=[detailLink(item.register_id,item.invoice_number,query),item.carrier_name,cash(item.invoice_total),
        cash(item.previous_total),cash(item.accepted_total),item.accepted_by_name,dateTime(item.accepted_at),item.reason];
    } else if (tab==='invoices') {
      const standalone=Boolean(Number(item.standalone));
      const showsPaid=item.status==='posted' && item.paid_minor!==undefined && item.total_minor!==null;
      values=[detailLink(item.id,item.invoice_number??'Уточнить реквизиты',query),date(item.invoice_date),item.carrier_name||'—',
        standalone ? '—' : item.number,cash(item.total_minor),label,showsPaid ? cash(item.paid_minor) : '—',
        showsPaid ? cash(item.total_minor-item.paid_minor) : '—'];
    } else {
      values=[detailLink(item.id,item.number,query),item.carrier_name,date(item.date_from)+' – '+date(item.date_to),
        item.tripCount,cash(item.registerAmount),label,item.invoice_number??'—'];
    }
    const tr=row(values);
    tr.setAttribute('data-vitrine-row','');
    const numbers={invoices:[4,6,7],registers:[3,4],adjustments:[2,3,4]}[tab];
    for (const [index,cell] of [...tr.cells].entries()) {
      cell.dataset.column=listColumns[index];
      if (numbers.includes(index)) cell.classList.add('registry-ui-number');
    }
    const number=node('th',String(rowIndex+1),'vitrine-row-number');
    number.scope='row';
    tr.prepend(number);
    return tr;
  }
  async function loadList(query=searchField.value.trim()) {
    const sequence=++latestListRequest;
    const isCurrent=()=>sequence===latestListRequest && query===searchField.value.trim();
    let data;
    try {
      if (tab==='adjustments') data={registers:await api('adjustments',null,{q:query}),carriers:[]};
      else data=await api('list',null,{q:query});
    } catch (error) {
      if (isCurrent()) throw error;
      return;
    }
    if (!isCurrent()) return;
    carriers=data.carriers;
    invoiceCarriers=data.invoiceCarriers??[];
    if (canPrepare && !q('carrier').firstElementChild) {
      initializeTripFilters();
      selectionToolbar.hidden=activeView!=='list';
      refreshTripCounts();
    }
    const rows=data.registers.map((item,index)=>registerRow(item,index,query));
    window.VitrineDisplay.prepareRows(rows);
    listBody.replaceChildren(...rows);
    const empty=q('list-rows-empty');
    empty.hidden=rows.length!==0;
    empty.textContent=query ? 'По вашему запросу ничего не найдено.' :
      ({invoices:'Счетов пока нет.',adjustments:'Согласованных превышений пока нет.'}[tab]??'Реестров пока нет.');
    q('search-limit').hidden=!data.hasMore;
    const url=new URL(location.href);
    if (query) url.searchParams.set('q',query);
    else url.searchParams.delete('q');
    if (url.href!==location.href) history.replaceState(history.state,'',url);
  }
  window.VitrineCarrierRegisterSearch=loadList;
  function refreshVisibleList() {
    if (activeView==='list') run(()=>loadList());
  }
  function receiveRegisterChange(startedIn,apply) {
    if (viewVersion!==startedIn) {
      refreshVisibleList();
      return false;
    }
    apply();
    return true;
  }
  function initializeTripFilters() {
    carrierSelect=mountSelect(q('carrier'),[{value:'',label:'Выбрать'},...carriers.map(item=>({value:item.id,label:item.name}))],
      '','carrier-register-carrier-label',value=>{
        carrier=value;
        q('carrier').querySelector('[role=combobox]').removeAttribute('aria-invalid');
        renderSelection();
      });
    const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
    q('filters').elements.from.value=today.slice(0,8)+'01';
    q('filters').elements.to.value=today;
    renderSelection();
  }
  function openNew() {
    if (!currentTripSelection() || !selection.trips.length) return;
    show('create');
    q('select-all').focus();
  }
  function clearTripSelection() {
    selection=null;
    gridRows('trip-rows',[],'Выберите перевозчика и период, затем нажмите «Найти рейсы».');
    renderSelection();
  }
  function input(name,value,label,mode='') {
    const field=node('input','','field-input');
    field.name=name;
    field.value=value;
    field.setAttribute('aria-label',label);
    if (mode) field.inputMode=mode;
    if (mode==='decimal') field.size=10;
    return field;
  }
  function tripFilters() {
    const fields=q('filters').elements;
    return {carrier,from:fields.from.value,to:fields.to.value};
  }
  function filtersMatch(filters) {
    const current=tripFilters();
    return Boolean(filters && filters.carrier===current.carrier && filters.from===current.from && filters.to===current.to);
  }
  function currentTripSelection() {
    return filtersMatch(selection) && !selection.stale;
  }
  function renderTripCounts() {
    const labels=new Map();
    for (const item of carriers) {
      const count=tripCounts[item.id];
      if (!Number.isInteger(count)) continue;
      const unit={one:'рейс',few:'рейса'}[tripPlural.select(count)]??'рейсов';
      labels.set(String(item.id),item.name+' · '+count+' '+unit);
    }
    carrierSelect.setOptionLabels(labels);
  }
  function refreshTripCounts(delay=0,clear=false) {
    if (!carrierSelect) return;
    window.clearTimeout(tripCountTimer);
    const request=++tripCountRequest;
    const {from,to}=tripFilters();
    const period=from+'/'+to;
    if (clear || tripCountPeriod!==period) {
      tripCountPeriod=period;
      tripCounts={};
      renderTripCounts();
    }
    if (!from || !to || from>to || selectionToolbar.hidden) return;
    tripCountTimer=window.setTimeout(async()=>{
      const isCurrent=()=>request===tripCountRequest && !selectionToolbar.hidden;
      try {
        const {counts}=await api('trip-counts',null,{from,to});
        if (!isCurrent()) return;
        tripCounts=counts;
        renderTripCounts();
        if (filtersMatch(selection) && Number.isInteger(counts[selection.carrier]) && counts[selection.carrier]!==selection.trips.length) {
          selection.stale=true;
          renderSelection();
        }
      } catch {
        if (isCurrent()) notice('Не удалось обновить число рейсов. Обновите страницу или повторите поиск.','warning');
      }
    },delay);
  }
  function renderSelection() {
    const visible=[...q('trip-rows').querySelectorAll('input[type=checkbox]')];
    const count=visible.filter(control=>control.checked).length;
    const current=currentTripSelection();
    q('select-all').disabled=!visible.length || !current;
    q('select-all').checked=visible.length>0 && count===visible.length;
    q('select-all').indeterminate=count>0 && count!==visible.length;
    const summary=q('selection');
    const selecting=activeView==='create';
    const tooMany=current && count>500;
    summary.hidden=selectionToolbar.hidden || (!(selection && !current) && !tooMany);
    if (selection?.stale && filtersMatch(selection)) {
      summary.textContent='Список рейсов изменился. Нажмите «Найти рейсы», чтобы обновить его.';
    } else if (selection && !current) {
      summary.textContent='Фильтры изменились. Показан список за '+date(selection.from)+' – '+
        date(selection.to)+'. Нажмите «Найти рейсы», чтобы обновить его.';
    } else if (tooMany) {
      summary.textContent='В реестр можно включить до 500 рейсов. Снимите часть отметок или сузьте период и повторите поиск.';
    }
    syncLeaveGuard();
    const counter=q('selection-count');
    counter.hidden=!current;
    counter.textContent='Подходит рейсов: '+visible.length+(selecting ? ' · Выбрано: '+count : '');
    q('new').disabled=!current || !visible.length;
    q('create-submit').disabled=isCreating() || !count || !current || tooMany;
    for (const control of visible) {
      control.disabled=!current;
      for (const field of control.closest('tr').querySelectorAll('input[inputmode=decimal]')) {
        field.disabled=!current || !control.checked;
        if (!control.checked) field.removeAttribute('aria-invalid');
      }
    }
  }
  function tripDraft() {
    return [...q('trip-rows').querySelectorAll('tr[data-trip]')].map(tr=>({
      id:Number(tr.dataset.trip),selected:tr.querySelector('input[type=checkbox]').checked,
      idle:tr.querySelector('[name=idle]').value,overweight:tr.querySelector('[name=overweight]').value,
    }));
  }
  function renderTrips(trips,previous) {
    gridRows('trip-rows',trips.map(trip=>{
      const draft=previous.get(trip.id);
      const selected=input('selected','','Выбрать рейс '+trip.row);
      selected.type='checkbox';
      selected.className='ui-checkbox';
      selected.checked=draft?.selected??false;
      selected.addEventListener('change',renderSelection);
      const selector=node('label','','vitrine-catalog-actions');
      selector.append(selected,node('span',trip.row));
      const tr=row([selector,date(trip.date),trip.values.H,trip.values.K||'—',cash(trip.rate),
        input('idle',draft?.idle??'','Простой по рейсу '+trip.row,'decimal'),
        input('overweight',draft?.overweight??'','Перевес по рейсу '+trip.row,'decimal')]);
      tr.dataset.trip=trip.id;
      tr.dataset.tripNumber=trip.row;
      return tr;
    }),'Подходящих рейсов без реестра и счёта нет.');
    renderSelection();
  }
  q('filters').addEventListener('input',event=>{
    if (event.target.type==='date') {
      q('filters').elements.to.removeAttribute('aria-invalid');
      renderSelection();
      refreshTripCounts(180);
    }
  });
  q('filters').addEventListener('submit',event=>{
    event.preventDefault();
    const current=tripFilters();
    const startedIn=viewVersion;
    run(async()=>{
      if (!current.carrier) {
        const field=q('carrier').querySelector('[role=combobox]');
        field.setAttribute('aria-invalid','true');
        field.focus();
        throw new Error('Выберите перевозчика.');
      }
      if (current.from>current.to) {
        const field=q('filters').elements.to;
        field.setAttribute('aria-invalid','true');
        field.focus();
        throw new Error('Дата «По» должна быть не раньше даты «С».');
      }
      const result=await api('trips',null,current);
      if (viewVersion!==startedIn || !filtersMatch(current)) return;
      const previous=new Map(selection?.carrier===current.carrier ? tripDraft().map(trip=>[trip.id,trip]) : []);
      selection={...current,trips:result.trips};
      renderTrips(result.trips,previous);
      tripCounts[current.carrier]=result.trips.length;
      renderTripCounts();
      refreshTripCounts();
    },event.submitter);
  });
  q('select-all').addEventListener('change',event=>{
    for (const control of q('trip-rows').querySelectorAll('input[type=checkbox]')) control.checked=event.currentTarget.checked;
    renderSelection();
  });
  function describeTripChargeError(error,trips,startedIn) {
    const labels={idle:'Простой',overweight:'Перевес'};
    const field=error.details?.field;
    if (viewVersion!==startedIn || !Object.hasOwn(labels,field)) return error;
    const id=Number(error.details.tripId);
    const trip=trips.find(item=>item.id===id);
    const line=Array.from(q('trip-rows').rows).find(row=>Number(row.dataset.trip)===id);
    const control=line?.querySelector('[name="'+field+'"]');
    if (!trip || !control || control.disabled || control.value!==trip[field]) return error;
    control.setAttribute('aria-invalid','true');
    control.focus();
    return new Error('Рейс №'+line.dataset.tripNumber+', «'+labels[field]+'». '+error.message);
  }
  tripForm.addEventListener('input',event=>{
    event.target.removeAttribute('aria-invalid');
    syncLeaveGuard();
  });
  tripForm.addEventListener('submit',event=>{
    event.preventDefault();
    const trips=tripDraft().filter(trip=>trip.selected).map(({id,idle,overweight})=>({id,idle,overweight}));
    const startedIn=viewVersion;
    run(async()=>{
      if (isCreating() || viewVersion!==startedIn || !currentTripSelection() || !trips.length) return;
      const request={viewVersion:startedIn};
      pendingCreate=request;
      syncCreateLock();
      let failure;
      try {
        const result=await api('create',{...selection,trips});
        await showCreatedRegister(result,startedIn);
      } catch (error) {
        failure=error;
      } finally {
        if (pendingCreate===request) {
          pendingCreate=null;
          syncCreateLock();
        }
      }
      if (failure) throw describeTripChargeError(failure,trips,startedIn);
    },event.submitter);
  });

  function mutate(action,extra={}) {
    return api(action,{id:register.id,revision:register.revision,...extra});
  }
  function isOpen() {
    return !['posted','cancelled'].includes(register.status);
  }
  function getConfirm(title,items,confirmLabel,opener,cancelLabel='Отмена') {
    dialog.querySelector('h2').textContent=title;
    q('dialog-body',dialog).replaceChildren(...items);
    dialog.querySelector('[value=confirm]').textContent=confirmLabel;
    const cancel=q('dialog-cancel',dialog);
    cancel.textContent=cancelLabel;
    dialog.returnValue='';
    if (opener instanceof HTMLButtonElement) opener.disabled=false;
    dialog.showModal();
    if (cancelLabel==='Остаться') cancel.focus();
    return new Promise(resolve=>dialog.addEventListener('close',()=>{
      const confirmed=dialog.returnValue==='confirm';
      if (confirmed && opener instanceof HTMLButtonElement) opener.disabled=true;
      if (!confirmed) opener.focus();
      resolve(confirmed);
    },{once:true}));
  }
  function confirmExit(opener) {
    if (!hasUnsavedChanges()) return true;
    if (dialog.open) return false;
    return getConfirm('Выйти без сохранения?',
      [node('p','Введённые изменения будут потеряны.')],'Выйти без сохранения',opener,'Остаться');
  }
  function renderSnapshot() {
    gridRows('snapshot',register.snapshot.trips.map(trip=>row([
      trip.row,date(trip.date),trip.values.H,cash(trip.rate),cash(trip.idle),cash(trip.overweight),
    ])));
  }
  function markDirty(manual=false) {
    draftDirty=true;
    manualPending=manual;
    draftVersion++;
    syncLeaveGuard();
    renderResult();
  }
  function editorLine(data={}) {
    const labels={ordinal:'Номер строки',container:'Номер КТК',date:'Дата по документу',rate:'Ставка',idle:'Простой и перевес'};
    const body=q('incoming');
    const remove=button('Убрать',()=>{
      const wasAtLimit=body.rows.length>=500;
      const neighbor=tr.nextElementSibling ?? tr.previousElementSibling;
      tr.remove();
      if (!body.rows.length) body.append(prepareRow(body,editorLine()));
      syncIncomingLimit();
      const add=q('add-line');
      if (wasAtLimit && !add.disabled) add.focus();
      else (neighbor ?? body.rows[0]).querySelector('input').focus();
      markDirty();
    });
    remove.setAttribute('aria-label','Убрать строку из сверки');
    const tr=row([...Object.entries(labels).map(([field,label])=>{
      const control=input(field,data[field]??'',label,field==='ordinal' ? 'numeric' : ['rate','idle'].includes(field) ? 'decimal' : '');
      if (field==='ordinal') control.size=6;
      if (field==='date') { control.type='date';control.value=data[field]??''; }
      return control;
    }),remove]);
    const choice=input('choice',data.choice??'','Рейс');
    choice.type='hidden';
    tr.lastElementChild.append(choice);
    return tr;
  }
  function syncIncomingLimit() {
    const atLimit=q('incoming').rows.length>=500;
    q('add-line').disabled=atLimit;
    q('incoming-limit').hidden=!atLimit;
  }
  function setIncoming(lines) {
    gridRows('incoming',(lines.length ? lines : [{}]).map(editorLine));
    syncIncomingLimit();
  }
  function hasIncomingValues() {
    return [...q('incoming').querySelectorAll('input')].some(control=>control.value.trim()!=='');
  }
  async function useRecognition(file,opener) {
    const extracted=file.extracted;
    if (!extracted) return;
    const containsRows=Boolean(extracted.lines?.length);
    const replacesRows=containsRows && hasIncomingValues();
    const changedFields=Object.keys(invoiceFields).filter(key=>extracted[key] &&
      String(extracted[key])!==compareForm.elements[key].value);
    const replacesProtectedFields=changedFields.some(key=>{
      const saved=register.review?.[key];
      return editedInvoiceFields.has(key) || (saved!==null && saved!==undefined && saved!=='');
    });
    if (replacesRows || replacesProtectedFields) {
      const details=[];
      if (replacesRows) details.push(node('p','Текущие строки будут заменены данными из файла «'+file.filename+'».'));
      if (changedFields.length) details.push(node('p','Будут обновлены реквизиты счёта: '+changedFields.map(key=>invoiceFields[key]).join(', ')+'.'));
      const target=replacesRows && changedFields.length ? 'данные сверки' : replacesRows ? 'строки сверки' : 'реквизиты счёта';
      if (!await getConfirm('Заменить '+target+'?',details,'Заменить',opener,'Остаться')) return;
    }

    for (const key of changedFields) {
      compareForm.elements[key].value=extracted[key];
      editedInvoiceFields.delete(key);
    }
    if (containsRows) {
      setIncoming(extracted.lines);
      selectSource(file.id);
      renderSources();
    }
    markDirty();
    notice(containsRows ? 'Строки подставлены. Сверьте их с оригиналом.' :
      'Реквизиты счёта подставлены.'+(source ? ' Источник строк сохранён.' : ''));
  }
  async function changeSource(value) {
    const selected=String(value??'');
    if (source===selected) return;
    if (source && hasIncomingValues()) {
      const field=q('source').querySelector('[role=combobox]');
      const confirmed=await getConfirm('Сменить источник строк?',
        [node('p','Текущие строки будут очищены. Реквизиты счёта сохранятся.')],'Сменить источник',field,'Остаться');
      if (!confirmed) {
        renderSources();
        q('source').querySelector('[role=combobox]').focus();
        return;
      }
      setIncoming([]);
      selectSource(selected);
      renderSources();
      q('source').querySelector('[role=combobox]').focus();
    } else {
      selectSource(selected);
      showScanField();
    }
    markDirty();
  }
  function renderSources() {
    const files=register.files.filter(file=>file.mime!=='application/octet-stream');
    const snapshot=register.canCompareSnapshot ? [{value:'snapshot',label:'Наш отправленный реестр'}] : [];
    mountSelect(q('source'),[{value:'',label:'Выберите источник'},...snapshot,...files.map(file=>({value:file.id,label:file.filename}))],
      source,'carrier-register-file-label',value=>run(()=>changeSource(value)));
    showScanField();
  }
  function selectSource(value) {
    const selected=String(value??'');
    if (source!==selected) compareForm.elements.scanReviewed.checked=false;
    source=selected;
  }
  function showScanField() {
    const file=register.files.find(item=>String(item.id)===source);
    const scan=file && (file.mime.startsWith('image/') || file.extracted?.method==='ocr');
    compareForm.elements.scanReviewed.closest('label').hidden=!scan;
    const snapshot=source==='snapshot';
    q('snapshot-source-note').hidden=!snapshot;
    q('incoming').closest('.table-card').hidden=snapshot;
    q('add-line').hidden=snapshot;
    q('number-field').hidden=q('compare-editor').hidden || snapshot || register.standalone;
    if (snapshot) q('incoming-limit').hidden=true;
    else syncIncomingLimit();
  }
  function renderFiles() {
    const files=q('files');
    files.hidden=!register.files.length;
    files.replaceChildren(...register.files.map(file=>{
      const item=node('div','','vitrine-catalog-actions');
      item.append(button(file.filename,()=>{ location.href=endpoint({action:'file',id:register.id,file:file.id}).href; }));
      if (file.source_key) item.append(node('span','Диадок','cell-muted'));
      if (file.signature==='edo-present') item.append(node('span','ЭП приложена','cell-muted'));
      if (file.extracted?.notice) item.append(node('span',file.extracted.notice,'cell-muted'));
      if (isOpen() && register.canReview && file.extracted && (file.extracted.lines?.length || file.extracted.invoice || file.extracted.total)) {
        item.append(' ',button('Подставить данные',event=>{
          const opener=event.currentTarget;
          run(()=>useRecognition(file,opener),opener);
        }));
      }
      if (file.extracted?.text) {
        const preview=node('details');
        preview.append(node('summary','Распознанный текст'),node('pre',file.extracted.text));
        item.append(preview);
      }
      return item;
    }));
  }
  function hasReconciliationDiscrepancy(review) {
    return Boolean(review && (review.numberConflict || review.total!==review.expectedTotal ||
      review.total!==review.rowsTotal || review.lines.some(line=>line.state!=='matched')));
  }
  function notifyReconciliation(result,includeNumber=false) {
    const prefix=includeNumber ? 'Реестр '+result.number+'. ' : '';
    if (result.status==='matched') {
      notice(includeNumber ? 'Реестр '+result.number+' сверён.' : 'Реестр сверён.');
    } else if (result.review?.needsScanReview) {
      const hint=hasReconciliationDiscrepancy(result.review)
        ? 'Есть расхождения. Требуется проверка скана.'
        : 'Требуется проверка скана.';
      notice(prefix+hint,'warning');
    } else {
      notice(prefix+'Сверка выявила расхождения.','warning');
    }
  }
  function renderResult() {
    const review=register.review;
    const preview=register.preview;
    const needsRecheck=Boolean(review && isOpen() && (draftDirty || review.stale));
    const missingLines=!review && register.invoice && isOpen() && source!=='snapshot' && !hasIncomingValues();
    const scanPending=register.status==='mismatch' && review?.needsScanReview;
    const hasDiscrepancy=hasReconciliationDiscrepancy(review);
    const scanHint='Проверьте данные и подпись на скане, отметьте проверку и нажмите «Сверить».';
    const mismatchHint='Есть расхождения. Исправьте строки или загрузите исправленный комплект.';
    const cancelled=register.status==='cancelled';
    const cancelledHint='Реестр отменён. Рейсы доступны для нового реестра.';
    q('state').textContent=missingLines ? 'Уточнить суммы по рейсам' : needsRecheck ? 'Требуется повторная сверка' :
      scanPending && !hasDiscrepancy ? 'Требуется проверка скана' : labels[register.status];
    q('result').hidden=!review && !cancelled && !missingLines;
    q('post').hidden=register.status!=='matched' || !register.canPost || needsRecheck || register.requiresCurrentReview;
    q('post').disabled=needsRecheck;
    const adjustable=register.status==='mismatch' && review?.complete && !needsRecheck;
    q('adjust').hidden=!adjustable || !register.canAdjust;
    q('result-rows').closest('.table-card').hidden=!review || (needsRecheck && !manualPending);
    if (!review && preview && !cancelled) {
      renderPreview(preview);
      return;
    }
    if (!review) {
      if (cancelled) q('summary').textContent=cancelledHint;
      else if (missingLines) q('summary').textContent='Итого по счёту '+cash(register.invoice.total)+
        ' ₽. Загрузите разбивку по рейсам или внесите суммы из оригинала.';
      return;
    }
    if (needsRecheck) {
      q('summary').textContent='Данные изменились. Нажмите «Сверить», чтобы проверить их заново.';
      if (!manualPending) return;
    }
    const hint=register.status==='posted' ? (register.acceptedWithAdjustment ? 'Счёт принят с корректировкой.' : 'Счёт разнесён по рейсам.') :
      cancelled ? cancelledHint :
      register.status==='received' ? 'Загружены новые документы. Выполните сверку заново.' :
      scanPending ? (hasDiscrepancy ? mismatchHint+' '+scanHint : scanHint) :
      review.matched ? (register.requiresCurrentReview ? 'Суммы сходятся. Повторите сверку в карточке счёта перед разноской.' :
        register.canPost ? 'Суммы сходятся. Подтвердите разноску.' : 'Суммы сходятся. Для разноски нужны права на запись счёта.') :
      adjustable ? (register.canAdjust ? 'Все рейсы сверены. Проверьте разницу и укажите причину корректировки.' :
        'Все рейсы сверены. Счёт с расхождением принимает старший логист.') : mismatchHint;
    if (!needsRecheck) {
      const initial=review.registerTotal!==undefined && review.registerTotal!==review.expectedTotal ?
        ' В отправленном реестре '+cash(review.registerTotal)+' ₽.' : '';
      q('summary').textContent=hint+' По расчёту '+cash(review.expectedTotal)+' ₽, по счёту '+cash(review.total)+' ₽, по строкам '+
        cash(review.rowsTotal)+' ₽.'+initial+(review.numberConflict ? ' Номер полученного реестра отличается.' : '');
    }
    renderComparisonRows(review.lines,register.snapshot.trips,register.canReview && isOpen());
  }
  function renderPreview(preview) {
    const isRegister=preview.source==='register';
    const changedHeader=isRegister && editedInvoiceFields.size>0;
    const totals=[];
    if (preview.expectedTotal!==null) {
      totals.push((isRegister ? 'По отправленному реестру ' : 'По найденным рейсам ')+cash(preview.expectedTotal)+' ₽');
    }
    if (preview.total!==null) totals.push('по счёту '+cash(preview.total)+' ₽');
    if (!isRegister && preview.rowsTotal!==null) totals.push('по распознанным строкам '+cash(preview.rowsTotal)+' ₽');
    if (isRegister) totals.push('разница '+cash(preview.total-preview.expectedTotal)+' ₽');
    let hint;
    let status='Предварительная сверка';
    if (changedHeader) {
      status='Реквизиты изменены';
      hint='Сохраните реквизиты, чтобы обновить предварительную сверку.';
    } else if (isRegister) {
      if (preview.rowsTotal===null) status='Уточнить суммы по рейсам';
      hint=preview.rowsTotal===null ? 'Итог отличается. Закреплённому логисту нужна разбивка перевозчика.' :
        'Итог совпал с отправленным реестром. '+(register.canReview ? 'Проверьте суммы и нажмите «Сверить».' :
          'Окончательную сверку выполнит закреплённый логист.');
    } else if (preview.multipleSources) {
      hint='В пакете несколько разных разбивок. Выберите нужный оригинал.';
    } else if (!preview.lines.length) {
      status='Уточнить суммы по рейсам';
      hint=register.canAssign ? 'Подтвердите реквизиты, затем загрузите разбивку или внесите суммы по рейсам из оригинала.' :
        'Загрузите разбивку или внесите суммы по рейсам из оригинала.';
    } else if (register.canAssign) {
      hint='Подтвердите реквизиты счёта, затем проверьте предложенные рейсы и суммы.';
    } else if (draftDirty) {
      hint='Проверьте введённые данные и выполните сверку.';
    } else {
      hint='Проверьте предложенные рейсы и суммы. Дополните пропуски и нажмите «Сверить».';
    }
    q('state').textContent=status;
    q('result').hidden=false;
    q('summary').textContent=hint+(!changedHeader && totals.length ? ' '+totals.join(', ').replace(/^./u,letter=>letter.toUpperCase())+'.' : '');
    const rowsVisible=!changedHeader && preview.lines.length && (!draftDirty || manualPending || isRegister);
    q('result-rows').closest('.table-card').hidden=!rowsVisible;
    if (rowsVisible) renderComparisonRows(preview.lines,preview.trips??register.snapshot.trips,
      !isRegister && register.canReview && !register.canAssign);
  }
  function renderComparisonRows(lines,trips,allowManual) {
    const byId=new Map(trips.map(trip=>[trip.id,trip]));
    gridRows('result-rows',lines.map((line,index)=>{
      const selected=q('incoming').rows[index]?.querySelector('[name=choice]')?.value;
      const trip=byId.get(selected ? Number(selected) : line.recordId);
      const proposed=trip ? '№ '+trip.row+' · '+trip.values.H+' · '+date(trip.date) : manualTripLabels.get(selected)??'—';
      const label=line.state==='absent' ? '—' : [line.ordinal || index+1,line.container,date(line.date)].filter(Boolean).join(' · ');
      const expected=line.expectedRate===null ? null : line.expectedRate+line.expectedIdle;
      const claimed=line.rate===null || line.idle===null ? null : line.rate+line.idle;
      const state=selected && manualPending ? 'Рейс выбран. Нужна повторная сверка' :
        line.sentRate!==undefined ? 'В отправленном реестре '+cash(line.sentRate+line.sentIdle)+' ₽' : explanations[line.state];
      const result=node('span',state);
      if (allowManual && ['invalid','missing','ambiguous','duplicate'].includes(line.state)) {
        const choose=button('Выбрать рейс',()=>selectTripForLine(index,line,choose));
        result.append(' ',choose);
      }
      return row([label,proposed,cash(expected),cash(claimed),expected===null || claimed===null ? '—' : cash(claimed-expected),result]);
    }));
  }
  async function selectTripForLine(index,line,opener) {
    const target=q('incoming').rows[index];
    if (!target) return;
    const trips=register.review ? register.snapshot.trips : register.preview?.trips??register.snapshot.trips;
    const available=trips.filter(trip=>!line.candidates?.length || line.candidates.includes(trip.id));
    const queryKey=value=>{
      const latin=value.trim().replace(/^(?:№|рейс)\s*/iu,'').replace(/[\s\p{Pd}]+/gu,'').toUpperCase()
        .replace(/[АВЕКМНОРСТУХ]/g,letter=>'ABEKMHOPCTYX'['АВЕКМНОРСТУХ'.indexOf(letter)]);
      return /^\d+$/.test(latin) ? latin.replace(/^0+(?=\d)/,'') : latin;
    };
    const hint={value:'',label:register.standalone ? 'Номер рейса или контейнер' : 'Выберите рейс'};
    const optionLabels=new Map();
    const option=trip=>{
      const container=trip.container??trip.values.H;
      const id=String(trip.id);
      const label='№ '+trip.row+' · '+container+' · '+date(trip.date);
      optionLabels.set(id,label);
      return {value:id,label,search:queryKey(container)+' '+trip.row};
    };
    const options=[hint,...available.map(option)];
    let chosen='';
    const caption=node('p','Рейс для строки '+(line.ordinal||index+1));
    caption.id='carrier-invoice-trip-choice';
    const place=node('div');
    const confirm=dialog.querySelector('[value=confirm]');
    const feedback=node('p');
    feedback.setAttribute('role','status');
    let timer=null,sequence=0;
    const select=mountSelect(place,options,'',caption.id,value=>{
      window.clearTimeout(timer);
      sequence++;
      chosen=value;
      confirm.disabled=!value;
    },{searchKey:queryKey});
    const activeQuery=request=>request===sequence && dialog.open &&
      document.activeElement===select.field && select.field.getAttribute('aria-expanded')==='true';
    if (register.standalone) {
      const id=register.id;
      select.field.addEventListener('input',()=>{
        chosen='';
        confirm.disabled=true;
        window.clearTimeout(timer);
        const query=select.field.value.trim();
        const request=++sequence;
        if (!query) {
          select.replaceOptions(options,'');
          select.open();
          feedback.textContent='';
          return;
        }
        timer=window.setTimeout(async()=>{
          try {
            const {trips}=await api('manual-trips',null,{id,q:query});
            if (!activeQuery(request)) return;
            select.replaceOptions([hint,...trips.map(option)],undefined);
            select.open();
            feedback.textContent=trips.length ? '' : 'Рейсы не найдены. Проверьте номер рейса или контейнер.';
          } catch (error) {
            if (activeQuery(request)) feedback.textContent=error.message;
          }
        },250);
      });
    }
    confirm.disabled=true;
    try {
      const response=getConfirm('Уточнить рейс',[caption,place,feedback],'Связать',opener);
      place.querySelector('[role=combobox]').focus();
      if (!await response || !chosen) return;
      target.querySelector('[name=choice]').value=chosen;
      manualTripLabels.set(chosen,optionLabels.get(chosen));
      target.querySelector('input').focus();
      markDirty(true);
    } finally {
      window.clearTimeout(timer);
      sequence++;
      confirm.disabled=false;
    }
  }
  function renderDetail(data,preserve=false) {
    register=data;
    const editable=isOpen();
    const review=register.review;
    const preview=register.preview;
    if (!preserve) {
      compareForm.reset();
      editedInvoiceFields.clear();
      q('upload').reset();
      draftDirty=false;
      manualPending=false;
      manualTripLabels.clear();
      source=review?.source==='snapshot' || (!review && preview?.source==='register' && preview.rowsTotal!==null && register.canCompareSnapshot)
        ? 'snapshot' : String(review?.fileId??preview?.fileId??
          (register.canCompareSnapshot && !register.files.length && !preview ? 'snapshot' : ''));
      if (review) {
        compareForm.elements.invoice.value=review.invoice;
        compareForm.elements.invoiceDate.value=review.invoiceDate;
        compareForm.elements.total.value=amountValue(review.total);
        compareForm.elements.registerNumber.value=review.registerNumber;
        compareForm.elements.scanReviewed.checked=review.scanReviewed;
      }
      if (register.invoice) {
        compareForm.elements.invoice.value=register.invoice.number;
        compareForm.elements.invoiceDate.value=register.invoice.date;
        compareForm.elements.total.value=amountValue(register.invoice.total);
      }
      const initialRows=review?.lines ?? (preview?.source==='diadoc' ? preview.lines : []);
      setIncoming(initialRows.filter(line=>line.state!=='absent').map(line=>({...line,rate:amountValue(line.rate),idle:amountValue(line.idle)})));
      if (!review && preview?.source==='diadoc') compareForm.elements.registerNumber.value=preview.registerNumber;
      if (register.canAssign) {
        invoiceCarrier=register.carrierId ? String(register.carrierId) : '';
        for (const field of ['invoice','invoiceDate','total']) {
          const suggestions=new Set(register.files.map(file=>file.extracted?.[field]).filter(Boolean));
          if (suggestions.size===1) compareForm.elements[field].value=[...suggestions][0];
        }
      }
    }
    q('title').textContent=register.standalone ? (register.invoice ? 'Счёт №'+register.invoice.number+' · '+register.carrier :
      'Входящий счёт') : register.number+' · '+register.carrier;
    q('invoice-conflict').hidden=true;
    q('intake-carrier-field').hidden=!register.canAssign;
    if (register.canAssign && !preserve) {
      mountSelect(q('intake-carrier'),[{value:'',label:'Выберите перевозчика'},
        ...invoiceCarriers.map(item=>({value:String(item.id),label:item.name}))],invoiceCarrier,'carrier-invoice-intake-carrier',value=>{
        invoiceCarrier=value;
        markDirty();
      });
    }
    const reviewEditable=editable && register.canReview && !register.canAssign &&
      (register.canCompareSnapshot || register.files.some(file=>file.mime!=='application/octet-stream'));
    const headerEditable=editable && (register.canPrepare || register.canAssign);
    q('sent').hidden=register.status!=='prepared' || !register.canPrepare;
    q('cancel').hidden=!headerEditable || register.standalone;
    q('export').hidden=q('snapshot-container').hidden=register.standalone;
    q('file-actions').hidden=!editable || !register.canReview;
    q('diadoc').hidden=!register.carrierId;
    q('compare-section').hidden=!headerEditable && !reviewEditable;
    q('compare-editor').hidden=!reviewEditable;
    q('source-field').hidden=!reviewEditable;
    q('number-field').hidden=!reviewEditable || register.standalone;
    q('save-header').hidden=!headerEditable;
    q('payments').hidden=register.status!=='posted' || !register.canSeePayments;
    if (!preserve) {
      q('payment-summary').textContent='';
      gridRows('payment-rows',[]);
    }
    renderSnapshot();
    renderFiles();
    renderSources();
    if (register.canAssign) compareForm.elements.scanReviewed.closest('label').hidden=true;
    renderResult();
    show('detail',register.id);
  }
  async function openRegister(id,startedIn) {
    if (tab==='adjustments') {
      const data=await api('adjustments',null,{id});
      if (viewVersion!==startedIn) return;
      const heading=q('adjustment-title');
      heading.textContent='Счёт №'+data.invoice_number+' · '+data.carrier_name;
      const original=q('adjustment-original');
      original.href=detailLink(id,data.invoice_number,'','invoices').href;
      original.hidden=!data.canOpenOriginal;
      q('adjustment-decision').textContent='Принял '+data.accepted_by_name+' · '+dateTime(data.accepted_at)+' · Причина — '+data.reason;
      gridRows('adjustment-rows',data.trips.map(trip=>{
        const tr=row([trip.row,trip.container,date(trip.date),cash(trip.previousRate),
          cash(trip.acceptedRate),cash(trip.difference),cash(trip.previousMargin),cash(trip.acceptedMargin),
          trip.difference ? 'Изменена' : 'Совпала']);
        if (trip.difference && adjustmentColor) for (const cell of tr.cells) {
          cell.classList.add('has-status-color');
          cell.dataset.statusColor=adjustmentColor;
          window.VitrineDisplay.paintCell(cell);
        }
        return tr;
      }));
      show('adjustment-detail',id);
      heading.tabIndex=-1;
      heading.focus();
      return;
    }
    const result=await api('details',null,{id});
    if (viewVersion!==startedIn) return;
    renderDetail(result);
    q('title').tabIndex=-1;
    q('title').focus();
  }
  async function showCreatedRegister(result,startedIn) {
    refreshTripCounts(0,true);
    if (viewVersion===startedIn) {
      clearTripSelection();
      try {
        await openRegister(result.id,startedIn);
      } catch {
        if (viewVersion===startedIn) {
          show('list');
          searchField.value=result.number;
          searchField.focus();
          let hint='Откройте его по номеру в списке.';
          try {
            await loadList();
          } catch {
            hint='Нажмите Enter в поле поиска, чтобы обновить список.';
          }
          notice('Реестр '+result.number+' сформирован. Карточку открыть не удалось. '+hint,'warning');
          return;
        }
      }
    }
    refreshVisibleList();
    notice('Реестр '+result.number+' сформирован.');
  }
  q('new').addEventListener('click',openNew);
  const intakeButton=q('intake');
  if (intakeButton) {
    const picker=q('intake-file');
    intakeButton.addEventListener('click',()=>picker.click());
    picker.addEventListener('change',()=>run(async()=>{
      if (!picker.files.length) return;
      const request=new FormData();
      request.set('action','upload-intake');
      request.set('document',picker.files[0]);
      const startedIn=viewVersion;
      try {
        const result=await api('upload-intake',request);
        if (viewVersion===startedIn) {
          lastOpened=result.id;
          renderDetail(result);
          q('title').tabIndex=-1;
          q('title').focus();
        }
        notice('Файл загружен. Проверьте реквизиты счёта.');
      } finally {picker.value='';}
    },intakeButton));
  }
  listBody.addEventListener('click',event=>{
    const link=event.target.closest('[data-register-open]');
    if (!link || event.button!==0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    lastOpened=link.dataset.registerOpen;
    run(()=>openRegister(lastOpened,viewVersion));
  });
  for (const back of root.querySelectorAll('[data-register-back],[data-register-adjustment-back]')) back.addEventListener('click',()=>run(async()=>{
    if (!await confirmExit(back)) return;
    const fromCreate=activeView==='create';
    if (fromCreate && isCreating()) clearTripSelection();
    else if (fromCreate && selection) renderTrips(selection.trips,new Map());
    show('list');
    const listVersion=viewVersion;
    const returnFocus=fromCreate ? (q('new').disabled ? q('filters').querySelector('[type=submit]') : q('new')) : searchField;
    returnFocus.focus();
    await loadList();
    if (!fromCreate && viewVersion===listVersion && document.activeElement===returnFocus) {
      listBody.querySelector('[data-register-open="'+lastOpened+'"]')?.focus();
    }
  },back));
  for (const link of root.querySelectorAll('[data-trip-view-link],[data-register-tab-link]')) link.addEventListener('click',event=>{
    if (event.defaultPrevented || event.button!==0 || event.ctrlKey || event.metaKey || event.shiftKey ||
        event.altKey || link.target || !hasUnsavedChanges()) return;
    event.preventDefault();
    run(async()=>{
      if (!await confirmExit(link)) return;
      confirmedNavigation=true;
      location.assign(link.href);
    });
  });
  q('export').addEventListener('click',()=>window.VitrineTableExport.downloadFilledCarrierRegister(register));
  q('sent').addEventListener('click',event=>run(async()=>{
    const startedIn=viewVersion;
    const result=await mutate('sent');
    receiveRegisterChange(startedIn,()=>renderDetail(result,true));
    notice('Отправка реестра '+result.number+' отмечена.');
  },event.currentTarget));
  q('cancel').addEventListener('click',event=>{
    const opener=event.currentTarget;
    run(async()=>{
      if (!await getConfirm('Отменить реестр?',[node('p','Рейсы снова будут доступны для нового реестра.')],'Отменить реестр',opener)) return;
      const startedIn=viewVersion;
      const result=await mutate('cancel');
      refreshTripCounts(0,true);
      receiveRegisterChange(startedIn,()=>{renderDetail(result);q('title').focus();});
      notice('Реестр '+result.number+' отменён.');
    },opener);
  });
  q('upload').addEventListener('change',syncLeaveGuard);
  q('upload').addEventListener('submit',event=>{
    event.preventDefault();
    const form=event.currentTarget;
    run(async()=>{
      const startedIn=viewVersion;
      const values=new FormData(form);
      const file=form.elements.document.files[0];
      values.set('id',register.id);
      values.set('revision',register.revision);
      const result=await api('upload',values);
      receiveRegisterChange(startedIn,()=>{
        if (form.elements.document.files[0]===file) form.reset();
        renderDetail(result,true);
      });
      notice('Документ доступен в карточке '+result.number+'.');
    },event.submitter);
  });
  q('diadoc').addEventListener('click',event=>{
    const opener=event.currentTarget;
    run(async()=>{
      const startedIn=viewVersion;
      const {documents}=await api('diadoc',null,{id:register.id});
      if (viewVersion!==startedIn) return;
      const available=documents.filter(document=>Number(document.available)===1);
      if (!available.length) throw new Error(documents.length ? 'Архивы Диадока ещё загружаются.' : 'У этого перевозчика нет входящих документов за период.');
      const holder=node('div');
      const label=node('p','Входящий документ перевозчика');
      label.id='carrier-register-diadoc-label';
      let documentId='';
      holder.append(label);
      const field=node('div');
      holder.append(field);
      mountSelect(field,[{value:'',label:'Выберите документ'},...available.map(item=>({value:item.id,
        label:[date(item.document_date),item.type_label,item.document_number].filter(Boolean).join(' · ')}))],
        '','carrier-register-diadoc-label',value=>{documentId=value;dialog.querySelector('[value=confirm]').disabled=!value;});
      const confirm=dialog.querySelector('[value=confirm]');
      confirm.disabled=true;
      try {
        if (await getConfirm('Документы из Диадока',[holder],'Привязать пакет',opener) && documentId) {
          const result=await mutate('diadoc',{document:documentId});
          receiveRegisterChange(startedIn,()=>renderDetail(result,true));
          notice('Пакет Диадока привязан к реестру '+result.number+'.');
        }
      } finally { confirm.disabled=false; }
    },opener);
  });
  compareForm.addEventListener('input',event=>{
    if (Object.hasOwn(invoiceFields,event.target.name)) editedInvoiceFields.add(event.target.name);
    markDirty();
  });
  q('add-line').addEventListener('click',()=>{
    const body=q('incoming');
    if (body.rows.length>=500) return;
    const tr=editorLine();
    body.append(prepareRow(body,tr));
    syncIncomingLimit();
    tr.querySelector('input').focus();
    markDirty();
  });
  compareForm.addEventListener('submit',event=>{
    event.preventDefault();
    if (q('compare-editor').hidden) {
      if (!q('save-header').hidden) q('save-header').click();
      return;
    }
    const fields=event.currentTarget.elements;
    const lines=[...q('incoming').rows].map(tr=>Object.fromEntries([...tr.querySelectorAll('input')].map(control=>[control.name,control.value])));
    const submittedDraft=draftVersion;
    const startedIn=viewVersion;
    run(async()=>{
      if (!source) throw new Error('Выберите источник строк.');
      const result=await mutate('compare',{source:source==='snapshot'?'snapshot':'document',fileId:source==='snapshot'?null:Number(source),
        invoice:fields.invoice.value,invoiceDate:fields.invoiceDate.value,
        total:fields.total.value,registerNumber:fields.registerNumber.value,scanReviewed:fields.scanReviewed.checked,lines});
      const applied=receiveRegisterChange(startedIn,()=>{
        draftDirty=draftVersion!==submittedDraft;
        if (!draftDirty) manualPending=false;
        renderDetail(result,true);
      });
      if (!applied || !draftDirty) notifyReconciliation(result,!applied);
    },event.submitter);
  });
  q('save-header').addEventListener('click',event=>run(async()=>{
    const fields=compareForm.elements;
    if (![fields.invoice,fields.invoiceDate,fields.total].every(field=>field.reportValidity())) return;
    const startedIn=viewVersion;
    const submittedDraft=draftVersion;
    const assign=register.canAssign;
    if (assign && !invoiceCarrier) {
      q('intake-carrier').querySelector('[role=combobox]').focus();
      throw new Error('Выберите перевозчика.');
    }
    let result;
    try {
      result=await mutate(assign ? 'assign-intake' : 'save-header',{invoice:fields.invoice.value,invoiceDate:fields.invoiceDate.value,
        total:fields.total.value,carrier:invoiceCarrier});
    } catch (error) {
      if (error.details?.existingId && viewVersion===startedIn) {
        const conflict=q('invoice-conflict');
        const link=detailLink(error.details.existingId,'Открыть счёт №'+error.details.invoice,'','invoices');
        conflict.replaceChildren(document.createTextNode(error.message+' '),link);
        conflict.hidden=false;
        link.focus();
      }
      throw error;
    }
    receiveRegisterChange(startedIn,()=>{
      if (!assign && !register.review && result.review) {
        renderDetail(result);
        return;
      }
      if (assign) {
        const keepLines=result.id===register.id && Boolean(source) && hasIncomingValues();
        if (keepLines && draftVersion===submittedDraft) editedInvoiceFields.clear();
        renderDetail(result,keepLines);
        const fromFile=result.files.find(file=>file.extracted?.lines?.length);
        if (!result.review && !result.preview && fromFile) {
          setIncoming(fromFile.extracted.lines);
          selectSource(fromFile.id);
          renderSources();
        }
        q('source').querySelector('[role=combobox]').focus();
        return;
      }
      if (draftVersion===submittedDraft) {
        editedInvoiceFields.clear();
        draftDirty=hasIncomingValues() && draftDirty;
      }
      renderDetail(result,true);
    });
    notice('Реквизиты счёта сохранены в '+result.number+'.');
  },event.currentTarget));
  q('post').addEventListener('click',event=>{
    const opener=event.currentTarget;
    run(async()=>{
      const description=node('p','Счёт №'+register.review.invoice+' на сумму '+cash(register.review.total)+' ₽ будет записан по рейсам этого реестра.');
      if (!await getConfirm('Разнести счёт по рейсам?',[description,node('p',postingUndoInfo)],'Разнести счёт',opener)) return;
      const startedIn=viewVersion;
      const result=await mutate('post');
      receiveRegisterChange(startedIn,()=>{renderDetail(result);q('title').focus();});
      notice('Счёт разнесён по рейсам реестра '+result.number+'.');
    },opener);
  });
  q('adjust').addEventListener('click',event=>{
    const opener=event.currentTarget;
    run(async()=>{
      const sent=register.review.registerTotal;
      const description=node('p',(sent===undefined ? '' : 'Отправленный реестр '+cash(sent)+' ₽. ')+
        'Текущий расчёт '+cash(register.review.expectedTotal)+' ₽. Сумма счёта '+cash(register.review.total)+' ₽.');
      const margins=Object.values(register.review.margins??{});
      const totalMargin=key=>margins.length && margins.every(item=>item[key]!==null) ? margins.reduce((sum,item)=>sum+item[key],0) : null;
      const projection=node('p','Маржа до '+cash(totalMargin('previous'))+' ₽. Маржа после '+cash(totalMargin('proposed'))+' ₽.');
      const undoNote=node('p',postingUndoInfo);
      const label=node('label','Причина корректировки','field-label');
      label.htmlFor='carrier-invoice-adjustment-reason';
      const reason=node('textarea','','field-input');
      reason.id=label.htmlFor;
      reason.maxLength=1000;
      const registerId=register.id;
      reason.value=adjustmentDrafts.get(registerId)??'';
      const confirm=dialog.querySelector('[value=confirm]');
      confirm.disabled=!reason.value.trim();
      reason.addEventListener('input',()=>{confirm.disabled=!reason.value.trim();});
      try {
        const response=getConfirm('Принять счёт с корректировкой?',[description,projection,undoNote,label,reason],'Принять с корректировкой',opener);
        reason.focus();
        if (!await response) return;
        const startedIn=viewVersion;
        adjustmentDrafts.set(registerId,reason.value);
        const result=await mutate('accept-adjustment',{reason:reason.value});
        adjustmentDrafts.delete(registerId);
        receiveRegisterChange(startedIn,()=>{renderDetail(result);q('title').focus();});
        notice('Счёт в реестре '+result.number+' принят с корректировкой.');
      } catch (error) {
        opener.disabled=false;
        if (register?.id===registerId && activeView==='detail') opener.focus();
        throw error;
      } finally {confirm.disabled=false;}
    },opener);
  });
  function renderPayments(data) {
    q('payment-summary').textContent='Оплачено '+cash(data.paid)+' ₽. Остаток '+cash(data.remaining)+' ₽.'+
      (data.configured ? '' : ' Для подбора платежей нужны организация, валюта и период выписки 1С.');
    const rows=data.linked.map(item=>row([item.number,date(item.date),item.purpose,cash(item.paymentAmount),
      cash(item.amount),cash(item.unallocated),
      item.needsReview ? 'Списание изменилось. Нужна проверка' : 'Распределён']));
    for (const payment of data.suggestions) {
      const state=node('span',payment.canAuto ? 'Совпало назначение' :
        payment.assignedInvoices.includes(register.id) ? 'Остаток можно распределить на другой счёт' : 'Нужна проверка');
      if (data.canAllocate && payment.confirmed) {
        const allocate=button('Распределить',()=>chooseAllocation(payment,data,allocate));
        state.append(' ',allocate);
        if (payment.canAuto) {
          const auto=button('Связать по назначению',()=>run(()=>saveAllocation(payment,
            [{id:register.id,amount:amountValue(payment.amount)}],true,auto),auto));
          state.append(' ',auto);
        }
      }
      rows.push(row([payment.number,date(payment.date),payment.purpose,cash(payment.amount),'—',cash(payment.available),state]));
    }
    gridRows('payment-rows',rows);
  }
  async function saveAllocation(payment,allocations,automatic=false,opener=null) {
    const startedIn=viewVersion;
    const id=register.id;
    let data;
    try {
      data=await requestAllocation(payment,allocations,id,automatic);
    } catch (error) {
      if (opener && viewVersion===startedIn) {
        opener.disabled=false;
        opener.focus();
      }
      throw error;
    }
    showAllocationSaved(data,startedIn);
  }
  function requestAllocation(payment,allocations,id,automatic=false) {
    return api(automatic ? 'auto-payment' : 'allocate-payment',{payment:payment.key,hash:payment.hash,allocations,viewId:id});
  }
  function showAllocationSaved(data,startedIn) {
    if (viewVersion===startedIn) {
      renderPayments(data);
      q('load-payments').focus();
    }
    notice('Распределение платежа сохранено.');
  }
  function allocationMinor(input) {
    const text=input.trim().replace(/[ \u00a0\u202f]/g,'');
    const match=/^([0-9]{1,10})(?:[.,]([0-9]{1,2}))?$/.exec(text);
    return match ? Number(match[1])*100+Number((match[2]??'').padEnd(2,'0')) : 0;
  }
  function chooseAllocation(payment,data,opener) {
    run(async()=>{
      const startedIn=viewVersion;
      const invoiceId=register.id;
      const draftKey=invoiceId+':'+payment.key;
      const {registers}=await api('list',null,{q:register.carrier,tab:'invoices'});
      if (viewVersion!==startedIn) return;
      const available=registers.filter(item=>item.status==='posted' && item.carrier_name===register.carrier &&
        !payment.assignedInvoices.includes(Number(item.id)) && Number(item.total_minor)>Number(item.paid_minor));
      const controls=available.map(item=>{
        const remaining=Number(item.total_minor)-Number(item.paid_minor);
        const label=node('label','Счёт №'+item.invoice_number+' · '+item.number+' · остаток '+cash(remaining)+' ₽','vitrine-tariff-edition');
        const amount=input('allocation','',label.textContent,'decimal');
        label.append(amount);
        return {id:Number(item.id),amount,label};
      });
      if (!controls.length) throw new Error('Для этого перевозчика нет принятых счетов с остатком.');
      const draft=paymentDrafts.get(draftKey);
      if (draft) {
        for (const control of controls) control.amount.value=draft.find(part=>part.id===control.id)?.amount??'';
      } else {
        const initial=controls.find(control=>control.id===register.id);
        if (initial) initial.amount.value=amountValue(Math.min(data.remaining,payment.available));
      }
      const caption=node('p','Платёж №'+payment.number+' · доступно '+cash(payment.available)+' ₽.');
      const response=getConfirm('Распределить платёж',[caption,...controls.map(control=>control.label)],'Распределить',opener);
      const form=dialog.querySelector('form');
      const confirm=form.querySelector('[value=confirm]');
      const buttons=[...form.querySelectorAll('button')];
      let lastAmount=(controls.find(control=>control.id===register.id)??controls[0]).amount;
      let saving=false;
      let saved=null;
      lastAmount.focus();
      const edited=event=>{
        if (event.target.name!=='allocation') return;
        lastAmount=event.target;
        lastAmount.removeAttribute('aria-invalid');
      };
      const cancel=event=>{if (saving) event.preventDefault();};
      const enter=event=>{
        if (event.key!=='Enter' || event.target.name!=='allocation') return;
        event.preventDefault();
        if (!saving) form.requestSubmit(confirm);
      };
      const fail=(message,amount=lastAmount)=>{
        amount.setAttribute('aria-invalid','true');
        amount.focus();
        notice(message,'danger');
      };
      const submit=async event=>{
        if (saving) {
          event.preventDefault();
          return;
        }
        if (event.submitter && event.submitter!==confirm) return;
        event.preventDefault();
        for (const control of controls) control.amount.removeAttribute('aria-invalid');
        const filled=controls.filter(control=>control.amount.value.trim());
        const allocations=filled.map(({id,amount})=>({id,amount:amount.value}));
        paymentDrafts.set(draftKey,allocations);
        if (!filled.length) return fail('Укажите сумму хотя бы для одного счёта.');
        const invalid=filled.find(control=>allocationMinor(control.amount.value)<=0);
        if (invalid) return fail('Укажите положительную сумму с точностью до копеек.',invalid.amount);
        const total=allocations.reduce((sum,item)=>sum+allocationMinor(item.amount),0);
        if (total>payment.available) return fail('Сумма распределения превышает доступные '+cash(payment.available)+' ₽.');
        saving=true;
        for (const button of buttons) button.disabled=true;
        for (const control of controls) control.amount.readOnly=true;
        try {
          saved=await requestAllocation(payment,allocations,invoiceId);
        } catch (error) {
          const rejected=controls.find(control=>control.id===error.details?.invoiceId);
          fail(error.message,rejected?.amount);
        } finally {
          saving=false;
          for (const button of buttons) button.disabled=false;
          for (const control of controls) control.amount.readOnly=false;
        }
        if (saved) dialog.close('confirm');
      };
      form.addEventListener('input',edited);
      form.addEventListener('keydown',enter);
      form.addEventListener('submit',submit);
      dialog.addEventListener('cancel',cancel);
      try {
        if (await response && saved) {
          paymentDrafts.delete(draftKey);
          showAllocationSaved(saved,startedIn);
        }
      } finally {
        form.removeEventListener('input',edited);
        form.removeEventListener('keydown',enter);
        form.removeEventListener('submit',submit);
        dialog.removeEventListener('cancel',cancel);
      }
    },opener);
  }
  q('load-payments').addEventListener('click',event=>run(async()=>{
    const startedIn=viewVersion;
    const data=await api('payments',null,{id:register.id});
    if (viewVersion===startedIn) renderPayments(data);
  },event.currentTarget));
  run(async()=>{
    const url=new URL(location.href);
    const initial=url.searchParams.get('id');
    const documentId=url.searchParams.get('diadoc');
    const startedIn=viewVersion;
    await loadList();
    if (viewVersion!==startedIn) return;
    if (documentId && tab==='invoices') {
      const result=await api('open-diadoc-invoice',{document:documentId});
      if (viewVersion!==startedIn) return;
      url.searchParams.delete('diadoc');
      url.searchParams.set('id',result.id);
      history.replaceState(history.state,'',url);
      renderDetail(result);
      q('title').tabIndex=-1;
      q('title').focus();
    } else if (initial) await openRegister(initial,startedIn);
  });
}, ['VitrineCarrierRegisterSearch']);
