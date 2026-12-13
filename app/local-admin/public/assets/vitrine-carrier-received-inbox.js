'use strict';
(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const root=document.querySelector('[data-carrier-received-inbox]');
  if (!root) return;
  const find=name=>root.querySelector('[data-carrier-inbox-'+name+']');
  const page=new URL(location.href);
  const filters=Object.fromEntries(['q','before','document','fromTrip','layoutScope'].map(key=>[key,page.searchParams.get(key)]));
  const inboxTab=root.dataset.inboxTab||'incoming';
  const connectionView=inboxTab!=='incoming';
  if (connectionView) filters.fromTrip=null;
  const fetchPage=scope?.request ?? window.fetch.bind(window);
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const cutoff='2026-12-09';
  const date=value=>value?.split('-').reverse().join('.')||'—';
  const message=find('message');
  let loading=false;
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
  function local(params) { return url(root.dataset.page,{tab:inboxTab,q:filters.q,fromTrip:filters.fromTrip,layoutScope:filters.layoutScope,...params}); }
  function row(index,values,detail=false) {
    const tr=node('tr');
    tr.dataset.vitrineRow='';
    const header=node('th',String(index+1),'vitrine-row-number');
    header.scope='row';
    tr.append(header);
    for (const [column,value] of values.entries()) {
      const cell=node('td');
      if (!detail) cell.dataset.column=String.fromCharCode(65+column);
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
  function renderList(data) {
    const tbody=root.querySelector('[data-register-list-rows]');
    const rows=data.documents.map((item,index)=>{
      const documentLink=link(item.number||item.title||'Документ №'+item.id,
        item.previewUrl??local({document:item.id,before:filters.before}));
      documentLink.id='carrier-inbox-document-'+item.id;
      if (connectionView) {
        documentLink.dataset.diadocInvoiceDocument=item.id;
        if (item.previewUrl) {
          documentLink.target='_blank';
          documentLink.rel='noopener';
          documentLink.setAttribute('aria-label',documentLink.textContent+' — открыть в новой вкладке');
        } else {
          documentLink.setAttribute('aria-haspopup','dialog');
        }
        const archive=item.archive && item.archiveVersion
          ? link('Скачать комплект Диадока',url(root.dataset.endpoint,{document:item.id,archive:'1',version:item.archiveVersion}))
          : item.archive ? 'Доступен' : 'Ожидает загрузки';
        return row(index,[documentLink,date(item.date),item.partyName,item.type,item.sellerInn,archive]);
      }
      return row(index,[documentLink,date(item.date),item.carrier,item.type,proposals(item.lines),recognition(item)]);
    });
    window.VitrineDisplay.prepareRows(rows);
    tbody.replaceChildren(...rows);
    const empty=root.querySelector('[data-register-list-rows-empty]');
    empty.hidden=rows.length!==0;
    empty.textContent=connectionView ? 'Счета не найдены.'
      : filters.q ? 'По вашему запросу документы не найдены.' : 'Полученных документов перевозчиков пока нет.';
    const more=find('more');
    more.hidden=!data.nextBefore;
    if (data.nextBefore) more.querySelector('a').href=local({before:data.nextBefore});
    if (/^#carrier-inbox-document-\d+$/.test(location.hash) && document.activeElement===document.body) {
      const returnTarget=document.getElementById(location.hash.slice(1)) ?? find('search')?.elements.q
        ?? root.querySelector('.vitrine-diadoc-toolbar [aria-current="page"]');
      returnTarget?.focus();
    }
  }
  function renderDetail(item) {
    find('title').textContent=item.number ? 'Документ №'+item.number : item.title||'Входящий документ';
    find('meta').textContent=[connectionView ? item.partyName : item.carrier,item.type,date(item.date),
      item.sellerInn ? 'ИНН '+item.sellerInn : null].filter(Boolean).join(' · ');
    const original=find('files');
    original.replaceChildren(...item.files.map(file=>link(connectionView && file.original ? 'Скачать счёт · '+file.name : file.name,
      url(root.dataset.endpoint,{document:item.id,file:file.index,version:item.archiveVersion}))));
    if (connectionView && item.archive && item.archiveVersion) {
      original.append(link('Скачать комплект Диадока',url(root.dataset.endpoint,{document:item.id,archive:'1',version:item.archiveVersion})));
    }
    if (connectionView) {
      original.hidden=!original.childElementCount;
      status(item.archive ? '' : 'Ожидает загрузки оригинала из Диадока.');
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
  async function load(recognize=false) {
    if (loading) return;
    loading=true;
    const trigger=find('recognize');
    trigger?.setAttribute('aria-disabled','true');
    status(recognize ? 'Распознаём оригинал…' : 'Загружаем документы…');
    const options=recognize ? {method:'POST',headers:{'X-CSRF-Token':csrf,'Content-Type':'application/json'},
      body:JSON.stringify({document:Number(filters.document)})} : {};
    try {
      const response=await fetchPage(url(root.dataset.endpoint,filters),options);
      const data=await response.json();
      if (!response.ok) throw new Error(data.error?.message||'Не удалось открыть входящие документы.');
      if (data.document) {
        renderDetail(data.document);
        if (!recognize && document.activeElement===document.body) find('title').focus();
      } else {renderList(data);status('');}
    } catch (error) {status(error.message);}
    finally {
      loading=false;
      trigger?.removeAttribute('aria-disabled');
    }
  }
  find('recognize')?.addEventListener('click',()=>load(true));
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
