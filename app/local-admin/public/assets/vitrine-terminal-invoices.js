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
    const mode=params.get('filter');
    if (mode && url.pathname.endsWith(page ? '/incoming-invoices' : '/api/diadoc-invoices')) url.searchParams.set('filter',mode);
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
  function row(number,values,numeric=[],columns=null) {
    const tr=node('tr');
    tr.dataset.vitrineRow='';
    const header=node('th',String(number),'vitrine-row-number');
    header.scope='row';
    tr.append(header);
    for (const [index,value] of values.entries()) {
      const cell=node('td','',numeric.includes(index) ? 'registry-ui-number' : '');
      cell.dataset.column=columns?.[index] ?? String.fromCharCode(65+index);
      if (value instanceof HTMLElement && value.hasAttribute('data-diadoc-invoice-actionable')) cell.dataset.multiline='';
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
  if (root.hasAttribute('data-terminal-received')) {
    const connectionView=root.hasAttribute('data-diadoc-invoices');
    const pendingCount=root.querySelector('[data-diadoc-invoice-pending-count]');
    const sentCount=root.querySelector('[data-diadoc-invoice-sent-count]');
    const summaryToggle=root.querySelector('[data-diadoc-summary-toggle]');
    const showHidden=connectionView && params.get('hidden')==='1';
    const packageLink=item=>link(item.source==='manual' ? 'Скачать комплект' : 'Скачать комплект Диадока',endpoint({id:item.id,archive:'1',version:item.archiveVersion}));
    if (connectionView && params.has('id')) {
      if (!/^[1-9]\d*$/.test(id||'')) {
        pageError('Входящий счёт терминала не найден.');
        return;
      }
      async function loadSource() {
        const status=find('file-status');
        status.hidden=false;
        status.textContent='Загружаем файлы счёта…';
        pageError();
        try {
          const item=await send({id,comparison:'1'});
          const title=find('title');
          title.textContent=item.number ? 'Счёт №'+item.number : item.title||'Счёт терминала';
          find('meta').textContent=[item.partyName,date(item.date),item.source==='manual' ? 'Загружен файлом' : null,item.sellerInn ? 'ИНН '+item.sellerInn : null]
            .filter(Boolean).join(' · ');
          const files=find('files');
          files.replaceChildren(...item.files.map(file=>link(file.original ? 'Скачать счёт · '+file.name : file.name,
            endpoint({id:item.id,file:file.index,version:item.archiveVersion}))));
          window.VitrineDiadocAppendRelatedPreviews?.(files,item.previews);
          if (item.rawArchive && item.archive && item.archiveVersion) files.append(packageLink(item));
          if (item.bundleUrl) files.append(link(item.bundleLabel || 'Скачать счёт и реестр',item.bundleUrl));
          const matched=params.get('services')==='matched' ? item.matchedServices : null;
          window.VitrineDiadocRenderServices?.(root.querySelector(':scope > [data-diadoc-preview-services]'),
            item.serviceReading,matched,item.rateComparison,item.workflow);
          files.hidden=!files.childElementCount;
          status.hidden=Boolean(files.childElementCount);
          if (!status.hidden) status.textContent=item.source==='manual' ? 'Загруженные файлы недоступны.' : 'Ожидает загрузки оригинала из Диадока.';
          if (document.activeElement===document.body) title.focus();
        } catch (error) {
          status.hidden=true;
          pageError(error.message);
        }
      }
      find('retry').addEventListener('click',loadSource);
      void loadSource();
      return;
    }
    const dialog=find('received-picker');
    const form=dialog?.querySelector('form');
    const confirm=form?.querySelector('[value="confirm"]');
    const tripSearch=find('trip-search');
    const tripOptions=find('trip-options');
    const hint=find('trip-hint');
    const recent=!connectionView && params.get('current')==='1';
    const receivedSearch=()=>filter?.value.trim()??params.get('q')??'';
    const showMore=find('more');
    let items=[],nextBefore,opened,selected,tripTimer;
    const tripLabel=trip=>`№${trip.row} · ${date(trip.date)} · ${trip.container}`;

    function receivedRow(item,index) {
      if (connectionView) {
        const number=item.number && !item.title.includes(item.number) ? '№ '+item.number : '';
        const title=[number,item.title].filter(Boolean).join(' · ') || 'Счёт без номера';
        const documentLabel=item.hasRegister ? title+' + Реестр' : title;
        const previewUrl=item.workflow ? null : item.previewUrl;
        const source=link(documentLabel,previewUrl??endpoint({id:item.id,q:receivedSearch(),layoutScope:params.get('layoutScope')},true));
        source.id='terminal-received-document-'+item.id;
        source.dataset.diadocInvoiceDocument=item.id;
        if (previewUrl) {
          source.target='_blank';
          source.rel='noopener';
          source.setAttribute('aria-label',source.textContent+' — открыть в новой вкладке');
        } else {
          source.setAttribute('aria-haspopup','dialog');
        }
        const documentType=(item.hasRegister ? 'Счёт + реестр' : item.type)
          +(item.source==='manual' ? ' · Загружен файлом' : '');
        const status=node('span',item.needsRegister ? 'Нужен реестр' : (item.archive ? 'Доступен' : 'Ожидает загрузки'));
        if (item.serviceCount || item.serviceState==='review') {
          const services=link(item.serviceCount ? `Услуги (${item.serviceCount})` : 'Проверить услуги',
            endpoint({id:item.id,q:receivedSearch(),layoutScope:params.get('layoutScope')},true));
          services.dataset.diadocInvoiceDocument=item.id;
          services.dataset.diadocInvoiceTrips=title;
          services.setAttribute('aria-haspopup','dialog');
          status.append(' · ',services);
        }
        const count=item.serviceCount && Number.isInteger(item.serviceMatchedCount)
          ? `${item.serviceMatchedCount} из ${item.serviceCount} услуг` : '—';
        const matches=item.serviceCount>0 && item.serviceCount===item.serviceMatchedCount
          ? node('strong','Полное','vitrine-invoice-recognition-complete') : count;
        let matched='—';
        if (item.hubTripCheck || item.hasTripReview || item.newServiceCount || item.rateState==='posted') {
          const label=item.hubTripCheck?.label ?? (item.rateState==='posted' && !item.newServiceCount ? 'Разнесено' : item.newServiceCount
            ? `Услуг ${item.newServiceCount} · рейсов ${item.newTripCount}` : 'Проверить рейсы');
          matched=link(label,
            endpoint({id:item.id,q:receivedSearch(),layoutScope:params.get('layoutScope'),services:'matched'},true));
          matched.dataset.diadocInvoiceDocument=item.id;
          matched.dataset.diadocInvoiceTrips=title;
          matched.dataset.diadocInvoiceMatched='';
          matched.setAttribute('aria-haspopup','dialog');
          if (!item.hubTripCheck) window.VitrineDiadocMarkRateCheck(matched,item.rateFullyMatched,item.rateState!=='posted' && item.rateDifference);
        }
        let original=item.archive ? packageLink(item) : '—';
        if (item.archive && !item.rawArchive) {
          original=link('Оригиналы',endpoint({id:item.id,q:receivedSearch(),layoutScope:params.get('layoutScope')},true));
          original.dataset.diadocInvoiceDocument=item.id;
          original.dataset.diadocInvoiceTrips=title;
          original.setAttribute('aria-haspopup','dialog');
        }
        const workflow=item.transferBlockedStatus ? {actionableStatus:item.transferBlockedStatus} : item.workflow;
        const entry=row(index+1,[date(item.date),window.VitrineDiadocWorkflowDocument(source,workflow),item.partyName,item.sellerInn,documentType,
          status,matches,matched,original],[],['A','B','C','D','E','F','H','I','G']);
        if (item.hubTripCheck) window.VitrineDiadocPaintHubTripCheck(matched,item.hubTripCheck);
        return item.transferRevision ? window.VitrineDiadocTransferChoice(entry,item) : entry;
      }
      const trips=node('div','','vitrine-catalog-actions');
      const linked=item.trips.filter(trip=>trip.linked);
      const candidates=item.trips.filter(trip=>!trip.linked && !trip.archived && (!recent || trip.date>='2026-12-09'));
      for (const trip of [...linked,...candidates].slice(0,3)) {
        trips.append(node('span',(trip.linked ? 'Привязан ' : 'Подходит ')+tripLabel(trip)));
      }
      if (linked.length+candidates.length>3) trips.append(node('span','Ещё '+(linked.length+candidates.length-3)));
      const choose=button(linked.length ? 'Привязки' : 'Выбрать рейс',()=>openTripPicker(item,choose));
      choose.id='terminal-received-trip-'+item.id;
      trips.append(choose);
      const number=item.number && !item.title.includes(item.number) ? '№ '+item.number : '';
      const description=[number,item.title].filter(Boolean).join(' · ');
      const source=[item.type,description].filter(Boolean).join(' · ');
      const files=node('div','','vitrine-catalog-actions');
      if (item.archivedDocument) {
        const original=new URL(root.dataset.archive,location.href);
        original.searchParams.set('id',item.id);
        files.append(link('Архив',original));
      }
      if (item.invoiceId) {
        const invoice=new URL(root.dataset.savedInvoices,location.href);
        invoice.searchParams.set('id',item.invoiceId);
        invoice.searchParams.set('returnTo','received');
        const q=filter.value.trim();
        if (q) invoice.searchParams.set('q',q);
        if (recent) invoice.searchParams.set('current','1');
        files.append(link('Сверка счёта',invoice));
      }
      const status=linked.length ? 'Рейс привязан' : candidates.length>1 ? 'Несколько вариантов'
        : candidates.length ? 'Рейс предложен' : item.recognized ? 'Рейс не найден'
          : item.archivedDocument ? 'Ожидает распознавания' : 'Архив загружается';
      return row(index+1,[date(item.date),source,item.terminal,item.containers.join(', ')||'—',trips,status,files]);
    }

    async function loadReceived(before=null,restore=null,renderLive=null,preservePages=Boolean(renderLive)) {
      if (renderLive && root.hasAttribute('aria-busy')) return false;
      const key=++request;
      const q=receivedSearch();
      if (!renderLive) {
        if (progress && !connectionView) progress.hidden=false;
        root.setAttribute('aria-busy','true');
        showMore.disabled=true;
        pageError();
      }
      try {
        const data=await send({q,before,current:recent ? '1' : null,hidden:showHidden ? '1' : null});
        if (preservePages) {
          while (key===request && data.nextBefore && data.documents.length<items.length) {
            const page=await send({q,before:data.nextBefore});
            data.documents.push(...page.documents);
            data.nextBefore=page.nextBefore;
          }
        }
        if (key!==request || q!==receivedSearch()) return;
        const applyRows=()=>{
          if (pendingCount) pendingCount.textContent=` (${data.pendingCount})`;
          if (sentCount && sentCount.textContent!==` (${data.sentCount})`) sentCount.textContent=` (${data.sentCount})`;
          if (summaryToggle) summaryToggle.hidden=!showHidden && !data.hasHidden;
          items=before ? [...items,...data.documents] : data.documents;
          nextBefore=data.nextBefore;
          const emptyMessage=connectionView ? (showHidden ? 'Скрытых счетов нет.' : 'Счета терминалов не найдены.')
            : recent ? 'Документы с рейсами с 09.12.2026 не найдены.' : 'Входящие документы терминалов не найдены.';
          setRows(items.map(receivedRow),emptyMessage);
          find('pagination').hidden=!nextBefore;
        };
        if (renderLive) return renderLive(()=>{applyRows();pageError();});
        applyRows();
        const url=new URL(location.href);
        if (q) url.searchParams.set('q',q); else url.searchParams.delete('q');
        if (connectionView) url.searchParams.delete('from');
        history.replaceState(history.state,'',url);
        if (!connectionView) find('cutoff').href=endpoint({q,layoutScope:params.get('layoutScope'),current:recent ? null : '1'},true);
        if (restore && (!connectionView || document.activeElement===document.body)) {
          const target='terminal-received-'+(connectionView ? 'document-' : 'trip-')+restore;
          (document.getElementById(target)??filter??root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]'))?.focus();
        }
      } catch (error) {
        if (!renderLive && key===request) pageError(error.message);
      } finally {
        if (!renderLive && key===request) {
          root.removeAttribute('aria-busy');
          showMore.disabled=false;
          if (progress) progress.hidden=true;
        }
      }
    }

    function showTrips(item) {
      confirm.disabled=true;
      selected=null;
      tripOptions.inert=false;
      tripOptions.replaceChildren();
      const options=item.trips.filter(trip=>!trip.archived && !trip.linked && (!recent || trip.date>='2026-12-09'))
        .map(trip=>({value:String(trip.id),label:tripLabel(trip)}));
      const control=window.VitrineSelect.create([{value:'',label:'Выберите рейс'},...options],'',
        {showLabels:true,floating:true,onSelect:value=>{ selected=Number(value)||null; confirm.disabled=!selected; }});
      control.field.setAttribute('aria-label','Рейс для привязки');
      control.field.disabled=!options.length;
      tripOptions.append(control.element);
      for (const trip of item.trips.filter(trip=>trip.linked)) {
        const line=node('div','','vitrine-catalog-actions');
        line.append(node('span','Привязан '+tripLabel(trip)));
        if (trip.editableLink) line.append(button('Снять привязку',()=>saveTrip(trip.id,false)));
        tripOptions.append(line);
      }
      hint.textContent=options.length ? 'Выберите рейс и подтвердите привязку.' : 'Укажите точный номер рейса или контейнер этого терминала.';
    }

    async function reloadTrips() {
      const key=++pickerRequest;
      try {
        const item=await send({id:opened.id,q:tripSearch.value.trim()});
        if (key===pickerRequest && dialog.open) showTrips(item);
      } catch (error) {
        if (key===pickerRequest && dialog.open) hint.textContent=error.message;
      }
    }

    function openTripPicker(item,trigger) {
      opened=item;
      opener=trigger;
      tripSearch.value='';
      showTrips(item);
      dialog.showModal();
      tripSearch.focus();
    }

    async function saveTrip(trip,attach=true) {
      if (saving || !trip) return;
      saving=true;
      confirm.disabled=true;
      try {
        const id=opened.id;
        await send({}, {id,trip,action:attach ? 'link' : 'unlink'});
        dialog.close();
        await loadReceived(null,id);
      } catch (error) {
        hint.textContent=error.message;
        window.PlanexNotifications.show({tone:'danger',message:error.message});
        confirm.disabled=!selected;
      } finally { saving=false; }
    }

    form?.addEventListener('submit',event=>{
      if (saving || event.submitter?.value==='confirm' || !event.submitter) {
        event.preventDefault();
        if (document.activeElement===tripSearch) void reloadTrips();
        else void saveTrip(selected);
      }
    });
    dialog?.addEventListener('cancel',event=>{ if (saving) event.preventDefault(); });
    dialog?.addEventListener('close',()=>{
      clearTimeout(tripTimer);
      pickerRequest++;
      if (opener?.isConnected) opener.focus();
    });
    tripSearch?.addEventListener('input',()=>{
      pickerRequest++;
      selected=null;
      confirm.disabled=true;
      tripOptions.inert=true;
      clearTimeout(tripTimer);
      tripTimer=setTimeout(reloadTrips,220);
    });
    tripSearch?.addEventListener('keydown',event=>{
      if (event.key!=='Enter' || event.isComposing) return;
      event.preventDefault();
      clearTimeout(tripTimer);
      void reloadTrips();
    });
    search?.addEventListener('submit',event=>{event.preventDefault(); clearTimeout(timer); void loadReceived();});
    filter?.addEventListener('input',()=>{clearTimeout(timer); timer=setTimeout(loadReceived,220);});
    showMore.addEventListener('click',()=>{ if (nextBefore) void loadReceived(nextBefore); });
    find('retry').addEventListener('click',()=>loadReceived());
    scope?.on(document,'diadoc-inbox-refresh',event=>{event.detail.result=loadReceived(null,null,event.detail.render);});
    root.addEventListener('diadoc-approval-changed',event=>{event.detail.result=loadReceived(null,null,null,true);});
    root.addEventListener('diadoc-summary-changed',async ()=>{
      await loadReceived();
      (root.querySelector('[data-diadoc-invoice-matched]')??root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]'))?.focus();
    });
    scope?.cleanup(()=>{clearTimeout(timer);clearTimeout(tripTimer);});
    void loadReceived(null,connectionView ? params.get('from') : null);
    return;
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
