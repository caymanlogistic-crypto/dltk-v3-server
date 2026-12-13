'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const root=document.querySelector('[data-terminal-invoices]');
  if (!root) return;
  const find=name=>root.querySelector('[data-terminal-invoice-'+name+']');
  const body=find('rows'), empty=find('empty'), search=find('search');
  const filter=search?.elements.q;
  const progress=search?.querySelector('[data-vitrine-search-progress]');
  const params=new URLSearchParams(location.search);
  const id=params.get('id');
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const fetchPage=scope?.request ?? window.fetch.bind(window);
  const labels={needs_review:'На сверке',mismatch:'Есть расхождения',matched:'Сверено',approved:'Согласован'};
  const formatter=new Intl.NumberFormat('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});
  const money=value=>value==null ? '—' : formatter.format(value/100);
  const date=value=>value?.split('-').reverse().join('.')||'—';
  let request=0, timer, card, activeLine=null, opener, pickerRequest=0, saving=false;

  function node(tag,text='',className='') {
    const result=document.createElement(tag);
    result.textContent=text;
    if (className) result.className=className;
    return result;
  }
  function link(label,url) {
    const result=node('a',label,'vitrine-cell-link');
    result.href=url;
    return result;
  }
  function button(label,action) {
    const result=node('button',label,'btn btn-secondary');
    result.type='button';
    result.addEventListener('click',action);
    return result;
  }
  function endpoint(query={},page=false) {
    const url=new URL(page ? root.dataset.page : root.dataset.endpoint,location.href);
    for (const [key,value] of Object.entries(query)) if (value!==null && value!=='') url.searchParams.set(key,value);
    return url;
  }
  async function send(query,mutation=null) {
    const options=mutation===null ? {} : {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify(mutation)};
    const response=await fetchPage(endpoint(query),options);
    const data=await response.json().catch(()=>null);
    if (!response.ok || !data) {
      const error=new Error(data?.error?.message||'Не удалось загрузить счёт. Повторите попытку.');
      error.code=data?.error?.code;
      throw error;
    }
    return data;
  }
  function setRows(rows,emptyMessage) {
    window.VitrineDisplay.prepareRows(rows);
    body.replaceChildren(...rows);
    empty.textContent=emptyMessage;
    empty.hidden=rows.length!==0 || !emptyMessage;
  }
  function row(number,values,numeric=[]) {
    const tr=node('tr');
    tr.dataset.vitrineRow='';
    const header=node('th',String(number),'vitrine-row-number');
    header.scope='row';
    tr.append(header);
    for (const [index,value] of values.entries()) {
      const cell=node('td','',numeric.includes(index) ? 'registry-ui-number' : '');
      cell.dataset.column=String.fromCharCode(65+index);
      cell.append(value instanceof Node ? value : String(value??'—'));
      tr.append(cell);
    }
    return tr;
  }
  function notice(tone,message) { window.PlanexNotifications.show({tone,message}); }
  function pageError(message='') {
    find('error-text').textContent=message;
    find('error').hidden=!message;
  }
  function listRow(invoice,index,q) {
    const number=link(invoice.number,endpoint({id:invoice.id,q,layoutScope:params.get('layoutScope')},true));
    number.id='terminal-invoice-'+invoice.id;
    return row(index+1,[number,date(invoice.date),invoice.terminal,invoice.tripCount,money(invoice.totalMinor),
      labels[invoice.status]??labels.needs_review],[3,4]);
  }
  let displayedInvoices=[], nextBefore=null;
  async function loadList(restore=null,before=null) {
    const key=++request;
    const q=filter.value.trim();
    const initialFocus=document.activeElement;
    pageError();
    progress.hidden=false;
    if (!before) {
      nextBefore=null;
      find('pagination').hidden=true;
    }
    const more=find('more');
    more.disabled=true;
    try {
      const data=await send({q,before});
      if (key!==request || q!==filter.value.trim()) return;
      const firstNew=before ? data.invoices[0]?.id : null;
      displayedInvoices=before ? [...displayedInvoices,...data.invoices] : data.invoices;
      nextBefore=data.nextBefore;
      find('pagination').hidden=!nextBefore;
      setRows(displayedInvoices.map((invoice,index)=>listRow(invoice,index,q)),q ? 'По вашему запросу счета не найдены.' : 'Счетов терминалов пока нет.');
      const url=new URL(location.href);
      if (q) url.searchParams.set('q',q); else url.searchParams.delete('q');
      url.searchParams.delete('from');
      if (url.href!==location.href) history.replaceState(history.state,'',url);
      if (firstNew || (restore && document.activeElement===initialFocus && initialFocus===document.body)) {
        (document.getElementById('terminal-invoice-'+(restore||firstNew))??filter).focus();
      }
    } catch (error) {
      if (key===request && q===filter.value.trim()) pageError(error.message);
    } finally {
      if (key===request) {progress.hidden=true;more.disabled=false;}
    }
  }
  if (search) {
    scope?.cleanup(()=>window.clearTimeout(timer));
    search.addEventListener('submit',event=>{event.preventDefault();window.clearTimeout(timer);loadList();});
    filter.addEventListener('input',()=>{window.clearTimeout(timer);timer=window.setTimeout(loadList,230);});
    find('retry').addEventListener('click',()=>loadList(null,nextBefore));
    find('more').addEventListener('click',()=>loadList(null,nextBefore));
    loadList(params.get('from'));
    return;
  }

  const dialog=find('dialog'), dialogForm=find('dialog-form'), dialogBody=find('dialog-body');
  const confirm=dialogForm.querySelector('[value="confirm"]');
  const cancel=dialogForm.querySelector('footer [value="cancel"]');
  const dialogTitle=dialog.querySelector('h2');
  const approvalButton=find('approve');
  const tripLabel=trip=>`№${trip.row} · ${date(trip.date)} · ${trip.container||'без КТК'}`;
  let dialogAction=null, selectedTrip=null;

  function tripCell(line) {
    const box=node('div','', 'vitrine-catalog-actions');
    if (line.trip) {
      box.append(node('span',tripLabel(line.trip)));
      if (line.trip.historical) box.append(node('span','На дату согласования','cell-muted'));
    } else if (line.suggestions?.length===1) box.append(node('span','Предложен рейс '+tripLabel(line.suggestions[0])));
    else box.append(node('span',line.suggestions?.length ? 'Подходит несколько рейсов' : 'Рейс не связан'));
    if (card.canLink) {
      const select=button(line.trip ? 'Изменить' : 'Выбрать рейс',()=>openPicker(line,select));
      select.dataset.line=String(line.id);
      select.setAttribute('aria-haspopup','dialog');
      select.setAttribute('aria-label',(line.trip ? 'Изменить рейс, позиция ' : 'Выбрать рейс, позиция ')+line.ordinal);
      box.append(select);
    }
    return box;
  }
  function render(next) {
    card=next;
    find('title').textContent='Счёт №'+card.number;
    find('meta').textContent=`${card.terminal} · ${date(card.date)} · ${money(card.totalMinor)} ₽`;
    const comparison=card.comparison;
    find('comparison').hidden=false;
    find('status').textContent=labels[card.status]??labels.needs_review;
    find('totals').textContent=comparison.expectedMinor==null ? '' :
      `Ожидали ${money(comparison.expectedMinor)} ₽ · предъявлено ${money(comparison.actualMinor)} ₽ · разница ${money(comparison.differenceMinor)} ₽`;
    const approval=card.approval;
    const approvedAt=approval?.at ? new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',dateStyle:'short',timeStyle:'short'}).format(new Date(approval.at)) : '';
    find('reason').textContent=approval ? `Согласовал ${approval.by}${approvedAt ? ' · '+approvedAt+' МСК' : ''}` : comparison.reason;
    approvalButton.hidden=!card.canApprove;
    const files=find('files');
    files.replaceChildren(...card.files.map(file=>link(file.name,endpoint({id:card.id,file:file.id}))));
    files.hidden=!card.files.length;
    const groups=new Map((comparison.groups??[]).filter(group=>group.serviceKey==null).map(group=>[group.tripId,group]));
    const displayed=new Set();
    setRows(card.lines.map((line,index)=>{
      const trip=line.trip;
      const first=trip && !displayed.has(trip.id);
      if (first) displayed.add(trip.id);
      const group=first ? groups.get(trip.id) : null;
      const expected=line.expectedMinor??group?.expectedMinor;
      const difference=line.differenceMinor??group?.differenceMinor;
      const customer=first && trip.billingUrl ? link(trip.clientInvoiceNumber||trip.billingLabel||'К подготовке счёта',trip.billingUrl) :
        first ? trip.clientInvoiceNumber||'—' : '—';
      return row(index+1,[line.service,line.container||'—',date(line.serviceDate),tripCell({...line,ordinal:index+1}),
        money(line.actualMinor),money(expected),money(difference),money(first ? trip.clientExpectedMinor : null),
        money(first ? trip.clientInvoiceMinor : null),customer],[4,5,6,7,8]);
    }),'');
  }
  async function loadDetail(focus=false) {
    pageError();
    try {
      const next=await send({id});
      render(next);
      if (focus) find('title').focus();
    } catch (error) {pageError(error.message);}
  }
  function modal(title,action,control,label) {
    dialogTitle.textContent=title;
    dialogAction=action;
    opener=control;
    confirm.textContent=label;
    confirm.disabled=false;
    dialogBody.replaceChildren();
    dialog.returnValue='';
    dialog.showModal();
  }
  function showOptions(trips,current,where,message,label) {
    const options=trips.map(trip=>({value:String(trip.id),label:tripLabel(trip)}));
    where.replaceChildren();
    message.textContent=trips.length ? '' : 'Подходящие рейсы не найдены. Проверьте номер рейса или контейнера.';
    selectedTrip=options.some(option=>option.value===current) ? current : null;
    confirm.disabled=selectedTrip===null;
    if (!options.length) return;
    const tripSelect=window.VitrineSelect.create(options,selectedTrip??'',{searchable:true,showLabels:true,onSelect:value=>{
      selectedTrip=value||null;
      confirm.textContent='Связать с рейсом';
      confirm.disabled=selectedTrip===null;
    }});
    tripSelect.field.setAttribute('aria-labelledby',label.id);
    tripSelect.field.addEventListener('input',()=>{
      selectedTrip=null;
      confirm.disabled=true;
    });
    where.append(tripSelect.element);
  }
  function openPicker(line,control) {
    modal('Рейс для позиции №'+line.ordinal,'link',control,'Связать с рейсом');
    activeLine=line;
    const field=node('label','', 'vitrine-tariff-edition');
    const input=node('input','','field-input');
    input.type='search';
    input.maxLength=160;
    input.value=line.container??'';
    field.append(node('span','Номер рейса или контейнера','field-label'),input);
    const controls=node('div','','vitrine-catalog-actions');
    const message=node('p','');
    message.setAttribute('role','status');
    const choices=node('div');
    const caption=node('span','Подходящие рейсы','field-label');
    caption.id='terminal-invoice-choice-label';
    const findTrips=button('Найти рейсы',async()=>{
      const token=++pickerRequest;
      findTrips.disabled=true;
      message.textContent='Поиск рейсов…';
      try {
        const result=await send({id,line:line.id,q:input.value.trim()});
        if (token===pickerRequest && dialog.open) showOptions(result.trips,selectedTrip,choices,message,caption);
      } catch (error) {
        if (token===pickerRequest && dialog.open) message.textContent=error.message;
      } finally { findTrips.disabled=false; }
    });
    controls.append(field,findTrips);
    if (line.trip) controls.append(button('Снять связь',()=>{
      selectedTrip=null;
      confirm.disabled=false;
      confirm.textContent='Снять связь';
      message.textContent='Подтвердите снятие связи с рейсом '+tripLabel(line.trip)+'.';
    }));
    dialogBody.append(controls,caption,choices,message);
    const suggested=line.suggestions??[];
    const options=line.trip && !suggested.some(trip=>trip.id===line.trip.id) ? [line.trip,...suggested] : suggested;
    const proposed=line.trip??(options.length===1 ? options[0] : null);
    showOptions(options,proposed ? String(proposed.id) : null,choices,message,caption);
    if (!options.length) message.textContent='Найдите рейс по номеру или контейнеру.';
    input.addEventListener('keydown',event=>{
      if (event.key==='Escape' && !saving) {
        event.preventDefault();
        dialog.close();
      }
      if (event.key==='Enter') {
        event.preventDefault();
        findTrips.click();
      }
    });
    input.focus();
  }
  approvalButton.addEventListener('click',()=>{
    modal('Согласовать счёт №'+card.number+'?','approve',approvalButton,'Согласовать счёт');
    dialogBody.append(node('p',`${card.terminal} · ${money(card.totalMinor)} ₽. Согласование сохранит результат сверки по всем позициям.`));
    cancel.focus();
  });
  dialogForm.addEventListener('submit',async event=>{
    if (saving) {event.preventDefault();return;}
    if (event.submitter?.value!=='confirm') return;
    event.preventDefault();
    if (saving || confirm.disabled) return;
    const action=dialogAction, line=activeLine?.id;
    const post=action==='link' ? {line,trip:selectedTrip===null ? null : Number(selectedTrip)} : {};
    saving=true;
    confirm.disabled=true;
    dialogBody.querySelector('[data-terminal-invoice-submit-error]')?.remove();
    try {
      const next=await send({}, {id:card.id,revision:card.revision,action,...post});
      render(next);
      dialog.close('saved');
      (action==='link' ? root.querySelector(`[data-line="${Number(line)}"]`) : find('title'))?.focus();
      notice('success',action==='approve' ? 'Счёт согласован.' : 'Связь с рейсом сохранена.');
    } catch (error) {
      const alert=node('div','', 'vitrine-message');
      alert.dataset.terminalInvoiceSubmitError='';
      alert.setAttribute('role','alert');
      alert.tabIndex=-1;
      alert.append(node('p',error.message));
      if (error.code==='revision_conflict' || error.code==='terminal_invoice_approved') {
        alert.append(button('Обновить счёт',()=>{dialog.close();loadDetail(true);}));
      }
      dialogBody.append(alert);
      alert.focus();
    } finally {
      saving=false;
      confirm.disabled=false;
    }
  });
  dialog.addEventListener('keydown',event=>{
    if (event.key==='Tab' && !event.defaultPrevented && !event.altKey && !event.ctrlKey && !event.metaKey) {
      window.VitrineClientRelationsKeyboard.moveTab(dialogForm,event);
    }
  });
  dialog.addEventListener('cancel',event=>{if (saving) event.preventDefault();});
  dialog.addEventListener('close',()=>{
    pickerRequest++;
    if (dialog.returnValue!=='saved') opener?.focus();
  });
  find('retry').addEventListener('click',()=>loadDetail(true));
  loadDetail(true);
});
