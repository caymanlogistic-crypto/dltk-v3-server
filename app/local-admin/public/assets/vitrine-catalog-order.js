'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const setTimeout = scope?.delay ?? window.setTimeout.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  const cancelAnimationFrame = scope?.cancelFrame ?? window.cancelAnimationFrame.bind(window);
  const body=document.getElementById('vitrine-rows');
  const template=document.getElementById('vitrine-row-drag-template');
  const scroll=body?.closest('.vitrine-table-scroll');
  const tripOrder=scroll?.hasAttribute('data-trip-row-order');
  if (!body || (!template && !tripOrder)) return;
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  let source=null, marker=null, busy=false;

  const activeRows='tr[data-row-number]:not([data-directory-archived])';
  const dragButton='button[data-quick-row-drag]';
  const findRow=id=>body.querySelector('tr[data-row-number="'+id+'"]');
  const ownMoves=new Map();
  const pendingMoves=new Map();
  const canChangeDay=scroll.hasAttribute('data-trip-row-change-day');
  let markerSide, pointer=null, pointerFrame=0;

  function orderPath() {
    const params=new URLSearchParams(scope?.url?.search ?? location.search);
    if (tripOrder) params.set('tripOrder','1');
    else {
      params.set('quickOrder',params.get('quickCatalog')??params.get('catalog'));
      params.delete('quickCatalog');
    }
    return window.DltkPaths.path('/api/vitrine/cell?'+params);
  }

  function decorate() {
    if (!template) return;
    for (const row of body.querySelectorAll(activeRows)) {
      const number=row.querySelector('th.vitrine-row-number');
      const handle=number.querySelector(dragButton);
      if (tripOrder && !row.hasAttribute('data-trip-date')) {
        handle?.remove();
        continue;
      }
      if (handle) continue;
      const button=template.content.firstElementChild.cloneNode(true);
      button.setAttribute('aria-label','Переместить строку '+number.firstChild.textContent.trim());
      number.append(button);
    }
  }

  function clearMarker() {
    marker?.removeAttribute('data-quick-drop');
    marker=null;
    markerSide=null;
  }

  function showMarker(target) {
    if (!target) {clearMarker();return;}
    const side=target.after ? 'after' : 'before';
    if (marker===target.row && markerSide===side) return;
    if (marker!==target.row) clearMarker();
    marker=target.row;
    markerSide=side;
    marker.dataset.quickDrop=side;
  }

  function targetFor(element,y,moved,date) {
    const row=element?.closest(tripOrder ? activeRows+',tr[data-trip-date-divider]' : activeRows);
    if (!moved || !row || row.dataset.rowNumber===moved || row.parentElement!==body) return null;
    const day=targetDate(row);
    if (tripOrder && (!/^20\d{2}-\d{2}-\d{2}$/.test(day) || (day!==date && !canChangeDay))) return null;
    const rect=row.getBoundingClientRect();
    return {row,after:y>rect.top+rect.height/2};
  }
  const targetDate=row=>row?.dataset.tripDate??row?.dataset.tripDraftDate??row?.dataset.tripDateKey;

  function queuePointer() {
    if (pointer?.started && !pointerFrame) pointerFrame=requestAnimationFrame(paintPointer);
  }
  function paintPointer(time) {
    pointerFrame=0;
    if (!pointer?.started) return;
    const {x,y,top,bottom,left,right}=pointer;
    if (x<left || x>=right) {clearMarker();return;}
    const depth=y<top+32 ? Math.max(-32,y-top-32) : Math.max(0,Math.min(32,y-bottom+32));
    const elapsed=Math.min(32,time-(pointer.time??time-16));
    pointer.time=time;
    const before=scroll.scrollTop;
    if (depth) scroll.scrollTop+=depth*elapsed/22;
    const hitY=Math.max(top+1,Math.min(bottom-1,y));
    const hit=document.elementFromPoint(x,hitY);
    showMarker(targetFor(hit,hitY,pointer.source,pointer.date));
    if (depth && scroll.scrollTop!==before) queuePointer();
  }
  function stopPointer() {
    pointer=null;
    cancelAnimationFrame(pointerFrame);
    pointerFrame=0;
    clearMarker();
  }
  if (tripOrder) {
    body.addEventListener('pointerdown',event=>{
      const handle=event.target.closest(dragButton);
      if (!handle || event.button!==0 || !event.isPrimary || busy || pointer || window.VitrineGrid.editing()) return;
      const row=handle.closest('tr');
      if (!row.dataset.tripDate) return;
      event.preventDefault();
      pointer={...window.VitrineRows.rowViewport(),id:event.pointerId,source:row.dataset.rowNumber,date:row.dataset.tripDate,
        x:event.clientX,y:event.clientY,startX:event.clientX,startY:event.clientY,started:false};
      scroll.setPointerCapture(event.pointerId);
    });
    scroll.addEventListener('pointermove',event=>{
      if (pointer?.id!==event.pointerId) return;
      pointer.x=event.clientX;
      pointer.y=event.clientY;
      pointer.started ||= Math.hypot(pointer.x-pointer.startX,pointer.y-pointer.startY)>=4;
      queuePointer();
    });
    scroll.addEventListener('pointerup',event=>{
      if (pointer?.id!==event.pointerId) return;
      const {source,date,started,top,bottom}=pointer;
      const y=event.clientY;
      const target=started && y>=top && y<bottom
        ? targetFor(document.elementFromPoint(event.clientX,y),y,source,date) : null;
      stopPointer();
      if (target) saveMove(source,{target:target.row.dataset.tripDate ? Number(target.row.dataset.rowNumber) : null,
        ...(target.row.hasAttribute('data-trip-day-slot') ? {draftSlot:Number(target.row.dataset.rowNumber)} : {}),
        date:targetDate(target.row),after:target.after,sourceDate:date});
    });
    scroll.addEventListener('lostpointercapture',stopPointer);
    scroll.addEventListener('scroll',queuePointer,{passive:true});
    on(window,'keydown',event=>{
      if (pointer && event.key==='Escape') {
        event.preventDefault();
        scroll.releasePointerCapture(pointer.id);
        stopPointer();
      }
    });
  }

  body.addEventListener('dragstart',event=>{
    const handle=event.target.closest(dragButton);
    if (!handle) return;
    if (tripOrder || busy || window.VitrineGrid.editing()) {
      event.preventDefault();
      return;
    }
    const row=handle.closest('tr');
    source=row.dataset.rowNumber;
    event.dataTransfer.effectAllowed='move';
    event.dataTransfer.setData('text/plain',source);
  });
  body.addEventListener('dragover',event=>{
    if (tripOrder) return;
    const target=targetFor(event.target,event.clientY,source);
    if (!target) {clearMarker();return;}
    event.preventDefault();
    event.dataTransfer.dropEffect='move';
    showMarker(target);
  });
  body.addEventListener('dragleave',event=>{
    if (!marker?.contains(event.relatedTarget)) clearMarker();
  });
  body.addEventListener('dragend',()=>{source=null;clearMarker();});
  body.addEventListener('drop',event=>{
    if (tripOrder) return;
    const target=targetFor(event.target,event.clientY,source);
    if (!target || busy) return;
    event.preventDefault();
    const moved=source;
    source=null;
    clearMarker();
    saveMove(moved,{target:Number(target.row.dataset.rowNumber),after:target.after});
  });
  body.addEventListener('keydown',event=>{
    const button=event.target.closest(dragButton);
    if (!button || !['ArrowUp','ArrowDown'].includes(event.key) || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    if (busy || pointer || window.VitrineGrid.editing()) return;
    const row=button.closest('tr');
    const after=event.key==='ArrowDown';
    if (tripOrder) {
      const destination=window.VitrineRows.neighboringTripTarget(row.dataset.rowNumber,after,canChangeDay);
      if (destination) saveMove(row.dataset.rowNumber,{...destination,sourceDate:row.dataset.tripDate},button);
      return;
    }
    const target=after ? row.nextElementSibling : row.previousElementSibling;
    if (target?.matches(activeRows)) saveMove(row.dataset.rowNumber,{target:Number(target.dataset.rowNumber),after},button);
  });

  async function saveMove(moved,destination,button) {
    const move={source:Number(moved),...destination};
    let confirm,applied=false;
    if (tripOrder) {
      move.requestId=crypto.randomUUID();
      ownMoves.set(move.requestId,new Promise(resolve=>{confirm=resolve;}));
    }
    busy=true;
    body.setAttribute('data-quick-order-saving','');
    try {
      const response=await fetch(orderPath(),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify(move)});
      const result=await response.json();
      if (!response.ok) throw new Error(result.error?.message || 'Не удалось изменить порядок строк.');
      if (!result.changed) {applied=true;return;}
      const history=tripOrder ? window.VitrineClipboardHistory?.refreshAfterWrite?.() : undefined;
      if (result.dateCell) window.VitrineRows.patch(result.dateCell);
      rememberMove(moved);
      await Promise.all([history,window.VitrineRows.refreshManifest({keepViewport:true,reordered:tripOrder,
        groups:result.groups,searchGroups:result.searchGroups})]);
      if (!tripOrder && button && (document.activeElement===button || document.activeElement===document.body || document.activeElement===scroll)) {
        findRow(moved)?.querySelector(dragButton)?.focus({preventScroll:true});
      }
      applied=true;
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      confirm?.(applied);
      if (move.requestId) setTimeout(()=>ownMoves.delete(move.requestId),30000);
      busy=false;
      body.removeAttribute('data-quick-order-saving');
    }
  }
  function rememberMove(id,direction=0) {
    const row=findRow(id);
    const rect=row && window.VitrineRows.visibleRowRect(row);
    const before={index:row?.getAttribute('aria-rowindex'),direction,
      top:rect ? rect.top+scroll.scrollTop : null};
    if (before.top===null && !direction) return;
    pendingMoves.set(String(id),before);
    setTimeout(()=>{if (pendingMoves.get(String(id))===before) pendingMoves.delete(String(id));},5000);
  }
  function animateMoves() {
    for (const [id,before] of pendingMoves) {
      const row=findRow(id);
      if (!row || row.getAttribute('aria-rowindex')===before.index) continue;
      pendingMoves.delete(id);
      const rect=window.VitrineRows.visibleRowRect(row);
      if (!rect) continue;
      const shift=before.top===null ? -before.direction*rect.height : before.top-rect.top-scroll.scrollTop;
      window.VitrineRows.moveRow(row,shift,Boolean(before.direction));
    }
  }
  if (tripOrder) {
    on(window,'workspace:event',event=>{
      const move=event.detail?.data;
      if (event.detail?.event!=='trip.row.reordered' || move?.tableSlug!=='vyvoz' || !Number.isSafeInteger(move.row)) return;
      function applyRemoteMove() {
        rememberMove(move.row,move.direction);
        window.VitrineRows.refreshManifest({keepViewport:true,reordered:true}).catch(error=>{
          window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось обновить порядок рейсов.'});
        });
      }
      const local=ownMoves.get(move.requestId);
      if (local) local.then(confirmed=>{if (!confirmed) applyRemoteMove();});
      else applyRemoteMove();
    });
  }
  on(window,'vitrine-rows-updated',animateMoves);
  on(window,'vitrine-rows-updated',decorate);
  if (tripOrder) on(window,'vitrine-rows-updated',queuePointer);
  decorate();
}, []);
