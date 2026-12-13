'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const setTimeout = scope?.delay ?? window.setTimeout.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  const cancelAnimationFrame = scope?.cancelFrame ?? window.cancelAnimationFrame.bind(window);
  const invoiceRows=document.querySelector('[data-invoice-base-order] [data-invoice-register]');
  const invoiceList=invoiceRows && !invoiceRows.hasAttribute('data-invoice-base-state');
  const body=invoiceRows??document.getElementById('vitrine-rows');
  const template=document.getElementById('vitrine-row-drag-template');
  const scroll=body?.closest('.vitrine-table-scroll');
  const tripOrder=scroll?.hasAttribute('data-trip-row-order');
  const pointerOrder=Boolean(tripOrder || invoiceRows);
  const savedRowsOnly=scroll?.hasAttribute('data-trip-order-saved-only');
  const discountOrder=document.body.dataset.vitrineCatalog==='terminal-discounts';
  if (!body || (!template && !pointerOrder)) return;
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  let source=null, marker=null, busy=false;

  const activeRows=invoiceRows ? (invoiceList ? 'tr[data-invoice-template-row]' : 'tr[data-invoice-grid-index]')
    : 'tr[data-row-number]:not([data-directory-archived])';
  const rowUnit=row=>invoiceRows
    ? row?.matches(activeRows) ? Number(row.dataset.rowNumber)-1 : undefined
    : window.VitrineRows.tripDragUnit(row);
  const dragButton='button[data-quick-row-drag]';
  const findRow=id=>(tripOrder ? scroll : body).querySelector('tr[data-row-number="'+id+'"]');
  const ownMoves=new Map();
  const pendingMoves=new Map();
  let tripMove;
  if (tripOrder) window.VitrineRowOrder=Object.freeze({settled:()=>tripMove});
  const canChangeDay=scroll.hasAttribute('data-trip-row-change-day');
  let markerSide, pointer=null, pointerFrame=0, tripPreview=null, departure=0;
  const active=()=>!scope?.inactive && (!window.VitrineTabGate || window.VitrineTabGate.active());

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
    for (const row of (tripOrder ? scroll : body).querySelectorAll(activeRows)) {
      const number=row.querySelector('th.vitrine-row-number');
      const handle=number.querySelector(dragButton);
      if (tripOrder && (!row.hasAttribute('data-trip-date') || (savedRowsOnly && Number(row.dataset.rowNumber)<1))) {
        handle?.remove();
        continue;
      }
      if (handle) continue;
      const button=template.content.firstElementChild.cloneNode(true);
      const label=number.firstChild.textContent.trim();
      button.setAttribute('aria-label',label ? 'Переместить строку '+label : 'Переместить пустую строку');
      number.insertBefore(button,number.querySelector('[data-trip-copy-details]'));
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

  function targetFor(element,y,moved) {
    const row=element?.closest(activeRows);
    if (!moved || !row || row.dataset.rowNumber===moved || row.parentElement!==body) return null;
    const rect=row.getBoundingClientRect();
    return {row,after:y>rect.top+rect.height/2};
  }

  function queuePointer() {
    if (pointer?.started && !pointerFrame) pointerFrame=requestAnimationFrame(paintPointer);
  }
  function previewGeometry(element, name, value) {
    element.style.setProperty('--vitrine-trip-drag-'+name,value+'px');
  }
  function snapshotTripCells(row, left) {
    const cells=[];
    for (const cell of row.cells) {
      const rect=cell.getBoundingClientRect();
      if (!rect.width) continue;
      const style=getComputedStyle(cell);
      const text=window.VitrineDisplay?.tripVatText(cell) ?? cell.innerText.trim();
      cells.push({x:rect.left-left,width:rect.width,text,
        frozen:cell.matches('[data-frozen-column],.vitrine-row-number'),
        fill:style.backgroundColor,ink:style.color,font:style.font,align:style.textAlign,
        padding:style.paddingInline,border:style.borderRight});
    }
    return cells;
  }
  function copyVisibleCells(preview) {
    const cells=[];
    const shift=scroll.scrollLeft-preview.initialLeftScroll;
    const width=preview.right-preview.left;
    for (const cell of preview.cells) {
      const x=cell.x-(cell.frozen ? 0 : shift);
      if (x>=width || x+cell.width<=0) continue;
      const sample=document.createElement('span');
      sample.textContent=cell.text;
      previewGeometry(sample,'x',x);
      previewGeometry(sample,'width',cell.width);
      for (const key of ['fill','ink','font','align','padding','border']) {
        sample.style.setProperty('--vitrine-trip-drag-'+key,cell[key]);
      }
      if (cell.frozen) sample.dataset.tripDragFrozen='';
      cells.push(sample);
    }
    preview.copy.replaceChildren(...cells);
    preview.leftScroll=scroll.scrollLeft;
  }
  function shiftTripRow(row, offset, size) {
    if (offset===null) row.dataset.tripDragHidden='';
    else delete row.dataset.tripDragHidden;
    if (offset) {
      row.dataset.tripDragShift='';
      previewGeometry(row,'offset',size*offset);
    } else {
      delete row.dataset.tripDragShift;
      row.style.removeProperty('--vitrine-trip-drag-offset');
    }
  }
  function beginTripPreview(gesture) {
    const row=findRow(gesture.source);
    if (!row) return null;
    const rect=row.getBoundingClientRect();
    const unit=rowUnit(row);
    if (unit===undefined || !rect.height) return null;
    const layer=document.createElement('div'), gap=document.createElement('div'), copy=document.createElement('div');
    layer.className='vitrine-trip-drag-preview';
    gap.className='vitrine-trip-drag-gap';
    copy.className='vitrine-trip-drag-copy';
    layer.setAttribute('aria-hidden','true');
    layer.inert=true;
    const {left,right}=gesture;
    previewGeometry(layer,'top',gesture.top);
    previewGeometry(layer,'left',left);
    previewGeometry(layer,'width',right-left);
    previewGeometry(layer,'height',gesture.bottom-gesture.top);
    previewGeometry(layer,'size',rect.height);
    layer.append(gap,copy);
    const preview={layer,gap,copy,left,right,top:gesture.top,unit,size:rect.height,grab:gesture.startY-rect.top,
      origin:row,shifts:new Map(),target:null,destination:unit,height:0,dirty:true,
      cells:snapshotTripCells(row,left),initialLeftScroll:scroll.scrollLeft};
    copyVisibleCells(preview);
    row.dataset.tripDragOrigin='';
    body.dataset.tripDragging='';
    row.parentElement.dataset.tripDragging='';
    document.body.append(layer);
    return preview;
  }
  function clearTripPreview() {
    if (!tripPreview) return;
    const {layer,origin,shifts}=tripPreview;
    tripPreview=null;
    for (const group of scroll.querySelectorAll('tbody[data-trip-dragging]')) delete group.dataset.tripDragging;
    delete origin.dataset.tripDragOrigin;
    for (const row of shifts.keys()) shiftTripRow(row,0);
    layer.remove();
  }
  function setTripPreview(gesture, target, plane) {
    const preview=tripPreview;
    if (!preview) return;
    const grid=window.VitrineRows;
    const nextOrigin=findRow(gesture.source);
    if (nextOrigin && preview.origin!==nextOrigin) {
      delete preview.origin.dataset.tripDragOrigin;
      preview.origin=nextOrigin;
      nextOrigin.dataset.tripDragOrigin='';
    }
    if (preview.leftScroll!==scroll.scrollLeft) copyVisibleCells(preview);
    const last=preview.target;
    if (preview.dirty || plane.height!==preview.height || target?.boundary!==last?.boundary ||
        target?.slotKey!==last?.slotKey || target?.day!==last?.day) {
      const layout=invoiceRows ? invoiceDragLayout(preview.unit,target) : grid.tripDragLayout(gesture.source,target);
      if (!layout) return;
      const shifts=new Map();
      for (const row of scroll.querySelectorAll('tbody > tr')) {
        const unit=rowUnit(row);
        if (unit===undefined || unit===preview.unit) continue;
        const offset=layout.offset(unit);
        if (offset!==0) shifts.set(row,offset);
      }
      for (const row of preview.shifts.keys()) if (!shifts.has(row)) shiftTripRow(row,0);
      for (const [row,offset] of shifts) {
        if (preview.shifts.get(row)!==offset || preview.height!==plane.height) shiftTripRow(row,offset,plane.height);
      }
      Object.assign(preview,{shifts,gapOffset:target?.gapOffset ?? layout.gapOffset?.(plane.height) ?? layout.destination*plane.height,
        height:plane.height,dirty:false});
    }
    preview.displayedGap=plane.top-preview.top+preview.gapOffset;
    previewGeometry(preview.gap,'y',preview.displayedGap);
    previewGeometry(preview.copy,'y',gesture.y-preview.top-preview.grab);
    preview.gap.hidden=!target;
    preview.copy.hidden=gesture.x<preview.left || gesture.x>=preview.right;
    preview.target=target;
  }
  function blocksTransitMove(sourceDay,targetDay,targetRow) {
    return (sourceDay==='transit' || targetDay==='transit') &&
      (sourceDay!==targetDay || targetRow===null);
  }
  function pointerTarget(gesture,plane,y,explainDateRestriction=false) {
    if (!plane.inside) return null;
    const preview=tripPreview;
    if (preview?.target && (!preview.dirty || plane.sameTarget) && plane.height===preview.height) {
      const gapTop=plane.top+preview.gapOffset;
      if (y>=gapTop && y<gapTop+plane.height) return preview.target;
    }
    const target=plane.target;
    if (invoiceRows) return target;
    if (!target?.day || target.row===Number(gesture.source) || target.slotKey===gesture.source ||
        (target.day!==gesture.date && !canChangeDay && !explainDateRestriction)) return null;
    if (blocksTransitMove(gesture.date,target.day,target.row)) return null;
    if (target.day==='general' && (savedRowsOnly || gesture.date!=='general')) return null;
    if (target.day!==gesture.date && Number(gesture.source)>0 &&
        ![gesture.date,target.day].every(day=>/^20\d{2}-\d{2}-\d{2}$/.test(day))) return null;
    return target;
  }
  function invoiceDragLayout(origin,target) {
    const destination=target?.destination??origin;
    return {destination,offset(unit) {
      if (unit>origin && unit<=destination) return -1;
      if (unit<origin && unit>=destination) return 1;
      return 0;
    }};
  }

  function tripDragPlane(x,y) {
    if (!invoiceRows) return window.VitrineRows.tripDragPlane(x,y,tripPreview?.dirty ? tripPreview.target : null);
    const top=body.getBoundingClientRect().top;
    const origin=tripPreview?.unit??rowUnit(findRow(pointer.source));
    const height=tripPreview?.size??findRow(pointer.source)?.offsetHeight;
    const rows=[...body.querySelectorAll(activeRows)];
    const inside=x>=pointer.left && x<pointer.right && y>=pointer.top && y<pointer.bottom;
    if (!inside || !height || !rows.length || origin===undefined) return {inside,top,height,target:null};
    if (invoiceList) {
      const start=rows[0].offsetTop;
      const offset=row=>row.offsetTop-start;
      const hit=rows.find(row=>y<top+offset(row)+row.offsetHeight)??rows.at(-1);
      const index=rowUnit(hit);
      const after=y>=top+offset(hit)+hit.offsetHeight/2;
      const boundary=index+Number(after);
      const destination=boundary-Number(origin<boundary);
      const gapOffset=offset(hit)+(after ? hit.offsetHeight : 0)-(origin<boundary ? height : 0);
      const target=destination===origin ? null : {row:Number(hit.dataset.rowNumber),after,boundary,destination,gapOffset};
      return {inside,top,height,target};
    }
    const edge=(y-top)/height;
    const index=Math.max(0,Math.min(rows.length-1,Math.floor(edge)));
    const after=edge>=index+0.5;
    const boundary=index+Number(after);
    const destination=boundary-Number(origin<boundary);
    const target=destination===origin ? null : {row:Number(rows[index].dataset.rowNumber),after,boundary,destination};
    return {inside,top,height,target};
  }
  function tripPointerY({y,top,bottom}) {
    if (y<top) return top;
    if (y<bottom) return y;
    return bottom-Math.max(1,Math.abs(bottom))*Number.EPSILON;
  }
  function paintPointer(time) {
    pointerFrame=0;
    if (!pointer?.started) return;
    const {x,y,top,bottom,left,right}=pointer;
    tripPreview??=beginTripPreview(pointer);
    if (x<left || x>=right) {
      setTripPreview(pointer,null,tripDragPlane(x,y));
      return;
    }
    const depth=y<top+32 ? Math.max(-32,y-top-32) : Math.max(0,Math.min(32,y-bottom+32));
    const elapsed=Math.min(32,time-(pointer.time??time-16));
    pointer.time=time;
    const before=scroll.scrollTop;
    if (depth) scroll.scrollTop+=depth*elapsed/22;
    const hitY=tripPointerY(pointer);
    const plane=tripDragPlane(x,hitY);
    setTripPreview(pointer,pointerTarget(pointer,plane,hitY),plane);
    if (depth && scroll.scrollTop!==before) queuePointer();
  }
  function stopPointer(keepPreview=false) {
    const gesture=pointer;
    pointer=null;
    cancelAnimationFrame(pointerFrame);
    pointerFrame=0;
    if (gesture && scroll.hasPointerCapture(gesture.id)) scroll.releasePointerCapture(gesture.id);
    if (!keepPreview) clearTripPreview();
  }
  async function selectedTrips(keys,day) {
    if (keys.length>100 || keys.some(key=>Number(key)<2)) {
      return {selectionNotice:'Выберите до 100 сохранённых рейсов одного дня.'};
    }
    if (!/^20\d{2}-\d{2}-\d{2}$/.test(day)) {
      return {selectionNotice:'Выберите рейсы одного дня и перенесите их на другую дату.'};
    }
    try {
      const rows=await window.VitrineRows.readRangeRows(keys);
      if (rows.some(row=>row.dataset.tripDate!==day)) {
        return {selectionNotice:'Выберите рейсы одного дня и перенесите их на другую дату.'};
      }
      if (rows.some(row=>!row.dataset.rowToken)) {
        return {selectionError:'Один из выбранных рейсов недоступен. Выберите рейсы снова.'};
      }
      return {selection:rows.map(row=>({row:Number(row.dataset.rowNumber),rowToken:row.dataset.rowToken}))};
    } catch (error) {
      return {selectionError:error.message || 'Не удалось прочитать выбранные рейсы.'};
    }
  }
  if (pointerOrder) {
    scroll.addEventListener('pointerdown',event=>{
      const handle=event.target.closest(dragButton);
      if (!handle || event.button!==0 || !event.isPrimary || busy || pointer || gridEditing()) return;
      const row=handle.closest('tr');
      if (invoiceRows ? !row.matches(activeRows) : !row.dataset.tripDate) return;
      event.preventDefault();
      const bounds=scroll.getBoundingClientRect();
      const viewport=invoiceRows
        ? {top:Math.max(bounds.top+scroll.clientTop,body.previousElementSibling.getBoundingClientRect().bottom),
          bottom:bounds.bottom,right:bounds.right}
        : window.VitrineRows.rowViewport();
      const left=bounds.left+scroll.clientLeft;
      pointer={...viewport,left,right:Math.min(viewport.right,left+scroll.clientWidth),
        bottom:Math.min(viewport.bottom,bounds.top+scroll.clientTop+scroll.clientHeight),
        id:event.pointerId,source:row.dataset.rowNumber,date:row.dataset.tripDate,
        x:event.clientX,y:event.clientY,startX:event.clientX,startY:event.clientY,started:false};
      const keys=invoiceRows || savedRowsOnly ? null : window.VitrineRange?.rowSelection();
      if (keys?.length>1 && keys.includes(pointer.source)) {
        pointer.grouped=true;
        if (canChangeDay) pointer.selected=selectedTrips(keys,pointer.date);
      }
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
      const {source,date,started,left,right,selected,grouped}=pointer;
      pointer.x=event.clientX;
      pointer.y=event.clientY;
      const hitY=tripPointerY(pointer);
      const inside=started && pointer.x>=left && pointer.x<right && pointer.y===hitY;
      const plane=inside ? tripDragPlane(pointer.x,hitY) : null;
      const explainDateRestriction=grouped && !canChangeDay;
      const target=plane ? pointerTarget(pointer,plane,hitY,explainDateRestriction) : null;
      if (target && explainDateRestriction) {
        stopPointer();
        window.PlanexNotifications.show({tone:'info',message:
          'У вас нет права менять дату рейсов. Для одиночной перестановки снимите групповое выделение.'});
        return;
      }
      if (target && tripPreview) {
        setTripPreview(pointer,target,plane);
        previewGeometry(tripPreview.copy,'y',tripPreview.displayedGap);
      }
      stopPointer(Boolean(target));
      if (target && invoiceRows) { void saveInvoiceMove(findRow(source),target); return; }
      if (target) saveMove(source,{target:target.row,
        ...(target.slotKey ? {draftSlot:Number(target.slotKey)} : {}),
        date:target.day,after:target.after,sourceDate:date},null,tripPreview,selected);
    });
    const cancelPointer=event=>{if (pointer?.id===event.pointerId) stopPointer();};
    scroll.addEventListener('pointercancel',cancelPointer);
    scroll.addEventListener('lostpointercapture',cancelPointer);
    scroll.addEventListener('scroll',()=>{
      if (pointer) queuePointer();
      else clearTripPreview();
    },{passive:true});
    on(window,'blur',()=>{if (pointer) stopPointer();});
    on(window,'vitrine-columns-updated',()=>{if (pointer) stopPointer();});
    on(window,'resize',()=>stopPointer());
    on(window,'keydown',event=>{
      if (pointer && event.key==='Escape') {
        event.preventDefault();
        event.stopImmediatePropagation();
        stopPointer();
      }
    },true);
    scope?.cleanup(stopPointer);
    scope?.beforeLeave(()=>stopPointer());
  }

  on(window,'pagehide',()=>{
    departure++;
    busy=false;
    body.removeAttribute('data-quick-order-saving');
    if (pointerOrder) stopPointer();
  });

  body.addEventListener('dragstart',event=>{
    const handle=event.target.closest(dragButton);
    if (!handle) return;
    if (pointerOrder || busy || gridEditing()) {
      event.preventDefault();
      return;
    }
    const row=handle.closest('tr');
    source=row.dataset.rowNumber;
    event.dataTransfer.effectAllowed='move';
    event.dataTransfer.setData('text/plain',source);
  });
  body.addEventListener('dragover',event=>{
    if (pointerOrder) return;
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
    if (pointerOrder) return;
    const target=targetFor(event.target,event.clientY,source);
    if (!target || busy) return;
    event.preventDefault();
    const moved=source;
    source=null;
    clearMarker();
    saveMove(moved,{target:Number(target.row.dataset.rowNumber),after:target.after});
  });
  function gridEditing() {
    return window.VitrineGrid.editing() || (invoiceRows && (body.dataset.invoiceBaseEditing==='1' ||
      body.dataset.invoiceBaseBusy==='1' || document.getElementById('invoice-base-remove-dialog')?.open));
  }

  async function saveInvoiceMove(row,target) {
    const targetRow=findRow(target.row);
    if (!row || !targetRow || !active() || gridEditing()) { clearTripPreview(); return; }
    busy=true;
    const detail={row,target:targetRow,after:target.after};
    try {
      body.dispatchEvent(new CustomEvent('invoice-row-move',{detail}));
      await detail.settlement;
    } finally {
      clearTripPreview();
      busy=false;
    }
  }

  (pointerOrder ? scroll : body).addEventListener('keydown',event=>{
    const button=event.target.closest(dragButton);
    if (!button || !['ArrowUp','ArrowDown'].includes(event.key) || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    if (busy || pointer || gridEditing()) return;
    const row=button.closest('tr');
    const after=event.key==='ArrowDown';
    if (tripOrder) {
      const destination=window.VitrineRows.neighboringTripTarget(row.dataset.rowNumber,after,canChangeDay);
      if (destination) saveMove(row.dataset.rowNumber,{...destination,sourceDate:row.dataset.tripDate},button);
      return;
    }
    const target=after ? row.nextElementSibling : row.previousElementSibling;
    if (!target?.matches(activeRows)) return;
    if (invoiceRows) { void saveInvoiceMove(row,{row:Number(target.dataset.rowNumber),after}); return; }
    saveMove(row.dataset.rowNumber,{target:Number(target.dataset.rowNumber),after},button);
  });

  async function saveMove(moved,destination,button,preview,selected) {
    if (!active() || blocksTransitMove(destination.sourceDate,destination.date,destination.target)) return;
    const move={source:Number(moved),...destination};
    // The undated rank in the database also supplies the order inside «В пути».
    if (move.sourceDate==='transit' && move.date==='transit') move.sourceDate=move.date='undated';
    const epoch=departure;
    const current=()=>epoch===departure && active();
    let confirm,applied=false;
    if (tripOrder) {
      move.requestId=crypto.randomUUID();
      tripMove=new Promise(resolve=>{confirm=resolve;});
      ownMoves.set(move.requestId,tripMove);
    }
    busy=true;
    body.setAttribute('data-quick-order-saving','');
    try {
      if (selected) {
        const {selection,selectionError,selectionNotice}=await selected;
        if (!current()) return;
        if (selectionError) throw new Error(selectionError);
        const notice=selectionNotice || (selection && move.date===move.sourceDate
          ? 'Выбранные рейсы можно перенести только на другую дату.' : '');
        if (notice) {
          window.PlanexNotifications.show({tone:'info',message:notice});
          return;
        }
        if (selection) {
          move.selection=selection;
          window.VitrineRows.trackRowWrite(move.requestId,tripMove);
        }
      }
      const response=await fetch(orderPath(),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify(move)});
      if (!current()) return;
      const result=await response.json();
      if (!current()) return;
      if (!response.ok) throw new Error(result.error?.message || 'Не удалось изменить порядок строк.');
      if (!result.changed) {applied=true;return;}
      const history=tripOrder || discountOrder ? window.VitrineClipboardHistory?.refreshAfterWrite?.() : undefined;
      if (result.dateCell) window.VitrineRows.patch(result.dateCell);
      for (const cell of result.dateCells??[]) window.VitrineRows.patch(cell);
      if (preview && tripPreview===preview) preview.confirmed=true;
      else rememberMove(result.row??moved);
      await Promise.all([history,window.VitrineRows.refreshManifest({keepViewport:true,reordered:tripOrder,
        groups:result.groups,searchGroups:result.searchGroups,rowIds:result.rowIds})]);
      if (!current()) return;
      if (result.dateCell?.column==='F') window.VitrineRows.refreshTripStorage?.(result.dateCell.row,'F');
      if ((!tripOrder || savedRowsOnly) && button && (document.activeElement===button || document.activeElement===document.body || document.activeElement===scroll)) {
        findRow(moved)?.querySelector(dragButton)?.focus({preventScroll:true});
      }
      applied=true;
    } catch (error) {
      if (current()) window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      confirm?.(applied);
      if (current()) {
        if (preview && tripPreview===preview) clearTripPreview();
        if (move.requestId) setTimeout(()=>ownMoves.delete(move.requestId),30000);
        busy=false;
        body.removeAttribute('data-quick-order-saving');
      } else if (move.requestId) ownMoves.delete(move.requestId);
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
    const remoteOrders=[];
    let remoteOrderTask=false,remoteOrderTimer=null;
    const blocked=()=>document.hidden || document.querySelector('dialog[open]') || window.VitrineGrid?.editing();
    function scheduleRemoteOrders() {
      if (!remoteOrders.length || remoteOrderTask || !active() || blocked()) return;
      if (window.VitrineGrid?.rangeBusy()) {
        if (remoteOrderTimer===null) remoteOrderTimer=setTimeout(()=>{
          remoteOrderTimer=null;
          scheduleRemoteOrders();
        },120);
        return;
      }
      const epoch=departure;
      const current=()=>epoch===departure && active();
      remoteOrderTask=true;
      void (async()=>{
        while (remoteOrders.length && current() && !blocked() && !window.VitrineGrid?.rangeBusy()) {
          const move=remoteOrders[0];
          const rows=window.VitrineRows;
          const groups=await rows.projectTripOrder?.(move).catch(()=>null);
          if (!current() || blocked() || window.VitrineGrid?.rangeBusy()) return;
          // A complete read covers every queued event if the next projection cannot be verified.
          const covered=remoteOrders.splice(0,groups ? 1 : remoteOrders.length);
          for (const change of covered) rememberMove(change.row,change.direction);
          await rows.refreshManifest({keepViewport:true,keepVisible:true,reordered:true,groups,orderToday:move.order?.today});
          if (current() && move.tableSlug==='vyvoz' && (!groups || Object.keys(groups.after).length>1)) {
            for (const change of covered) rows.refreshTripStorage?.(change.row,'F');
          }
        }
      })().catch(error=>{
        if (current()) window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось обновить порядок рейсов.'});
      }).finally(()=>{remoteOrderTask=false;scheduleRemoteOrders();});
    }
    on(window,'workspace:event',event=>{
      const move=event.detail?.data;
      if (!active() || event.detail?.event!=='trip.row.reordered' || move?.tableSlug!==document.body.dataset.workspaceTable || !Number.isSafeInteger(move.row)) return;
      const epoch=departure;
      function applyRemoteMove() {
        if (epoch!==departure || !active()) return;
        remoteOrders.push(move);
        scheduleRemoteOrders();
      }
      const local=ownMoves.get(move.requestId);
      if (local) local.then(confirmed=>{if (!confirmed) applyRemoteMove();});
      else applyRemoteMove();
    });
    on(window,'vitrine-editor-closed',scheduleRemoteOrders);
    on(document,'close',scheduleRemoteOrders,true);
    on(document,'visibilitychange',scheduleRemoteOrders);
  }
  on(window,'vitrine-rows-updated',animateMoves);
  on(window,'vitrine-rows-updated',decorate);
  if (invoiceRows) on(window,'vitrine-rows-updated',()=>{ if (pointer) stopPointer(); });
  if (tripOrder) on(window,'vitrine-rows-updated',()=>{
    if (tripPreview?.confirmed) {clearTripPreview();return;}
    if (!pointer) return;
    if (tripPreview) {
      const current=findRow(pointer.source);
      if ((current && current.dataset.tripDate!==pointer.date) ||
          window.VitrineRows.tripDragUnit(current??tripPreview.origin)!==tripPreview.unit) {
        stopPointer();
        return;
      }
      tripPreview.dirty=true;
    }
    queuePointer();
  });
  decorate();
}, ['VitrineRowOrder']);
