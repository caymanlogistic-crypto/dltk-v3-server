'use strict';
(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const root=document.querySelector('[data-carrier-received-inbox]');
  if (!root) return;
  const find=name=>root.querySelector('[data-carrier-inbox-'+name+']');
  const page=new URL(location.href);
  const filters=Object.fromEntries(['q','before','document','fromTrip','layoutScope','hidden','filter'].map(key=>[key,page.searchParams.get(key)]));
  const inboxTab=root.dataset.inboxTab||'incoming';
  const overview=['sent','archive'].includes(inboxTab);
  const connectionView=inboxTab!=='incoming';
  if (connectionView) filters.fromTrip=null;
  if (overview) filters.document=null;
  const fetchPage=scope?.request ?? window.fetch.bind(window);
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const cutoff='2026-12-09';
  const tripReviewLabels=new Map([['revoked','Счёт аннулирован'],['trip_not_found','Рейс не найден'],
    ['register_breakdown','Нужна разбивка услуг']]);
  const date=value=>value?.split('-').reverse().join('.')||'—';
  const message=find('message');
  const decisionDialog=root.querySelector('[data-diadoc-invoice-decision]');
  const decisionField=name=>decisionDialog?.querySelector('[data-decision-'+name+']');
  const pendingCount=root.querySelector('[data-diadoc-invoice-pending-count]');
  const sentCount=root.querySelector('[data-diadoc-invoice-sent-count]');
  const summaryToggle=root.querySelector('[data-diadoc-summary-toggle]');
  let loading=false;
  let savingDecision=false;
  let decision=null;
  function url(path,params) {
    const result=new URL(path,location.href);
    for (const [key,value] of Object.entries(params)) if (value!=null && value!=='') result.searchParams.set(key,value);
    return result;
  }
  function node(tag,text='',className='') {
    const result=document.createElement(tag);
    result.textContent=text;
    if (className) result.className=className;
    return result;
  }
  function link(label,href) { const result=node('a',label,'vitrine-cell-link'); result.href=href; return result; }
  function status(text) { message.textContent=text;message.hidden=!text; }
  function local(params) { return url(root.dataset.page,{tab:inboxTab,q:filters.q,fromTrip:filters.fromTrip,
    layoutScope:filters.layoutScope,hidden:filters.hidden,filter:filters.filter,...params}); }
  function row(index,values,detail=false) {
    const tr=node('tr');
    tr.dataset.vitrineRow='';
    const header=node('th',String(index+1),'vitrine-row-number');
    header.scope='row';
    tr.append(header);
    for (const [column,value] of values.entries()) {
      const cell=node('td');
      if (!detail) cell.dataset.column=String.fromCharCode(65+column);
      if (value instanceof HTMLElement && value.hasAttribute('data-diadoc-invoice-actionable')) cell.dataset.multiline='';
      cell.append(value instanceof Node ? value : String(value??'—'));
      tr.append(cell);
    }
    return tr;
  }
  function tripLabel(trip) {return `№${trip.row} · ${date(trip.date)}${trip.archived ? ' · архив' : ''}`;}
  function proposals(lines) {
    const result=node('span');
    const trips=new Map(lines.flatMap(line=>line.trips).filter(trip=>!filters.fromTrip || trip.date>=cutoff).map(trip=>[trip.id,trip]));
    const chosen=[...trips.values()];
    if (!chosen.length) result.textContent='—';
    chosen.slice(0,3).forEach((trip,index)=>{
      if (index) result.append(' / ');
      result.append(link(tripLabel(trip),url(root.dataset.tripPage,
        {table:'vyvoz',tripView:'main',q:trip.container,archive:trip.archived ? '1' : null})));
    });
    if (chosen.length>3) result.append(` · ещё ${chosen.length-3}`);
    return result;
  }
  function recognition(item) {
    if (!item.archive) return 'Ожидает оригинала';
    if (!item.analyzed) return 'Ожидает распознавания';
    if (item.conflictingHeader) return 'Несколько документов · проверить';
    if (!item.lines.length) return 'Нет разбивки по рейсам';
    if (!item.complete) return 'Разобрана часть документа · проверить';
    if (item.lines.every(line=>line.unique)) return 'Есть предложения';
    return item.lines.some(line=>line.trips.length) ? 'Требуется проверка связей' : 'Рейсы не найдены';
  }
  function decisionCell(item,carriers) {
    const excluded=item.exclusion.document || item.exclusion.inn;
    const label=item.exclusion.inn ? 'ИНН исключён · Вернуть'
      : excluded ? 'Счёт исключён · Вернуть' : 'Исключить…';
    const button=node('button',label,'vitrine-client-relations-cell vitrine-cell-link');
    button.type='button';
    button.id='diadoc-invoice-decision-'+item.id;
    button.setAttribute('aria-haspopup','dialog');
    button.addEventListener('click',()=>openDecision(item,button,excluded));
    if (!item.canAssignCarrier || !carriers.length) return button;
    const assign=node('button','Перенести к перевозчикам','vitrine-client-relations-cell vitrine-cell-link');
    assign.type='button';
    assign.id='diadoc-invoice-assign-'+item.id;
    assign.setAttribute('aria-haspopup','dialog');
    assign.addEventListener('click',()=>openCarrierAssignment(item,assign,carriers));
    const actions=node('span');
    actions.append(assign,' · ',button);
    return actions;
  }
  function openDecision(item,button,restore) {
    const scopes=[];
    if (!restore || item.exclusion.document) scopes.push({value:'document',label:'Только этот счёт'});
    if (item.sellerInn && (!restore || item.exclusion.inn)) {
      scopes.push({value:'inn',label:'Все счета по ИНН '+item.sellerInn});
    }
    decision={item,button,restore,scope:scopes[0].value};
    const updateDescription=()=>{
      const wholeSupplier=decision.scope==='inn';
      const target=wholeSupplier ? 'Все полученные и будущие счета по этому ИНН' : 'Этот счёт';
      const action=restore ? (wholeSupplier ? 'снова попадут' : 'снова попадёт') : (wholeSupplier ? 'не попадут' : 'не попадёт');
      decisionField('description').textContent=`${target} ${action} в обработку автодоставки и терминальных услуг.`;
    };
    const control=window.VitrineSelect.create(scopes,decision.scope,{showLabels:true,floating:true,onSelect:value=>{
      decision.scope=value;
      updateDescription();
    }});
    showDecision(control,restore ? 'Вернуть в обработку' : 'Исключить из обработки',
      'Применить к',restore ? 'Вернуть' : 'Исключить');
    updateDescription();
  }
  function openCarrierAssignment(item,button,carriers) {
    decision={item,button,assign:true,carrierId:''};
    const save=decisionField('save');
    const control=window.VitrineSelect.create([{value:'',label:'Выберите перевозчика'},...carriers],'',{
      searchable:true,showLabels:true,floating:true,onSelect:value=>{
        decision.carrierId=value;
        save.disabled=!value;
      },
    });
    control.field.addEventListener('input',()=>{
      decision.carrierId='';
      save.disabled=true;
    });
    control.field.addEventListener('keydown',event=>{
      if (event.key==='Enter') event.preventDefault();
    });
    showDecision(control,'Перенести к перевозчикам','Перевозчик','Перенести');
    decisionField('description').textContent='Счёт появится во вкладке «Счета перевозчиков».';
    control.field.focus();
  }
  function showDecision(control,title,scopeLabel,saveLabel) {
    const {item,assign,carrierId}=decision;
    control.field.setAttribute('aria-labelledby','diadoc-invoice-decision-scope');
    decisionField('options').replaceChildren(control.element);
    decisionField('scope-label').textContent=scopeLabel;
    decisionField('document').textContent=[item.number || item.title,item.partyName].filter(Boolean).join(' · ');
    decisionDialog.querySelector('h2').textContent=title;
    decisionField('error').hidden=true;
    decisionField('save').textContent=saveLabel;
    decisionField('save').disabled=Boolean(assign && !carrierId);
    decisionDialog.showModal();
    decisionField('cancel').focus();
  }
  decisionField('cancel')?.addEventListener('click',()=>decisionDialog.close());
  decisionDialog?.addEventListener('cancel',event=>{ if (savingDecision) event.preventDefault(); });
  decisionDialog?.addEventListener('close',()=>decision?.button.focus());
  decisionDialog?.querySelector('form')?.addEventListener('submit',async event=>{
    event.preventDefault();
    if (savingDecision || !decision || (decision.assign && !decision.carrierId)) return;
    savingDecision=true;
    const {item,button,restore,scope,assign,carrierId}=decision;
    const payload=assign ? {action:'assign-carrier',document:item.id,carrierId:Number(carrierId),archiveVersion:item.archiveVersion}
      : {document:item.id,scope,inn:item.sellerInn,excluded:!restore};
    const save=decisionField('save');
    const cancel=decisionField('cancel');
    const errorField=decisionField('error');
    save.disabled=true;
    cancel.disabled=true;
    decisionField('options').inert=true;
    errorField.hidden=true;
    try {
      const response=await fetchPage(url(root.dataset.endpoint,{}),{method:'POST',
        headers:{'X-CSRF-Token':csrf,'Content-Type':'application/json'},
        body:JSON.stringify(payload)});
      const data=await response.json();
      if (!response.ok) throw new Error(data.error?.message||'Не удалось сохранить решение.');
      decisionDialog.close();
      window.PlanexNotifications?.show({tone:'success',message:assign ? 'Счёт перенесён к перевозчикам.'
        : restore ? 'Решение отменено.' : 'Решение сохранено.'});
      await load();
      if (!button.isConnected && document.activeElement===document.body) {
        (document.getElementById(button.id) ?? root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]'))?.focus();
      }
    } catch (error) {
      errorField.textContent=error.message;
      errorField.hidden=false;
    } finally {
      savingDecision=false;
      save.disabled=false;
      cancel.disabled=false;
      decisionField('options').inert=false;
      if (decisionDialog.open && document.activeElement===document.body) save.focus();
    }
  });
  function tripReadingCell(item,title) {
    const reading=item.tripReading;
    if (!reading || (reading.state==='pending' && !reading.serviceCount)) return 'Ожидает распознавания';
    if (reading.state==='awaiting_register' && !reading.serviceCount) return 'Ожидает реестра';
    const first=reading.pairs[0];
    const undated=reading.undated?.[0];
    const services=reading.serviceCount ? `${reading.serviceReview==='revoked' ? 'Аннулирован · ' : ''}Услуги (${reading.serviceCount})` : '';
    if (!first && !undated && !services) return 'Нет распознанных данных';
    const estimated=!first && undated && reading.invoiceDateHint;
    const label=first ? date(first.date)+' · '+first.container
      : estimated ? date(estimated)+' · по дате счёта · '+undated : (undated??'');
    const more=reading.pairCount+reading.undatedCount-1;
    const note=first ? (reading.state==='partial' ? ' · частично' : '') : (undated && !estimated ? ' · дата не найдена' : '');
    const text=[label+(more>0 ? ` · ещё ${more}` : '')+note,services].filter(Boolean).join(' · ');
    const result=link(text,local({document:item.id,before:filters.before}));
    result.dataset.diadocInvoiceDocument=item.id;
    result.dataset.diadocInvoiceTrips=item.title||title;
    result.setAttribute('aria-haspopup','dialog');
    if (reading.dateField) result.title=reading.dateField;
    return result;
  }
  function renderList(data,{live=false}={}) {
    if (pendingCount) pendingCount.textContent=` (${data.pendingCount})`;
    if (sentCount && sentCount.textContent!==` (${data.sentCount})`) sentCount.textContent=` (${data.sentCount})`;
    const tbody=root.querySelector('[data-register-list-rows]');
    const rows=data.documents.map((item,index)=>{
      const title=item.number||item.title||'Документ №'+item.id;
      const documentLabel=connectionView && item.hasRegister ? title+' + Реестр' : title;
      const documentKey=item.bucket==='terminals' ? 'id' : 'document';
      const previewUrl=item.workflow ? null : item.previewUrl;
      const documentLink=link(documentLabel,
        previewUrl??(overview ? local({tab:item.bucket,[documentKey]:item.id,hidden:item.hidden ? '1' : null})
          : local({document:item.id,before:filters.before})));
      documentLink.id='carrier-inbox-document-'+item.id;
      if (connectionView) {
        documentLink.dataset.diadocInvoiceDocument=item.id;
        if (overview) documentLink.dataset.diadocInvoiceBucket=item.bucket;
        if (previewUrl) {
          documentLink.target='_blank';
          documentLink.rel='noopener';
          documentLink.setAttribute('aria-label',documentLink.textContent+' — открыть в новой вкладке');
        } else {
          documentLink.setAttribute('aria-haspopup','dialog');
        }
        let archive=item.rawArchive && item.archive && item.archiveVersion
          ? link(item.source==='manual' ? 'Скачать комплект' : 'Скачать комплект Диадока',url(root.dataset.endpoint,{
            tab:item.bucket,[documentKey]:item.id,archive:'1',version:item.archiveVersion}))
          : item.archive ? 'Доступен' : 'Ожидает загрузки';
        if (item.archive && !item.rawArchive) {
          archive=link('Оригиналы',local({document:item.id,before:filters.before}));
          archive.dataset.diadocInvoiceDocument=item.id;
          archive.dataset.diadocInvoiceTrips=item.title||title;
          archive.setAttribute('aria-haspopup','dialog');
        }
        const original=node('span');
        original.append(archive);
        if (item.needsRegister) original.append(' · Нужен реестр');
        const documentType=(item.hasRegister ? 'Счёт + реестр' : item.type)
          +(item.source==='manual' ? ' · Загружен файлом' : '');
        const posted=inboxTab==='carriers' && item.rateState==='posted' && item.workflow?.state==='accepted'
          && item.tripReviewReason!=='revoked';
        const workflow=item.transferBlockedStatus ? {actionableStatus:item.transferBlockedStatus} : item.workflow;
        const cells=[window.VitrineDiadocWorkflowDocument(documentLink,workflow,posted),date(item.date),
          item.partyName,documentType,item.sellerInn,original];
        if (overview) cells.push(item.bucketLabel);
        if (inboxTab==='carriers') {
          cells.push(tripReadingCell(item,title));
          const reason=tripReviewLabels.get(item.tripReviewReason);
          const revocation=['revoked','revoke_pending'].includes(item.workflow?.state)
            ? window.VitrineDiadocWorkflowLabel(item.workflow) : item.tripReviewReason==='revoked' ? reason : '';
          if (item.hubTripCheck || item.hasTripReview || item.newServiceCount || item.rateState==='posted' || reason) {
            const label=item.hubTripCheck?.label ?? (revocation || (item.rateState==='posted' && !item.newServiceCount ? 'Разнесено' : item.newServiceCount
              ? `Услуг ${item.newServiceCount} · рейсов ${item.newTripCount}`
              : reason ?? 'Проверить рейсы'));
            const matched=link(label,
              local({document:item.id,before:filters.before,services:'matched'}));
            matched.dataset.diadocInvoiceDocument=item.id;
            matched.dataset.diadocInvoiceTrips=item.title||title;
            matched.dataset.diadocInvoiceMatched='';
            matched.setAttribute('aria-haspopup','dialog');
            if (!item.hubTripCheck) window.VitrineDiadocMarkRateCheck(matched,item.rateFullyMatched,item.rateState!=='posted' && item.rateDifference);
            cells.push(matched);
          } else cells.push('—');
          if (Object.hasOwn(item,'responsibleManager')) cells.push(item.responsibleManager);
        }
        if (decisionDialog) cells.push(decisionCell(item,data.carrierChoices??[]));
        const entry=row(index,cells);
        const tripCheck=entry.querySelector('[data-diadoc-invoice-matched]');
        if (tripCheck && item.hubTripCheck) window.VitrineDiadocPaintHubTripCheck(tripCheck,item.hubTripCheck);
        return item.transferRevision || item.recallRevision ? window.VitrineDiadocTransferChoice(entry,item) : entry;
      }
      return row(index,[documentLink,date(item.date),item.carrier,item.type,proposals(item.lines),recognition(item)]);
    });
    window.VitrineDisplay.prepareRows(rows);
    tbody.replaceChildren(...rows);
    const empty=root.querySelector('[data-register-list-rows-empty]');
    empty.hidden=rows.length!==0;
    empty.textContent=connectionView ? (inboxTab==='sent' ? 'Переданных счетов нет.'
      : inboxTab==='archive' || filters.hidden==='1' ? 'Скрытых счетов нет.' : 'Счета не найдены.')
      : filters.q ? 'По вашему запросу документы не найдены.' : 'Полученных документов перевозчиков пока нет.';
    if (summaryToggle) summaryToggle.hidden=filters.hidden!=='1' && !data.hasHidden;
    const more=find('more');
    more.hidden=!data.nextBefore;
    if (data.nextBefore) more.querySelector('a').href=local({before:data.nextBefore});
    if (/^#carrier-inbox-document-\d+$/.test(location.hash) && document.activeElement===document.body) {
      const returnTarget=document.getElementById(location.hash.slice(1)) ?? find('search')?.elements.q
        ?? root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]');
      returnTarget?.focus({preventScroll:live});
    }
  }
  function renderDetail(item) {
    const numberTitle=item.number ? 'Документ №'+item.number : '';
    find('title').textContent=(connectionView ? item.title||numberTitle : numberTitle||item.title)||'Входящий документ';
    find('meta').textContent=[connectionView ? item.partyName : item.carrier,item.type,date(item.date),item.source==='manual' ? 'Загружен файлом' : null,
      item.sellerInn ? 'ИНН '+item.sellerInn : null].filter(Boolean).join(' · ');
    const original=find('files');
    original.replaceChildren(...item.files.map(file=>link(connectionView && file.original ? 'Скачать счёт · '+file.name : file.name,
      url(root.dataset.endpoint,{document:item.id,file:file.index,version:item.archiveVersion}))));
    if (connectionView) window.VitrineDiadocAppendRelatedPreviews?.(original,item.previews);
    if (connectionView && item.rawArchive && item.archive && item.archiveVersion) {
      original.append(link(item.source==='manual' ? 'Скачать комплект' : 'Скачать комплект Диадока',url(root.dataset.endpoint,{document:item.id,archive:'1',version:item.archiveVersion})));
    }
    if (connectionView) {
      const reading=item.tripReading;
      const matched=new URLSearchParams(location.search).get('services')==='matched' ? item.matchedServices : null;
      window.VitrineDiadocRenderServices?.(root.querySelector(':scope > [data-diadoc-preview-services]'),
        reading,matched,item.rateComparison,item.workflow);
      if (item.bundleUrl) original.append(link(item.bundleLabel || 'Скачать счёт и реестр',item.bundleUrl));
      window.VitrineDiadocRenderTrips?.(find('trip-reading'),reading);
      original.hidden=!original.childElementCount;
      status(item.archive ? '' : (item.source==='manual' ? 'Загруженные файлы недоступны.' : 'Ожидает загрузки оригинала из Диадока.'));
      return;
    }
    if (item.registerId) original.append(link('Открыть связанную сверку',url(root.dataset.reconciliationPage||root.dataset.page,
      {tab:'invoices',id:item.registerId,q:filters.q,layoutScope:filters.layoutScope})));
    original.hidden=!original.childElementCount;
    find('recognize').hidden=!item.archive;
    find('recognize').textContent=item.analyzed ? 'Повторить распознавание' : 'Распознать документ';
    status(recognition(item));
    const lines=find('lines');
    lines.replaceChildren(...item.lines.map((line,index)=>{
      const candidates=line.trips.filter(trip=>!filters.fromTrip || trip.date>=cutoff);
      const state=line.unique && candidates.length ? 'Предложение' : candidates.length ? 'Проверьте вручную' :
        line.trips.length ? 'Рейс до 09.12.2026' : 'Рейс не найден';
      return row(index,[line.container,date(line.date),proposals([{trips:candidates}]),state],true);
    }));
  }
  async function load(recognize=false,renderLive=null) {
    if (loading) return;
    loading=true;
    const trigger=find('recognize');
    trigger?.setAttribute('aria-disabled','true');
    if (!renderLive) root.setAttribute('aria-busy','true');
    if (!connectionView) status(recognize ? 'Распознаём оригинал…' : 'Загружаем документы…');
    const options=recognize ? {method:'POST',headers:{'X-CSRF-Token':csrf,'Content-Type':'application/json'},
      body:JSON.stringify({document:Number(filters.document)})} : {};
    try {
      const query=connectionView && filters.document && inboxTab==='carriers' ? {...filters,comparison:'1'} : filters;
      const response=await fetchPage(url(root.dataset.endpoint,query),renderLive ? {cache:'no-store'} : options);
      const data=await response.json();
      if (!response.ok) throw new Error(data.error?.message||'Не удалось открыть входящие документы.');
      if (renderLive) return renderLive(()=>{renderList(data,{live:true});status('');});
      if (data.document) {
        renderDetail(data.document);
        if (!recognize && document.activeElement===document.body) find('title').focus();
      } else {renderList(data);status('');}
    } catch (error) {if (!renderLive) status(error.message);}
    finally {
      loading=false;
      root.removeAttribute('aria-busy');
      trigger?.removeAttribute('aria-disabled');
    }
  }
  scope?.on(document,'diadoc-inbox-refresh',event=>{event.detail.result=load(false,event.detail.render);});
  root.addEventListener('diadoc-approval-changed',event=>{event.detail.result=load();});
  find('recognize')?.addEventListener('click',()=>load(true));
  root.addEventListener('diadoc-summary-changed',async ()=>{
    await load();
    (root.querySelector('[data-diadoc-invoice-matched]')??root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]'))?.focus();
  });
  find('cutoff')?.addEventListener('click',event=>{
    const field=find('search')?.elements.q;
    if (!field) return;
    const target=new URL(event.currentTarget.href,location.href);
    if (field.value.trim()) target.searchParams.set('q',field.value.trim()); else target.searchParams.delete('q');
    event.currentTarget.href=target.href;
  });
  if (connectionView && find('title') && !/^[1-9]\d*$/.test(filters.document||'')) {
    status('Входящий счёт не найден.');
    return;
  }
  load();
});
