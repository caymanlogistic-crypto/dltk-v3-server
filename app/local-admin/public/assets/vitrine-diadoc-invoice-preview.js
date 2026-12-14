'use strict';
const diadocDisplayDate=value=>value?.split('-').reverse().join('.');
const diadocDateHintLabel=reading=>'По дате счёта'+(reading.invoiceDateToleranceDays ? ` (±${reading.invoiceDateToleranceDays} дней)` : '');
const diadocTripLabel=result=>({
  found:result?.row ? `№${result.row}` : '',
  old_period:'До 09.12.2026',date_review:'Проверить дату',date_missing:'Нет даты',
  container_missing:'Нет контейнера',ambiguous:'Несколько рейсов',not_found:'Не найден',
}[result?.state]??'');

function diadocPreviewRow(values,amountColumn=-1) {
  const row=document.createElement('tr');
  for (const [index,value] of values.entries()) {
    const cell=document.createElement('td');
    if ([amountColumn].flat().includes(index)) cell.className='registry-ui-number';
    cell.append(value instanceof Node ? value : value || '—');
    row.append(cell);
  }
  return row;
}

function diadocRateButton(item,title) {
  const action=document.createElement('button');
  action.type='button';
  action.className='vitrine-cell-link vitrine-diadoc-rate-action';
  action.dataset.diadocInvoiceDocument=item.id;
  action.dataset.diadocInvoiceTrips=title;
  action.dataset.diadocInvoiceRates='';
  action.setAttribute('aria-haspopup','dialog');
  setDiadocRateState(action,item.rateState,item.rateDifference);
  return action;
}

function setDiadocRateState(action,state,different=false) {
  action.dataset.rateState=state;
  action.toggleAttribute('data-rate-difference',different && state!=='posted');
  action.textContent=state==='posted' ? 'Разнесено' : 'Подробнее';
  const status={matched:'Суммы совпадают',different:'Суммы расходятся',review:'Требуется сверка',posted:'Разнесено'};
  action.setAttribute('aria-label',action.textContent+' · '+action.dataset.diadocInvoiceTrips+' · '+status[state]);
}

window.VitrineDiadocRateButton=diadocRateButton;

window.VitrineDiadocRenderTrips=(section,reading)=>{
  if (!section) return;
  section.hidden=true;
  if (!(reading?.pairs?.length || reading?.undated?.length)) return;
  const heading=section.querySelector('h3');
  heading.textContent='Даты и контейнеры';
  const source=reading.source==='register' ? 'Реестр' : 'Счёт';
  const services=reading.services??[];
  const rows=reading.pairs.flatMap((pair,index)=>services.some(item=>item.container===pair.container && item.date===pair.date)
    ? [] : [diadocPreviewRow([pair.container,diadocDisplayDate(pair.date),reading.dateField ? source+' · '+reading.dateField : source,
      diadocTripLabel(reading.pairResults?.[index])])]);
  for (const container of reading.undated??[]) {
    if (services.some(item=>item.container===container)) continue;
    rows.push(diadocPreviewRow([container,diadocDisplayDate(reading.invoiceDateHint),
      reading.invoiceDateHint ? diadocDateHintLabel(reading) : 'Дата не найдена',diadocTripLabel(reading.undatedResults?.[container])]));
  }
  if (!rows.length) return;
  section.querySelector('[data-diadoc-preview-trips-list]').replaceChildren(...rows);
  section.hidden=false;
};

window.VitrineDiadocRenderServices=(services,reading,matched=null)=>{
  if (!services) return;
  services.hidden=true;
  if (!reading) return;
  const currency=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
  const rows=(reading.services??[]).filter((_,index)=>matched===null || matched.rows?.services?.includes(index));
  const rateRows=(reading.carrierRates??[]).filter((_,index)=>matched===null || matched.rows?.carrierRates?.includes(index));
  if (matched===null && !rows.length && !rateRows.length && reading.state!=='review' && !reading.serviceReview) return;
  const heading=services.querySelector('h3');
  heading.dataset.originalTitle??=heading.textContent;
  heading.textContent=matched===null ? heading.dataset.originalTitle : 'Услуги по рейсам новой базы';
  services.querySelector('[data-diadoc-preview-service-container]').textContent=rows.some(row=>row.transportReference)
    ? 'Контейнер / ТРН' : 'Контейнер';
  const list=services.querySelector('[data-diadoc-preview-service-list]');
  const note=services.querySelector('[data-diadoc-preview-service-note]');
  const showTotal=matched===null && Number.isFinite(reading.serviceInvoiceTotal) &&
    !(rows.length===1 && rows[0].amountMinor===reading.serviceInvoiceTotal);
  note.textContent=[reading.serviceReview==='revoked' ? 'Счёт аннулирован' : '',
    showTotal ? `Итого по счёту ${currency.format(reading.serviceInvoiceTotal/100)}` : ''].filter(Boolean).join(' · ');
  note.hidden=!note.textContent;
  const mapping={transport:'Y Расход · CW/CX Счёт перевозчика',
    idle:'DL/DM Полученный счёт за простой',overweight:'DL/DM Доплата по сверке'};
  const dateOf=(start,end)=>{
    if (start) return [diadocDisplayDate(start),end && end!==start ? diadocDisplayDate(end) : ''].filter(Boolean).join('–');
    if (!reading.invoiceDateHint) return '';
    const estimate=document.createElement('span');
    const source=document.createElement('small');
    source.className='registry-ui-secondary';
    source.textContent=diadocDateHintLabel(reading);
    estimate.append(diadocDisplayDate(reading.invoiceDateHint),document.createElement('br'),source);
    return estimate;
  };
  const rates=rateRows.map(rate=>diadocPreviewRow(['Ставка с выездом за МКАД',rate.container,dateOf(rate.date),
    currency.format(rate.amountMinor/100),mapping.transport,diadocTripLabel(rate.tripResult),
    currency.format(rate.baseMinor/100)+' + '+currency.format(rate.extraMinor/100)],3));
  list.replaceChildren(...rates,...rows.map(service=>{
    const fields=service.fieldLabel ? `${service.fields.join(' / ')} ${service.fieldLabel}`
      : (mapping[service.type]??service.fields?.join(' / '));
    const difference=/^доплат[аы] без денежной разбивки$/iu.test(service.label);
    const sharedAmount=/общая сумма[^.]*контейнер|сумм по каждому контейнеру/iu.test(service.label+' '+(service.note??''));
    const check=reading.serviceReview==='revoked' ? 'Аннулирован' : service.amountMinor===0 ? 'Распознано'
      : service.type==='part_of_carrier_rate' ? 'В общей ставке' : difference ? 'Причина не указана'
      : sharedAmount ? 'Нет сумм по контейнерам'
      : !Number.isFinite(service.amountMinor) ? 'Нет суммы' : !fields ? 'Поле не найдено' : 'Распознано';
    const tripReference=service.container || (service.transportReference ? 'ТРН '+service.transportReference : '');
    return diadocPreviewRow([difference ? 'Разница по рейсу' : service.label,tripReference,
      service.dateConflict ? 'Даты расходятся' : dateOf(service.date,service.dateTo),
      Number.isFinite(service.amountMinor) ? currency.format(service.amountMinor/100) : '',fields,diadocTripLabel(service.tripResult),check],3);
  }));
  if (!rows.length && !rates.length) {
    const empty=diadocPreviewRow([matched===null ? 'Услуги не распознаны' : 'Нет услуг по рейсам новой базы']);
    empty.firstElementChild.colSpan=7;
    list.append(empty);
  }
  services.hidden=false;
};

(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const dialog=document.querySelector('[data-diadoc-invoice-selector]');
  if (!dialog) return;
  const root=dialog.closest('.vitrine-grid-region');
  const files=dialog.querySelector('[data-diadoc-preview-files]');
  const status=dialog.querySelector('[data-diadoc-preview-status]');
  const retry=dialog.querySelector('[data-diadoc-preview-retry]');
  const trips=dialog.querySelector('[data-diadoc-preview-trips]');
  const services=dialog.querySelector('[data-diadoc-preview-services]');
  const footer=dialog.querySelector('[data-diadoc-preview-footer]');
  const archive=dialog.querySelector('[data-diadoc-preview-archive]');
  const bundle=dialog.querySelector('[data-diadoc-preview-bundle]');
  const ratePreview=dialog.querySelector('[data-diadoc-rate-preview]');
  const rateFooter=dialog.querySelector('[data-diadoc-rate-footer]');
  const ratePost=dialog.querySelector('[data-diadoc-rate-post]');
  const rateError=dialog.querySelector('[data-diadoc-rate-error]');
  const title=dialog.querySelector('#diadoc-invoice-selector-title');
  const close=dialog.querySelector('.modal-close');
  const request=scope?.request ?? window.fetch.bind(window);
  const on=scope?.on ?? ((target,type,listener)=>target.addEventListener(type,listener));
  let opener, pending, comparison, posting=false;

  function url(parameters={}) {
    const target=new URL(root.dataset.endpoint,location.href);
    target.searchParams.set(dialog.dataset.detailKey,opener.dataset.diadocInvoiceDocument);
    for (const [key,value] of Object.entries(parameters)) target.searchParams.set(key,value);
    return target;
  }

  function showRates(value) {
    comparison=value;
    setDiadocRateState(opener,value.state,value.hasDifference);
    const format=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
    const money=amount=>Number.isInteger(amount) ? format.format(amount/100) : '—';
    const lines=value.lines.map(line=>{
      const service=document.createElement('span');
      service.append(line.service);
      if (line.trip || line.issue) {
        const detail=document.createElement('small');
        detail.className='registry-ui-secondary';
        detail.textContent=[line.trip ? `Рейс №${line.trip}` : '',line.issue].filter(Boolean).join(' · ');
        service.append(document.createElement('br'),detail);
      }
      const row=diadocPreviewRow([value.supplier,service,money(line.incomingMinor),money(line.baseMinor),money(line.differenceMinor)],[2,3,4]);
      if (line.differenceMinor) row.lastElementChild.classList.add('registry-ui-error');
      return row;
    });
    const body=ratePreview.querySelector('[data-diadoc-rate-rows]');
    body.replaceChildren(...lines);
    const message=ratePreview.querySelector('[data-diadoc-rate-message]');
    message.textContent=value.messages.join(' ') || (value.state==='different' && !value.canPost
      ? 'Расхождение может принять только старший.' : value.state==='posted' ? 'Разнесено · '+value.actor : '');
    message.hidden=!message.textContent;
    body.closest('.table-scroll').hidden=!lines.length;
    ratePreview.hidden=false;
    rateFooter.hidden=!value.canPost;
    ratePost.className=value.state==='different' ? 'btn btn-danger' : 'btn btn-primary';
    status.textContent='';
  }

  async function load() {
    pending?.abort();
    const controller=new AbortController();
    pending=controller;
    const rates=opener.hasAttribute('data-diadoc-invoice-rates');
    status.textContent=rates ? '' : 'Загружаем документы…';
    retry.hidden=true;
    footer.hidden=true;
    archive.hidden=true;
    archive.removeAttribute('href');
    bundle.hidden=true;
    bundle.removeAttribute('href');
    files.replaceChildren();
    files.hidden=true;
    if (trips) trips.hidden=true;
    if (services) services.hidden=true;
    if (ratePreview) ratePreview.hidden=true;
    rateFooter.hidden=true;
    comparison=null;
    try {
      const response=await request(url(rates ? {rates:'1'} : {}),{signal:controller.signal});
      const data=await response.json().catch(()=>null);
      if (controller.signal.aborted || !dialog.open) return;
      if (!response.ok || !data) {
        throw new Error(data?.error?.message || (rates ? 'Не удалось открыть сверку.' : 'Не удалось открыть список документов.'));
      }
      if (rates) {
        showRates(data.comparison);
        return;
      }
      const item=data.document??data;
      for (const file of item.previews??[]) {
        const row=document.createElement('li');
        const preview=document.createElement('a');
        preview.textContent=file.format ? file.name+' · '+file.format : file.name;
        preview.href=file.previewUrl??url({preview:file.index,version:item.archiveVersion});
        preview.target='_blank';
        preview.rel='noopener';
        preview.className='vitrine-cell-link';
        preview.setAttribute('aria-label',preview.textContent+' — открыть в новой вкладке');
        row.append(preview);
        if (!item.rawArchive && Number.isInteger(file.index)) {
          const download=document.createElement('a');
          download.className='vitrine-cell-link';
          download.textContent='Скачать';
          download.setAttribute('aria-label','Скачать '+file.name);
          download.href=url({file:file.index,version:item.archiveVersion});
          row.append(' · ',download);
        }
        files.append(row);
      }
      files.hidden=!files.children.length;
      const matched=opener.hasAttribute('data-diadoc-invoice-matched') ? item.matchedServices : null;
      if (!matched) window.VitrineDiadocRenderTrips(trips,item.tripReading);
      window.VitrineDiadocRenderServices(services,item.serviceReading??item.tripReading,matched);
      status.textContent=item.needsRegister ? 'Нужен реестр.' : (files.hidden
        ? (item.archive ? 'В комплекте нет документов для предварительного просмотра.' : 'Оригинал ещё загружается из Диадока.')
        : '');
      if (item.bundleUrl) {
        bundle.href=item.bundleUrl;
        bundle.hidden=false;
        footer.hidden=false;
      }
      if (item.rawArchive && item.archive && item.archiveVersion) {
        archive.hidden=false;
        archive.textContent=item.bundleUrl ? 'Архив сообщения Диадока' : 'Скачать комплект Диадока';
        archive.href=url({archive:'1',version:item.archiveVersion});
        footer.hidden=false;
      }
    } catch (error) {
      if (controller.signal.aborted || !dialog.open) return;
      status.textContent=error instanceof TypeError
        ? (rates ? 'Не удалось открыть сверку.' : 'Не удалось открыть список документов.') : error.message;
      retry.hidden=false;
    }
  }

  on(root,'click',event=>{
    const trigger=event.target.closest('[data-diadoc-invoice-document]');
    if (!trigger || trigger.target==='_blank' || event.defaultPrevented || event.button!==0
        || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    opener=trigger;
    const name=trigger.dataset.diadocInvoiceTrips??trigger.textContent.trim();
    title.textContent=trigger.hasAttribute('data-diadoc-invoice-rates') ? 'Разнесение ставок · '+name : name;
    if (rateError) rateError.hidden=true;
    dialog.showModal();
    close.focus();
    void load();
  });
  if (ratePost) on(ratePost,'click',async ()=>{
    if (posting || !comparison?.canPost) return;
    posting=true;
    rateError.hidden=true;
    ratePost.disabled=true;
    close.disabled=true;
    try {
      const response=await request(url(),{method:'POST',headers:{'Content-Type':'application/json',
        'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},
        body:JSON.stringify({action:'post-rates',document:Number(opener.dataset.diadocInvoiceDocument),revision:comparison.revision})});
      const data=await response.json();
      if (!response.ok || data.state!=='posted') {
        if (response.status===409) await load();
        throw new Error(data.error?.message || 'Не удалось разнести счёт.');
      }
      setDiadocRateState(opener,'posted');
      dialog.close();
      window.PlanexNotifications?.show({tone:'success',message:'Счёт разнесён.'});
    } catch (error) {
      rateError.textContent=error instanceof TypeError || error instanceof SyntaxError ? 'Не удалось разнести счёт.' : error.message;
      rateError.hidden=false;
      ratePreview.hidden=false;
    } finally {
      posting=false;
      close.disabled=false;
      ratePost.disabled=false;
      if (dialog.open && document.activeElement===document.body) (rateFooter.hidden ? close : ratePost).focus();
    }
  });
  on(dialog,'cancel',event=>{
    if (posting) event.preventDefault();
  });
  on(retry,'click',()=>{
    close.focus();
    void load();
  });
  on(dialog,'close',()=>{
    if (dialog.open) return;
    pending?.abort();
    const target=opener?.isConnected ? opener : root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]');
    target?.focus();
  });
  scope?.cleanup(()=>pending?.abort());
});
