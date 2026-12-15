'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const setTimeout = scope?.delay ?? window.setTimeout.bind(window);
  const clearTimeout = scope?.clearDelay ?? window.clearTimeout.bind(window);
  const setInterval = scope?.repeat ?? window.setInterval.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  let preparingView=Boolean(scope?.url), viewError, prepared, failed;
  const initialView = preparingView || window.VitrinePageNavigation?.awaiting() ? new Promise((resolve,reject) => {
    prepared=resolve;
    failed=reject;
  }) : Promise.resolve();
  initialView.catch(() => {});
  const table=document.querySelector('.vitrine-table'),body=document.getElementById('vitrine-rows'),scroll=document.querySelector('.vitrine-table-scroll');
  if(!table||!body||!scroll)return;
  const usable=()=>!scope?.inactive && (!window.VitrineTabGate || window.VitrineTabGate.active());
  const pageParams=new URLSearchParams(scope?.url?.search ?? location.search);
  const tripGrid=document.body.dataset.workspaceTable==='vyvoz' && !document.body.dataset.vitrineCatalog;
  const archive=pageParams.get('archive')==='1';
  const activeTrips=tripGrid && !archive;
  const internationalRegister=document.body.dataset.workspaceTable==='international'
    && !document.body.dataset.vitrineCatalog && !archive;
  const tripView=window.VitrineGridScope.currentTripView;
  const viewportView=internationalRegister ? 'international' : tripView;
  const account=document.body.dataset.workspaceUser;
  const basePath=document.querySelector('meta[name="app-base-path"]')?.content ?? '';
  const positionKey=(tripGrid || internationalRegister) && account
    ? JSON.stringify([archive ? 'vitrine.position' : 'vitrine.position.v2',basePath,account,viewportView,archive]) : null;
  const lastViewKey=activeTrips && account ? JSON.stringify(['vitrine.last-trip-view',basePath,account]) : null;
  function readPosition(key) {
    if (!key) return null;
    try { return JSON.parse(localStorage.getItem(key)); } catch { return null; }
  }
  function savePosition(key,value) {
    if (!key) return;
    try { localStorage.setItem(key,JSON.stringify(value)); } catch {}
  }
  function rememberView() { if (!preparingView) savePosition(lastViewKey,tripView); }
  rememberView();
  on(window,'pageshow',event=>{if(event.persisted)rememberView();});
  const startup=window.VitrineTripStartup?.attach(table);
  let ids=[];try{ids=JSON.parse(document.getElementById('vitrine-row-manifest').content);}catch{}
  const drafts=Array.from(document.querySelectorAll('[data-draft-slot]:not([data-trip-day-slot])'));
  const tripDraftBody=document.querySelector('[data-trip-drafts]');
  const inlineDraftTemplate=tripDraftBody?.querySelector('[data-trip-day-draft-template]')?.content.firstElementChild
    ?? drafts[0]?.cloneNode(true);
  const initialDraftKeys=tripDraftBody?.dataset.initialDraftKeys;
  let deferredDraftKeys=initialDraftKeys ? JSON.parse(initialDraftKeys).map(String) : null;
  const generalDraftSpacer=deferredDraftKeys
    ? (tripDraftBody.querySelector('[data-virtual-spacer]') ?? document.createElement('tr'))
    : null;
  let draftObserver;
  const draftKeys=()=>deferredDraftKeys ?? drafts.map(row=>row.dataset.rowNumber);
  const draftCount=()=>deferredDraftKeys?.length ?? drafts.length;
  const dateLayout=window.VitrineTripDateGroups?.create(ids,tripDraftBody?.hasAttribute('data-trip-day-drafts'));
  const tripDateMeta=document.getElementById('vitrine-trip-date-groups');
  let manifestToday=tripDateMeta?.dataset.today;
  if (dateLayout) {
    const checkTripDay=()=>{
      if (!usable()) return;
      const today=dateLayout.refreshToday(body);
      if (manifestToday && today!==manifestToday) refreshManifest({keepViewport:true}).catch(report);
    };
    setInterval(checkTripDay,60000);
    on(document,'visibilitychange',()=>{
      if (!document.hidden) checkTripDay();
    });
  }
  const inlineDraftRows=new Map(Array.from(body.querySelectorAll('[data-trip-day-slot]'),row=>[row.dataset.rowNumber,row]));
  const dayRefills=new Map();
  const localDateEdits=new Set();
  const rowMotions=new WeakMap();
  const rowFlashes=new WeakMap();
  const reducedMotion=window.matchMedia('(prefers-reduced-motion: reduce)');
  const empty=document.getElementById('vitrine-empty');
  const directoryRowCount=document.querySelector('[data-directory-row-count]');
  const search=document.querySelector('.vitrine-catalog-search input[type="search"]');
  let appliedSearch=search?.value.trim() ?? '', requestedSearch=appliedSearch;
  const tripFilterKey=params=>JSON.stringify(['tripStatus','tripClient'].map(key=>params.get(key) || ''));
  const noTripFilter=tripFilterKey(new URLSearchParams());
  let appliedTripFilter=tripFilterKey(pageParams);
  let appliedColumnFilters=document.getElementById('vitrine-column-filters')?.content ?? '{}';
  const terminalPickupFilter=document.querySelector('[data-terminal-pickup-filter]');
  const onlyDepotTrips=()=>terminalPickupFilter?.dataset.terminalPickupFilter==='depot';
  const unfilteredTrips=()=>!appliedSearch && appliedTripFilter===noTripFilter && appliedColumnFilters==='{}';

  function focusFirstTripRow() {
    if (!usable() || !unfilteredTrips() || window.VitrinePageNavigation?.awaiting()) return;
    if (internationalRegister && startup?.openAtEnd && !savedViewport) {
      const row=[...body.querySelectorAll('tr[data-row-number]')].at(-1);
      window.VitrineGrid?.focusInitialTripCell(row?.querySelector('td[data-edit-cell]:not([hidden])'));
      return;
    }
    if (!activeTrips) return;
    const row=manifestToday
      ? body.querySelector('tr[data-row-number][data-trip-date="'+manifestToday+'"]')
      : table.querySelector(startup?.firstTodayRow
        ? 'tr[data-row-number="'+startup.firstTodayRow+'"]' : 'tr[data-vitrine-row]');
    window.VitrineGrid?.focusInitialTripCell(row?.querySelector('td[data-edit-cell]:not([hidden])'));
  }
  on(window,'vitrine-document-revealed',focusFirstTripRow);
  const draftIndex=cell=>drafts.indexOf(cell.closest?.('[data-draft-slot]'));
  const dataRowCount=()=>dateLayout?.rowKeys.length ?? ids.length;
  const rowIndex=cell=>dateLayout?.rowIndex(cell.dataset.row) ?? positions.get(cell.dataset.row) ?? dataRowCount()+draftIndex(cell);
  function setRowPosition(row,index) {
    const ariaIndex=String(index+2);
    if (row.getAttribute('aria-rowindex')!==ariaIndex) row.setAttribute('aria-rowindex',ariaIndex);
    if (tripGrid) {
      const position=positions.get(row.dataset.rowNumber);
      setRowLabel(row,position===undefined ? '' : String(position+1));
    }
  }
  function setCounts() {
    table.dataset.totalRows=String(ids.length);
    if (directoryRowCount && directoryRowCount.textContent!==table.dataset.totalRows) {
      directoryRowCount.textContent=table.dataset.totalRows;
    }
    table.setAttribute('aria-rowcount',String(dataRowCount()+draftCount()+1));
    drafts.forEach((row,index)=>setRowPosition(row,dataRowCount()+index));
    if (empty) {
      const filtered=appliedSearch || appliedColumnFilters!=='{}';
      empty.hidden = Boolean(dateLayout?.length || ids.length || (draftCount()>0 && !filtered));
      empty.textContent = filtered ? 'По вашему запросу ничего не найдено.' : 'В таблице пока нет строк для отображения.';
    }
  }
  const positions=new Map(ids.map((id,index)=>[String(id),index]));
  const remotePatches=new Map(),catalogPatches=new Map();
  const greyRowLoads=new Set();
  const pageSize=Number(table.dataset.rowPageSize)||100,cache=new Map(),loaded=new Map(),pending=new Map();
  const compactWindow=table.hasAttribute('data-row-page-size');
  const bufferBefore=compactWindow ? 6 : 20;
  const bufferAfter=compactWindow ? 12 : 20;
  const refillMargin=compactWindow ? 3 : 5;
  const cachedPages=compactWindow ? 5 : 3;
  let windowStartPage=0,windowEndPage=-1;
  let statusCatalogVersion=0;
  function updateVehicleDriver(row) {
    const vehicle=row.querySelector('[data-trip-vehicle-driver]');
    if (!vehicle) return;
    const text=vehicle.textContent;
    const driver=window.VitrinePersonNames.driverShortName(row.querySelector('td[data-column="P"]')?.textContent ?? '');
    const cell=vehicle.closest('td');
    if (text && driver) {
      vehicle.dataset.tripDriverSuffix=' '+driver;
      cell.setAttribute('aria-label',text+' '+driver);
    } else {
      delete vehicle.dataset.tripDriverSuffix;
      cell.removeAttribute('aria-label');
    }
  }
  const initial=Array.from(body.querySelectorAll('[data-vitrine-row]:not([data-trip-day-slot])'));
  for (const row of initial) {
    updateVehicleDriver(row);
    cache.set(Number(row.dataset.rowNumber),row);
  }
  const initialStart=positions.get(initial[0]?.dataset.rowNumber) ?? 0;
  for (let page=Math.floor(initialStart/pageSize);page*pageSize<initialStart+initial.length;page++) {
    if (ids.slice(page*pageSize,(page+1)*pageSize).every(id=>cache.has(id))) loaded.set(page,true);
  }
  let height=body.querySelector('[data-vitrine-row],[data-trip-date-divider]')?.getBoundingClientRect().height||32,headHeight=table.querySelector('thead').getBoundingClientRect().height,generation=0,frame=0,first=-1,last=-1,navigation=null,navigationGeneration=0,mounts=0,lastScrollTop=scroll.scrollTop,manifestVersion=0;
  const top=body.querySelector('[data-initial-top-spacer]')??document.createElement('tr');
  const bottom=body.querySelector('[data-initial-bottom-spacer]')??document.createElement('tr');
  for (const spacer of [top,bottom,generalDraftSpacer]) {
    if (!spacer || spacer.firstElementChild) continue;
    spacer.dataset.virtualSpacer='';
    spacer.setAttribute('aria-hidden','true');
    const cell=document.createElement('td');
    cell.colSpan=table.querySelectorAll('thead th:not([hidden])').length;
    spacer.append(cell);
  }
  if (generalDraftSpacer) {
    stamp(generalDraftSpacer,(deferredDraftKeys.length-drafts.length)*height);
    tripDraftBody.append(generalDraftSpacer);
  }
  if (tripGrid) {
    for (const row of body.querySelectorAll('tr[data-row-number]')) {
      const key=row.dataset.rowNumber;
      const index=dateLayout?.rowIndex(key) ?? positions.get(key);
      if (index!==undefined) setRowPosition(row,index);
    }
  }
  setCounts();
  table.setAttribute('aria-colcount',String(table.querySelectorAll('thead th').length));
  function report(error){
    if (!usable() || error.name==='AbortError') return;
    if (window.WorkspaceLive?.scoped && (error.status===401 || error.status===403)) {
      window.WorkspaceLive.stop();
      table.closest('#workspace')?.replaceChildren();
      window.PlanexNotifications.show({tone:'danger',message:error.message});
      return;
    }
    if (preparingView) {
      viewError=error;
      failed(error);
      return;
    }
    failed?.(error);
    window.PlanexNotifications.show({tone:'danger',message:error.message||'Не удалось загрузить строки. Повторите прокрутку.'});
  }
  function prune(){
    // A zoomed-out viewport can need more pages than the usual cache limit.
    const limit=Math.max(cachedPages,windowEndPage-windowStartPage+2);
    for (const number of loaded.keys()) {
      if (loaded.size<=limit) break;
      if (number<windowStartPage || number>windowEndPage) loaded.delete(number);
    }
    for(const [id,row] of cache) {
      const number=Math.floor(positions.get(String(id))/pageSize);
      const needed=tripDateMeta && (pending.has(number) || (number>=windowStartPage && number<=windowEndPage));
      if(!row.isConnected && !loaded.has(number) && !needed)cache.delete(id);
    }
    for(const [key,row] of inlineDraftRows) if(!row.isConnected) inlineDraftRows.delete(key);
  }
  function setRowLabel(row,label) {
    const header=row.querySelector('th');
    const text=label || ' ';
    if (header.firstChild.textContent!==text) header.firstChild.textContent=text;
    for (const [selector,accessibleLabel] of [
      ['[data-directory-row-menu]',label ? 'Действия со строкой '+label : 'Действия с пустой строкой'],
      ['[data-trip-copy-details]',label ? 'Скопировать данные рейса, строка '+label : 'Скопировать данные рейса'],
      ['[data-quick-row-drag]',label ? 'Переместить строку '+label : 'Переместить пустую строку'],
    ]) {
      const button=header.querySelector(selector);
      if (button && button.getAttribute('aria-label')!==accessibleLabel) button.setAttribute('aria-label',accessibleLabel);
    }
  }
  function setTripDraftKey(row,key,number) {
    row.dataset.rowNumber=key;
    setRowLabel(row,tripGrid ? '' : 'П'+number);
    for (const cell of row.querySelectorAll('td[data-edit-cell]')) {
      cell.dataset.row=key;
      cell.tabIndex=-1;
    }
  }
  function buildInlineDraft(key,slot) {
    const row=inlineDraftTemplate.cloneNode(true);
    setTripDraftKey(row,key,slot.label);
    row.dataset.tripDate=row.dataset.tripDraftDate=slot.key;
    row.dataset.tripDaySlot='';
    row.setAttribute('aria-label','Новая строка на '+slot.key);
    return row;
  }
  function createGeneralDraft(key) {
    const row=inlineDraftTemplate.cloneNode(true);
    setTripDraftKey(row,String(key),Math.abs(key));
    if (activeTrips && manifestToday) row.dataset.tripTransitDraft='';
    return row;
  }
  function syncGeneralDrafts(keys) {
    if (!tripDraftBody || !keys || keys.join(',')===draftKeys().join(',')) return;
    if (deferredDraftKeys) {
      deferredDraftKeys=keys.map(String);
      if (drafts[0] && drafts[0].dataset.rowNumber!==deferredDraftKeys[0]) drafts.pop().remove();
      stamp(generalDraftSpacer,(deferredDraftKeys.length-drafts.length)*height);
      return;
    }
    const previous=new Map(drafts.map(row=>[Number(row.dataset.rowNumber),row]));
    const next=keys.map(key=>previous.get(key)??createGeneralDraft(key));
    window.VitrineDisplay?.prepareRows(next.filter(row=>!row.isConnected));
    drafts.splice(0,drafts.length,...next);
    tripDraftBody.replaceChildren(...next);
  }
  function mountGeneralDrafts() {
    if (!deferredDraftKeys) return;
    const next=deferredDraftKeys.slice(drafts.length).map(createGeneralDraft);
    deferredDraftKeys=null;
    draftObserver?.disconnect();
    delete tripDraftBody.dataset.initialDraftKeys;
    window.VitrineDisplay?.prepareRows(next);
    drafts.push(...next);
    generalDraftSpacer.replaceWith(...next);
    setCounts();
    window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
  }
  function mountedInlineDraft(key) {
    const slot=dateLayout.draft(key);
    const row=inlineDraftRows.get(key) ?? buildInlineDraft(key,slot);
    if (!tripGrid) setRowLabel(row,'П'+slot.label);
    const anchor=slot.anchor===null ? undefined : String(slot.anchor);
    if (row.dataset.tripDraftAnchor!==anchor) {
      if (anchor===undefined) delete row.dataset.tripDraftAnchor;
      else row.dataset.tripDraftAnchor=anchor;
    }
    setRowPosition(row,dateLayout.rowIndex(key));
    inlineDraftRows.set(key,row);
    return row;
  }
  function animateDayRefills() {
    if (!dayRefills.size) return;
    const painted=new Set();
    for (const [key,row] of inlineDraftRows) {
      const slot=dateLayout.draft(key);
      const count=slot ? dayRefills.get(slot.key) : null;
      if (!row.isConnected || !count || slot.slot<=slot.free-count) continue;
      row.dataset.tripDraftArrival='';
      const animation=row.getAnimations().find(item=>item.animationName==='vitrine-trip-draft-arrival');
      if (animation) animation.finished.then(
        ()=>{delete row.dataset.tripDraftArrival;},()=>{}
      );
      else delete row.dataset.tripDraftArrival;
      painted.add(slot.key);
    }
    for (const key of painted) dayRefills.delete(key);
  }
  function rowViewport() {
    const {left,right,bottom}=scroll.getBoundingClientRect();
    return {top:table.tHead.getBoundingClientRect().bottom,bottom,left,right};
  }
  function visibleRowRect(row,viewport=rowViewport()) {
    const rect=row.getBoundingClientRect();
    return rect.bottom>viewport.top && rect.top<viewport.bottom ? rect : null;
  }
  function moveRow(row,shift,remote=false) {
    if (remote) {
      row.setAttribute('data-trip-row-reordered','');
      const flash={};
      rowFlashes.set(row,flash);
      setTimeout(()=>{
        if (rowFlashes.get(row)!==flash) return;
        rowFlashes.delete(row);
        row.removeAttribute('data-trip-row-reordered');
      },620);
    }
    if (reducedMotion.matches || Math.abs(shift)<1) return;
    const limit=scroll.clientHeight;
    const start=Math.max(-limit,Math.min(limit,shift));
    row.style.setProperty('--vitrine-row-shift',start+'px');
    row.setAttribute('data-vitrine-row-moving','');
    const motion={};
    rowMotions.set(row,motion);
    const cleanup=()=>{
      if (rowMotions.get(row)!==motion) return;
      rowMotions.delete(row);
      row.removeAttribute('data-vitrine-row-moving');
      row.style.removeProperty('--vitrine-row-shift');
    };
    const animation=row.getAnimations().find(item=>item.animationName==='vitrine-row-shift');
    if (animation) {
      animation.currentTime=0;
      animation.play();
      animation.finished.then(cleanup,cleanup);
    } else cleanup();
  }
  function tripDateOrigins() {
    const origins=new Map();
    const viewport=rowViewport();
    for (const row of body.querySelectorAll('[data-vitrine-row]:not([data-trip-draft])')) {
      const key=row.dataset.rowNumber;
      const index=positions.get(key);
      const date=dateLayout.keyAt(index);
      const rect=date && visibleRowRect(row,viewport);
      if (rect) {
        const id=Number(key);
        origins.set(id,{date,top:rect.top,offset:rowOffset(index),remote:!localDateEdits.has(id)});
      }
    }
    return origins;
  }
  function animateTripDateMoves(moves) {
    if (!moves?.size) return;
    const viewport=rowViewport();
    for (const [id,origin] of moves) {
      const row=cache.get(id);
      if (!row?.isConnected) continue;
      const rect=visibleRowRect(row,viewport);
      if (!rect) continue;
      const targetOffset=rowOffset(positions.get(String(id)));
      const fallback=targetOffset>=origin.offset ? -height : height;
      const delta=origin.top-rect.top;
      moveRow(row,Math.abs(delta)>1 ? delta : fallback,origin.remote);
    }
  }
  async function fetchRows(wanted, search, excelColumns=null, trigger='grid'){
    const url=window.VitrineGridScope.url('/api/vitrine/rows',{rowFilters:true,ids:wanted,search})+
      (excelColumns===null ? '' : '&excelColumns='+encodeURIComponent(excelColumns.join(',')));
    const timing=window.DltkPerformance?.http?.('load_rows',trigger);
    let response;
    try {
      response=await fetch(url,{credentials:'same-origin'});
    } catch (error) {
      timing?.failed(error);
      throw error;
    }
    timing?.headers(response);
    const result=await response.json().catch(error => {
      timing?.failed(error);
      return null;
    });
    const hasRows=Array.isArray(result?.rowIds) && typeof result.html==='string';
    timing?.complete(hasRows && !result?.error);
    if (excelColumns!==null && ((response.ok && !result?.error && !hasRows) ||
      (response.status===400 && result?.error?.code==='invalid_columns'))) return fetchRows(wanted,search,null,trigger);
    if(!response.ok||result?.error)throw Object.assign(new Error(result?.error?.message||'Не удалось загрузить строки.'),{status:response.status});
    if(!hasRows)throw new Error('Не удалось прочитать строки таблицы.');
    const template=document.createElement('template');
    template.innerHTML='<table><tbody>'+result.html+'</tbody></table>';
    const rows=template.content.querySelectorAll('[data-vitrine-row]');
    if (excelColumns===null) for (const row of rows) updateVehicleDriver(row);
    return {rowIds:result.rowIds, rows};
  }
  async function exportRows(columns){
    const selectedIds=[...ids], search=appliedSearch, values=new Map(), missing=[];
    function capture(row){
      const cells=new Map(Array.from(row.querySelectorAll('td[data-column]:not([data-no-export])'),cell=>{
        const value=cell.dataset.unloadValue ?? cell.dataset.tripPersonName
          ?? cell.querySelector('[data-trip-margin-value]')?.dataset.tripMarginValue
          ?? cell.querySelector('[data-trip-vehicle-value],[data-integration-public-value]')?.textContent ?? cell.textContent;
        const weight=cell.dataset.compactInput==='decimal-weight' && /^[0-9 ]+(?:,[0-9]{1,2})?$/.test(value)
          || cell.dataset.compactInput==='cargo-weights' && /^[0-9 ]+(?:,[0-9]{1,3})?$/.test(value);
        if ((cell.dataset.compactInput==='decimalMoney' || weight) && value.trim()!=='') {
          const amount=Number(value.replace(/[ \u00a0\u202f]/g,'').replace(',','.'));
          if (Number.isFinite(amount)) return [cell.dataset.column,amount];
        }
        return [cell.dataset.column,value];
      }));
      const rowNumber=tripGrid ? row.dataset.rowNumber : row.querySelector('th')?.firstChild?.textContent;
      values.set(Number(row.dataset.rowNumber),[rowNumber ?? '',...columns.map(column=>cells.get(column) ?? '')]);
    }
    for(const id of selectedIds){
      const row=cache.get(id);
      if(row)capture(row);
      else missing.push(id);
    }
    const exportBatchSize=100;
    const excelColumns=window.VitrineGridScope.tableSlug==='vyvoz' && !document.body.dataset.vitrineCatalog ? columns : null;
    for(let start=0;start<missing.length;start+=exportBatchSize){
      const result=await fetchRows(missing.slice(start,start+exportBatchSize),search,excelColumns,'export');
      for(const row of result.rows)capture(row);
    }
    if(values.size!==selectedIds.length)throw new Error('Состав таблицы изменился. Скачайте Excel ещё раз.');
    return selectedIds.map(id=>values.get(id));
  }
  async function page(number, trigger='grid'){
    if(!usable())return;
    if(loaded.has(number)){loaded.delete(number);loaded.set(number,true);return;}
    if(pending.has(number))return pending.get(number);
    const wanted=ids.slice(number*pageSize,(number+1)*pageSize);
    const requested=tripGrid ? wanted.filter(id=>!cache.has(id)) : wanted;
    if(!requested.length){
      if(wanted.length)loaded.set(number,true);
      return;
    }
    const greyDuringLoad=new Map();
    greyRowLoads.add(greyDuringLoad);
    const task=(async()=>{
      const version=manifestVersion;
      const statusVersion=statusCatalogVersion;
      const result=await fetchRows(requested,appliedSearch,null,trigger);
      if(!usable())return;
      if(version!==manifestVersion){queue();return;}
      if(statusVersion!==statusCatalogVersion)return page(number,trigger);
      const received=new Set(result.rowIds);
      const missing=new Set(requested.filter(id=>!received.has(id)));
      if(missing.size){
        const remaining=ids.filter(id=>!missing.has(id));
        dateLayout?.remove(ids,remaining);
        ids=remaining;positions.clear();ids.forEach((id,index)=>positions.set(String(id),index));
        for(const id of missing)cache.delete(id);
        loaded.clear();pending.clear();manifestVersion++;generation++;navigationGeneration++;navigation=null;first=last=-1;viewportPlan=null;
        setCounts();table.removeAttribute('aria-busy');
        queue();return;
      }
      for (const row of result.rows) {
        const id=Number(row.dataset.rowNumber);
        if (cache.get(id)?.isConnected) continue;
        for (const patch of remotePatches.values()) if (Number(patch.row)===id) applyPatch(row,patch);
        for (const patch of catalogPatches.values()) applyCatalogPatch(row,patch);
        const greyPatch=greyDuringLoad.get(id);
        if (greyPatch) paintTripRowGrey(row,greyPatch);
        cache.set(id,row);
      }
      loaded.set(number,true);prune();
    })().finally(()=>{
      greyRowLoads.delete(greyDuringLoad);
      if (pending.get(number)===task) pending.delete(number);
    });
    pending.set(number,task);return task;
  }
  let viewportPlan=null;
  const pendingInsertions=new Map();
  function paintInsertedTrips() {
    if (!pendingInsertions.size) return;
    const now=performance.now();
    const viewportBottom=scroll.getBoundingClientRect().bottom;
    const headerBottom=table.tHead.getBoundingClientRect().bottom;
    for (const [id,expires] of pendingInsertions) {
      if (expires<=now) {pendingInsertions.delete(id);continue;}
      const row=cache.get(id);
      if (!row?.isConnected) continue;
      const bounds=row.getBoundingClientRect();
      if (bounds.top>=viewportBottom || bounds.bottom<=headerBottom) continue;
      pendingInsertions.delete(id);
      row.dataset.tripRowInserted='';
      setTimeout(()=>{delete row.dataset.tripRowInserted;},620);
    }
  }
  function flashInsertedTrips(rows) {
    const expires=performance.now()+5000;
    for (const id of rows) {
      if (Number.isSafeInteger(id) && id>0) pendingInsertions.set(id,expires);
    }
    paintInsertedTrips();
    setTimeout(()=>{
      for (const [id,until] of pendingInsertions) if (until<=expires) pendingInsertions.delete(id);
    },5000);
  }
  const removedRows=new Map();
  function rowRemovalFinished(row) {
    const animation=row.getAnimations().find(item=>item.animationName==='vitrine-trip-row-remove');
    return animation?.finished;
  }
  async function animateRowRemoval(row) {
    if (!row?.isConnected) return;
    row.dataset.tripRowRemoving='';
    await Promise.allSettled([rowRemovalFinished(row)]);
  }
  async function animateRemovedRows(remaining=positions) {
    const rows=[];
    for (const [id,selection] of removedRows) {
      if (remaining.has(String(id))) continue;
      const row=table.querySelector('tbody tr[data-row-number="'+id+'"]');
      if (!row) {
        removedRows.delete(id);
        continue;
      }
      row.dataset.tripRowRemoving=selection ? 'selection' : '';
      rows.push(row);
    }
    await Promise.allSettled(rows.map(rowRemovalFinished));
  }
  function clearRemovedRows() {
    for (const id of removedRows.keys()) if (!positions.has(String(id))) removedRows.delete(id);
  }
  function stamp(spacer,size){spacer.hidden=size===0;spacer.firstElementChild.style.setProperty('--spacer-height',size+'px');}
  const availableHeight=()=>scroll.clientHeight-headHeight;
  const windowLength=()=>dateLayout?.length??ids.length;
  const windowCovers=(start,end,length,windowFirst=first,windowLast=last)=>windowFirst>=0 &&
    (windowFirst===0 || start>=windowFirst+refillMargin) && (windowLast===length || end<=windowLast-refillMargin);
  const unitOffset=unit=>dateLayout?.offset(unit,height)??unit*height;
  const unitAtOffset=position=>dateLayout?.unitAtOffset(position,height)??Math.floor(position/height);
  const rowOffset=index=>unitOffset(dateLayout?.units(index)??index);
  const savedViewport=readPosition(positionKey);
  let lastLiveViewport=Number.isFinite(savedViewport?.top) ? savedViewport : null;
  let appliedViewport=null;
  function captureViewport() {
    const top=scroll.scrollTop, left=scroll.scrollLeft;
    const unit=unitAtOffset(top);
    const entry=dateLayout ? dateLayout.viewportEntry(unit) : {row:ids[unit]};
    const dayUnit=dateLayout?.dayUnits(entry?.day);
    return {top,left,row:entry?.row,day:entry?.day,offset:top-unitOffset(unit),dayOffset:dayUnit===undefined ? 0 : top-unitOffset(dayUnit)};
  }
  function rememberLiveViewport(current) {
    // An empty or automatically clamped result must keep the preceding position.
    if ((ids.length || (activeTrips && manifestToday && unfilteredTrips())) &&
        (!lastLiveViewport || current.top!==appliedViewport?.top || current.left!==appliedViewport?.left)) {
      lastLiveViewport=current;
      appliedViewport=null;
    }
    return lastLiveViewport;
  }
  function viewportTop(saved) {
    const index=positions.get(String(saved.row));
    if (index!==undefined && (!saved.day || dateLayout?.keyAt(index)===saved.day) && Number.isFinite(saved.offset)) {
      return Math.max(0,rowOffset(index)+saved.offset);
    }
    const dayUnit=dateLayout?.dayUnits(saved.day);
    if (dayUnit!==undefined && Number.isFinite(saved.dayOffset)) {
      const start=unitOffset(dayUnit), remaining=unitOffset(dateLayout.dayEndUnits(saved.day))-start;
      return start+Math.max(0,Math.min(saved.dayOffset,remaining-1));
    }
    return Math.max(0,saved.top);
  }
  function applyViewport(plan) {
    if (!plan) return;
    scroll.scrollTop=plan.openAtEnd ? scroll.scrollHeight : plan.top;
    if (Number.isFinite(plan.left)) scroll.scrollLeft=plan.left;
    appliedViewport={top:scroll.scrollTop,left:scroll.scrollLeft};
  }
  function stampEnd(end) {
    stamp(bottom,unitOffset(windowLength())-unitOffset(end));
  }
  function keepMountedTripWindow(previous,topOffset,reloadGeneration) {
    if (viewportPlan || pendingRestoration || previous.first<0) return false;
    // Earlier days can change the spacer heights while every mounted row still belongs in the same window.
    const visibleStart=Math.floor(topOffset/height);
    const shift=visibleStart-Math.floor(previous.top/height);
    const start=previous.first+shift, end=previous.last+shift;
    const length=windowLength();
    const visibleEnd=Math.min(length,visibleStart+Math.max(1,Math.ceil(availableHeight()/height))+1);
    if (end>length || !windowCovers(visibleStart,visibleEnd,length,start,end)) return false;
    const mounted=Array.from(body.children).filter(row=>row!==top && row!==bottom);
    if (mounted.length!==end-start || mounted.some((row,index)=>{
      if (!dateLayout.matchesMounted?.(start+index,row)) return true;
      const id=row.dataset.rowNumber;
      if (dateLayout.draft(id)) return inlineDraftRows.get(id)!==row;
      return Number(id)>0 && (cache.get(Number(id))!==row || row.dataset.tripDate!==(dateLayout.keyAt(positions.get(id))??'flat'));
    })) return false;
    for (const row of mounted) {
      const id=row.dataset.rowNumber;
      if (dateLayout.draft(id)) mountedInlineDraft(id);
      else if (id) setRowPosition(row,dateLayout.rowIndex(id));
    }
    first=start;last=end;
    const firstRecord=dateLayout.firstRecord(start), lastRecord=dateLayout.firstRecord(end);
    windowStartPage=Math.floor(firstRecord/pageSize);
    windowEndPage=firstRecord===lastRecord ? windowStartPage-1 : Math.floor((lastRecord-1)/pageSize);
    stamp(top,unitOffset(start));stampEnd(end);
    applyViewport({top:topOffset});
    lastScrollTop=scroll.scrollTop;
    mountedReloadGeneration=reloadGeneration;
    clearRemovedRows();
    table.removeAttribute('aria-busy');
    prune();
    window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
    return true;
  }
  // The fetched rows contain saved state. Keep interactive state owned by the mounted grid.
  const liveRowAttributes=new Set(['tabindex','aria-selected','aria-rowindex','aria-expanded',
    'data-vitrine-range','data-vitrine-range-edges','data-vitrine-copy-error','data-vitrine-row-selected',
    'data-vitrine-row-moving','data-trip-row-reordered','data-trip-row-removing','data-trip-row-inserted','data-quick-drop']);
  const savedAnimations=['just-saved','just-remote','just-cleared','just-restored','just-row-selected'];
  const liveRowClasses=new Set(['is-current-row','is-current-cell','is-remotely-editing',
    'vitrine-column-moving',...savedAnimations]);
  function syncSavedAttributes(current,fresh) {
    for (const {name} of Array.from(current.attributes)) {
      if (name==='class' || liveRowAttributes.has(name) || name==='style' && current.tagName==='TR') continue;
      if (!fresh.hasAttribute(name)) current.removeAttribute(name);
    }
    for (const {name,value} of fresh.attributes) {
      if (name==='class' || liveRowAttributes.has(name) && current.hasAttribute(name)) continue;
      if (current.getAttribute(name)!==value) current.setAttribute(name,value);
    }
    for (const name of Array.from(current.classList)) {
      if (!liveRowClasses.has(name) && !fresh.classList.contains(name)) current.classList.remove(name);
    }
    for (const name of fresh.classList) if (!current.classList.contains(name)) current.classList.add(name);
  }
  function syncSavedCell(current,fresh) {
    if (current.isEqualNode(fresh)) return;
    if (current.nodeType!==Node.ELEMENT_NODE) {
      current.nodeValue=fresh.nodeValue;
      return;
    }
    syncSavedAttributes(current,fresh);
    const handle=current.querySelector(':scope > button[data-quick-row-drag]');
    const previous=Array.from(current.childNodes).filter(node=>node!==handle);
    const next=Array.from(fresh.childNodes);
    for (const [index,node] of next.entries()) {
      const old=previous[index];
      if (old?.nodeName===node.nodeName && old.namespaceURI===node.namespaceURI) syncSavedCell(old,node);
      else if (old) old.replaceWith(node);
      else current.insertBefore(node,handle);
    }
    for (const node of previous.slice(next.length)) node.remove();
  }
  function keepMountedHistoryRows(rows) {
    const mounted=new Map(Array.from(body.querySelectorAll('tr[data-vitrine-row]:not([data-draft-slot])'),
      row=>[row.dataset.rowNumber,row]));
    window.VitrineDisplay?.prepareRows(rows.filter(row=>mounted.has(row.dataset.rowNumber) && !row.isConnected));
    const cellKey=cell=>cell.tagName+':'+(cell.dataset.column??'');
    return rows.map(fresh=>{
      const row=mounted.get(fresh.dataset.rowNumber);
      if (!row || row===fresh) return fresh;
      syncSavedAttributes(row,fresh);
      const previous=new Map(Array.from(row.cells,cell=>[cellKey(cell),cell]));
      let cursor=row.firstElementChild;
      for (const cell of Array.from(fresh.cells)) {
        const key=cellKey(cell);
        const old=previous.get(key);
        if (old) {
          if (old.tagName==='TD' && savedAnimations.some(name=>old.classList.contains(name)) &&
              restorationValue(old)!==restorationValue(cell)) old.classList.remove(...savedAnimations);
          syncSavedCell(old,cell);
        }
        const shown=old??cell;
        if (shown===cursor) cursor=cursor.nextElementSibling;
        else row.insertBefore(shown,cursor);
        previous.delete(key);
      }
      for (const cell of previous.values()) cell.remove();
      cache.set(Number(row.dataset.rowNumber),row);
      return row;
    });
  }
  const restorationCells=()=>body.querySelectorAll('tr[data-vitrine-row]:not([data-draft-slot]) td[data-edit-cell]:not([hidden])');
  const restorationKey=cell=>cell.dataset.row+':'+cell.dataset.column;
  const restorationValue=cell=>JSON.stringify([cell.dataset.unloadValue ?? cell.textContent,cell.style.getPropertyValue('--order-status-fill'),
    cell.style.getPropertyValue('--catalog-fill'),cell.style.getPropertyValue('--status-fill')]);
  function captureRestoration() {
    return new Map(Array.from(restorationCells(),cell=>[restorationKey(cell),restorationValue(cell)]));
  }
  function flashRestoredCells() {
    if (!pendingRestoration || pendingRestoration.generation>mountedReloadGeneration) return;
    const {values,targets,slots}=pendingRestoration;
    pendingRestoration=null;
    const viewport=rowViewport();
    const flashes=new Set();
    const visibleCells=row=>row.querySelectorAll('td[data-edit-cell]:not([hidden]),th.vitrine-row-number:not([hidden])');
    function visibleRow(row) {
      return row?.isConnected && visibleRowRect(row,viewport);
    }
    function flashRow(row) {
      for (const cell of visibleCells(row)) flashes.add(cell);
    }
    function changed(cell,target) {
      const key=restorationKey(cell);
      return target?.columns.has(cell.dataset.column) ||
        (values?.has(key) && values.get(key)!==restorationValue(cell));
    }
    if (targets) {
      for (const [key,target] of targets) {
        const row=positions.has(key) ? cache.get(Number(key)) : null;
        if (!visibleRow(row)) continue;
        if (target.fullRow) {
          flashRow(row);
          continue;
        }
        let flashed=false;
        for (const cell of row.querySelectorAll('td[data-edit-cell]:not([hidden])')) {
          if (!changed(cell,target)) continue;
          flashes.add(cell);
          flashed=true;
        }
        if (target.restored && !flashed) {
          const header=row.querySelector('th.vitrine-row-number');
          if (header) flashes.add(header);
        }
      }
    } else if (values) {
      for (const cell of restorationCells()) {
        if (visibleRow(cell.parentElement) && changed(cell)) flashes.add(cell);
      }
    }
    for (const draft of slots) {
      const row=inlineDraftRows.get(String(draft)) ?? drafts.find(row=>row.dataset.rowNumber===String(draft));
      if (visibleRow(row)) flashRow(row);
    }
    let restart=false;
    for (const cell of flashes) {
      if (savedAnimations.some(name=>cell.classList.contains(name))) {cell.classList.remove(...savedAnimations);restart=true;}
    }
    if (restart) void body.offsetWidth;
    for (const cell of flashes) cell.classList.add('just-restored');
  }
  table.addEventListener('animationend',event=>{
    if (event.animationName==='vitrine-cell-saved') event.target.classList.remove('just-restored','just-row-selected');
  });
  async function render(trigger='grid'){
    if(!usable()||window.VitrineGrid?.editing())return;
    const plan=viewportPlan;
    const reloadGeneration=loadedReloadGeneration;
    if(!windowLength()){
      if (removedRows.size) {
        const ticket=generation;
        await animateRemovedRows();
        if (!usable() || generation!==ticket || window.VitrineGrid?.editing()) return;
      }
      clearRemovedRows();
      viewportPlan=null;body.replaceChildren(top,bottom);stamp(top,0);stamp(bottom,0);first=last=0;windowStartPage=0;windowEndPage=-1;prune();table.removeAttribute('aria-busy');
      applyViewport(plan);
      mountedReloadGeneration=reloadGeneration;
      flashRestoredCells();
      window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
      prepared?.();
      return;
    }
    const length=windowLength();
    const viewportHeight=availableHeight();
    // A shorter result must mount the window at the same offset the browser can display.
    const displayTop=plan && (plan.selectionChanged || plan.clampViewport)
      ? Math.min(plan.top,Math.max(0,unitOffset(length)-viewportHeight))
      : plan?.top??scroll.scrollTop;
    const visible=Math.max(1,Math.ceil(viewportHeight/height));
    const viewportStart=Math.max(0,Math.min(length-1,unitAtOffset(displayTop)));
    const viewportEnd=Math.min(length,viewportStart+visible+1);
    if (windowCovers(viewportStart,viewportEnd,length)) {
      if (plan) {
        viewportPlan=null;
        applyViewport(plan);
        window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
      }
      prepared?.();
      return;
    }
    const start=Math.max(0,viewportStart-bufferBefore);
    const end=Math.min(length,compactWindow ? viewportEnd+bufferAfter : start+visible+bufferBefore+bufferAfter);
    const startRecord=dateLayout?.firstRecord(start)??start;
    const endRecord=dateLayout?.firstRecord(end)??end;
    const ticket=++generation;
    windowStartPage=Math.floor(startRecord/pageSize);
    windowEndPage=startRecord===endRecord ? windowStartPage-1 : Math.floor((endRecord-1)/pageSize);
    table.setAttribute('aria-busy','true');
    const statusVersion=statusCatalogVersion;
    try{
      const needed=[];for(let p=windowStartPage;p<=windowEndPage;p++)needed.push(page(p,trigger));
      await Promise.all(needed);if(!usable()||ticket!==generation||window.VitrineGrid?.editing())return;
      if (removedRows.size) {
        await animateRemovedRows();
        if (!usable() || ticket!==generation || window.VitrineGrid?.editing()) return;
        clearRemovedRows();
      }
      if(statusVersion!==statusCatalogVersion)return render(trigger);
      let rows=ids.slice(startRecord,endRecord).map(id=>cache.get(id));
      if(rows.some(row=>!row))throw new Error('Не удалось загрузить все строки окна. Повторите прокрутку.');
      const mountStarted=performance.now();
      const historyRefresh=reloadGeneration!==mountedReloadGeneration;
      const activeElement=document.activeElement;
      const focused=(plan?.keepFocus || (historyRefresh && !compactWindow)) && body.contains(activeElement)
        ? activeElement : activeElement===document.body ? plan?.fallbackFocus : null;
      if (historyRefresh) rows=keepMountedHistoryRows(rows);
      rows.forEach((row,index)=>{
        setRowPosition(row,dateLayout?.rowIndex(row.dataset.rowNumber)??startRecord+index);
        if (dateLayout) {
          row.dataset.tripDate=dateLayout.keyAt(startRecord+index)??'flat';
        }
      });
      stamp(top,unitOffset(start));stampEnd(end);
      if(top.parentElement!==body)body.prepend(top);
      if(bottom.parentElement!==body)body.append(bottom);
      const mounted=dateLayout?.rowsWithDividers(start,end,body,visibleColumns().length+1,mountedInlineDraft,id=>cache.get(id))??rows;
      window.VitrineDisplay?.prepareRows(mounted.filter(row=>row.hasAttribute('data-vitrine-row')&&!row.isConnected));
      const keep=new Set(mounted);
      for(const row of body.querySelectorAll('[data-vitrine-row],[data-trip-date-divider]'))if(!keep.has(row))row.remove();
      let cursor=top.nextSibling;
      for (const row of mounted) {
        if (cursor===row) cursor=cursor.nextSibling;
        else if (row.parentNode===body && body.moveBefore) body.moveBefore(row,cursor||bottom);
        else body.insertBefore(row,cursor||bottom);
      }
      if (focused?.isConnected && document.activeElement===document.body) focused.focus({preventScroll:true});
      first=start;last=end;
      if(plan) {
        viewportPlan=null;
        applyViewport(plan);
      }
      mountedReloadGeneration=reloadGeneration;
      flashRestoredCells();
      window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
      focusFirstTripRow();
      prepared?.();
      paintInsertedTrips();
      animateDayRefills();
      animateTripDateMoves(plan?.dateMoves);
      table.dataset.windowMounts=String(++mounts);table.dataset.lastMountScriptMs=(performance.now()-mountStarted).toFixed(2);
      prune();
      const upward=scroll.scrollTop<lastScrollTop;lastScrollTop=scroll.scrollTop;
      const ahead=upward?Math.floor(startRecord/pageSize)-1:Math.floor((endRecord-1)/pageSize)+1;
      if(!plan?.scopedRefresh&&!plan?.selectionChanged&&ahead>=0&&ahead*pageSize<ids.length&&!loaded.has(ahead))page(ahead,'prefetch').catch(()=>{});
    }catch(error){if(ticket===generation)report(error);}
    finally{
      if(ticket===generation){
        if(viewportPlan===plan)viewportPlan=null;
        table.removeAttribute('aria-busy');
      }
    }
  }
  function queue(){if(!frame&&!viewportPlan)frame=requestAnimationFrame(()=>{frame=0;if(!viewportPlan)render();});}
  let positionTimer;
  function saveViewport(viewport) {
    if (!positionKey || !viewport) return;
    savePosition(positionKey,viewport);
    if (startup) window.VitrineTripStartup.remember(viewport,Math.max(1,Math.ceil(availableHeight()/height)));
  }
  function rememberPosition() {
    if (!positionKey || preparingView) return;
    rememberView();
    const viewport=viewportPlan || !scroll.clientHeight ? lastLiveViewport : rememberLiveViewport(captureViewport());
    saveViewport(viewport);
  }
  let tripDayJump=0;
  function tripDayJumpBlocked() {
    return window.VitrineGrid?.editing() || window.VitrineGrid?.rangeBusy();
  }
  async function jumpToTripDay(day) {
    const ticket=++tripDayJump;
    if (refreshTask) await refreshTask;
    if (ticket!==tripDayJump) return;
    if (tripDayJumpBlocked()) return 'editing';
    const unit=dateLayout?.dayUnits(day);
    if (!manifestToday) return 'unavailable';
    if (unit===undefined) return 'missing';
    const length=windowLength();
    const available=Math.max(0,availableHeight());
    const visible=Math.max(1,Math.ceil(available/height));
    const plan={
      top:Math.min(unitOffset(unit),Math.max(0,unitOffset(length)-available)),
      left:scroll.scrollLeft,
    };
    const start=Math.min(length-1,unitAtOffset(plan.top));
    const end=Math.min(length,start+visible+1);
    if (!viewportPlan && windowCovers(start,end,length)) {
      applyViewport(plan);
    } else {
      viewportPlan=plan;
      first=-1;
      await render('calendar');
    }
    if (ticket!==tripDayJump || first<0 || unit<first || unit>=last) return;
    lastLiveViewport=captureViewport();
    saveViewport(lastLiveViewport);
  }
  scroll.addEventListener('scroll',()=>{
    paintInsertedTrips();
    flashRestoredCells();
    queue();
    if (positionKey) {
      clearTimeout(positionTimer);
      positionTimer=setTimeout(rememberPosition,150);
    }
  },{passive:true});
  scope?.beforeLeave(rememberPosition);
  on(window,'pagehide',()=>{
    clearTimeout(positionTimer);
    rememberPosition();
  });
  if (startup) on(document,'click',event=>{
    if (event.target.closest?.('[data-trip-view-link]') ||
        (internationalRegister && event.target.closest?.('#workspace-logout'))) rememberPosition();
  },true);
  let previousWidth=scroll.clientWidth,previousHeight=scroll.clientHeight;
  const resize = () => {
    const nextHeadHeight=table.querySelector('thead').getBoundingClientRect().height;
    if (headHeight===nextHeadHeight && previousWidth===scroll.clientWidth && previousHeight===scroll.clientHeight) return;
    headHeight=nextHeadHeight;previousWidth=scroll.clientWidth;previousHeight=scroll.clientHeight;
    first=-1;
    queue();
  };
  const gridResize=new ResizeObserver(() => { if (!scope?.inactive) resize(); });
  scope?.observe(gridResize);
  gridResize.observe(scroll);
  gridResize.observe(table.tHead);
  on(window,'vitrine-editor-closed',queue);
  on(window,'vitrine-statuses-updated',()=>{
    loaded.clear();
    if(!tripDateMeta)return;
    // The editor updates mounted cells. Discard detached rows and prefetches with old statuses.
    for(const [id,row] of cache)if(!row.isConnected)cache.delete(id);
    pending.clear();
    statusCatalogVersion++;
  });
  on(window,'vitrine-cell-selected',()=>{navigation=null;});
  on(window,'vitrine-columns-updated',()=>{
    const colspan=visibleColumns().length+1;
    for (const spacer of [top,bottom]) spacer.firstElementChild.colSpan=colspan;
    if (deferredDraftKeys) generalDraftSpacer.firstElementChild.colSpan=colspan;
    first=-1;queue();
  });
  const rangeRows=()=>[...(dateLayout?.rowKeys??ids.map(String)),...draftKeys()];
  function cachedRangeRows(keys){
    if (deferredDraftKeys && keys.some(key=>deferredDraftKeys.includes(key))) mountGeneralDrafts();
    return keys.map(key=>Number(key)>0 ? cache.get(Number(key))
      : inlineDraftRows.get(key) ?? drafts.find(row=>row.dataset.rowNumber===key));
  }
  async function readRangeRows(keys,extraDrafts){
    const version=manifestVersion;
    const rows=cachedRangeRows(keys).map((row,index)=>{
      const slot=dateLayout?.draft(keys[index]) ?? extraDrafts?.get(keys[index]);
      if (row || !slot) return row;
      const draft=slot.key===null ? createGeneralDraft(keys[index]) : buildInlineDraft(keys[index],slot);
      if (slot.anchor!==null) draft.dataset.tripDraftAnchor=String(slot.anchor);
      return draft;
    });
    const missing=keys.filter((_,index)=>!rows[index]).map(Number);
    const fresh=new Map();
    for (let offset=0;offset<missing.length;offset+=100) {
      const page=await fetchRows(missing.slice(offset,offset+100),appliedSearch);
      for (const row of page.rows) fresh.set(row.dataset.rowNumber,row);
    }
    if (version!==manifestVersion) throw new Error('Состав таблицы изменился. Выберите диапазон заново.');
    const resolved=cachedRangeRows(keys).map((row,index)=>row??rows[index]??fresh.get(keys[index]));
    if (resolved.some(row=>!row)) throw new Error('Не удалось загрузить диапазон таблицы.');
    return resolved;
  }
  async function resolvePasteCell(cell) {
    const {row,column}=cell.dataset;
    if (!positions.has(row) && !dateLayout?.draft(row) && !draftKeys().includes(row)) {
      throw new Error('Строка вставки больше недоступна.');
    }
    const [target]=await readRangeRows([row]);
    return target.querySelector('td[data-column="'+column+'"]') ?? cell;
  }
  let rangeReveal=0;
  async function revealRangeEnd(key,column){
    const ticket=++rangeReveal;
    const index=positions.get(key) ?? dateLayout?.draft(key)?.index;
    if (index!==undefined) {
      ensureVisible(index,key);
      await render();
    }
    if (ticket!==rangeReveal) return;
    const row=cachedRangeRows([key])[0];
    const cell=row?.querySelector('td[data-column="'+column+'"]');
    if (cell?.isConnected) window.VitrineGrid.reveal(cell);
  }
  function invalidateRangeRows(keys){
    for (const key of keys) {
      const index=positions.get(String(key));
      if (index===undefined || cache.get(Number(key))?.isConnected) continue;
      cache.delete(Number(key));
      loaded.delete(Math.floor(index/pageSize));
    }
  }
  function visibleColumns(){return Array.from(table.querySelectorAll('thead th[data-column]:not([hidden])')).map(node=>node.dataset.column);}
  function ensureVisible(index,key){
    const available=availableHeight();
    const offset=dateLayout?.draft(key) ? dateLayout.draftUnits(key)*height : rowOffset(index);
    if(offset<scroll.scrollTop)scroll.scrollTop=offset;
    else if(offset+height>scroll.scrollTop+available)scroll.scrollTop=Math.max(0,offset+height-available);
  }
  async function activate(cell,action){
    if (deferredDraftKeys?.includes(cell.dataset.row)) {
      const [row]=cachedRangeRows([cell.dataset.row]);
      cell=row.querySelector('td[data-column="'+cell.dataset.column+'"]:not([hidden])')??cell;
    }
    if(draftIndex(cell)>=0){
      window.VitrineGrid.select(cell);cell.focus({preventScroll:true});window.VitrineGrid.reveal(cell);action?.(cell);
      return cell;
    }
    const key=cell.dataset.row;
    const index=positions.get(key) ?? dateLayout?.draft(key)?.index;
    if(index===undefined)return null;
    const ticket=++navigationGeneration;
    if (!dateLayout?.draft(key)) await page(Math.floor(index/pageSize),'keyboard');
    if(ticket!==navigationGeneration)return null;
    ensureVisible(index,key);await render();if(ticket!==navigationGeneration)return null;
    const target=(inlineDraftRows.get(key)??cache.get(Number(key)))?.querySelector('td[data-column="'+cell.dataset.column+'"]:not([hidden])');
    if(target){window.VitrineGrid.select(target);target.focus({preventScroll:true});window.VitrineGrid.reveal(target);action?.(target);}
    return target;
  }
  function go(cell,r,c){
    const columns=visibleColumns(),count=dataRowCount();if(r<0||r>=count+draftCount()||c<0||c>=columns.length)return false;
    if(r>=count){
      mountGeneralDrafts();
      const target=drafts[r-count].querySelector('td[data-column="'+columns[c]+'"]');
      if(!target)return false;
      navigationGeneration++;
      activate(target);
      return true;
    }
    const key=dateLayout?.rowKeys[r] ?? String(ids[r]);
    const index=positions.get(key) ?? dateLayout?.draft(key)?.index;
    if(index===undefined)return false;
    navigation={r,c};const ticket=++navigationGeneration;
    const ready=(inlineDraftRows.get(key)??cache.get(Number(key)))?.querySelector('td[data-column="'+columns[c]+'"]');
    if(ready?.isConnected){
      window.VitrineGrid.select(ready);ready.focus({preventScroll:true});ensureVisible(index,key);
      if(ready.dataset.column!==cell.dataset.column)window.VitrineGrid.reveal(ready);
      const offset=index%pageSize;
      const ahead=Math.floor(index/pageSize)+(offset>pageSize*.6?1:offset<pageSize*.4?-1:0);
      if(ahead>=0&&ahead*pageSize<ids.length&&!loaded.has(ahead))page(ahead,'prefetch').catch(()=>{});
      return true;
    }
    (async()=>{
    if (!dateLayout?.draft(key)) await page(Math.floor(index/pageSize),'keyboard');
      if(ticket!==navigationGeneration)return;
      ensureVisible(index,key);await render();if(ticket!==navigationGeneration)return;
      const target=(inlineDraftRows.get(key)??cache.get(Number(key)))?.querySelector('td[data-column="'+columns[c]+'"]');
      if(target){window.VitrineGrid.select(target);target.focus({preventScroll:true});window.VitrineGrid.reveal(target);}
    })().catch(report);return true;
  }
  function applyPatch(row,patch){
    const cell=row?.querySelector('td[data-column="'+patch.column+'"]');
    if(cell && Number(cell.dataset.revision||0)<Number(patch.revision))window.VitrineGrid?.applyRemote(cell,patch);
    else if (!cell && row) {
      if (typeof patch.tripCancelled==='boolean' && Number(patch.revision)>Number(row.dataset.tripStatusRevision??0)) {
        setTripRowGreyFlag(row,'data-trip-row-cancelled',patch.tripCancelled);
        row.dataset.tripStatusRevision=String(patch.revision);
      }
      applyRowToken(row,patch);
    }
  }
  function applyRowToken(row,patch) {
    if (!patch.rowToken || !row?.hasAttribute('data-row-token')) return;
    const version=row.dataset.rowTokenVersion??row.dataset.tripRowVersion;
    if (patch.rowVersion && version && patch.rowVersion<=version) return;
    row.dataset.rowToken=patch.rowToken;
    if (patch.rowVersion) row.dataset.rowTokenVersion=patch.rowVersion;
  }
  function updateSettlementAmount(element,value) {
    if (!element.hasAttribute('data-settlement-amount')) return;
    const amount=String(value??'').trim();
    const negative=/^-(?:[0-9]{1,12}|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3}){1,3})(?:[.,][0-9]{1,2})?$/.test(amount)
      && /[1-9]/.test(amount);
    element.toggleAttribute('data-settlement-negative',negative);
  }
  function patchInvoiceResults(patches=[]) {
    for (const patch of patches) {
      const row=cache.get(Number(patch.row));
      const version=row?.dataset.rowTokenVersion ?? row?.dataset.tripRowVersion;
      if (!row || (version && patch.rowVersion<version)) continue;
      const cell=row.querySelector(`td[data-column="${patch.column}"]`);
      const value=cell?.querySelector('[data-trip-invoice-value],[data-settlement-amount]') ?? cell;
      if (!value) continue;
      value.textContent=patch.value;
      updateSettlementAmount(value,patch.value);
      if (patch.value) cell.removeAttribute('aria-label');
      else if (cell.dataset.emptyLabel) cell.setAttribute('aria-label',cell.dataset.emptyLabel);
    }
    if (patches.length && (requestedSearch || appliedSearch || appliedColumnFilters!=='{}')) {
      refreshManifest({keepViewport:true,filtersChanged:true}).catch(report);
    }
  }
  function patchInvoiceComparison(rowNumber,group,comparison,rowVersion) {
    if (!comparison) return;
    const row=cache.get(Number(rowNumber));
    const version=row?.dataset.rowTokenVersion ?? row?.dataset.tripRowVersion;
    if (!row || (version && rowVersion && rowVersion<version)) return;
    const button=row.querySelector(`[data-trip-invoice-open="${group}"][data-invoice-comparison]`);
    if (!button) return;
    button.dataset.invoiceComparison=comparison.state;
    button.setAttribute('aria-label',`${button.dataset.invoiceName} — ${comparison.label}`);
  }
  function setTripRowGreyFlag(row,attribute,enabled) {
    row.toggleAttribute(attribute,enabled);
    row.toggleAttribute('data-trip-row-grey',
      row.hasAttribute('data-trip-row-manual-grey') || row.hasAttribute('data-trip-row-cancelled'));
  }
  function paintTripRowGrey(row,patch) {
    const version=row?.dataset.tripRowVersion;
    if (!version || version>=patch.rowVersion) return;
    applyRowToken(row,patch);
    setTripRowGreyFlag(row,'data-trip-row-manual-grey',patch.grey);
    row.dataset.tripRowVersion=patch.rowVersion;
  }
  function applyTripRowGrey(patch) {
    const id=patch.row;
    if (!Number.isSafeInteger(id) || id<2 || typeof patch.grey!=='boolean' || typeof patch.rowToken!=='string' ||
        typeof patch.rowVersion!=='string') return false;
    const cached=cache.get(id);
    paintTripRowGrey(cached,patch);
    if (!cached?.isConnected) paintTripRowGrey(body.querySelector('tr[data-row-number="'+id+'"]'),patch);
    // Keep an older in-flight page response from replacing the current flag.
    for (const patches of greyRowLoads) {
      const current=patches.get(id);
      if (!current || current.rowVersion<patch.rowVersion) patches.set(id,patch);
    }
    return true;
  }
  async function refreshUnloadChoices(row,patch) {
    const client=row?.querySelector('td[data-column="B"]');
    const address=row?.querySelector('td[data-column="K"][data-catalog-id]');
    if (!address || Number(client?.dataset.revision)!==Number(patch.revision)) return;
    address.dataset.choices='[]';
    const response=await fetch(window.VitrineGridScope.url('/api/vitrine/rows',{ids:[Number(patch.row)]}),{credentials:'same-origin'});
    const data=await response.json();
    if (!response.ok || typeof data.html!=='string') return;
    const template=document.createElement('template');
    template.innerHTML='<table><tbody>'+data.html+'</tbody></table>';
    const fresh=template.content.querySelector('td[data-column="K"]');
    const freshClient=template.content.querySelector('td[data-column="B"]');
    if (fresh && freshClient?.dataset.revision===client.dataset.revision) address.dataset.choices=fresh.dataset.choices??'[]';
  }
  const normalizedCatalogName = name => (name ?? '').trim().toLowerCase().replace(/\s+/gu,' ');
  function applyCatalogPatch(row,patch){
    if(!row || patch.kind==='edo-counterparties')return;
    const active=window.VitrineGrid?.editingCell();
    if (patch.kind==='unload-points') {
      const address=row.querySelector('td[data-column="K"]');
      if (document.body.dataset.workspaceTable==='vyvoz' && address && address!==active &&
          !address.hasAttribute('data-unload-redirected') &&
          Number(address.dataset.unloadPrimaryPoint??address.dataset.referenceId)===Number(patch.id)) {
        if (patch.color) address.style.setProperty('--catalog-fill',patch.color);
        else address.style.removeProperty('--catalog-fill');
        window.VitrineDisplay?.paintCell(address);
      }
      return;
    }
    for(const cell of row.querySelectorAll('td[data-catalog-id]')){
      if(String(cell.dataset.catalogId)!==String(patch.catalogId)||cell===active)continue;
      const bindings=patch.bindings||[];
      if(bindings.length&&!bindings.some(binding=>binding.tableSlug===(document.body.dataset.workspaceTable||'vyvoz')&&binding.fieldKey===cell.dataset.column))continue;
      if(cell.dataset.column==='A'||((cell.dataset.column==='K'||cell.dataset.column==='O')&&document.body.dataset.workspaceTable==='vyvoz'))continue;
      if (!cell.dataset.sharedChoices) {
        let choices=[];try{choices=JSON.parse(cell.dataset.choices||'[]');}catch{}
        choices=choices.filter(value=>!(patch.aliases||[patch.beforeName,patch.name]).includes(value));
        if(patch.active!==false&&patch.active!==0)choices.push(patch.name);
        cell.dataset.choices=JSON.stringify([...new Set(choices)]);
      }
      const matchesReference=String(cell.dataset.referenceId)===String(patch.id);
      const coloredCatalog=['E','T','U','U2'].includes(cell.dataset.column)&&document.body.dataset.workspaceTable==='vyvoz';
      const legacyMatch=coloredCatalog&&!Number(cell.dataset.referenceId)&&cell.textContent!==''&&
        [patch.name,patch.beforeName,...(patch.aliases||[])].some(name=>normalizedCatalogName(name)===normalizedCatalogName(cell.textContent));
      if(coloredCatalog&&(matchesReference||legacyMatch)){
        if(patch.color)cell.style.setProperty('--catalog-fill',patch.color);
        else cell.style.removeProperty('--catalog-fill');
        window.VitrineDisplay?.paintCell(cell);
        const saved=remotePatches.get(cell.dataset.row+':'+cell.dataset.column);
        if(saved)saved.catalogFill=patch.color;
      }
      if(matchesReference){
        const key='catalogRevision'+patch.id;
        if(Number(cell.dataset[key]||0)>Number(patch.revision||0))continue;
        cell.dataset[key]=String(patch.revision||0);
        (cell.querySelector('[data-trip-delivered-value]')||cell).textContent=patch.name;
        const saved=remotePatches.get(cell.dataset.row+':'+cell.dataset.column);
        if(saved&&String(saved.referenceId??cell.dataset.referenceId)===String(patch.id))saved.value=patch.name;
      }
    }
  }
  on(window,'vitrine-editor-closed',()=>{for(const row of cache.values())for(const patch of catalogPatches.values())applyCatalogPatch(row,patch);});
  let refreshTask=null,manifestRead=null,refreshAgain=false,manifestDeferred=false,keepAbsoluteTop=false,keepLiveWindow=false,manifestWriteEpoch=0;
  let filterRefresh=0,keepFilteredWindow=false;
  function refreshActiveColumnFilters({keepVisible=false,pickupChanged=false}={}) {
    if (appliedColumnFilters==='{}' && !(pickupChanged && onlyDepotTrips())) return;
    keepFilteredWindow ||= keepVisible;
    clearTimeout(filterRefresh);
    filterRefresh=setTimeout(()=>{
      const keepVisible=keepFilteredWindow;
      keepFilteredWindow=false;
      refreshManifest({keepViewport:true,keepVisible,filtersChanged:true}).catch(report);
    },120);
  }
  const terminalCalculationColumns=new Set([
    'BA','BB','BC','BD','BE','BF','BG','BH','BI','BJ','BK','BL','BV',
    'CJ','CK','CL','CM','CN','CO','CP','CQ','CR','CS','CT','DC','DD','DE','DN','DO',
  ]);
  function refreshTerminalCalculationFilters() {
    const filters=JSON.parse(appliedColumnFilters);
    if (Object.keys(filters).some(column=>terminalCalculationColumns.has(column))) refreshActiveColumnFilters();
  }
  let rowsReloadGeneration=0,loadedReloadGeneration=0,mountedReloadGeneration=0,fullReloadGeneration=0;
  const rowsToReload=new Map();
  const rowRangesToReload=new Map();
  function readRowIdRanges(value) {
    if (!Array.isArray(value) || !value.length) return null;
    let previousEnd=0;
    for (const range of value) {
      if (!Array.isArray(range) || range.length!==2) return null;
      const [start,end]=range;
      if (!Number.isSafeInteger(start) || !Number.isSafeInteger(end) || start<=previousEnd || end<start) return null;
      previousEnd=end;
    }
    return value;
  }
  function rangeContainsRow(ranges,id) {
    let first=0,last=ranges.length-1;
    while (first<=last) {
      const index=Math.floor((first+last)/2);
      const [start,end]=ranges[index];
      if (id<start) last=index-1;
      else if (id>end) first=index+1;
      else return true;
    }
    return false;
  }
  let pendingRestoration=null;
  const localRowWrites=new Map();
  const localCellWrites=new Map();
  const directoryView=Boolean(document.body.dataset.vitrineCatalog);
  const manifestEditorOpen=()=>window.VitrineGrid?.editing() || (directoryView && document.querySelector('dialog[open]'));
  const scopedRefreshBlocked=()=>manifestEditorOpen() || document.querySelector('dialog[open]:not(.vitrine-trip-driver-dialog)');
  function trackWrite(writes,requestId,result) {
    writes.set(requestId,result);
    result.then(()=>setTimeout(()=>{
      if(writes.get(requestId)===result)writes.delete(requestId);
    },30000));
  }
  function refreshAfterCellChange(requestId,refresh) {
    const local=localCellWrites.get(requestId);
    if (!local) return refresh();
    void local.then(confirmed=>{if (!confirmed) refresh();});
  }
  function refreshAfterRowChange(patch,options) {
    const local=localRowWrites.get(patch.requestId);
    const apply=()=>{
      if (patch.action==='setRowGrey' && !patch.insertedRows?.length && applyTripRowGrey(patch)) return;
      return refreshManifest({...options,keepVisible:true});
    };
    if (!local) return Promise.resolve(apply());
    // Another session or a failed local response still receives the event.
    return local.then(confirmed=>{if (!confirmed) return apply();});
  }

  async function projectTripOrder({row,target,order}) {
    if (!activeTrips || !dateLayout || !manifestToday || !order || order.today!==manifestToday ||
        order.today!==window.VitrineCalendar?.todayKey() || typeof order.after!=='boolean' ||
        !Array.isArray(order.slots) || order.slots.length!==2 || !/^[0-9a-f]{64}$/.test(order.signature) || !crypto.subtle ||
        requestedSearch || appliedSearch || appliedTripFilter!==noTripFilter || appliedColumnFilters!=='{}' || onlyDepotTrips()) return null;
    const sourceIndex=positions.get(String(row)),targetIndex=positions.get(String(target));
    if (sourceIndex===undefined || targetIndex===undefined || row===target) return null;
    const from=dateLayout.keyAt(sourceIndex),to=dateLayout.keyAt(targetIndex);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(from) || !/^\d{4}-\d{2}-\d{2}$/.test(to)) return null;
    function members(index,day) {
      let start=index,end=index+1;
      while (start && dateLayout.keyAt(start-1)===day) start--;
      while (end<ids.length && dateLayout.keyAt(end)===day) end++;
      return ids.slice(start,end);
    }
    const crosses=from!==to;
    const fromBefore=members(sourceIndex,from),toBefore=crosses ? members(targetIndex,to) : null;
    const fromAfter=fromBefore.filter(id=>id!==row),toAfter=toBefore?.slice()??fromAfter;
    toAfter.splice(toAfter.indexOf(target)+Number(order.after),0,row);
    // Both sides hash the complete transition without broadcasting the groups' membership or dates.
    const snapshot=[from,to,fromBefore,toBefore,fromAfter,crosses ? toAfter : null,
      [dateLayout.groupSlotProjection(from),crosses ? dateLayout.groupSlotProjection(to) : null],order.slots];
    const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(JSON.stringify(snapshot)));
    if (Array.from(new Uint8Array(digest),byte=>byte.toString(16).padStart(2,'0')).join('')!==order.signature) return null;
    const before={[from]:fromBefore},after={[from]:fromAfter},slots={};
    if (order.slots[0]) slots[from]=order.slots[0];
    if (crosses) {
      before[to]=toBefore;
      after[to]=toAfter;
      if (order.slots[1]) slots[to]=order.slots[1];
    }
    return {before,after,slots};
  }

  async function refreshManifest({keepViewport=false,keepVisible=false,removedRow=null,deletedRows=[],groupDeletion=false,filledDrafts=[],reloadRows=false,rowIds=[],rowRangeSets=[],reordered=false,groups=null,searchGroups=null,orderToday=null,filtersChanged=false,replacePendingRead=false,restoration,scopedRefresh=false}={}){
    keepAbsoluteTop ||= keepViewport;
    keepLiveWindow ||= keepVisible;
    if (reloadRows || rowIds.length || rowRangeSets.length || restoration) rowsReloadGeneration++;
    if (reloadRows) fullReloadGeneration=rowsReloadGeneration;
    for (const id of rowIds) rowsToReload.set(id,rowsReloadGeneration);
    if (rowRangeSets.length) rowRangesToReload.set(rowsReloadGeneration,rowRangeSets);
    if (restoration!==undefined) pendingRestoration=restoration ? {
      values:restoration.values,generation:rowsReloadGeneration,slots:restoration.slots??[],focus:restoration.focus,
      fallbackFocus:restoration.fallbackFocus,
      targets:restoration.targets && new Map(restoration.targets.map(target=>[String(target.row),{
        columns:new Set(target.columns),restored:target.restored,fullRow:target.fullRow
      }]))
    } : null;
    if (filledDrafts.length || filtersChanged || rowIds.length || rowRangeSets.length || restoration) manifestWriteEpoch++;
    const filledByDay=new Map();
    for (const key of filledDrafts) {
      const slot=dateLayout?.draft(String(key));
      if (!slot?.key) continue;
      const current=filledByDay.get(slot.key);
      filledByDay.set(slot.key,{spare:slot.free-3,used:(current?.used??0)+1});
    }
    for (const [day,{spare,used}] of filledByDay) if (used>spare) dayRefills.set(day,used-spare);
    if (removedRow!==null && positions.has(String(removedRow))) removedRows.set(Number(removedRow),false);
    for (const row of deletedRows) {
      if (positions.has(String(row)) || (groupDeletion && row<0)) removedRows.set(Number(row),groupDeletion);
    }
    if(manifestEditorOpen()){manifestDeferred=true;return;}
    if(replacePendingRead) manifestRead?.abort();
    if(refreshTask){refreshAgain=true;return refreshTask;}
    const reorderedGroups=requestedSearch ? (searchGroups?.search===requestedSearch && ids.length<searchGroups.limit ? searchGroups : null) : groups;
    let updated=!internationalRegister && reorderedGroups && !filtersChanged && requestedSearch===appliedSearch &&
      appliedTripFilter===noTripFilter && appliedColumnFilters==='{}' && !onlyDepotTrips() && manifestToday && (!orderToday || orderToday===manifestToday) &&
      dateLayout?.reorderedManifest(ids,reorderedGroups,manifestToday,Boolean(requestedSearch));
    if (updated && requestedSearch && updated.rowIds.length>=searchGroups.limit) updated=null;
    let requestedEpoch=manifestWriteEpoch;
    refreshTask=(async()=>{
      do{
        refreshAgain=false;
        if(manifestEditorOpen()){manifestDeferred=true;return;}
        requestedEpoch=manifestWriteEpoch;
        const reloadGeneration=rowsReloadGeneration;
        const query=requestedSearch;
        const manifestUrl=()=>window.VitrineGridScope.url('/api/workspace/manifest',{rowFilters:true,search:requestedSearch});
        const urlRequested=manifestUrl();
        let result=updated;
        updated=null;
        if (!result) {
          const read=new AbortController();
          manifestRead=read;
          let response;
          try {
            response=await fetch(urlRequested,{credentials:'same-origin',signal:read.signal,
              ...(scopedRefresh ? {headers:{'X-DLTK-Scoped-Live':'1'}} : {})});
            if(query!==requestedSearch||urlRequested!==manifestUrl()||requestedEpoch!==manifestWriteEpoch){refreshAgain=true;continue;}
            result=await response.json();
          } catch (error) {
            if (!read.signal.aborted) throw error;
            refreshAgain=true;
            continue;
          } finally {
            if (manifestRead===read) manifestRead=null;
          }
          if(!response.ok||result.error)throw Object.assign(new Error(result.error?.message||'Не удалось обновить список строк.'),{status:response.status});
          if (scopedRefresh && Array.isArray(result.viewableColumns) &&
              [...table.tHead.querySelectorAll('th[data-column]')].some(header=>!result.viewableColumns.includes(header.dataset.column))) {
            throw Object.assign(new Error('Доступные столбцы изменились. Откройте таблицу заново.'),{status:403});
          }
        } else if (query) {
          // Show the confirmed groups now, then reconcile other matching rows from the full list.
          refreshAgain=true;
        }
        if(query!==requestedSearch||urlRequested!==manifestUrl()||requestedEpoch!==manifestWriteEpoch){refreshAgain=true;continue;}
        if(search&&search.value.trim()!==query)continue;
        if(!Array.isArray(result.rowIds)||result.rowIds.some(id=>!Number.isInteger(id)))throw new Error('Некорректный список строк.');
        if(manifestEditorOpen() || (scopedRefresh && scopedRefreshBlocked())){manifestDeferred=true;return;}
        const next=[...new Set(result.rowIds)];
        const nextDateGroups=result.tripDateGroups??[];
        manifestToday=result.tripDateToday;
        const searchChanged=query!==appliedSearch;
        const tripFilter=tripFilterKey(new URL(urlRequested,location.href).searchParams);
        const columnFilters=JSON.stringify(result.columnFilters??{});
        const pickupFilterChanged=terminalPickupFilter && result.terminalPickupFilter!==undefined &&
          result.terminalPickupFilter!==terminalPickupFilter.dataset.terminalPickupFilter;
        const filterChanged=tripFilter!==appliedTripFilter || columnFilters!==appliedColumnFilters || pickupFilterChanged;
        const selectionChanged=searchChanged || filterChanged;
        window.VitrineColumnFilters?.sync(result.columnFilters??{});
        if (internationalRegister && Array.isArray(result.internationalRequestChoices)) {
          window.VitrineGrid?.updateInternationalRequestChoices?.(result.internationalRequestChoices);
        }
        const generalDraftsChanged=tripDraftBody && result.tripGeneralDrafts &&
          result.tripGeneralDrafts.join(',')!==draftKeys().join(',');
        const structureChanged=next.join(',')!==ids.join(',') || (dateLayout && !dateLayout.agrees(nextDateGroups));
        const replaceRows=reloadGeneration!==loadedReloadGeneration;
        const replaceAllRows=fullReloadGeneration>loadedReloadGeneration;
        if(!searchChanged && !filterChanged && !structureChanged && !replaceRows && !generalDraftsChanged) {
          keepAbsoluteTop=keepLiveWindow=false;
          localDateEdits.clear();
          animateDayRefills();
          continue;
        }
        if (generalDraftsChanged && drafts.some(row=>removedRows.get(Number(row.dataset.rowNumber)) &&
            !result.tripGeneralDrafts.includes(Number(row.dataset.rowNumber)))) {
          await animateRemovedRows(new Set(next.map(String)));
          if (query!==requestedSearch || urlRequested!==manifestUrl() || requestedEpoch!==manifestWriteEpoch) {
            refreshAgain=true;
            continue;
          }
          if (manifestEditorOpen()) {manifestDeferred=true;return;}
        }
        const hadRows=ids.length>0;
        const physicalViewport=captureViewport();
        const preserveViewport=keepAbsoluteTop;
        const preserveLiveWindow=keepLiveWindow && activeTrips && dateLayout && physicalViewport.day && !searchChanged && !filterChanged;
        keepAbsoluteTop=keepLiveWindow=false;
        const previousWindow={first,last,top:physicalViewport.top};
        const viewport=rememberLiveViewport(physicalViewport) ?? physicalViewport;
        const oldPositions=document.body.hasAttribute('data-vitrine-catalog') ? new Map(positions) : null;
        const dateMoves=dateLayout && !searchChanged && !filterChanged && structureChanged && !reordered
          ? tripDateOrigins() : null;
        dateLayout?.replace(next,nextDateGroups);
        if (generalDraftsChanged) syncGeneralDrafts(result.tripGeneralDrafts);
        ids=next;positions.clear();ids.forEach((id,index)=>positions.set(String(id),index));
        if (dateMoves) {
          for (const [id,origin] of dateMoves) {
            const index=positions.get(String(id));
            if (index===undefined || dateLayout.keyAt(index)===origin.date) dateMoves.delete(id);
          }
        }
        localDateEdits.clear();
        manifestVersion++;generation++;navigationGeneration++;navigation=null;pending.clear();loaded.clear();first=last=-1;
        const allowed=new Set(ids);
        window.VitrineGrid?.clearUnavailableSelection?.(allowed);
        if (tripGrid && selectionChanged) window.VitrineRange?.clearSelection?.();
        const reloadRanges=[...rowRangesToReload.values()].flat();
        // Explicit trip rows are identical across searches and filters within the same view.
        const discardSelectionRows=!tripGrid && selectionChanged;
        for(const id of cache.keys())if(replaceAllRows||rowsToReload.has(id)||reloadRanges.some(ranges=>rangeContainsRow(ranges,id))||discardSelectionRows||!allowed.has(id)||oldPositions&&oldPositions.get(String(id))!==positions.get(String(id)))cache.delete(id);
        for (const [id,ticket] of rowsToReload) if (ticket<=reloadGeneration) rowsToReload.delete(id);
        for (const ticket of rowRangesToReload.keys()) if (ticket<=reloadGeneration) rowRangesToReload.delete(ticket);
        loadedReloadGeneration=reloadGeneration;
        if(searchChanged){
          appliedSearch=query;
          syncSearchHistory();
        }
        appliedTripFilter=tripFilter;
        appliedColumnFilters=columnFilters;
        if (pickupFilterChanged) {
          terminalPickupFilter.dataset.terminalPickupFilter=result.terminalPickupFilter;
          terminalPickupFilter.dispatchEvent(new Event('vitrine:terminal-pickup-filter-changed'));
        }
        setCounts();
        const restoredFocus=pendingRestoration?.focus;
        const keepRestoredFocus=restoredFocus && document.activeElement===restoredFocus && positions.has(restoredFocus.dataset.row);
        const restoredTargets=pendingRestoration?.targets;
        const keepUnchangedWindow=Boolean(restoredTargets?.size) && !structureChanged &&
          ![...restoredTargets.keys()].some(row=>positions.has(row));
        const top=hadRows && (preserveViewport || keepRestoredFocus || keepUnchangedWindow) && !preserveLiveWindow && !selectionChanged
          ? physicalViewport.top : viewportTop(preserveLiveWindow ? physicalViewport : viewport);
        if (preserveLiveWindow && keepMountedTripWindow(previousWindow,top,reloadGeneration)) continue;
        viewportPlan={top,left:!hadRows && ids.length ? viewport.left : undefined,dateMoves,
          keepFocus:preserveLiveWindow||scopedRefresh||keepRestoredFocus||keepUnchangedWindow,scopedRefresh,selectionChanged,
          fallbackFocus:keepUnchangedWindow ? pendingRestoration.fallbackFocus : null,
          clampViewport:Boolean(pendingRestoration) && Boolean(query || tripFilter!==noTripFilter || columnFilters!=='{}' || onlyDepotTrips())};
        await render();
      }while(refreshAgain);
    })().finally(()=>{
      refreshTask=null;
      if (!manifestDeferred && requestedEpoch===manifestWriteEpoch) dayRefills.clear();
    });
    return refreshTask;
  }
  function syncSearchHistory() {
    if (preparingView || (scope && !scope.ownsHistory())) return;
    const url=new URL(location.href);
    if ((url.searchParams.get('q') ?? '')===appliedSearch) return;
    if (appliedSearch) url.searchParams.set('q',appliedSearch);
    else url.searchParams.delete('q');
    history.replaceState(history.state,'',url);
  }
  async function refreshAfterViewRollback() {
    if (refreshTask) await refreshTask.catch(() => {});
    if (!scope?.inactive) await refreshManifest({reloadRows:true,keepViewport:true});
  }
  async function refreshScopedWindow() {
    if (!usable() || preparingView || document.hidden || refreshTask || window.VitrineViewLifecycle?.busy ||
        scopedRefreshBlocked() || window.VitrineGrid?.rangeBusy()) return;
    const mounted=[...body.querySelectorAll('tr[data-row-number]')].filter(row=>Number(row.dataset.rowNumber)>0);
    const viewport=rowViewport();
    const visible=mounted.filter(row=>visibleRowRect(row,viewport));
    const rowIds=[...new Set([...visible,...mounted])].slice(0,100).map(row=>Number(row.dataset.rowNumber));
    for (const [id,row] of cache) if (!row.isConnected) cache.delete(id);
    loaded.clear();
    try {
      await refreshManifest({rowIds,keepViewport:true,keepVisible:true,scopedRefresh:true});
      return table.isConnected && usable();
    }
    catch (error) { report(error); }
  }
  function refreshDriverProfiles(driverIds,{undone=false}={}) {
    if (directoryView || document.body.dataset.workspaceTable!=='vyvoz') return;
    const changed=new Set(driverIds.map(Number));
    if (undone) {
      for (const [key,patch] of catalogPatches) {
        if (patch.kind==='fleet-drivers' && changed.has(Number(patch.id))) catalogPatches.delete(key);
      }
    }
    const rowIds=[];
    for (const [id,row] of cache) {
      if (!row.querySelector('td[data-column="O"],td[data-column="P"],td[data-column="Q"],td[data-column="R"]')) continue;
      const driver=Number(row.querySelector('td[data-column="P"]')?.dataset.referenceId);
      if (!driver || changed.has(driver)) rowIds.push(id);
    }
    if (rowIds.length || requestedSearch) refreshManifest({keepViewport:true,keepVisible:true,rowIds}).catch(report);
  }
  let tripDateFrame=0;
  function refreshTripDates(cell) {
    if (!dateLayout) return;
    localDateEdits.add(Number(cell.dataset.row));
    queueTripManifestRefresh();
  }
  function queueTripManifestRefresh() {
    manifestWriteEpoch++;
    if (tripDateFrame) return;
    tripDateFrame=requestAnimationFrame(()=>{
      tripDateFrame=0;
      refreshManifest({keepViewport:true}).catch(report);
    });
  }
  function resumeManifest() {
    if (!manifestDeferred || manifestEditorOpen()) return;
    manifestDeferred=false;
    refreshManifest().catch(report);
  }
  on(window,'vitrine-editor-closed',resumeManifest);
  if (['terminals-main','terminal-discounts'].includes(document.body.dataset.vitrineCatalogKind)) {
    on(window,'workspace:event',({detail})=>{
      if (detail?.event==='terminal-tariffs.changed' && String(detail.data?.catalogId)===pageParams.get('id')) {
        refreshManifest({keepViewport:true,reloadRows:true}).catch(report);
      }
    });
  }
  const directoryLive=document.getElementById('vitrine-directory-live');
  if (directoryLive) {
    const {key,catalogId,unloadCatalogId}=JSON.parse(directoryLive.content);
    const kind=document.body.dataset.vitrineCatalogKind;
    const directory=document.body.dataset.vitrineCatalog;
    let updatePending=false, timer=null;
    function scheduleDirectoryRefresh() {
      if (!updatePending || timer!==null) return;
      timer=setTimeout(()=>{
        timer=null;
        if (document.hidden || document.querySelector('dialog[open]') || window.VitrineGrid?.editing()) return;
        if (window.VitrineGrid?.rangeBusy()) {scheduleDirectoryRefresh();return;}
        updatePending=false;
        refreshManifest({keepViewport:true,reloadRows:true}).catch(report);
      },150);
    }
    on(window,'workspace:event',({detail})=>{
      const {event,data}=detail;
      if (!data) return;
      const matchesCatalog=id=>Boolean(id) && (id===catalogId || id===unloadCatalogId);
      const relevant=event==='catalog.changed' && (matchesCatalog(data.catalogId) || (kind==='unload-points' && data.kind==='clients')) ||
        event==='directory.changed' && (data.key===key || matchesCatalog(data.key)) ||
        event==='users.changed' && directory==='employees' ||
        event==='roles.changed' && (directory==='roles' || directory==='employees');
      if (!relevant) return;
      updatePending=true;
      scheduleDirectoryRefresh();
    });
    on(window,'vitrine-editor-closed',scheduleDirectoryRefresh);
    on(document,'close',()=>{resumeManifest();scheduleDirectoryRefresh();},true);
    on(document,'visibilitychange',scheduleDirectoryRefresh);
  }
  const fleetDocumentRequests=new WeakMap();
  function fleetDocumentCell(rowNumber) {
    return cache.get(Number(rowNumber))?.querySelector('td[data-fleet-documents-visible]');
  }

  function applyFleetDocuments(rowNumber,value,cleared=false) {
    const cell=fleetDocumentCell(rowNumber);
    if (!cell) return;
    fleetDocumentRequests.delete(cell);
    if (cell.textContent===value) return;
    cell.textContent=value;
    if (value) cell.removeAttribute('aria-label');
    else cell.setAttribute('aria-label',cell.dataset.emptyLabel);
    cell.classList.remove('just-saved','just-remote','just-cleared','just-restored');
    void cell.offsetWidth;
    cell.classList.add(cleared ? 'just-cleared' : 'just-saved');
  }

  async function refreshFleetDocuments(rowNumber,cleared=false) {
    const cell=fleetDocumentCell(rowNumber);
    if (!cell) return;
    const request=Symbol();
    fleetDocumentRequests.set(cell,request);
    const url=window.VitrineGridScope.url('/api/vitrine/rows',{ids:[Number(rowNumber)],rowFilters:true,fleetDocuments:true});
    const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
    const data=await response.json();
    if (!response.ok || typeof data.value!=='string') throw new Error(data.error?.message || 'Не удалось обновить ПД.');
    if (fleetDocumentCell(rowNumber)===cell && fleetDocumentRequests.get(cell)===request) {
      applyFleetDocuments(rowNumber,data.value,cleared);
    }
  }

  const storageRequests=new Map();
  let storageFrame=0;
  function refreshTripStorage(rowNumber,column) {
    if (column==='BL') refreshTerminalCalculationFilters();
    const row=Number(rowNumber);
    const element=cache.get(row);
    if (row<=0 || !element) return;
    const wantServices=['B','BL','AZ'].includes(column);
    const serviceFields='td[data-trip-service-result],td[data-trip-storage-date]';
    const terminalField='td[data-trip-terminal-field]';
    const margin=element.querySelector('td[data-trip-margin-color]');
    const refreshMargin=margin && ['B','F','W','X','Y'].includes(column);
    const calculated=[...element.querySelectorAll('td[data-derived-source="Тарифы терминалов"],td[data-derived-source="Расчёт рейса"],'+serviceFields+','+terminalField)];
    const invoiceComparison=element.querySelector('[data-invoice-comparison]') &&
        ['X','Y','B','E','I','AZ','BA','BB','BD','BL','CV','CX','CZ','DB'].includes(column);
    if (!calculated.some(cell=>cell.dataset.derivedFrom?.split(' ').includes(column)
      || (column==='E' && cell.matches(terminalField))
      || (wantServices && (cell.dataset.column==='BL' || cell.matches(serviceFields)))) && !invoiceComparison && !refreshMargin) return;
    storageRequests.set(row,{element,calculated,margin});
    if (storageFrame) return;
    storageFrame=requestAnimationFrame(async()=>{
      storageFrame=0;
      const requested=[...storageRequests.entries()].filter(([,request])=>!request.sent);
      for (const [,request] of requested) request.sent=true;
      for (let start=0; start<requested.length; start+=100) {
        const batch=requested.slice(start,start+100);
        try {
          const url=window.VitrineGridScope.url('/api/vitrine/rows',{ids:batch.map(([id])=>id),rowFilters:true,tripStorage:true});
          const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
          const data=await response.json();
          if (!response.ok) throw new Error(data.error?.message || 'Не удалось обновить сумму хранения.');
          for (const [id,request] of batch) {
            if (storageRequests.get(id)!==request || cache.get(id)!==request.element) continue;
            if (request.margin && Object.hasOwn(data.marginColors??{},id)) {
              request.margin.dataset.tripMarginColor=data.marginColors[id];
            }
            const terminalBlocked=data.terminalFieldsBlocked?.[id]===true;
            request.element.toggleAttribute('data-trip-terminal-fields-blocked',terminalBlocked);
            const terminalButton=request.element.querySelector('[data-trip-services-button]');
            if (terminalButton) terminalButton.hidden=terminalBlocked;
            const comparison=data.invoiceComparisons?.[id];
            for (const [group,state] of Object.entries(comparison?.groups??{})) {
              patchInvoiceComparison(id,group,state,comparison.rowVersion);
            }
            for (const cell of request.calculated) {
              const result=data.calculations?.[id]?.[cell.dataset.column];
              if (!result || (result.revision!==undefined && Number(cell.dataset.revision)>result.revision)) continue;
              if (cell.matches(terminalField) && !cell.matches('[data-derived-source],[data-readonly-cell]')) {
                cell.toggleAttribute('aria-readonly',terminalBlocked);
                if (terminalBlocked) cell.setAttribute('aria-readonly','true');
              }
              if (result.revision!==undefined) {
                cell.dataset.revision=String(result.revision);
                cell.classList.toggle('local-edited',result.edited);
              }
              const output=cell.querySelector('[data-trip-services-value],[data-settlement-amount],[data-trip-delivered-value]')||cell;
              output.textContent=result.value;
              updateSettlementAmount(output,result.value);
              if (cell.dataset.column==='BL' && terminalButton) {
                if (result.copyVersion) terminalButton.dataset.tripServicesCopyVersion=result.copyVersion;
                else delete terminalButton.dataset.tripServicesCopyVersion;
              }
              const clientTotal=cell.querySelector('[data-trip-services-client-total]');
              if (clientTotal) {
                const processing=cell.querySelector('[data-trip-services-client-processing]');
                const storagePending=cell.querySelector('[data-trip-services-storage-pending]');
                const pending=result.pendingClientProcessing!=null;
                clientTotal.hidden=result.clientTotal==null || pending;
                clientTotal.textContent=result.clientTotal==null ? '' : ' / '+result.clientTotal;
                updateSettlementAmount(clientTotal,result.clientTotal);
                if (processing && storagePending) {
                  processing.hidden=storagePending.hidden=!pending;
                  processing.textContent=pending ? ' / '+result.pendingClientProcessing : '';
                  storagePending.textContent=pending ? (result.storagePendingNote || 'Хранение ещё не рассчитано') : '';
                  storagePending.title=storagePending.textContent;
                }
              }
              if (typeof result.label==='string') {
                cell.dataset.emptyLabel=result.label;
                if (result.value) cell.removeAttribute('aria-label');
                else cell.setAttribute('aria-label',result.label);
              }
            }
          }
        } catch (error) {
          report(error);
        } finally {
          for (const [id,request] of batch) if (storageRequests.get(id)===request) storageRequests.delete(id);
        }
      }
    });
  }

  function refreshTripStorageTariffs(catalogId) {
    refreshTerminalCalculationFilters();
    for (const [id,row] of cache) {
      const terminal=row.querySelector('td[data-column="E"]');
      if (Number(terminal?.dataset.catalogId)!==catalogId) continue;
      if (['BA','BB','BD'].every(column=>row.querySelector('td[data-column="'+column+'"]')?.textContent.trim())) {
        refreshTripStorage(id,'E');
      }
    }
  }

  window.VitrineRows=Object.freeze({
    captureRestoration,
    refreshManifest,
    projectTripOrder,
    readRowIdRanges,
    syncSearchHistory,
    refreshAfterViewRollback,
    refreshActiveColumnFilters,
    trackRowWrite:(requestId,result)=>trackWrite(localRowWrites,requestId,result),
    trackCellWrite:(requestId,result)=>trackWrite(localCellWrites,requestId,result),
    refreshAfterCellChange,
    updateSettlementAmount,
    patchInvoiceResults,
    patchInvoiceComparison,
    applyRowToken,
    applyTripRowGrey,
    setTripRowGreyFlag,
    refreshAfterRowChange,
    animateRowRemoval,
    moveRow,
    visibleRowRect,
    flashInsertedTrips,
    refreshTripDates,rowViewport,resolvePasteCell,refreshScopedWindow,refreshDriverProfiles,
    jumpToTripDay,tripDayJumpBlocked,
    currentTripDay:()=>captureViewport().day ?? null,
    dayPasteRows:(anchor,count,insertBefore)=>activeTrips ? dateLayout?.pasteRows(anchor,count,insertBefore) : undefined,
    neighboringTripTarget(row,down,canChangeDay) {
      if (!dateLayout) return null;
      if (deferredDraftKeys?.includes(row)) mountGeneralDrafts();
      const index=drafts.findIndex(draft=>draft.dataset.rowNumber===row);
      if (index<0) return dateLayout.neighboringTarget(row,down,canChangeDay);
      const adjacent=drafts[index+(down ? 1 : -1)];
      if (adjacent) return {target:null,date:'general',draftSlot:Number(adjacent.dataset.rowNumber),after:down};
      if (down || !canChangeDay) return null;
      const target=dateLayout.dragTarget(dateLayout.length-1,false)??dateLayout.dragTarget(dateLayout.length-2,false);
      return target ? {target:target.row,date:target.day,after:false,
        ...(target.slotKey ? {draftSlot:Number(target.slotKey)} : {})} : null;
    },
    tripDragUnit(row) {
      const {tripDateDivider,rowNumber}=row.dataset;
      if (tripDateDivider) return dateLayout?.dayUnits(tripDateDivider);
      const unit=dateLayout?.rowUnit(rowNumber);
      const draft=drafts.indexOf(row);
      return unit ?? (draft<0 ? undefined : dateLayout.length+draft);
    },
    tripDragLayout(source,target) {
      const draft=drafts.findIndex(row=>row.dataset.rowNumber===source);
      if (draft<0) return dateLayout?.dragLayout(source,target,
        Boolean(appliedSearch || appliedTripFilter!==noTripFilter || appliedColumnFilters!=='{}'),manifestToday);
      const sourceUnit=dateLayout.length+draft;
      if (!target) return {destination:sourceUnit,offset:()=>0};
      const boundary=target.boundary+Number(Boolean(target.slotKey && target.after));
      return {destination:boundary-Number(sourceUnit<boundary),offset:unit=>Number(unit>=boundary)-Number(unit>sourceUnit)};
    },
    tripDragPlane(x,y,previous) {
      // The row group stays in normal flow while preview transforms its children.
      const bounds=body.getBoundingClientRect();
      const offset=y-bounds.top;
      const unit=unitAtOffset(offset);
      const after=offset>(unitOffset(unit)+unitOffset(unit+1))/2;
      function hit(at,after) {
        if (at>=first && at<last) return dateLayout?.dragTarget(at,after);
        if (at>=(dateLayout?.length??0) && at<(dateLayout?.length??0)+draftCount()) mountGeneralDrafts();
        const draft=drafts[at-(dateLayout?.length??0)];
        return draft ? {unit:at,day:'general',row:null,slotKey:draft.dataset.rowNumber,boundary:at,after} : null;
      }
      const target=hit(unit,after);
      const inside=x>=bounds.left && x<bounds.right && Boolean(target);
      const cached=previous && hit(previous.unit,previous.after);
      const sameTarget=Boolean(cached && cached.day===previous.day && cached.boundary===previous.boundary &&
        cached.row===previous.row && cached.slotKey===previous.slotKey);
      return {top:bounds.top,height,inside,sameTarget,target:inside ? target : null};
    },
    refreshTripStorage,
    refreshTripStorageTariffs,
    refreshFleetDocuments,
    applyFleetDocuments,
    updateVehicleDriver,
    exportRows,
    rangeRows,
    cachedRangeRows,
    readRangeRows,
    reportHiddenPastedRows(rowIds){
      if (!appliedSearch && appliedTripFilter===noTripFilter && appliedColumnFilters==='{}' && !onlyDepotTrips()) return;
      const hidden=rowIds.filter(row=>!positions.has(String(row)));
      if (!hidden.length) return;
      const message=rowIds.length===1
        ? 'Рейс №'+hidden[0]+' сохранён. Его скрывает текущий поиск или фильтр.'
        : 'Скрытых поиском или фильтрами рейсов после вставки — '+hidden.length+'.';
      window.PlanexNotifications.show({tone:'info',message});
    },
    tripDraftKeys:()=>tripDraftBody ? [...draftKeys()] : [],
    freshRangeRows:async keys=>Array.from((await fetchRows(keys.map(Number),appliedSearch)).rows),
    revealRangeEnd,
    invalidateRangeRows,
    visibleColumns,
    replaceUnloadChoices(groups,clients){
      for (const row of cache.values()) {
        const client=row.querySelector('td[data-column="B"]');
        const address=row.querySelector('td[data-column="K"][data-catalog-id]:not([data-catalog-id="0"])');
        if (!client || !address) continue;
        const name=client.textContent.trim().replace(/\s+/g,' ').toLocaleLowerCase('ru');
        const referenceId=Number(client.dataset.referenceId);
        if (!referenceId && clients===null) continue;
        const id=referenceId || (Object.hasOwn(clients,name) ? clients[name] : null);
        address.dataset.choices=JSON.stringify(groups[id ? 'id:'+id : 'name:'+name]??[]);
      }
    },
    filterDirectory(query,{force=false}={}){
      const replacePendingRead=force || query!==requestedSearch;
      requestedSearch=query;
      if(!force&&!replacePendingRead&&refreshTask)return query!==appliedSearch ? refreshTask : undefined;
      if(force||query!==appliedSearch||refreshTask)return refreshManifest({replacePendingRead});
    },
    catalogPatch(patch){
      if(!patch.catalogId||!patch.id||typeof patch.name!=='string')return;
      const key=patch.catalogId+':'+patch.id,old=catalogPatches.get(key);
      if(old&&Number(old.revision||0)>Number(patch.revision||0))return;
      patch={...patch,aliases:[...new Set([...(old?.aliases||[]),patch.beforeName,patch.name])]};
      catalogPatches.set(key,patch);window.VitrineGrid?.patchSharedOptions(patch);
      for(const row of cache.values())applyCatalogPatch(row,patch);
      if (patch.driverPhonesChanged || patch.kind==='fleet-drivers' && patch.beforeName!==patch.name) refreshDriverProfiles([patch.id]);
    },
    patch(patch){
      const key=patch.row+':'+patch.column,old=remotePatches.get(key);
      if(!old||Number(old.revision)<Number(patch.revision))remotePatches.set(key,patch);
      const row=cache.get(Number(patch.row));
      applyPatch(row,patch);
      if(patch.column==='B'&&document.body.dataset.workspaceTable==='vyvoz')refreshUnloadChoices(row,patch).catch(report);
      for(const item of catalogPatches.values())applyCatalogPatch(row,item);
    },
    activate:(cell,action)=>activate(cell,action).catch(report),
    resolveCell:cell=>cache.get(Number(cell.dataset.row))?.querySelector('td[data-column="'+cell.dataset.column+'"]')||cell,
    move(cell,dr,dc,wrap){const columns=visibleColumns();let r=(navigation?.r??rowIndex(cell))+dr,c=(navigation?.c??columns.indexOf(cell.dataset.column))+dc;if(wrap&&c<0){r--;c=columns.length-1;}if(wrap&&c>=columns.length){r++;c=0;}return go(cell,r,c);},
    edge(cell,end,full){const columns=visibleColumns();return go(cell,full?(end?dataRowCount()+draftCount()-1:0):rowIndex(cell),end?columns.length-1:0);},
    async ready() {
      await initialView;
      if (viewError) throw viewError;
    },
    finishViewMount() {
      preparingView=false;
      rememberPosition();
    },
    get total(){return ids.length;}
  });
  if (deferredDraftKeys && typeof IntersectionObserver==='function') {
    on(tripDraftBody,'focusin',mountGeneralDrafts);
    draftObserver=new IntersectionObserver(entries=>{
      if (usable() && entries.some(entry=>entry.isIntersecting)) mountGeneralDrafts();
    },{root:scroll,rootMargin:'192px 0px'});
    scope?.observe(draftObserver);
    draftObserver.observe(tripDraftBody);
  } else mountGeneralDrafts();
  if (startup && startup.length===windowLength() && body.children.length-2===startup.end-startup.start) {
    first=startup.start;last=startup.end;
    const startRecord=dateLayout?.firstRecord(first)??first;
    const endRecord=dateLayout?.firstRecord(last)??last;
    windowStartPage=Math.floor(startRecord/pageSize);
    windowEndPage=endRecord>startRecord ? Math.floor((endRecord-1)/pageSize) : windowStartPage-1;
    dateLayout?.refreshToday(body);
    if (!preparingView && lastLiveViewport && (window.VitrinePageNavigation?.importedTripViewport
      || (internationalRegister && startup.openAtEnd))) {
      viewportPlan={top:viewportTop(lastLiveViewport),left:lastLiveViewport.left};
    } else {
      applyViewport(startup);
      window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
      focusFirstTripRow();
      prepared?.();
    }
  } else if (lastLiveViewport) {
    viewportPlan={top:viewportTop(lastLiveViewport),left:lastLiveViewport.left};
  } else if (activeTrips) {
    const today=dateLayout?.dayUnits(manifestToday);
    if (today!==undefined) viewportPlan={top:today*height};
  }
  if (!preparingView && table.hasAttribute('data-vitrine-login-arrival')) {
    const url=new URL(location.href);
    url.searchParams.delete('from');
    url.searchParams.delete('viewport');
    history.replaceState(history.state,'',url);
  }
  if (first!==0 || last!==0) render();
}, ['VitrineRows']);
