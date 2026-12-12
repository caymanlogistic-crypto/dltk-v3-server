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
  const explanations={
    matched:'Совпало',amount:'Разница в суммах',missing:'Рейс не найден в периоде ±14 дней',
    ambiguous:'Подходит несколько рейсов',absent:'Нет строки в полученном реестре',duplicate:'Рейс указан повторно',
    invalid:'Проверьте КТК, дату и суммы',
  };
  const money=new Intl.NumberFormat('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});
  const cash=value=>value===null || value===undefined ? '—' : money.format(value/100);
  const date=value=>value?.split('-').reverse().join('.')||'—';
  const amountValue=value=>value===null || value===undefined ? '' : (value/100).toFixed(2);
  const lists=['list','create','detail'];
  const compareForm=q('compare');
  const invoiceFields={invoice:'Номер счёта',invoiceDate:'Дата счёта',total:'Итого по счёту',registerNumber:'Номер нашего реестра'};
  const editedInvoiceFields=new Set();
  const tripForm=q('create-form');
  const dialog=q('dialog');
  let register=null,carrier='',selection=null,source='',draftDirty=false,draftVersion=0,carriers=[];
  let guardingUnload=false,confirmedNavigation=false;
  let activeView='list',activeRegisterId=null,viewVersion=0,pendingCreate=null;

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
  function mountSelect(where,options,value,label,onSelect) {
    const select=window.VitrineSelect.create(options,value,{searchable:true,showLabels:true,onSelect});
    select.field.setAttribute('aria-labelledby',label);
    where.replaceChildren(select.element);
  }
  function endpoint(params={}) {
    const url=new URL(root.dataset.endpoint,location.href);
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
    if (view!==activeView || id!==activeRegisterId) {
      activeView=view;
      activeRegisterId=id;
      viewVersion++;
    }
    for (const name of lists) q(name).hidden=name!==view;
    q('list-actions').hidden=view!=='list';
    syncCreateLock();
    syncLeaveGuard();
    const url=new URL(location.href);
    if (id) url.searchParams.set('id',id);
    else url.searchParams.delete('id');
    if (url.href!==location.href) history.replaceState(history.state,'',url);
  }
  const listBody=q('list-rows');
  const listColumns=listBody.closest('table').dataset.originalColumns.split(',');
  const searchField=q('list-actions').elements.q;
  let latestListRequest=0;
  function registerRow(item,rowIndex,query) {
    const link=node('a',item.number,'vitrine-cell-link');
    const url=new URL(root.dataset.registerPage,location.href);
    const layoutScope=new URL(location.href).searchParams.get('layoutScope');
    if (layoutScope) url.searchParams.set('layoutScope',layoutScope);
    if (query) url.searchParams.set('q',query);
    url.searchParams.set('id',item.id);
    link.href=url.href;

    const tr=row([link,item.carrier_name,date(item.date_from)+' – '+date(item.date_to),labels[item.status]]);
    tr.setAttribute('data-vitrine-row','');
    for (const [index,cell] of [...tr.cells].entries()) cell.dataset.column=listColumns[index];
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
      data=await api('list',null,{q:query});
    } catch (error) {
      if (isCurrent()) throw error;
      return;
    }
    if (!isCurrent()) return;
    carriers=data.carriers;
    q('new').disabled=false;
    const rows=data.registers.map((item,index)=>registerRow(item,index,query));
    window.VitrineDisplay.prepareRows(rows);
    listBody.replaceChildren(...rows);
    const empty=q('list-rows-empty');
    empty.hidden=rows.length!==0;
    empty.textContent=query ? 'По вашему запросу ничего не найдено.' : 'Реестров пока нет.';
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
  function openNew() {
    carrier='';
    selection=null;
    q('filters').reset();
    gridRows('trip-rows',[],'Выберите перевозчика и период, затем нажмите «Найти рейсы».');
    mountSelect(q('carrier'),[{value:'',label:'Выбрать'},...carriers.map(item=>({value:item.id,label:item.name}))],
      '','carrier-register-carrier-label',value=>{carrier=value;renderSelection();});
    const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
    q('filters').elements.from.value=today.slice(0,8)+'01';
    q('filters').elements.to.value=today;
    q('select-all').checked=false;
    q('select-all').disabled=true;
    show('create');
    renderSelection();
    q('carrier').querySelector('[role=combobox]').focus();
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
  function renderSelection() {
    const visible=[...q('trip-rows').querySelectorAll('input[type=checkbox]')];
    const count=visible.filter(control=>control.checked).length;
    const current=filtersMatch(selection);
    q('select-all').disabled=!visible.length || !current;
    q('select-all').checked=visible.length>0 && count===visible.length;
    q('select-all').indeterminate=count>0 && count!==visible.length;
    const summary=q('selection');
    const tooMany=current && count>500;
    summary.hidden=!(selection && !current) && !tooMany;
    if (selection && !current) {
      summary.textContent='Фильтры изменились. Показан список за '+date(selection.from)+' – '+
        date(selection.to)+'. Нажмите «Найти рейсы», чтобы обновить его.';
    } else if (tooMany) {
      summary.textContent='В реестр можно включить до 500 рейсов. Снимите часть отметок или сузьте период и повторите поиск.';
    }
    syncLeaveGuard();
    const counter=q('selection-count');
    counter.hidden=!current;
    counter.textContent='Выбрано рейсов: '+count;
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
    if (event.target.type==='date') renderSelection();
  });
  q('filters').addEventListener('submit',event=>{
    event.preventDefault();
    const current=tripFilters();
    const startedIn=viewVersion;
    run(async()=>{
      if (!current.carrier) throw new Error('Выберите перевозчика.');
      const result=await api('trips',null,current);
      if (viewVersion!==startedIn || !filtersMatch(current)) return;
      const previous=new Map(selection?.carrier===current.carrier ? tripDraft().map(trip=>[trip.id,trip]) : []);
      selection=current;
      renderTrips(result.trips,previous);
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
      if (isCreating() || viewVersion!==startedIn || !filtersMatch(selection) || !trips.length) return;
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
  function markDirty() {
    draftDirty=true;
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
    mountSelect(q('source'),[{value:'',label:'Выберите полученный документ'},...files.map(file=>({value:file.id,label:file.filename}))],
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
      if (isOpen() && file.extracted && (file.extracted.lines?.length || file.extracted.invoice || file.extracted.total)) {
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
    const needsRecheck=Boolean(review && isOpen() && draftDirty);
    const scanPending=register.status==='mismatch' && review?.needsScanReview;
    const hasDiscrepancy=hasReconciliationDiscrepancy(review);
    const scanHint='Проверьте данные и подпись на скане, отметьте проверку и нажмите «Сверить».';
    const mismatchHint='Есть расхождения. Исправьте строки или загрузите исправленный комплект.';
    const cancelled=register.status==='cancelled';
    const cancelledHint='Реестр отменён. Рейсы доступны для нового реестра.';
    q('state').textContent=needsRecheck ? 'Требуется повторная сверка' :
      scanPending && !hasDiscrepancy ? 'Требуется проверка скана' : labels[register.status];
    q('result').hidden=!review && !cancelled;
    q('post').hidden=register.status!=='matched' || !register.canPost || needsRecheck;
    q('post').disabled=needsRecheck;
    q('result-rows').closest('.table-card').hidden=!review || needsRecheck;
    if (!review) {
      if (cancelled) q('summary').textContent=cancelledHint;
      return;
    }
    if (needsRecheck) {
      q('summary').textContent='Данные изменились. Нажмите «Сверить», чтобы проверить их заново.';
      return;
    }
    const hint=register.status==='posted' ? 'Счёт разнесён по рейсам.' :
      cancelled ? cancelledHint :
      register.status==='received' ? 'Загружены новые документы. Выполните сверку заново.' :
      scanPending ? (hasDiscrepancy ? mismatchHint+' '+scanHint : scanHint) :
      review.matched ? (register.canPost ? 'Суммы сходятся. Подтвердите разноску.' : 'Суммы сходятся. Для разноски нужны права на запись счёта.') :
      mismatchHint;
    q('summary').textContent=hint+' По реестру '+cash(review.expectedTotal)+' ₽, по счёту '+cash(review.total)+
      ' ₽, по строкам '+cash(review.rowsTotal)+' ₽.'+(review.numberConflict ? ' Номер полученного реестра отличается.' : '');
    gridRows('result-rows',review.lines.map(line=>row([
      line.container,date(line.date),cash(line.expectedRate),cash(line.rate),cash(line.expectedIdle),cash(line.idle),
      [line.rate,line.idle,line.expectedRate,line.expectedIdle].some(value=>value===null) ? '—' :
        cash(line.rate+line.idle-line.expectedRate-line.expectedIdle),
      explanations[line.state],
    ])));
  }
  function renderDetail(data,preserve=false) {
    register=data;
    const editable=isOpen();
    const review=register.review;
    if (!preserve) {
      compareForm.reset();
      editedInvoiceFields.clear();
      q('upload').reset();
      draftDirty=false;
      source=String(review?.fileId??'');
      if (review) {
        compareForm.elements.invoice.value=review.invoice;
        compareForm.elements.invoiceDate.value=review.invoiceDate;
        compareForm.elements.total.value=amountValue(review.total);
        compareForm.elements.registerNumber.value=review.registerNumber;
        compareForm.elements.scanReviewed.checked=review.scanReviewed;
      }
      setIncoming(review?.lines.filter(line=>line.state!=='absent').map(line=>({...line,rate:amountValue(line.rate),idle:amountValue(line.idle)}))??[]);
    }
    q('title').textContent=register.number+' · '+register.carrier;
    q('sent').hidden=register.status!=='prepared';
    q('cancel').hidden=!editable;
    q('file-actions').hidden=!editable;
    q('compare-section').hidden=!editable || !register.files.length;
    renderSnapshot();
    renderFiles();
    renderSources();
    renderResult();
    show('detail',register.id);
  }
  async function openRegister(id,startedIn) {
    const result=await api('details',null,{id});
    if (viewVersion!==startedIn) return;
    renderDetail(result);
    q('title').tabIndex=-1;
    q('title').focus();
  }
  async function showCreatedRegister(result,startedIn) {
    if (viewVersion===startedIn) {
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
  for (const back of root.querySelectorAll('[data-register-back]')) back.addEventListener('click',()=>run(async()=>{
    if (!await confirmExit(back)) return;
    show('list');
    q('new').focus();
    await loadList();
  },back));
  for (const link of root.querySelectorAll('[data-trip-view-link]')) link.addEventListener('click',event=>{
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
      receiveRegisterChange(startedIn,()=>renderDetail(result));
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
    const fields=event.currentTarget.elements;
    const lines=[...q('incoming').rows].map(tr=>Object.fromEntries([...tr.querySelectorAll('input')].map(control=>[control.name,control.value])));
    const submittedDraft=draftVersion;
    const startedIn=viewVersion;
    run(async()=>{
      if (!source) throw new Error('Выберите источник строк.');
      const result=await mutate('compare',{fileId:Number(source),invoice:fields.invoice.value,invoiceDate:fields.invoiceDate.value,
        total:fields.total.value,registerNumber:fields.registerNumber.value,scanReviewed:fields.scanReviewed.checked,lines});
      const applied=receiveRegisterChange(startedIn,()=>{
        draftDirty=draftVersion!==submittedDraft;
        renderDetail(result,true);
      });
      if (!applied || !draftDirty) notifyReconciliation(result,!applied);
    },event.submitter);
  });
  q('post').addEventListener('click',event=>{
    const opener=event.currentTarget;
    run(async()=>{
      const description=node('p','Счёт №'+register.review.invoice+' на сумму '+cash(register.review.total)+' ₽ будет записан по рейсам этого реестра.');
      if (!await getConfirm('Разнести счёт по рейсам?',[description],'Разнести счёт',opener)) return;
      const startedIn=viewVersion;
      const result=await mutate('post');
      receiveRegisterChange(startedIn,()=>renderDetail(result));
      notice('Счёт разнесён по рейсам реестра '+result.number+'.');
    },opener);
  });
  run(async()=>{
    const initial=new URLSearchParams(location.search).get('id');
    const startedIn=viewVersion;
    await loadList();
    if (initial && viewVersion===startedIn) await openRegister(initial,startedIn);
  });
}, ['VitrineCarrierRegisterSearch']);
