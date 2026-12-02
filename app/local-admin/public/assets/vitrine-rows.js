'use strict';
(() => {
  const table=document.querySelector('.vitrine-table'),body=document.getElementById('vitrine-rows'),scroll=document.querySelector('.vitrine-table-scroll');
  if(!table||!body||!scroll)return;
  let ids=[];try{ids=JSON.parse(document.getElementById('vitrine-row-manifest').content);}catch{}
  const drafts=Array.from(document.querySelectorAll('[data-draft-slot]'));
  const tripDraftBody=document.querySelector('[data-trip-drafts]');
  const inlineDraftTemplate=tripDraftBody ? drafts[0].cloneNode(true) : null;
  const dateLayout=window.VitrineTripDateGroups?.create(ids,tripDraftBody?.hasAttribute('data-trip-day-drafts'));
  const tripDateMeta=document.getElementById('vitrine-trip-date-groups');
  let manifestToday=tripDateMeta?.dataset.today;
  if (dateLayout) {
    const checkTripDay=()=>{
      const today=dateLayout.refreshToday(body);
      if (manifestToday && today!==manifestToday) refreshManifest({keepViewport:true}).catch(report);
    };
    setInterval(checkTripDay,60000);
    document.addEventListener('visibilitychange',()=>{
      if (!document.hidden) checkTripDay();
    });
  }
  const inlineDraftRows=new Map();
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
  let appliedTripFilter=tripFilterKey(new URLSearchParams(location.search));
  let appliedColumnFilters=document.getElementById('vitrine-column-filters')?.content ?? '{}';
  const draftIndex=cell=>drafts.indexOf(cell.closest?.('[data-draft-slot]'));
  const dataRowCount=()=>dateLayout?.rowKeys.length ?? ids.length;
  const rowIndex=cell=>dateLayout?.rowIndex(cell.dataset.row) ?? positions.get(cell.dataset.row) ?? dataRowCount()+draftIndex(cell);
  function setCounts() {
    table.dataset.totalRows=String(ids.length);
    if (directoryRowCount && directoryRowCount.textContent!==table.dataset.totalRows) {
      directoryRowCount.textContent=table.dataset.totalRows;
    }
    table.setAttribute('aria-rowcount',String(dataRowCount()+drafts.length+1));
    drafts.forEach((row,index)=>row.setAttribute('aria-rowindex',String(dataRowCount()+index+2)));
    if (empty) {
      const filtered=appliedSearch || appliedColumnFilters!=='{}';
      empty.hidden = Boolean(dateLayout?.length || ids.length || (drafts.length>0 && !filtered));
      empty.textContent = filtered ? 'По вашему запросу ничего не найдено.' : 'В таблице пока нет строк для отображения.';
    }
  }
  const positions=new Map(ids.map((id,index)=>[String(id),index]));
  const remotePatches=new Map(),catalogPatches=new Map();
  const pageSize=Number(table.dataset.rowPageSize)||100,cache=new Map(),loaded=new Map(),pending=new Map();
  const compactWindow=table.hasAttribute('data-row-page-size');
  const openAtLastRow=table.hasAttribute('data-open-at-last-row');
  const openUnfiltered=openAtLastRow && !appliedSearch && appliedTripFilter===noTripFilter && appliedColumnFilters==='{}';
  const centerOnLogin=openUnfiltered && table.hasAttribute('data-center-on-login');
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
  const initial=Array.from(body.querySelectorAll('[data-vitrine-row]'));
  for (const row of initial) {
    updateVehicleDriver(row);
    cache.set(Number(row.dataset.rowNumber),row);
  }
  const initialStart=positions.get(initial[0]?.dataset.rowNumber) ?? 0;
  for (let start=initialStart;start<initialStart+initial.length;start+=pageSize) {
    if (!ids.slice(start,start+pageSize).every(id=>cache.has(id))) break;
    loaded.set(start/pageSize,true);
  }
  let height=initial[0]?.getBoundingClientRect().height||32,headHeight=table.querySelector('thead').getBoundingClientRect().height,generation=0,frame=0,first=-1,last=-1,navigation=null,navigationGeneration=0,mounts=0,lastScrollTop=scroll.scrollTop,manifestVersion=0;
  const top=document.createElement('tr'),bottom=document.createElement('tr'),tail=document.createElement('tr');
  for(const spacer of [top,bottom,tail]){spacer.dataset.virtualSpacer='';spacer.setAttribute('aria-hidden','true');const cell=document.createElement('td');cell.colSpan=table.querySelectorAll('thead th:not([hidden])').length;spacer.append(cell);}
  setCounts();
  table.setAttribute('aria-colcount',String(table.querySelectorAll('thead th').length));
  function report(error){window.PlanexNotifications.show({tone:'danger',message:error.message||'Не удалось загрузить строки. Повторите прокрутку.'});}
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
  function buildInlineDraft(key,slot) {
    const row=inlineDraftTemplate.cloneNode(true);
    row.dataset.rowNumber=key;
    row.dataset.tripDraftDate=slot.key;
    row.setAttribute('aria-label','Новая строка на '+slot.key);
    for (const cell of row.querySelectorAll('td[data-edit-cell]')) {
      cell.dataset.row=key;
      cell.tabIndex=-1;
    }
    return row;
  }
  function mountedInlineDraft(key) {
    const slot=dateLayout.draft(key);
    const row=inlineDraftRows.get(key) ?? buildInlineDraft(key,slot);
    if (slot.anchor!==null) row.dataset.tripDraftAnchor=String(slot.anchor);
    else delete row.dataset.tripDraftAnchor;
    row.setAttribute('aria-rowindex',String(dateLayout.rowIndex(key)+2));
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
  function tripDateOrigins(focus) {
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
    if (focus?.originalDate) {
      origins.set(focus.row,{date:focus.originalDate,top:focus.screenTop,
        offset:focus.startScroll+focus.offset,remote:false});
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
  async function fetchRows(wanted, search){
    const url=window.VitrineGridScope.url('/api/vitrine/rows',{rowFilters:true,ids:wanted,search});
    const response=await fetch(url,{credentials:'same-origin'});
    const result=await response.json();
    if(!response.ok||result.error)throw new Error(result.error?.message||'Не удалось загрузить строки.');
    if(!Array.isArray(result.rowIds)||typeof result.html!=='string')throw new Error('Не удалось прочитать строки таблицы.');
    const template=document.createElement('template');
    template.innerHTML='<table><tbody>'+result.html+'</tbody></table>';
    const rows=template.content.querySelectorAll('[data-vitrine-row]');
    for (const row of rows) updateVehicleDriver(row);
    return {rowIds:result.rowIds, rows};
  }
  async function exportRows(columns){
    const selectedIds=[...ids], search=appliedSearch, values=new Map(), missing=[];
    function capture(row){
      const cells=new Map(Array.from(row.querySelectorAll('td[data-column]'),cell=>{
        const value=cell.dataset.tripPersonName ?? cell.querySelector('[data-trip-vehicle-value]')?.textContent ?? cell.textContent;
        if (cell.dataset.compactInput==='decimalMoney' && value.trim()!=='') {
          const amount=Number(value.replace(/[ \u00a0\u202f]/g,'').replace(',','.'));
          if (Number.isFinite(amount)) return [cell.dataset.column,amount];
        }
        return [cell.dataset.column,value];
      }));
      values.set(Number(row.dataset.rowNumber),[row.querySelector('th')?.firstChild?.textContent ?? '',...columns.map(column=>cells.get(column) ?? '')]);
    }
    for(const id of selectedIds){
      const row=cache.get(id);
      if(row)capture(row);
      else missing.push(id);
    }
    const exportBatchSize=100;
    for(let start=0;start<missing.length;start+=exportBatchSize){
      const result=await fetchRows(missing.slice(start,start+exportBatchSize),search);
      for(const row of result.rows)capture(row);
    }
    if(values.size!==selectedIds.length)throw new Error('Состав таблицы изменился. Скачайте Excel ещё раз.');
    return selectedIds.map(id=>values.get(id));
  }
  async function page(number){
    if(loaded.has(number)){loaded.delete(number);loaded.set(number,true);return;}
    if(pending.has(number))return pending.get(number);
    const wanted=ids.slice(number*pageSize,(number+1)*pageSize);
    const requested=tripDateMeta ? wanted.filter(id=>!cache.has(id)) : wanted;
    if(!requested.length){
      if(wanted.length)loaded.set(number,true);
      return;
    }
    const task=(async()=>{
      const version=manifestVersion;
      const statusVersion=statusCatalogVersion;
      const result=await fetchRows(requested,appliedSearch);
      if(version!==manifestVersion){queue();return;}
      if(statusVersion!==statusCatalogVersion)return page(number);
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
      for(const row of result.rows){const id=Number(row.dataset.rowNumber);const old=cache.get(id);if(!old?.isConnected){for(const patch of remotePatches.values())if(Number(patch.row)===id)applyPatch(row,patch);for(const patch of catalogPatches.values())applyCatalogPatch(row,patch);cache.set(id,row);}}
      loaded.set(number,true);prune();
    })().finally(()=>{if(pending.get(number)===task)pending.delete(number);});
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
  const removedRows=new Set();
  async function animateRowRemoval(row) {
    if (!row?.isConnected) return;
    row.dataset.tripRowRemoving='';
    const animation=row.getAnimations().find(item=>item.animationName==='vitrine-trip-row-remove');
    if (animation) await Promise.allSettled([animation.finished]);
  }
  async function animateRemovedRows() {
    const animations=[];
    for (const id of removedRows) {
      if (positions.has(String(id))) continue;
      const row=body.querySelector('tr[data-row-number="'+id+'"]');
      if (row) animations.push(animateRowRemoval(row));
      else removedRows.delete(id);
    }
    await Promise.all(animations);
  }
  function clearRemovedRows() {
    for (const id of removedRows) if (!positions.has(String(id))) removedRows.delete(id);
  }
  function stamp(spacer,size){spacer.hidden=size===0;spacer.firstElementChild.style.setProperty('--spacer-height',size+'px');}
  const availableHeight=()=>scroll.clientHeight-headHeight;
  // Only the login arrival adds space to center the last row of a short table.
  let endPadding=centerOnLogin ? Math.max(0,(availableHeight()-height)/2) : 0;
  const windowLength=()=>dateLayout?.length??ids.length;
  const lastRowUnits=dateLayout?.units(Math.max(0,ids.length-1))??ids.length-1;
  let startPadding=centerOnLogin ? Math.max(0,availableHeight()/2-(lastRowUnits+.5)*height) : 0;
  const rowOffset=index=>startPadding+(dateLayout?.units(index)??index)*height;
  const viewportIndex=(top=scroll.scrollTop)=>dateLayout
    ? dateLayout.indexAt(top-startPadding,height,ids.length)
    : Math.max(0,Math.min(ids.length-1,Math.floor((top-startPadding)/height)));
  function stampEnd(end) {
    stamp(bottom,(windowLength()-end)*height+(tripDraftBody ? 0 : endPadding));
    if(tripDraftBody)stamp(tail,Math.max(0,endPadding-drafts.length*height));
  }
  // The fetched rows contain saved state. Keep interactive state owned by the mounted grid.
  const liveRowAttributes=new Set(['tabindex','aria-selected','aria-rowindex','aria-expanded',
    'data-vitrine-range','data-vitrine-range-edges','data-vitrine-copy-error','data-vitrine-row-selected',
    'data-vitrine-row-moving','data-trip-row-reordered','data-trip-row-removing','data-trip-row-inserted','data-quick-drop']);
  const savedAnimations=['just-saved','just-remote','just-cleared','just-restored'];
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
  const restorationValue=cell=>JSON.stringify([cell.textContent,cell.style.getPropertyValue('--order-status-fill'),
    cell.style.getPropertyValue('--catalog-fill'),cell.style.getPropertyValue('--status-fill')]);
  function captureRestoration() {
    return new Map(Array.from(restorationCells(),cell=>[restorationKey(cell),restorationValue(cell)]));
  }
  function flashRestoredCells() {
    if (!pendingRestoration || pendingRestoration.generation>mountedReloadGeneration) return;
    const now=performance.now();
    pendingRestoration.expires ??= now+5000;
    if (pendingRestoration.expires<=now) {pendingRestoration=null;return;}
    const {values,targets}=pendingRestoration;
    const mountedRows=new Set();
    if (targets?.size) {
      const top=table.tHead.getBoundingClientRect().bottom;
      const bottom=scroll.getBoundingClientRect().bottom;
      for (const [key] of targets) {
        if (!positions.has(key)) {targets.delete(key);continue;}
        const row=cache.get(Number(key));
        if (!row?.isConnected) continue;
        const bounds=row.getBoundingClientRect();
        if (bounds.top<bottom && bounds.bottom>top) mountedRows.add(key);
      }
    }
    const flashedRows=new Set(), flashes=[];
    if (values || mountedRows.size) {
      for (const cell of restorationCells()) {
        const row=cell.dataset.row;
        const target=mountedRows.has(row) ? targets.get(row) : null;
        const key=restorationKey(cell);
        if (target?.columns.has(cell.dataset.column) ||
            ((!targets || target) && values?.has(key) && values.get(key)!==restorationValue(cell))) {
          flashes.push(cell);
          flashedRows.add(row);
        }
      }
    }
    for (const key of mountedRows) {
      if (targets.get(key).restored && !flashedRows.has(key)) {
        const header=cache.get(Number(key))?.querySelector('th.vitrine-row-number');
        if (header) flashes.push(header);
      }
      targets.delete(key);
    }
    let restart=false;
    for (const cell of flashes) {
      if (savedAnimations.some(name=>cell.classList.contains(name))) {cell.classList.remove(...savedAnimations);restart=true;}
    }
    if (restart) void body.offsetWidth;
    for (const cell of flashes) cell.classList.add('just-restored');
    if (targets?.size) pendingRestoration.values=null;
    else pendingRestoration=null;
  }
  body.addEventListener('animationend',event=>{
    if (event.animationName==='vitrine-cell-saved') event.target.classList.remove('just-restored');
  });
  async function render(){
    if(window.VitrineGrid?.editing())return;
    const plan=viewportPlan;
    const reloadGeneration=loadedReloadGeneration;
    if(!windowLength()){
      if (removedRows.size) {
        const ticket=generation;
        await animateRemovedRows();
        if (generation!==ticket || window.VitrineGrid?.editing()) return;
      }
      clearRemovedRows();
      viewportPlan=null;body.replaceChildren(top,bottom);stamp(top,0);stamp(bottom,0);stamp(tail,0);first=last=0;windowStartPage=0;windowEndPage=-1;prune();table.removeAttribute('aria-busy');
      if (plan) scroll.scrollTop=plan.top;
      mountedReloadGeneration=reloadGeneration;
      flashRestoredCells();
      window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
      return;
    }
    const displayTop=plan?.top??scroll.scrollTop;
    const length=windowLength();
    const visible=Math.max(1,Math.ceil(availableHeight()/height));
    const viewportStart=Math.max(0,Math.min(length-1,Math.floor((displayTop-startPadding)/height)));
    const viewportEnd=Math.min(length,viewportStart+visible+1);
    if(first>=0&&(first===0||viewportStart>=first+refillMargin)&&(last===length||viewportEnd<=last-refillMargin))return;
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
      const needed=[];for(let p=windowStartPage;p<=windowEndPage;p++)needed.push(page(p));
      await Promise.all(needed);if(ticket!==generation||window.VitrineGrid?.editing())return;
      if (removedRows.size) {
        await animateRemovedRows();
        if (ticket!==generation || window.VitrineGrid?.editing()) return;
        clearRemovedRows();
      }
      if(statusVersion!==statusCatalogVersion)return render();
      let rows=ids.slice(startRecord,endRecord).map(id=>cache.get(id));
      if(rows.some(row=>!row))throw new Error('Не удалось загрузить все строки окна. Повторите прокрутку.');
      const mountStarted=performance.now();
      const historyRefresh=reloadGeneration!==mountedReloadGeneration;
      const focused=historyRefresh && body.contains(document.activeElement) ? document.activeElement : null;
      if (historyRefresh) rows=keepMountedHistoryRows(rows);
      rows.forEach((row,index)=>{
        row.setAttribute('aria-rowindex',String((dateLayout?.rowIndex(row.dataset.rowNumber)??start+index)+2));
        if (dateLayout) {
          const date=dateLayout.keyAt(startRecord+index);
          if (/^\d{4}-\d{2}-\d{2}$/.test(date)) row.dataset.tripDate=date;
          else delete row.dataset.tripDate;
        }
      });
      stamp(top,startPadding+start*height);stampEnd(end);
      if(top.parentElement!==body)body.prepend(top);
      if(bottom.parentElement!==body)body.append(bottom);
      const mounted=dateLayout?.rowsWithDividers(start,end,body,visibleColumns().length+1,mountedInlineDraft,id=>cache.get(id))??rows;
      window.VitrineDisplay?.prepareRows(mounted.filter(row=>row.hasAttribute('data-vitrine-row')&&!row.isConnected));
      const keep=new Set(mounted);
      for(const row of body.querySelectorAll('[data-vitrine-row],[data-trip-date-divider]'))if(!keep.has(row))row.remove();
      let cursor=top.nextSibling;
      for(const row of mounted){if(cursor===row)cursor=cursor.nextSibling;else body.insertBefore(row,cursor||bottom);}
      if (focused?.isConnected && document.activeElement===document.body) focused.focus({preventScroll:true});
      first=start;last=end;
      if(plan) {
        viewportPlan=null;
        scroll.scrollTop=plan.top;
      }
      mountedReloadGeneration=reloadGeneration;
      flashRestoredCells();
      window.dispatchEvent(new CustomEvent('vitrine-rows-updated'));
      paintInsertedTrips();
      animateDayRefills();
      animateTripDateMoves(plan?.dateMoves);
      if(plan?.focus && (!plan.focus.onClear || search?.value.trim()==='')) {
        const row=cache.get(plan.focus.row);
        const cell=(plan.focus.column && row?.querySelector('td[data-column="'+plan.focus.column+'"]:not([hidden])'))
          || row?.querySelector('td[data-edit-cell]:not([hidden])');
        if(cell?.isConnected) {
          if(plan.focus.onClear) scroll.scrollLeft=0;
          window.VitrineGrid?.select(cell);
          cell.focus({preventScroll:true});
          plan.focus.action?.(cell);
        }
      }
      table.dataset.windowMounts=String(++mounts);table.dataset.lastMountScriptMs=(performance.now()-mountStarted).toFixed(2);
      prune();
      const upward=scroll.scrollTop<lastScrollTop;lastScrollTop=scroll.scrollTop;
      const ahead=upward?Math.floor(startRecord/pageSize)-1:Math.floor((endRecord-1)/pageSize)+1;
      if(ahead>=0&&ahead*pageSize<ids.length&&!loaded.has(ahead))page(ahead).catch(()=>{});
    }catch(error){if(ticket===generation)report(error);}
    finally{
      if(ticket===generation){
        if(viewportPlan===plan)viewportPlan=null;
        table.removeAttribute('aria-busy');
      }
    }
  }
  function queue(){if(!frame&&!viewportPlan)frame=requestAnimationFrame(()=>{frame=0;if(!viewportPlan)render();});}
  scroll.addEventListener('scroll',()=>{paintInsertedTrips();flashRestoredCells();queue();},{passive:true});
  const resize = () => {
    headHeight=table.querySelector('thead').getBoundingClientRect().height;
    first=-1;
    queue();
  };
  new ResizeObserver(resize).observe(scroll);
  window.addEventListener('vitrine-editor-closed',queue);
  window.addEventListener('vitrine-statuses-updated',()=>{
    loaded.clear();
    if(!tripDateMeta)return;
    // The editor updates mounted cells. Discard detached rows and prefetches with old statuses.
    for(const [id,row] of cache)if(!row.isConnected)cache.delete(id);
    pending.clear();
    statusCatalogVersion++;
  });
  window.addEventListener('vitrine-cell-selected',()=>{navigation=null;});
  window.addEventListener('vitrine-columns-updated',()=>{for(const spacer of [top,bottom,tail])spacer.firstElementChild.colSpan=visibleColumns().length+1;first=-1;queue();});
  const rangeRows=()=>[...(dateLayout?.rowKeys??ids.map(String)),...drafts.map(row=>row.dataset.rowNumber)];
  async function revealOrderedRow(row) {
    const key=String(row);
    const index=positions.get(key);
    if (index===undefined) return null;
    ensureVisible(index,key);
    await render();
    return cache.get(Number(row));
  }
  function cachedRangeRows(keys){
    return keys.map(key=>Number(key)>0 ? cache.get(Number(key))
      : inlineDraftRows.get(key) ?? drafts.find(row=>row.dataset.rowNumber===key));
  }
  async function readRangeRows(keys){
    const version=manifestVersion;
    const rows=cachedRangeRows(keys).map((row,index)=>{
      const slot=dateLayout?.draft(keys[index]);
      if (row || !slot) return row;
      const draft=buildInlineDraft(keys[index],slot);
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
    const offset=dateLayout?.draft(key) ? startPadding+dateLayout.draftUnits(key)*height : rowOffset(index);
    if(offset<scroll.scrollTop)scroll.scrollTop=offset;
    else if(offset+height>scroll.scrollTop+available)scroll.scrollTop=Math.max(0,offset+height-available);
  }
  async function activate(cell,action){
    if(draftIndex(cell)>=0){
      window.VitrineGrid.select(cell);cell.focus({preventScroll:true});window.VitrineGrid.reveal(cell);action?.(cell);
      return cell;
    }
    const key=cell.dataset.row;
    const index=positions.get(key) ?? dateLayout?.draft(key)?.index;
    if(index===undefined)return null;
    const ticket=++navigationGeneration;
    if (!dateLayout?.draft(key)) await page(Math.floor(index/pageSize));
    if(ticket!==navigationGeneration)return null;
    ensureVisible(index,key);await render();if(ticket!==navigationGeneration)return null;
    const target=(inlineDraftRows.get(key)??cache.get(Number(key)))?.querySelector('td[data-column="'+cell.dataset.column+'"]:not([hidden])');
    if(target){window.VitrineGrid.select(target);target.focus({preventScroll:true});window.VitrineGrid.reveal(target);action?.(target);}
    return target;
  }
  function go(cell,r,c){
    const columns=visibleColumns(),count=dataRowCount();if(r<0||r>=count+drafts.length||c<0||c>=columns.length)return false;
    if(r>=count){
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
      if(ahead>=0&&ahead*pageSize<ids.length&&!loaded.has(ahead))page(ahead).catch(()=>{});
      return true;
    }
    (async()=>{
      if (!dateLayout?.draft(key)) await page(Math.floor(index/pageSize));
      if(ticket!==navigationGeneration)return;
      ensureVisible(index,key);await render();if(ticket!==navigationGeneration)return;
      const target=(inlineDraftRows.get(key)??cache.get(Number(key)))?.querySelector('td[data-column="'+columns[c]+'"]');
      if(target){window.VitrineGrid.select(target);target.focus({preventScroll:true});window.VitrineGrid.reveal(target);}
    })().catch(report);return true;
  }
  function applyPatch(row,patch){
    const cell=row?.querySelector('td[data-column="'+patch.column+'"]');
    if(cell && Number(cell.dataset.revision||0)<Number(patch.revision))window.VitrineGrid?.applyRemote(cell,patch);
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
        cell.dataset[key]=String(patch.revision||0);cell.textContent=patch.name;
        const saved=remotePatches.get(cell.dataset.row+':'+cell.dataset.column);
        if(saved&&String(saved.referenceId??cell.dataset.referenceId)===String(patch.id))saved.value=patch.name;
      }
    }
  }
  window.addEventListener('vitrine-editor-closed',()=>{for(const row of cache.values())for(const patch of catalogPatches.values())applyCatalogPatch(row,patch);});
  let refreshTask=null,refreshAgain=false,manifestDeferred=false,createdFocus=null,keepAbsoluteTop=false,manifestWriteEpoch=0;
  let filterRefresh=0;
  function refreshActiveColumnFilters() {
    if (appliedColumnFilters==='{}') return;
    clearTimeout(filterRefresh);
    filterRefresh=setTimeout(()=>refreshManifest({keepViewport:true,filtersChanged:true}).catch(report),120);
  }
  function refreshTerminalCalculationFilters() {
    const filters=JSON.parse(appliedColumnFilters);
    if (['BL','DC','DD','DE'].some(column=>Object.hasOwn(filters,column))) refreshActiveColumnFilters();
  }
  let rowsReloadGeneration=0,loadedReloadGeneration=0,mountedReloadGeneration=0;
  let pendingRestoration=null;
  const localRowWrites=new Map();
  function trackRowWrite(requestId,result) {
    localRowWrites.set(requestId,result);
    result.then(()=>setTimeout(()=>{
      if(localRowWrites.get(requestId)===result)localRowWrites.delete(requestId);
    },30000));
  }
  function refreshAfterRowChange(patch,options) {
    const local=localRowWrites.get(patch.requestId);
    if(!local)return refreshManifest(options);
    // Other tabs and failed responses still refresh from the event.
    return local.then(confirmed=>{if(!confirmed)return refreshManifest(options);});
  }
  function rememberTripFocus(focus) {
    manifestWriteEpoch++;
    const headBottom=table.tHead.getBoundingClientRect().bottom;
    const screenTop=focus.origin.getBoundingClientRect().top;
    const originalDate=focus.origin.closest('tr')?.dataset.tripDraftDate
      ?? dateLayout?.keyAt(positions.get(String(focus.row)));
    createdFocus={...focus,offset:screenTop-headBottom,originalDate,screenTop,startScroll:scroll.scrollTop};
  }
  async function refreshManifest({focus=null,keepViewport=false,removedRow=null,deletedRows=[],filledDrafts=[],reloadRows=false,reordered=false,groups=null,filtersChanged=false,restoration}={}){
    keepAbsoluteTop ||= keepViewport;
    if (reloadRows) rowsReloadGeneration++;
    if (restoration!==undefined) pendingRestoration=restoration ? {
      values:restoration.values,generation:rowsReloadGeneration,
      targets:restoration.targets && new Map(restoration.targets.map(target=>[String(target.row),{
        columns:new Set(target.columns),restored:target.restored
      }]))
    } : null;
    if (filledDrafts.length || filtersChanged) manifestWriteEpoch++;
    const filledByDay=new Map();
    for (const key of filledDrafts) {
      const slot=dateLayout?.draft(String(key));
      if (!slot?.key) continue;
      const current=filledByDay.get(slot.key);
      filledByDay.set(slot.key,{spare:slot.free-3,used:(current?.used??0)+1});
    }
    for (const [day,{spare,used}] of filledByDay) if (used>spare) dayRefills.set(day,used-spare);
    if (removedRow!==null && positions.has(String(removedRow))) removedRows.add(Number(removedRow));
    for (const row of deletedRows) if (positions.has(String(row))) removedRows.add(Number(row));
    if(focus) rememberTripFocus(focus);
    if(window.VitrineGrid?.editing()){manifestDeferred=true;return;}
    if(refreshTask){refreshAgain=true;return refreshTask;}
    let updated=groups && !filtersChanged && !requestedSearch && appliedTripFilter===noTripFilter && appliedColumnFilters==='{}' && manifestToday &&
      dateLayout?.reorderedManifest(ids,groups,manifestToday);
    let requestedEpoch=manifestWriteEpoch;
    refreshTask=(async()=>{
      do{
        refreshAgain=false;
        requestedEpoch=manifestWriteEpoch;
        const reloadGeneration=rowsReloadGeneration;
        const query=requestedSearch;
        const manifestUrl=()=>window.VitrineGridScope.url('/api/workspace/manifest',{rowFilters:true,search:requestedSearch});
        const urlRequested=manifestUrl();
        let result=updated;
        updated=null;
        if (!result) {
          const response=await fetch(urlRequested,{credentials:'same-origin'});
          if(query!==requestedSearch||urlRequested!==manifestUrl()||requestedEpoch!==manifestWriteEpoch){refreshAgain=true;continue;}
          result=await response.json();
          if(!response.ok||result.error)throw new Error(result.error?.message||'Не удалось обновить список строк.');
        }
        if(query!==requestedSearch||urlRequested!==manifestUrl()||requestedEpoch!==manifestWriteEpoch){refreshAgain=true;continue;}
        if(search&&search.value.trim()!==query)continue;
        if(!Array.isArray(result.rowIds)||result.rowIds.some(id=>!Number.isInteger(id)))throw new Error('Некорректный список строк.');
        if(window.VitrineGrid?.editing()){manifestDeferred=true;return;}
        const next=[...new Set(result.rowIds)];
        const nextDateGroups=result.tripDateGroups??[];
        manifestToday=result.tripDateToday;
        const searchChanged=query!==appliedSearch;
        const tripFilter=tripFilterKey(new URL(urlRequested,location.href).searchParams);
        const columnFilters=JSON.stringify(result.columnFilters??{});
        const filterChanged=tripFilter!==appliedTripFilter || columnFilters!==appliedColumnFilters;
        window.VitrineColumnFilters?.sync(result.columnFilters??{});
        const candidate=createdFocus && next.includes(createdFocus.row) ? createdFocus : null;
        if(candidate)createdFocus=null;
        const preserveViewport=keepAbsoluteTop;
        keepAbsoluteTop=false;
        const structureChanged=next.join(',')!==ids.join(',') || (dateLayout && !dateLayout.agrees(nextDateGroups));
        const replaceRows=reloadGeneration!==loadedReloadGeneration;
        if(!searchChanged && !filterChanged && (!candidate || candidate.dateChange) && !structureChanged && !replaceRows) {
          localDateEdits.clear();
          animateDayRefills();
          continue;
        }
        const anchorIndex=Math.max(0,Math.min(ids.length-1,viewportIndex()));
        const anchor=ids[anchorIndex],offset=scroll.scrollTop-rowOffset(anchorIndex);
        const anchorDate=dateLayout?.keyAt(anchorIndex);
        const onBlankDay=dateLayout && Math.abs(offset)>height*2;
        const chosen=table.querySelector('td.is-current-cell'),chosenRow=chosen?.dataset.row,chosenColumn=chosen?.dataset.column;
        const oldPositions=document.body.hasAttribute('data-vitrine-catalog') ? new Map(positions) : null;
        const dateMoves=dateLayout && !searchChanged && !filterChanged && (candidate || structureChanged && !reordered)
          ? tripDateOrigins(candidate) : null;
        dateLayout?.replace(next,nextDateGroups);
        ids=next;positions.clear();ids.forEach((id,index)=>positions.set(String(id),index));
        if (dateMoves) {
          for (const [id,origin] of dateMoves) {
            const index=positions.get(String(id));
            if (index===undefined || dateLayout.keyAt(index)===origin.date) dateMoves.delete(id);
          }
        }
        localDateEdits.clear();
        const target=candidate && (!candidate.dateChange || dateMoves?.has(candidate.row)) ? candidate : null;
        manifestVersion++;generation++;navigationGeneration++;navigation=null;pending.clear();loaded.clear();first=last=-1;
        const allowed=new Set(ids);
        for(const id of cache.keys())if(replaceRows||searchChanged||filterChanged||!allowed.has(id)||oldPositions&&oldPositions.get(String(id))!==positions.get(String(id)))cache.delete(id);
        loadedReloadGeneration=reloadGeneration;
        if(searchChanged){
          appliedSearch=query;
          const url=new URL(location.href);
          if(query)url.searchParams.set('q',query);else url.searchParams.delete('q');
          history.replaceState(history.state,'',url);
        }
        appliedTripFilter=tripFilter;
        appliedColumnFilters=columnFilters;
        setCounts();
        const resetScroll=searchChanged || filterChanged;
        if (resetScroll) startPadding=endPadding=0;
        const returnToEnd=openAtLastRow && resetScroll && !query && columnFilters==='{}' && windowLength()>0
          && (searchChanged || tripFilter===noTripFilter);
        const anchorPosition=positions.get(String(anchor));
        const anchorMoved=anchorDate && anchorPosition!==undefined && dateLayout.keyAt(anchorPosition)!==anchorDate;
        const newAnchor=resetScroll?0:anchorPosition??Math.min(anchorIndex,Math.max(ids.length-1,0));
        const top=target
          ? rowOffset(positions.get(String(target.row)))-Math.max(0,Math.min(target.offset,availableHeight()-height))
          : returnToEnd ? (todayOffset()??rowOffset(ids.length-1)+height-availableHeight())
            : resetScroll ? 0 : preserveViewport || anchor===undefined || anchorMoved || onBlankDay ? scroll.scrollTop : rowOffset(newAnchor)+offset;
        viewportPlan={top:Math.max(0,top),focus:target ?? (returnToEnd ? {row:ids.at(-1),onClear:true} : null),dateMoves};
        await render();
        if(!target&&!returnToEnd&&chosenRow&&!chosen?.closest('[data-draft-slot]')&&!positions.has(chosenRow)){
          const candidate=body.querySelector('td[data-column="'+chosenColumn+'"]:not([hidden])')||table.querySelector('tbody td[data-edit-cell]:not([hidden])');
          if(candidate)window.VitrineGrid?.select(candidate);
        }
      }while(refreshAgain);
    })().finally(()=>{
      refreshTask=null;
      if (!manifestDeferred && requestedEpoch===manifestWriteEpoch) {
        createdFocus=null;
        dayRefills.clear();
      }
    });
    return refreshTask;
  }
  let tripDateFrame=0;
  function refreshTripDates(cell,follow) {
    if (!dateLayout) return;
    const row=Number(cell.dataset.row);
    localDateEdits.add(row);
    if (follow && cell.isConnected) rememberTripFocus({row,column:'F',origin:cell,dateChange:true});
    else manifestWriteEpoch++;
    if (tripDateFrame) return;
    tripDateFrame=requestAnimationFrame(()=>{
      tripDateFrame=0;
      refreshManifest().catch(report);
    });
  }
  window.addEventListener('vitrine-editor-closed',()=>{if(manifestDeferred){manifestDeferred=false;refreshManifest().catch(report);}});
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
    const calculated=[...element.querySelectorAll('td[data-derived-source="Тарифы терминалов"],td[data-derived-source="Расчёт рейса"]')];
    const serviceFields='td[data-trip-service-result],td[data-trip-storage-date]';
    calculated.push(...element.querySelectorAll(serviceFields));
    if (!calculated.some(cell=>cell.dataset.derivedFrom?.split(' ').includes(column)
      || (wantServices && (cell.dataset.column==='BL' || cell.matches(serviceFields))))) return;
    storageRequests.set(row,{element,calculated});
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
            for (const cell of request.calculated) {
              const result=data.calculations?.[id]?.[cell.dataset.column];
              if (!result || (result.revision!==undefined && Number(cell.dataset.revision)>result.revision)) continue;
              if (result.revision!==undefined) {
                cell.dataset.revision=String(result.revision);
                cell.classList.toggle('local-edited',result.edited);
              }
              const output=cell.querySelector('[data-trip-services-value]')||cell;
              output.textContent=result.value;
              const clientTotal=cell.querySelector('[data-trip-services-client-total]');
              if (clientTotal) {
                clientTotal.hidden=result.clientTotal==null;
                clientTotal.textContent=clientTotal.hidden ? '' : ' / '+result.clientTotal;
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
    refreshActiveColumnFilters,
    trackRowWrite,
    refreshAfterRowChange,
    animateRowRemoval,
    moveRow,
    visibleRowRect,
    flashInsertedTrips,
    refreshTripDates,rowViewport,revealOrderedRow,
    neighboringTripTarget:(row,down,canChangeDay)=>dateLayout?.neighboringTarget(row,down,canChangeDay),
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
      if (!appliedSearch && appliedTripFilter===noTripFilter && appliedColumnFilters==='{}') return;
      const hidden=rowIds.filter(row=>!positions.has(String(row)));
      if (!hidden.length) return;
      const message=rowIds.length===1
        ? 'Рейс №'+hidden[0]+' сохранён. Его скрывает текущий поиск или фильтр.'
        : 'Скрытых поиском или фильтрами рейсов после вставки — '+hidden.length+'.';
      window.PlanexNotifications.show({tone:'info',message});
    },
    tripDraftKeys:()=>tripDraftBody ? drafts.map(row=>row.dataset.rowNumber) : [],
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
      requestedSearch=query;
      if(force||query!==appliedSearch||refreshTask)return refreshManifest();
    },
    catalogPatch(patch){
      if(!patch.catalogId||!patch.id||typeof patch.name!=='string')return;
      const key=patch.catalogId+':'+patch.id,old=catalogPatches.get(key);
      if(old&&Number(old.revision||0)>Number(patch.revision||0))return;
      patch={...patch,aliases:[...new Set([...(old?.aliases||[]),patch.beforeName,patch.name])]};
      catalogPatches.set(key,patch);window.VitrineGrid?.patchSharedOptions(patch);
      for(const row of cache.values())applyCatalogPatch(row,patch);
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
    edge(cell,end,full){const columns=visibleColumns();return go(cell,full?(end?dataRowCount()+drafts.length-1:0):rowIndex(cell),end?columns.length-1:0);},
    get total(){return ids.length;}
  });
  if(tripDraftBody)tripDraftBody.append(tail);
  function todayOffset() {
    const units=dateLayout?.dayUnits(manifestToday);
    return units===undefined ? null : startPadding+units*height;
  }
  if(openUnfiltered && windowLength()){
    const today=todayOffset();
    if (today!==null) startPadding=endPadding=0;
    const alignment=centerOnLogin ? (height-availableHeight())/2 : height-availableHeight();
    viewportPlan={top:Math.max(0,todayOffset()??rowOffset(ids.length-1)+alignment)};
  }
  if (table.hasAttribute('data-center-on-login')) {
    const url=new URL(location.href);
    url.searchParams.delete('from');
    url.searchParams.delete('viewport');
    history.replaceState(history.state,'',url);
  }
  render();
})();
