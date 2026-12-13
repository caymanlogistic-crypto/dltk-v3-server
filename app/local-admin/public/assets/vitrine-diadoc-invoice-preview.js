'use strict';
window.VitrineDiadocRenderServices=(services,reading)=>{
  if (!services) return;
  services.hidden=true;
  if (!reading) return;
  const currency=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
  const rows=reading.services??[];
  if (!rows.length && reading.state!=='review' && !reading.serviceReview) return;
  const list=services.querySelector('[data-diadoc-preview-service-list]');
  const note=services.querySelector('[data-diadoc-preview-service-note]');
  note.textContent=[reading.serviceReview==='revoked' ? 'Счёт аннулирован' : '',
    Number.isFinite(reading.serviceInvoiceTotal) ? `Итого по счёту ${currency.format(reading.serviceInvoiceTotal/100)}` : '',
    reading.serviceReviewNote].filter(Boolean).join(' · ');
  note.hidden=!note.textContent;
  const mapping={transport:'Y Расход · CW/CX Счёт перевозчика',
    idle:'DL/DM Полученный счёт за простой',overweight:'DL/DM Доплата по сверке'};
  const rates=(reading.carrierRates??[]).map(rate=>{
    const item=document.createElement('li');
    const amount=document.createElement('strong');
    amount.textContent='Ставка с выездом за МКАД '+currency.format(rate.amountMinor/100);
    const date=rate.date?.split('-').reverse().join('.')||'Дата перевозки не указана';
    item.append(amount, ' · '+[rate.container,date,
      currency.format(rate.baseMinor/100)+' + '+currency.format(rate.extraMinor/100),mapping.transport].join(' · '));
    return item;
  });
  list.replaceChildren(...rates,...rows.map(service=>{
    const item=document.createElement('li');
    const start=service.date?.split('-').reverse().join('.');
    const end=service.dateTo && service.dateTo!==service.date ? service.dateTo.split('-').reverse().join('.') : '';
    const fields=service.fieldLabel ? `${service.fields.join(' / ')} ${service.fieldLabel}`
      : (mapping[service.type]??service.fields?.join(' / '));
    item.textContent=[service.label,service.container,[start,end].filter(Boolean).join('–'),
      Number.isFinite(service.amountMinor) ? currency.format(service.amountMinor/100) : 'Сумма требует проверки',fields,
      service.note||(!fields && reading.serviceReview!=='revoked' ? 'Поле требует проверки' : '')].filter(Boolean).join(' · ');
    return item;
  }));
  if (!rows.length) {
    const item=document.createElement('li');
    item.textContent='Разбивка услуг требует проверки по оригиналу';
    list.append(item);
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
  const title=dialog.querySelector('#diadoc-invoice-selector-title');
  const close=dialog.querySelector('.modal-close');
  const request=scope?.request ?? window.fetch.bind(window);
  const on=scope?.on ?? ((target,type,listener)=>target.addEventListener(type,listener));
  let opener, pending;

  function url(parameters={}) {
    const target=new URL(root.dataset.endpoint,location.href);
    target.searchParams.set(dialog.dataset.detailKey,opener.dataset.diadocInvoiceDocument);
    for (const [key,value] of Object.entries(parameters)) target.searchParams.set(key,value);
    return target;
  }

  function renderTrips(reading) {
    if (!trips || !(reading?.pairs?.length || reading?.undated?.length)) return;
    const heading=trips.querySelector('[data-diadoc-preview-trips-heading]');
    const source=reading.source==='register' ? 'из реестра' : 'из счёта';
    const status=reading.state==='partial' ? ' · частично' : '';
    heading.textContent='Даты и контейнеры '+source+status+(reading.dateField ? ` (${reading.dateField})` : '');
    const rows=reading.pairs.map(pair=>{
      const li=document.createElement('li');
      li.textContent=pair.date.split('-').reverse().join('.')+' · '+pair.container;
      return li;
    });
    for (const container of reading.undated??[]) {
      const li=document.createElement('li');
      li.textContent='Дата не найдена · '+container;
      rows.push(li);
    }
    trips.querySelector('[data-diadoc-preview-trips-list]').replaceChildren(...rows);
    trips.hidden=false;
  }

  async function load() {
    pending?.abort();
    const controller=new AbortController();
    pending=controller;
    status.textContent='Загружаем документы…';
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
    try {
      const response=await request(url(),{signal:controller.signal});
      const data=await response.json().catch(()=>null);
      if (controller.signal.aborted || !dialog.open) return;
      if (!response.ok || !data) {
        throw new Error(data?.error?.message || 'Не удалось открыть список документов.');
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
        files.append(row);
      }
      files.hidden=!files.children.length;
      renderTrips(item.tripReading);
      window.VitrineDiadocRenderServices(services,item.serviceReading??item.tripReading);
      status.textContent=item.needsRegister ? 'Нужен реестр.' : (files.hidden
        ? (item.archive ? 'В комплекте нет документов для предварительного просмотра.' : 'Оригинал ещё загружается из Диадока.')
        : '');
      if (item.bundleUrl) {
        bundle.href=item.bundleUrl;
        bundle.hidden=false;
        footer.hidden=false;
      }
      if (item.archive && item.archiveVersion) {
        archive.hidden=false;
        archive.textContent=item.bundleUrl ? 'Архив сообщения Диадока' : 'Скачать комплект Диадока';
        archive.href=url({archive:'1',version:item.archiveVersion});
        footer.hidden=false;
      }
    } catch (error) {
      if (controller.signal.aborted || !dialog.open) return;
      status.textContent=error instanceof TypeError ? 'Не удалось открыть список документов.' : error.message;
      retry.hidden=false;
    }
  }

  on(root,'click',event=>{
    const trigger=event.target.closest('a[data-diadoc-invoice-document]');
    if (!trigger || trigger.target==='_blank' || event.defaultPrevented || event.button!==0
        || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    opener=trigger;
    title.textContent=trigger.dataset.diadocInvoiceTrips??trigger.textContent.trim();
    dialog.showModal();
    close.focus();
    void load();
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
