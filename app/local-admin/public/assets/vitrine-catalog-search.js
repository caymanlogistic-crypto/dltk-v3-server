'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const setTimeout = scope?.delay ?? window.setTimeout.bind(window);
  const clearTimeout = scope?.clearDelay ?? window.clearTimeout.bind(window);
  const fetch = scope?.request ?? window.fetch.bind(window);
  const form = document.querySelector('form.vitrine-catalog-search:not([data-terminal-invoice-search],[data-trip-billing-filter])');
  const grid = window.VitrineRows;
  const filterDirectory=grid?.filterDirectory?.bind(grid) ?? window.VitrineCarrierRegisterSearch;
  const field = form?.elements.q;
  let timer;
  const invoiceFilter = document.querySelector('[data-incoming-invoice-filter]');
  if (invoiceFilter) {
    const initial = invoiceFilter.dataset.incomingInvoiceFilter;
    const options = [
      {value:'all',label:'Показать все'},
      {value:'mine',label:invoiceFilter.dataset.incomingInvoiceMineLabel},
      {value:'different',label:'Только счета с расхождениями'},
    ];
    const selector = window.VitrineSelect.create(options,initial,{showLabels:true,floating:true});
    selector.field.setAttribute('aria-label','Отбор входящих счетов');
    invoiceFilter.append(selector.element);
    selector.field.addEventListener('change',()=>{
      const mode=selector.resolveValue();
      if (mode===initial || !options.some(option=>option.value===mode)) return;
      clearTimeout(timer);
      const url=new URL(location.href);
      if (mode==='all') url.searchParams.delete('filter');
      else url.searchParams.set('filter',mode);
      url.searchParams.delete('before');
      url.searchParams.delete('from');
      if (field) {
        const query=field.value.trim();
        if (query) url.searchParams.set('q',query); else url.searchParams.delete('q');
      }
      location.assign(url);
    });
  }
  const visibility = document.querySelector('[data-directory-visibility]');
  if (visibility) {
    const modes = new Map([['Активные',''],['Архив','1']]);
    if (visibility.dataset.allLabel) modes.set(visibility.dataset.allLabel,'all');
    const initial = [...modes].find(([,mode])=>mode===visibility.dataset.directoryVisibility)?.[0] ?? 'Активные';
    const selector = window.VitrineSelect.create([...modes.keys()].map(label=>({value:label,label})),initial);
    selector.field.setAttribute('aria-label',visibility.dataset.filterLabel);
    visibility.append(selector.element);
    selector.field.addEventListener('change',()=>{
      const current = selector.resolveValue();
      if (current===initial) return;
      if (window.VitrineGrid.editing() || document.querySelector('dialog[open]')) {
        selector.field.value = initial;
        window.PlanexNotifications.show({tone:'info',message:'Завершите редактирование перед сменой фильтра.'});
        return;
      }
      clearTimeout(timer);
      const url = new URL(location.href);
      const mode = modes.get(current);
      if (mode) url.searchParams.set('archive',mode); else url.searchParams.delete('archive');
      if (field) {
        const query = field.value.trim();
        if (query) url.searchParams.set('q',query); else url.searchParams.delete('q');
      }
      if (document.querySelector('[data-vitrine-tab-embedded="analytics"]')) location.replace(url);
      else location.assign(url);
    });
  }
  const partyFilter = document.querySelector('[data-party-role]');
  if (partyFilter) {
    const modes = new Map([['Все роли',''], ...Object.entries(JSON.parse(partyFilter.dataset.partyRoles)).map(([key,label])=>[label,key])]);
    const initial = [...modes].find(([,key])=>key===partyFilter.dataset.partyRole)?.[0] ?? 'Все роли';
    const selector = window.VitrineSelect.create([...modes.keys()].map(label=>({value:label,label})),initial);
    selector.field.setAttribute('aria-label','Фильтр по роли контрагента');
    partyFilter.append(selector.element);
    selector.field.addEventListener('change',()=>{
      const mode = modes.get(selector.resolveValue());
      if (mode===undefined || mode===partyFilter.dataset.partyRole) return;
      if (window.VitrineGrid.editing() || document.querySelector('dialog[open]')) {
        selector.field.value=initial;
        window.PlanexNotifications.show({tone:'info',message:'Завершите редактирование перед сменой фильтра.'});
        return;
      }
      clearTimeout(timer);
      const url = new URL(location.href);
      if (mode) url.searchParams.set('partyRole',mode); else url.searchParams.delete('partyRole');
      const query=field.value.trim();
      if (query) url.searchParams.set('q',query); else url.searchParams.delete('q');
      location.assign(url);
    });
  }
  if (!field || !filterDirectory) return;
  const pickupFilter = form.querySelector('[data-terminal-pickup-filter]');
  if (pickupFilter) {
    const options = [{value:'all',label:'Показать все'},{value:'depot',label:'Показать (Д)'}];
    const selector = window.VitrineSelect.create(options,pickupFilter.dataset.terminalPickupFilter,{showLabels:true});
    const sync = () => {
      selector.field.value=options.find(option=>option.value===pickupFilter.dataset.terminalPickupFilter)?.label ?? '';
    };
    selector.field.setAttribute('aria-label','Показ рейсов по постановке');
    pickupFilter.append(selector.element);
    pickupFilter.addEventListener('vitrine:terminal-pickup-filter-changed',sync);
    selector.field.addEventListener('change',async()=>{
      const mode=selector.resolveValue();
      if (mode===pickupFilter.dataset.terminalPickupFilter) return;
      if (window.VitrineGrid.editing() || document.querySelector('dialog[open]')) {
        sync();
        window.PlanexNotifications.show({tone:'info',message:'Завершите редактирование перед сменой фильтра.'});
        return;
      }
      clearTimeout(timer);
      selector.field.setAttribute('aria-busy','true');
      let savedMode=false;
      try {
        const csrf=document.querySelector('meta[name=csrf-token]')?.content ?? '';
        const response=await fetch(window.VitrineGridScope.url('/api/workspace/preferences'),{
          method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
          body:JSON.stringify({changes:{terminalPickupFilter:mode}})
        });
        const saved=await response.json();
        if (!response.ok || saved.terminalPickupFilter!==mode) {
          throw new Error(saved.error?.message || 'Не удалось сохранить фильтр.');
        }
        savedMode=true;
        await grid.filterDirectory(field.value.trim(),{force:true});
      } catch (error) {
        if (!scope?.inactive) window.PlanexNotifications.show({tone:'danger',message:savedMode
          ? 'Режим сохранён. Обновите страницу, чтобы увидеть список.'
          : error.message || 'Не удалось сохранить фильтр.'});
      } finally {
        selector.field.removeAttribute('aria-busy');
        sync();
      }
    });
    for (const type of ['click','keydown']) {
      selector.field.addEventListener(type,event=>{
        if (selector.field.hasAttribute('aria-busy') && event.key!=='Tab') {
          event.preventDefault();
          event.stopImmediatePropagation();
        }
      },true);
    }
  }
  const progress=form.querySelector('[data-vitrine-search-progress]');
  let updateSequence=0;
  async function update() {
    clearTimeout(timer);
    const sequence=++updateSequence;
    let showProgress;
    try {
      const request=filterDirectory(field.value.trim());
      if (progress && request) {
        field.setAttribute('aria-busy','true');
        showProgress=setTimeout(()=>{if(sequence===updateSequence)progress.hidden=false;},120);
      }
      await request;
    } catch (error) {
      if (!scope?.inactive && sequence===updateSequence) {
        window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось выполнить поиск.'});
      }
    } finally {
      clearTimeout(showProgress);
      if (progress && sequence===updateSequence) {
        progress.hidden=true;
        field.removeAttribute('aria-busy');
      }
    }
  }
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(update,220);
  }
  field.addEventListener('input',event=>{ if (!event.isComposing) schedule(); });
  field.addEventListener('compositionstart',()=>clearTimeout(timer));
  field.addEventListener('compositionend',schedule);
  form.addEventListener('submit',event=>{
    event.preventDefault();
    update();
  });
}, []);
