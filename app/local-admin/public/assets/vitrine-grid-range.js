'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  const cancelAnimationFrame = scope?.cancelFrame ?? window.cancelAnimationFrame.bind(window);
  const grid = window.VitrineGrid;
  const isTripGrid = document.body.dataset.workspaceTable==='vyvoz' && !document.body.dataset.vitrineCatalog;
  const rows = window.VitrineRows;
  const table = document.querySelector('.vitrine-table');
  if (!grid || !rows || !table) return;
  const selectableOrderRows = isTripGrid || document.body.hasAttribute('data-vitrine-row-selection');
  const scroll = table.closest('.vitrine-table-scroll');
  const cellSelector = 'td[data-edit-cell]:not([hidden])';
  const pasteCellSelector = cellSelector+':not([data-readonly-cell],[data-derived-source],[aria-readonly="true"])';
  const rowKey = cell => cell.closest('tr').dataset.rowNumber;
  const point = cell => ({row:rowKey(cell),column:cell.dataset.column});
  const same = (a,b) => a?.row===b?.row && a?.column===b?.column;
  const report = error => window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось обработать диапазон.'});
  const rowHeaders = '[data-trip-row-selector]';
  const selectedRows = new Set();
  let lastHeader = null;
  let range = null;
  let separateSelection = null;
  let lastCell = null;
  let copiedRange = null;
  let copyCheck = null;
  const invalidCopies = new Set();
  let copiedSelection = null;
  let singleSelection = null;
  let clipboard = scope?.carry.clipboard ?? null;
  let copyVersion = 0;
  let hiddenCopyVersion = 0;
  let rowCopyInFlight = null;
  const rowClipboardType = 'application/x-dltk-rows';
  const linkedCopyColumns = ['B','M','O','S','W','Y','AE','AF','AG','DP'];
  const view=window.VitrineGridScope.currentTripView;
  let drag = null;
  let scrollFrame = 0;
  let swallowClick = false;
  let inspectionFocus = null;
  let painted = new Set();

  function span(values,first,last) {
    const a=values.indexOf(first), b=values.indexOf(last);
    return a<0 || b<0 ? [] : values.slice(Math.min(a,b),Math.max(a,b)+1);
  }

  function bounds(selection=range,rowOrder=rows.rangeRows(),columnOrder=rows.visibleColumns()) {
    if (!selection) return null;
    const rowKeys = span(rowOrder,selection.anchor.row,selection.end.row);
    const columns = span(columnOrder,selection.anchor.column,selection.end.column);
    return rowKeys.length && columns.length ? {rowKeys,columns} : null;
  }

  const cellKey = ({row,column}) => row+':'+column;
  const includesPoint = (area,location) => area.rowKeys.includes(location.row) && area.columns.includes(location.column);

  function separateBounds(preview=false) {
    const {ranges,omitted}=separateSelection;
    const selected=preview && drag?.additive && drag.started ? [...ranges,drag] : ranges;
    const rowOrder=rows.rangeRows(), columnOrder=rows.visibleColumns();
    return {areas:selected.map(item=>bounds(item,rowOrder,columnOrder)).filter(Boolean),omitted};
  }

  function addSeparateRange({anchor,end,started}) {
    const {ranges,omitted}=separateSelection;
    const area=bounds({anchor,end});
    if (!area) return;
    if (started) {
      ranges.push({anchor,end});
      for (const [key,location] of omitted) {
        if (includesPoint(area,location)) omitted.delete(key);
      }
    } else {
      const key=cellKey(anchor);
      if (omitted.delete(key)) return;
      if (separateBounds().areas.some(item=>includesPoint(item,anchor))) omitted.set(key,anchor);
      else ranges.push({anchor,end});
    }
  }

  function rowSelection() {
    return rows.rangeRows().filter(key=>selectedRows.has(key));
  }

  function headerRows(header) {
    const key=header.closest('tr').dataset.rowNumber;
    return selectedRows.has(key) ? rowSelection() : [key];
  }

  function deletionRows(header=null) {
    const key=header?.closest('tr').dataset.rowNumber;
    if (key && !selectedRows.has(key)) return [key];
    const visible=rowSelection();
    const visibleKeys=new Set(visible);
    return [...visible,...Array.from(selectedRows).filter(row=>!visibleKeys.has(row))];
  }

  function selectHeader(header,extendRows=false) {
    const key=header.closest('tr').dataset.rowNumber;
    const added=[];
    if (selectedRows.has(key) && !extendRows) selectedRows.delete(key);
    else {
      const keys=extendRows && lastHeader ? span(rows.rangeRows(),lastHeader,key) : [key];
      for (const id of keys) {
        if (!Number(id) || selectedRows.has(id)) continue;
        selectedRows.add(id);
        added.push(id);
      }
    }
    lastHeader=key;
    range=separateSelection=lastCell=singleSelection=null;
    if (!selectedRows.size) {
      copyVersion++;
      removeCopyHighlight();
    }
    draw();
    if (added.length) flashCopiedCells({rowKeys:added,columns:rows.visibleColumns(),wholeRows:true,selection:true});
    if (selectedRows.size) copyRows(rowSelection()).catch(report);
  }

  function copyHeader(header) {
    const key=header.closest('tr').dataset.rowNumber;
    const keys=headerRows(header);
    if (!selectedRows.has(key)) {
      selectedRows.clear();
      selectedRows.add(key);
      lastHeader=key;
      range=separateSelection=lastCell=singleSelection=null;
      draw();
    }
    return copyRows(keys);
  }

  function rowTarget() {
    if (!selectedRows.size) return null;
    const records=Array.from(table.querySelectorAll('tr[data-row-number]'));
    const record=records.find(row=>row.dataset.rowNumber===lastHeader && selectedRows.has(lastHeader))
      ?? records.find(row=>selectedRows.has(row.dataset.rowNumber));
    return record?.querySelector(pasteCellSelector)??record?.querySelector(cellSelector)??null;
  }

  function clearRows() {
    if (!selectedRows.size && lastHeader===null) return false;
    selectedRows.clear();
    lastHeader=null;
    draw();
    return true;
  }

  function addresses(cell) {
    const selected = bounds();
    if (selected && includesPoint(selected,point(cell))) return selected;
    return {rowKeys:[rowKey(cell)],columns:[cell.dataset.column]};
  }

  function protectedCopyColumns(wholeRows) {
    const selector=wholeRows ? 'thead th:is([data-no-copy],[data-no-row-copy])' : 'thead th[data-no-copy]';
    return new Set(Array.from(table.querySelectorAll(selector),header=>header.dataset.column));
  }

  function separateCopyArea(protectedColumns) {
    const {areas,omitted}=separateBounds();
    const permitted=areas.map(part=>({...part,columns:part.columns.filter(column=>!protectedColumns.has(column))}))
      .filter(part=>part.columns.length);
    return {areas:permitted,omitted:new Map(omitted),rowKeys:[...new Set(permitted.flatMap(part=>part.rowKeys))],
      columns:[...new Set(permitted.flatMap(part=>part.columns))]};
  }

  function canCopyAsTable() {
    if (!isTripGrid || !separateSelection) return false;
    const area=separateCopyArea(protectedCopyColumns(false));
    if (area.columns.length<2) return false;
    const selectedColumns=new Set();
    for (const {column} of separateCopyCells(area,rows.cachedRangeRows(area.rowKeys))) {
      selectedColumns.add(column);
      if (selectedColumns.size>1) return true;
    }
    return false;
  }

  function draw() {
    const visible = new Map(Array.from(table.querySelectorAll('tbody tr[data-row-number]'),row=>[row.dataset.rowNumber,row]));
    const marks = new Map();
    function mark(area,kind,omitted) {
      if (!area) return;
      for (const [r,id] of area.rowKeys.entries()) {
        const row = visible.get(id);
        if (!row) continue;
        for (const [c,column] of area.columns.entries()) {
          if (omitted?.has(id+':'+column)) continue;
          const cell = row.querySelector('td[data-column="'+column+'"]:not([hidden])');
          if (!cell) continue;
          const edges = [area.wholeRows || r===0?'top':'',area.wholeRows || r===area.rowKeys.length-1?'bottom':'',
            c===0?'left':'',c===area.columns.length-1?'right':''].filter(Boolean).join(' ');
          marks.set(cell,{kind,edges});
          if (kind==='selected' || kind==='row-selected') cell.setAttribute('aria-selected','true');
        }
      }
    }
    for (const cell of painted) {
      cell.removeAttribute('data-vitrine-range');
      cell.removeAttribute('data-vitrine-range-edges');
      cell.removeAttribute('data-vitrine-copy-error');
      if (!cell.classList.contains('is-current-cell')) cell.setAttribute('aria-selected','false');
    }
    const selected = selectedRows.size ? {rowKeys:rowSelection(),columns:rows.visibleColumns(),wholeRows:true}
      : bounds() ?? (singleSelection ? {rowKeys:[singleSelection.row],columns:[singleSelection.column]} : null);
    const separate=separateSelection && separateBounds(true);
    function markSelection() {
      if (separate) {
        for (const area of separate.areas) mark(area,'selected',separate.omitted);
        const active=table.querySelector('.is-current-cell');
        if (active && separate.omitted.has(cellKey(point(active)))) active.setAttribute('aria-selected','false');
      } else mark(selected,selected?.wholeRows ? 'row-selected' : 'selected');
    }
    function markCopied() {
      if (copiedRange?.areas) {
        for (const area of copiedRange.areas) mark(area,'copied',copiedRange.omitted);
      } else mark(copiedRange,'copied');
    }
    for (const row of visible.values()) {
      const header=row.querySelector(rowHeaders);
      if (header) {
        const selected=selectedRows.has(row.dataset.rowNumber);
        if (!selected && row.hasAttribute('data-vitrine-row-selected')) {
          for (const cell of row.querySelectorAll('.just-row-selected')) cell.classList.remove('just-row-selected');
        }
        row.toggleAttribute('data-vitrine-row-selected',selected);
        row.setAttribute('aria-selected',String(selected));
      }
    }
    if (copiedRange && ((separateSelection??range)!==copiedSelection || singleSelection)) {
      markCopied();
      markSelection();
    } else {
      markSelection();
      markCopied();
    }
    for (const [cell,{kind,edges}] of marks) {
      cell.dataset.vitrineRange=kind;
      cell.dataset.vitrineRangeEdges=edges;
      if (kind==='copied' && invalidCopies.has(rowKey(cell)+':'+cell.dataset.column)) {
        cell.setAttribute('data-vitrine-copy-error','');
      }
    }
    painted = new Set(marks.keys());
  }

  function clearSelection() {
    lastCell=null;
    if (!range && !separateSelection) return;
    if (separateSelection) copyVersion++;
    range=separateSelection=null;
    table.querySelector('.is-current-cell')?.setAttribute('aria-selected','true');
    draw();
  }

  function extend(anchor,end) {
    if (same(anchor,end)) {
      if (!range) return;
      range=null;
      draw();
    }
    else {
      if (same(range?.anchor,anchor) && same(range?.end,end)) return;
      range={anchor,end};
      draw();
    }
  }

  table.setAttribute('aria-multiselectable','true');
  table.addEventListener('pointerdown',event=>{
    swallowClick=false;
    if (event.button!==0 || grid.editing() || grid.rangeBusy() || event.target.closest('button, a, input, select, textarea')) return;
    const cell = event.target.closest(cellSelector);
    if (!cell) return;
    const anchor=point(cell);
    if (isTripGrid && (event.ctrlKey || event.metaKey) && !event.altKey) {
      if (selectedRows.size) clearRows();
      const previous=range ?? (lastCell ? {anchor:lastCell,end:lastCell} : null);
      const {ranges,omitted}=separateSelection ?? {ranges:previous ? [previous] : [],omitted:new Map()};
      separateSelection={ranges,omitted,active:anchor};
      range=singleSelection=null;
      copyVersion++;
      drag={pointer:event.pointerId,anchor,end:anchor,additive:true,started:false,x:event.clientX,y:event.clientY};
      grid.select(cell);
      draw();
      return;
    }
    if (event.shiftKey) {
      const current = table.querySelector('.is-current-cell');
      const anchor = range?.anchor ?? (current ? point(current) : grid.tripSelection?.());
      if (anchor && rows.rangeRows().includes(anchor.row) && rows.visibleColumns().includes(anchor.column)) {
        event.preventDefault();
        event.stopPropagation();
        if (separateSelection) clearSelection();
        extend(anchor,point(cell));
        swallowClick=true;
        return;
      }
    }
    if (selectedRows.size) clearRows();
    clearSelection();
    lastCell=anchor;
    drag={pointer:event.pointerId,anchor,started:false,x:event.clientX,y:event.clientY};
    grid.select(cell);
    if (copiedRange) {
      singleSelection=drag.anchor;
      draw();
    }
  },true);

  function updateDrag() {
    if (!drag) return;
    const rect = scroll.getBoundingClientRect();
    const bodyTop = Math.min(rect.bottom-2,Math.max(rect.top,table.tHead.getBoundingClientRect().bottom));
    const x = Math.max(rect.left+1,Math.min(rect.right-2,drag.x));
    const y = Math.max(bodyTop+1,Math.min(rect.bottom-2,drag.y));
    const cell = document.elementFromPoint(x,y)?.closest(cellSelector);
    if (cell && table.contains(cell)) {
      const end=point(cell);
      if (!same(drag.anchor,end)) drag.started=true;
      if (drag.started && drag.additive) {
        if (!same(drag.end,end)) {
          drag.end=end;
          draw();
        }
      } else if (drag.started) extend(drag.anchor,end);
    }
    if (!drag.started) return;
    const dx = drag.x<rect.left+16 ? -16 : drag.x>rect.right-16 ? 16 : 0;
    const dy = drag.y<bodyTop+12 ? -16 : drag.y>rect.bottom-16 ? 16 : 0;
    const left=scroll.scrollLeft, top=scroll.scrollTop;
    if (dx || dy) scroll.scrollBy(dx,dy);
    if (!scrollFrame && (left!==scroll.scrollLeft || top!==scroll.scrollTop)) {
      scrollFrame=requestAnimationFrame(()=>{scrollFrame=0;updateDrag();});
    }
  }

  on(window,'pointermove',event=>{
    if (drag?.pointer!==event.pointerId || !(event.buttons&1)) return;
    drag.x=event.clientX;
    drag.y=event.clientY;
    updateDrag();
  });
  function finishDrag(commit=false) {
    if (drag?.additive && separateSelection) {
      if (commit) addSeparateRange(drag);
      swallowClick=true;
      drag=null;
      draw();
    } else {
      swallowClick=drag?.started??swallowClick;
    }
    drag=null;
    cancelAnimationFrame(scrollFrame);
    scrollFrame=0;
  }
  on(window,'pointerup',event=>{if (drag?.pointer===event.pointerId) finishDrag(true);});
  on(window,'pointercancel',()=>finishDrag());
  on(window,'blur',()=>finishDrag());
  table.addEventListener('click',event=>{
    const header=event.target.closest(rowHeaders);
    if (header && !event.target.closest('button,a') && !grid.editing() && !grid.rangeBusy()) {
      event.preventDefault();
      event.stopImmediatePropagation();
      selectHeader(header,event.shiftKey);
      return;
    }
    if (!swallowClick) return;
    swallowClick=false;
    event.preventDefault();
    event.stopImmediatePropagation();
  },true);
  function focusKeepingSelection(cell) {
    inspectionFocus=cell;
    try {
      cell.focus({preventScroll:true});
    } finally {
      inspectionFocus=null;
    }
  }

  on(window,'vitrine-cell-selected',()=>{
    const active=table.querySelector('.is-current-cell');
    if (!active) return;
    const location=point(active);
    const keepSelection=active===inspectionFocus;
    if (separateSelection && !same(location,separateSelection.active)) {
      if (keepSelection) separateSelection.active=location;
      else clearSelection();
    }
    if (table.classList.contains('keyboard-navigation')) lastCell=location;
    const previousSingle=singleSelection;
    if (copiedRange && table.classList.contains('keyboard-navigation')) singleSelection=point(active);
    else if (singleSelection && !same(point(active),singleSelection)) singleSelection=null;
    if (range && !keepSelection && !same(location,range.anchor)) clearSelection();
    else if (keepSelection || !same(previousSingle,singleSelection)) draw();
  });
  for (const name of ['vitrine-rows-updated','vitrine-columns-updated']) {
    on(window,name,()=>{if (painted.size || range || separateSelection || copiedRange || selectedRows.size) draw();});
  }

  on(document,'keydown',event=>{
    if (window.VitrineClipboardMenu?.opened()) return;
    const control=event.target.closest('button,a,input,select,textarea,[contenteditable="true"],dialog,[role="menu"]');
    const header=control && event.key!=='Escape' ? null : event.target.closest(rowHeaders);
    const cell=event.target.closest(cellSelector);
    const gridBackground=event.target===document.body || event.target===scroll;
    const remembered=gridBackground ? grid.tripSelection?.() : null;
    const focusLeftViewport=gridBackground && (range || separateSelection || copiedRange || selectedRows.size || remembered);
    if (event.key==='Delete' && selectedRows.size && !control && (header || cell || focusLeftViewport) &&
      !event.defaultPrevented && !event.isComposing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey &&
      !grid.editing() && !grid.rangeBusy() && !document.querySelector('dialog[open]')) {
      event.preventDefault();
      event.stopImmediatePropagation();
      const actions=window.VitrineDirectoryActions;
      if (!event.repeat && actions?.canDeleteTripRows) actions.deleteRows(deletionRows()).catch(report);
      return;
    }
    if (header && ['Enter',' ','Escape'].includes(event.key) && !grid.editing() && !grid.rangeBusy()) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (event.key==='Escape') {
        const cleared=removeCopyHighlight();
        if (!clearRows() && cleared) draw();
      } else selectHeader(header,event.shiftKey);
      return;
    }
    if ((!cell && !focusLeftViewport) || grid.editing() || grid.rangeBusy()) return;
    if (separateSelection && event.key==='Delete' && !control && !event.defaultPrevented && !event.isComposing &&
      !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey && !document.querySelector('dialog[open]')) {
      event.preventDefault();
      if (!event.repeat) window.PlanexNotifications.show({tone:'info',message:'Для очистки сначала выделите одну ячейку или соседние ячейки.'});
      return;
    }
    if (event.key==='Escape') {
      const clearedCopy=removeCopyHighlight();
      if (range || separateSelection) {
        event.preventDefault();
        clearSelection();
      } else if (!clearRows() && clearedCopy) draw();
      return;
    }
    const movement = {ArrowLeft:[0,-1],ArrowRight:[0,1],ArrowUp:[-1,0],ArrowDown:[1,0]}[event.key];
    if (!event.shiftKey || !movement || event.altKey || event.ctrlKey || event.metaKey) return;
    if (separateSelection) clearSelection();
    const anchor=range?.anchor ?? (cell ? point(cell) : remembered);
    if (!anchor) return;
    event.preventDefault();
    event.stopPropagation();
    const end=range?.end??anchor;
    const rowKeys=rows.rangeRows(), columns=rows.visibleColumns();
    const rowIndex=rowKeys.indexOf(end.row), columnIndex=columns.indexOf(end.column);
    if (rowIndex<0 || columnIndex<0) return;
    const row=rowKeys[rowIndex+movement[0]], column=columns[columnIndex+movement[1]];
    if (!row || !column) return;
    extend(anchor,{row,column});
    rows.revealRangeEnd(row,column).catch(report);
  },true);

  function selectContext(cell) {
    if (selectedRows.size) clearRows();
    const area=bounds(), location=point(cell);
    if (area && includesPoint(area,location)) return table.querySelector('.is-current-cell')??cell;
    if (separateSelection) {
      const {areas,omitted}=separateBounds();
      if (!omitted.has(cellKey(location)) && areas.some(item=>includesPoint(item,location))) return cell;
    }
    clearSelection();
    if (!isTripGrid) {
      grid.select(cell);
      cell.focus({preventScroll:true});
    }
    return cell;
  }

  function cellText(cell) {
    if (cell.hasAttribute('data-no-copy')) return '';
    return cell.dataset.unloadValue ?? cell.querySelector('[data-trip-margin-value]')?.dataset.tripMarginValue
      ?? cell.querySelector('[data-trip-vehicle-value],[data-password-cell-value],[data-trip-services-value],[data-trip-invoice-value],[data-integration-public-value],[data-trip-delivered-value]')?.textContent ?? cell.textContent;
  }

  function externalCellText(cell,value) {
    const dropoff=window.VitrineDropoff;
    if (isTripGrid && !view && cell.dataset.column==='M' && value.trim() && dropoff?.supports(cell)) return dropoff.copyText(cell);
    return value;
  }

  if (isTripGrid) {
    const tripCopyFields=[
      ['C','Слот'],['D','Релиз'],['E','Постановка'],['F','Дата'],['G','Время'],
      ['H','Номер КТК'],['I','Тип'],['J','Вес (брутто)'],['K','Выгрузка'],
      ['L','Контакты'],['M','Сдача'],['N','Слот/Заявка'],['V','Комментарий'],
    ];

    function tripCopyText(row) {
      const lines=[];
      for (const [column,label] of tripCopyFields) {
        const cell=row.querySelector(`td[data-column="${column}"]:not([data-no-copy])`);
        if (!cell || table.tHead.querySelector(`th[data-column="${column}"]:is([data-no-copy],[data-no-row-copy])`)) continue;
        let value=cellText(cell).trim();
        if (column==='J' && /^[0-9 \u00a0\u202f]+(?:[.,][0-9]+)?$/u.test(value)) value+=' кг';
        if (column==='L') value=value.replace(/^Контакты на выгрузке:\s*/i,'');
        const dropoff=window.VitrineDropoff;
        if (column==='M' && dropoff?.supports(cell)) lines.push(dropoff.copyText(cell,value || '—',label));
        else lines.push(`${label}: ${value || '—'}`);
      }
      return lines.join('\n');
    }

    async function readClientTripCopy(row) {
      const endpoint=window.VitrineGridScope.url('/api/vitrine/rows',{ids:[Number(row.dataset.rowNumber)],
        rowFilters:true,tripClientCopy:true});
      const response=await fetch(endpoint,{credentials:'same-origin',cache:'no-store'});
      const result=await response.json();
      if (!response.ok || !result.text) throw new Error('Не удалось получить данные рейса.');
      return result;
    }

    on(table,'click',async event=>{
      const button=event.target.closest('[data-trip-copy-details]');
      if (!button) return;
      const row=button.closest('tr');
      if (row.hasAttribute('data-trip-draft')) {
        window.PlanexNotifications.show({tone:'info',message:'Сначала заполните данные рейса.'});
        return;
      }
      try {
        const data=table.hasAttribute('data-trip-client-copy') ? readClientTripCopy(row) : {text:tripCopyText(row)};
        if (data.text==='') return;
        await writeClipboard(data,false);
      } catch {
        window.PlanexNotifications.show({tone:'danger',message:'Не удалось скопировать данные рейса.'});
        return;
      }
      window.PlanexNotifications.show({tone:'success',message:'Данные рейса скопированы.'});
    });
  }

  function transportRevisions(row) {
    const fields=['O','P','S'].map(column=>[column,row.querySelector('td[data-column="'+column+'"]')?.dataset.revision]);
    if (fields.some(([,revision])=>revision===undefined)) return undefined;
    return Object.fromEntries(fields.map(([column,revision])=>[column,Number(revision)]));
  }

  function copyData(area,mountedRows,clearEmptySelection) {
    let hasCopyableCell=false;
    const values = mountedRows.map(row=>area.columns.map(column=>{
      const cell=row.querySelector('td[data-column="'+column+'"]');
      const copyable=!cell.hasAttribute('data-no-copy');
      hasCopyableCell ||= copyable;
      const value=cellText(cell);
      const dropoff=window.VitrineDropoff;
      const copyLink=!(area.wholeRows && dropoff?.supports(cell) && !dropoff.hasActiveTerminal(cell,value));
      const ref=copyLink && copyable && Number(cell.dataset.row)>0 ? {row:Number(cell.dataset.row),column,revision:Number(cell.dataset.revision),
        table:document.body.dataset.workspaceTable,baseHash:window.VitrineGridScope.baseHash(cell),value} : null;
      if (ref && isTripGrid && column==='O') ref.transportRevisions=transportRevisions(row);
      if (ref && isTripGrid && ['W','Y'].includes(column) && cell.hasAttribute('data-formula') &&
        !row.hasAttribute('data-directory-archived')) ref.hasFormula=true;
      return {value,source:ref};
    }));
    if (clearEmptySelection) {
      if (!hasCopyableCell) return null;
      if (values.every(row=>row.every(({value})=>!value.trim()))) return {text:'',emptySelection:true};
    }
    const one=values.length===1 && values[0].length===1;
    if (one) {
      const {value}=values[0][0];
      // Outside LK, expose the dispatch instructions. Within LK, keep the linked terminal value and source.
      if (!area.wholeRows && area.columns[0]==='M') {
        const cell=mountedRows[0].querySelector('td[data-column="M"]');
        const text=externalCellText(cell,value);
        if (text!==value) return {text,values,formattedDropoff:true};
      }
      if (isTripGrid && !area.wholeRows && area.columns[0]==='BL' && values[0][0].source) {
        const version=mountedRows[0].querySelector('[data-trip-services-copy-version]')?.dataset.tripServicesCopyVersion;
        if (version) return {text:value,values,terminalServicesSource:{row:values[0][0].source.row,version}};
      }
      return {text:value,values};
    }
    // Keep source values for copying inside LK and provide the full M text to external applications.
    const displayValues=!area.wholeRows && area.columns.includes('M') ? values.map((row,index)=>row.map(({value},column)=>
      area.columns[column]==='M' ? externalCellText(mountedRows[index].querySelector('td[data-column="M"]'),value) : value)) : null;
    return tableCopyData(values,displayValues);
  }

  function tableCopyData(values,displayValues=null) {
    const escape=value=>/["\t\n\r]/.test(value) ? '"'+value.replaceAll('"','""')+'"' : value;
    const display=displayValues??values.map(row=>row.map(cell=>cell.value));
    const expanded=displayValues?.some((row,index)=>row.some((value,column)=>value!==values[index][column].value));
    return {text:display.map(row=>row.map(escape).join('\t')).join('\r\n'),values,displayValues:expanded ? displayValues : null};
  }

  const alignedColumnGap=5;

  function alignedTableParts(values,displayValues=null) {
    const widths=Array(values[0].length).fill(0);
    const lines=values.map((row,index)=>row.map(({value},column)=>{
      // Plain text uses one line per record. The HTML table retains line breaks within cells.
      const text=(displayValues?.[index][column]??value).replace(/[\t\r\n\f\u0085\u2028\u2029]+/g,' ').replace(/[\u00a0\u202f]/g,' ').trim();
      const width=Array.from(text.replace(/\p{M}/gu,'')).length;
      widths[column]=Math.max(widths[column],width);
      return {text,width};
    }));
    return {widths,lines};
  }

  function alignedTableText(values,displayValues=null) {
    const {widths,lines}=alignedTableParts(values,displayValues);
    return lines.map(row=>row.map(({text,width},column)=>column===widths.length-1
      ? text : text+' '.repeat(widths[column]-width+alignedColumnGap)).join('').trimEnd()).join('\r\n');
  }

  function* separateCopyCells({areas,omitted,rowKeys},mountedRows) {
    const records=new Map(rowKeys.map((key,index)=>[key,mountedRows[index]]));
    const seen=new Set(omitted.keys());
    for (const {rowKeys,columns} of areas) {
      for (const row of rowKeys) {
        for (const column of columns) {
          const key=cellKey({row,column});
          if (seen.has(key)) continue;
          seen.add(key);
          const record=records.get(row);
          const cell=record?.querySelector('td[data-column="'+column+'"]');
          if (!record || (cell && !cell.hasAttribute('data-no-copy'))) yield {row,column,cell};
        }
      }
    }
  }

  function separateCopyData(area,mountedRows) {
    const values=[];
    const display=[];
    let hasCopyableCell=false;
    for (const {cell} of separateCopyCells(area,mountedRows)) {
      if (!cell) continue;
      hasCopyableCell=true;
      const value=cellText(cell);
      if (value) {
        values.push([{value}]);
        display.push(externalCellText(cell,value));
      }
    }
    if (!hasCopyableCell) return null;
    if (!values.some(([{value}])=>value.trim())) return {text:'',emptySelection:true};
    const formattedDropoffList=display.some((text,index)=>text!==values[index][0].value);
    return {text:display.join('\r\n'),values,plainList:true,formattedDropoffList,
      displayValues:formattedDropoffList ? display.map(value=>[value]) : null};
  }

  function separateTableCopyData(area,mountedRows,columns,orderedRows) {
    const selected=new Map(), copiedColumns=new Set();
    for (const {row,column,cell} of separateCopyCells(area,mountedRows)) {
      if (!cell) continue;
      if (!selected.has(row)) selected.set(row,new Map());
      const value=cellText(cell);
      selected.get(row).set(column,{value,display:externalCellText(cell,value)});
      copiedColumns.add(column);
    }
    if (!selected.size) return null;
    const visibleColumns=columns.filter(column=>copiedColumns.has(column));
    const records=orderedRows.filter(row=>selected.has(row)).map(row=>visibleColumns.map(column=>
      selected.get(row).get(column)??{value:'',display:''}));
    const values=records.map(row=>row.map(({value})=>({value})));
    if (values.every(row=>row.every(({value})=>!value.trim()))) return {text:'',emptySelection:true};
    const displayValues=records.map(row=>row.map(({display})=>display));
    const expanded=displayValues.some((row,index)=>row.some((value,column)=>value!==values[index][column].value));
    return {text:alignedTableText(values,displayValues),values,displayValues:expanded ? displayValues : null,alignedTable:true};
  }

  function isRangeData(data) {
    return data.values.length>1 || data.values[0].length>1;
  }

  function rowClipboardClass(id) {
    return 'dltk-clipboard-rows-'+id;
  }

  const observerClipboardAttribute='data-dltk-clipboard-observer';
  function observerClipboardSource(raw,value,column) {
    if (!raw) return null;
    let source;
    try { source=JSON.parse(raw); } catch { return null; }
    if (source?.table!=='vyvoz' || !['AE','AF','AG','DP'].includes(source.column) || (column && source.column!==column) ||
        typeof source.value!=='string' || source.value.replace(/\r\n?/g,'\n')!==value.replace(/\r\n?/g,'\n')) return null;
    return source;
  }
  function markObserverClipboard(cell,source) {
    if (source?.table==='vyvoz' && ['AE','AF','AG','DP'].includes(source.column)) {
      cell.setAttribute(observerClipboardAttribute,JSON.stringify(source));
    }
  }

  const dropoffClipboardAttribute='data-dltk-clipboard-dropoff';
  const dropoffClipboardSourceAttribute='data-dltk-clipboard-dropoff-source';
  const dropoffClipboardListAttribute='data-dltk-clipboard-dropoff-list';
  function appendClipboardLines(element,text) {
    for (const [index,line] of text.split(/\r\n?|\n/).entries()) {
      if (index>0) element.append(document.createElement('br'));
      element.append(line);
    }
  }
  function clipboardDisplayText(element) {
    return element.childNodes ? Array.from(element.childNodes,node=>node.nodeName==='BR' ? '\n' : node.textContent).join('') : element.textContent;
  }
  function dropoffClipboardValue(cell,value) {
    if (!isTripGrid) return value;
    const raw=cell.getAttribute?.(dropoffClipboardAttribute);
    if (raw && clipboardDisplayText(cell).replace(/\r\n?/g,'\n')===value.replace(/\r\n?/g,'\n')) return raw;
    return value;
  }

  function dropoffClipboardSource(cell,value) {
    const raw=dropoffClipboardValue(cell,value);
    if (raw===value) return null;
    let source;
    try { source=JSON.parse(cell.getAttribute(dropoffClipboardSourceAttribute)); } catch { return null; }
    return source?.table==='vyvoz' && source.column==='M' && source.value===raw &&
      Number.isSafeInteger(source.row) && source.row>0 && Number.isSafeInteger(source.revision) && source.revision>=0 &&
      typeof source.baseHash==='string' && source.baseHash ? source : null;
  }

  const terminalServicesClipboardAttribute='data-dltk-clipboard-terminal-services';

  function terminalServicesClipboardSource(text,html) {
    if (!isTripGrid || !html?.includes(terminalServicesClipboardAttribute)) return null;
    const element=new DOMParser().parseFromString(html,'text/html').querySelector('span['+terminalServicesClipboardAttribute+']');
    if (!element || element.textContent!==text) return null;
    let source;
    try { source=JSON.parse(element.getAttribute(terminalServicesClipboardAttribute)); } catch { return null; }
    return Number.isSafeInteger(source?.row) && source.row>0 && /^[a-f0-9]{64}$/.test(source.version) ? source : null;
  }

  function rangeHtml({values,displayValues,rowCopyId,linkedCopyId,text,formattedDropoff,plainList,formattedDropoffList,alignedTable,terminalServicesSource}) {
    if (plainList) {
      const list=document.createElement('div');
      if (formattedDropoffList) list.setAttribute(dropoffClipboardListAttribute,'1');
      for (const [index,[{value}]] of values.entries()) {
        if (index>0) list.append(document.createElement('br'));
        const item=document.createElement('span');
        const display=displayValues?.[index][0]??value;
        if (display!==value) item.setAttribute(dropoffClipboardAttribute,value);
        appendClipboardLines(item,display);
        list.append(item);
      }
      return list.outerHTML;
    }
    if (linkedCopyId && values.length===1 && values[0].length===1) {
      const element=document.createElement('span');
      element.className='dltk-clipboard-linked-'+linkedCopyId;
      markObserverClipboard(element,values[0][0].source);
      if (terminalServicesSource) element.setAttribute(terminalServicesClipboardAttribute,JSON.stringify(terminalServicesSource));
      if (formattedDropoff) {
        element.setAttribute(dropoffClipboardAttribute,values[0][0].value);
        appendClipboardLines(element,text);
      } else element.textContent=values[0][0].value;
      return element.outerHTML;
    }
    const table=document.createElement('table');
    table.className='dltk-clipboard-range';
    if (alignedTable) table.classList.add(alignedClipboardClass);
    if (rowCopyId) table.classList.add(rowClipboardClass(rowCopyId));
    if (linkedCopyId) table.classList.add('dltk-clipboard-linked-'+linkedCopyId);
    for (const [index,cells] of values.entries()) {
      const row=table.insertRow();
      for (const [column,{value,source}] of cells.entries()) {
        const cell=row.insertCell();
        const display=displayValues?.[index][column]??value;
        if (display!==value) {
          cell.setAttribute(dropoffClipboardAttribute,value);
          if (source?.column==='M' && source.table==='vyvoz') cell.setAttribute(dropoffClipboardSourceAttribute,JSON.stringify(source));
          appendClipboardLines(cell,display);
        } else cell.textContent=display;
        markObserverClipboard(cell,source);
      }
    }
    return table.outerHTML;
  }

  async function writeClipboard(data,structured) {
    if ((structured || data instanceof Promise) && window.ClipboardItem && navigator.clipboard?.write) {
      const ready=Promise.resolve(data);
      const formats={'text/plain':ready.then(({text})=>new Blob([text],{type:'text/plain'}))};
      if (structured) formats['text/html']=ready.then(item=>new Blob([item.emptySelection ? '' : rangeHtml(item)],{type:'text/html'}));
      await navigator.clipboard.write([new ClipboardItem(formats)]);
    } else await navigator.clipboard.writeText((await data)?.text??'');
  }

  function resetCopyCheck() {
    copyCheck?.abort();
    invalidCopies.clear();
  }

  function removeCopyHighlight() {
    hiddenCopyVersion=copyVersion;
    if (!copiedRange) return false;
    resetCopyCheck();
    copiedRange=copiedSelection=singleSelection=null;
    return true;
  }

  async function checkCopiedFormats(area) {
    const ids=area.rowKeys.map(Number).filter(id=>id>0);
    const controller=new AbortController();
    copyCheck=controller;
    const url=window.VitrineGridScope.url('/api/vitrine/paste-check',{rowFilters:true});
    const csrf=document.querySelector('meta[name="csrf-token"]').content;
    for (let i=0; i<ids.length; i+=100) {
      const response=await fetch(url,{
        method:'POST',credentials:'same-origin',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:'copyDiagnostics',rows:ids.slice(i,i+100),columns:area.columns})
      });
      if (!response.ok) return;
      const {invalid}=await response.json();
      if (controller.signal.aborted || !Array.isArray(invalid)) return;
      for (const {row,column} of invalid) invalidCopies.add(row+':'+column);
      if (invalid.length) draw();
    }
  }

  function showClipboard(state) {
    resetCopyCheck();
    clipboard=state.clipboard;
    if (scope) scope.carry.clipboard=clipboard;
    copiedRange=state.view===view ? state.copiedRange : null;
    copiedSelection=state.view===view ? state.copiedSelection : null;
    singleSelection=null;
    draw();
    if (copiedRange && !copiedRange.areas && document.body.hasAttribute('data-copy-diagnostics')) checkCopiedFormats(copiedRange).catch(()=>{});
  }

  function flashCopiedCells(area) {
    const ids=new Set(area.rowKeys);
    const columns=new Set(area.columns);
    const cells=[];
    const viewport=area.wholeRows ? rows.rowViewport() : null;
    const selector='td[data-edit-cell][data-column]:not([hidden])'+(area.wholeRows ? ',th.vitrine-row-number' : '');
    for (const row of table.querySelectorAll('tbody tr[data-row-number]')) {
      if (!ids.has(row.dataset.rowNumber) || (viewport && !rows.visibleRowRect(row,viewport))) continue;
      for (const cell of row.querySelectorAll(selector)) {
        const selected=area.areas
          ? !area.omitted.has(cellKey(point(cell))) && area.areas.some(part=>includesPoint(part,point(cell)))
          : cell.matches('th') || columns.has(cell.dataset.column);
        if (selected) cells.push(cell);
      }
    }
    const animations=['just-saved','just-remote','just-cleared','just-restored','just-row-selected'];
    let restart=false;
    for (const cell of cells) {
      if (!animations.some(name=>cell.classList.contains(name))) continue;
      cell.classList.remove(...animations);
      restart=true;
    }
    if (restart) void table.offsetWidth;
    for (const cell of cells) cell.classList.add(area.selection ? 'just-row-selected' : 'just-restored');
  }

  function copied(area,data,selection,highlight) {
    const before={clipboard,copiedRange,copiedSelection,view};
    const after={clipboard:data && {...data,rowColumns:area.wholeRows ? area.columns : null},
      copiedRange:data && highlight ? area : null,copiedSelection:data ? selection : null,view};
    showClipboard(after);
    void window.VitrineClipboardHistory?.trackCopy(async direction=>{
      const state=direction==='undo' ? before : after;
      try {
        await writeClipboard(state.clipboard,Boolean(selectableOrderRows && state.clipboard &&
          (state.clipboard.formattedDropoffList || (!state.clipboard.plainList &&
            (state.clipboard.rowColumns || state.clipboard.linkedCopyId || isRangeData(state.clipboard))))));
      } catch {
        throw new Error('Разрешите сайту запись в буфер обмена и повторите действие.');
      }
      window.VitrineRange.restoreClipboard(state,area);
    });
  }

  function copyRows(keys) {
    const operation=copy(null,null,true,keys);
    rowCopyInFlight=operation;
    const finish=()=>{if (rowCopyInFlight===operation) rowCopyInFlight=null;};
    void operation.then(finish,finish);
    return operation;
  }

  function copy(cell,event=null,wholeRows=false,keys,asTable=false) {
    const work=()=>copySelection(cell,event,wholeRows,keys,asTable);
    if (scope) return scope.perform(work);
    return work();
  }

  async function copyAsTable(cell) {
    if (!isTripGrid || !separateSelection) return;
    try {
      await copy(cell,null,false,undefined,true);
    } catch (error) {
      const accessDenied=['NotAllowedError','SecurityError'].includes(error?.name);
      window.PlanexNotifications.show({tone:'danger',message:accessDenied
        ? 'Таблица не скопирована. Разрешите доступ к буферу обмена и повторите.'
        : 'Не удалось скопировать таблицу. Повторите копирование.'});
    }
  }

  async function copySelection(cell,event,wholeRows,keys,asTable) {
    const copyWholeRows=wholeRows || selectedRows.size>0;
    const protectedColumns=protectedCopyColumns(copyWholeRows);
    const separated=!copyWholeRows && separateSelection;
    let area;
    if (separated) {
      area=separateCopyArea(protectedColumns);
      event?.preventDefault();
    } else {
      area=copyWholeRows
        ? {rowKeys:keys??rowSelection(),columns:rows.visibleColumns(),wholeRows:true} : cell ? addresses(cell) : bounds();
      if (!area?.rowKeys.length) return;
      event?.preventDefault();
      area.columns=area.columns.filter(column=>!protectedColumns.has(column));
    }
    if (!area.columns.length) return;
    const selection=separated || range;
    let mountedRows=rows.cachedRangeRows(area.rowKeys);
    let plainList=Boolean(separated && !asTable);
    if (plainList) {
      const points=separateCopyCells(area,mountedRows);
      const first=points.next().value;
      if (!first) return;
      if (isTripGrid && !view && first.column==='M' && points.next().done) {
        mountedRows=[mountedRows[area.rowKeys.indexOf(first.row)]];
        area={rowKeys:[first.row],columns:['M']};
        plainList=false;
      }
    }
    const structured=!plainList && selectableOrderRows && (area.wholeRows || area.rowKeys.length>1 || area.columns.length>1);
    const version=++copyVersion;
    const rowCopyId=area.wholeRows ? crypto.randomUUID() : null;
    const terminalServicesOnly=isTripGrid && area.rowKeys.length===1 && area.columns.length===1 && area.columns[0]==='BL';
    const linkedCopyId=!asTable && !plainList && isTripGrid && !area.wholeRows &&
      (terminalServicesOnly || area.columns.some(column=>linkedCopyColumns.includes(column))) ? crypto.randomUUID() : null;
    const tableOrder=asTable ? {columns:rows.visibleColumns(),rows:rows.rangeRows()} : null;
    const values=mounted=>{
      let result;
      if (tableOrder) result=separateTableCopyData(area,mounted,tableOrder.columns,tableOrder.rows);
      else if (plainList) result=separateCopyData(area,mounted);
      else result=copyData(area,mounted,isTripGrid && !copyWholeRows);
      return result && {...result,rowCopyId,linkedCopyId};
    };
    const current=()=>version===copyVersion;
    let unavailable=false;
    const data=mountedRows.every(Boolean) ? values(mountedRows) : rows.readRangeRows(area.rowKeys).then(complete=>{
      if (!current()) throw new DOMException('Clipboard selection changed','AbortError');
      const result=values(complete);
      if (!result) {
        unavailable=true;
        throw new DOMException('No copyable cells','AbortError');
      }
      return result;
    });
    if (!data) return;
    try {
      if (event && !(data instanceof Promise)) {
        if (data.emptySelection) event.clipboardData.clearData();
        event.clipboardData.setData('text/plain',data.text);
        if (!data.emptySelection && !plainList && !data.terminalServicesSource &&
          data.values.length===1 && data.values[0].length===1 && data.values[0][0].source) {
          event.clipboardData.setData('application/x-dltk-cell',JSON.stringify(data.values[0][0].source));
        }
        if (structured && !data.emptySelection) {
          event.clipboardData.setData('application/x-dltk-range','1');
          if (rowCopyId) event.clipboardData.setData(rowClipboardType,rowCopyId);
        }
        if (!data.emptySelection && (structured || linkedCopyId || data.formattedDropoffList)) event.clipboardData.setData('text/html',rangeHtml(data));
      } else await writeClipboard(data,!data.emptySelection && (structured || Boolean(linkedCopyId) ||
        (data instanceof Promise ? plainList && isTripGrid && !view && area.columns.includes('M') : data.formattedDropoffList)));
      const completed=await data;
      if (!current()) return;
      copied(area,completed.emptySelection ? null : completed,selection,version!==hiddenCopyVersion);
      if (completed.emptySelection) window.PlanexNotifications.show({tone:'info',message:'В выбранных ячейках нет данных.'});
      else if (asTable) window.PlanexNotifications.show({tone:'success',message:'Скопировано в буфер обмена.'});
    } catch (error) {
      if (current() && !unavailable) throw error;
    }
  }

  function matchesClipboard(text) {
    return clipboard?.text.replace(/\r\n/g,'\n')===text.replace(/\r\n/g,'\n');
  }

  const alignedClipboardClass='dltk-clipboard-aligned';
  const hasAlignedClipboard=html=>html?.includes('class="dltk-clipboard-range '+alignedClipboardClass+'"')===true;
  // The range request in vitrine-range-paste.js applies the actual UTF-8 byte limit.
  const alignedPasteBudget=99000;
  const alignedPasteCellLimit=20000;
  // Dispatch comments and instructions may be long and HTML escaping expands their text.
  // The parsed raw values still use the ordinary paste budget.
  const dropoffClipboardHtmlBudget=6000000;

  function formattedDropoffListValues(text,html='') {
    if (!isTripGrid || typeof html!=='string' || !html.includes(dropoffClipboardListAttribute)) return null;
    if (clipboard?.formattedDropoffList && matchesClipboard(text)) return clipboard.values;
    if (html.length>dropoffClipboardHtmlBudget) throw new Error('Диапазон слишком большой. Вставьте его частями.');
    const list=new DOMParser().parseFromString(html,'text/html').querySelector('div['+dropoffClipboardListAttribute+']');
    if (!list) return null;
    const values=[],display=[];
    let size=0;
    for (const item of list.querySelectorAll('span')) {
      const text=clipboardDisplayText(item);
      const value=dropoffClipboardValue(item,text);
      size+=value.length+2;
      if (text.length>alignedPasteCellLimit || value.length>alignedPasteCellLimit || size>alignedPasteBudget) {
        throw new Error('Диапазон слишком большой. Вставьте его частями.');
      }
      display.push(text);
      values.push([{value}]);
    }
    const normalize=value=>value.replace(/\r\n?/g,'\n');
    return values.length && normalize(display.join('\r\n'))===normalize(text) ? values : null;
  }

  function alignedTextMatches(text,values,displayValues=null) {
    const {widths,lines}=alignedTableParts(values,displayValues);
    let offset=0;
    for (const [index,row] of lines.entries()) {
      const lastColumn=row.findLastIndex(cell=>cell.text!=='');
      for (let column=0;column<=lastColumn;column++) {
        const cell=row[column];
        if (!text.startsWith(cell.text,offset)) return false;
        offset+=cell.text.length;
        if (column===lastColumn) break;
        const paddingEnd=offset+widths[column]-cell.width+alignedColumnGap;
        if (paddingEnd>text.length) return false;
        while (offset<paddingEnd && text.charCodeAt(offset)===32) offset++;
        if (offset!==paddingEnd) return false;
      }
      if (index===lines.length-1) break;
      if (text.charCodeAt(offset)===13) offset++;
      if (text.charCodeAt(offset)!==10) return false;
      offset++;
    }
    return offset===text.length;
  }

  function alignedClipboardValues(text,html) {
    // The generated HTML contains escaped values and fixed table tags.
    if (!text || typeof html!=='string') return null;
    if (clipboard?.alignedTable && clipboard.values[0].length>1) {
      const lengthDifference=clipboard.text.length-text.length;
      if (lengthDifference>=0 && lengthDifference<clipboard.values.length && matchesClipboard(text)) return clipboard.values;
    }
    const formattedDropoff=isTripGrid && html.includes(dropoffClipboardAttribute);
    if (html.length>(formattedDropoff ? dropoffClipboardHtmlBudget : alignedPasteBudget*6)) {
      if (formattedDropoff) throw new Error('Диапазон слишком большой. Вставьте его частями.');
      return null;
    }
    const table=new DOMParser().parseFromString(html,'text/html').querySelector('table.'+alignedClipboardClass);
    const rowCount=table?.rows.length, columnCount=table?.rows[0]?.cells.length ?? 0;
    if (!rowCount || columnCount<2 || rowCount>text.length+1) return null;
    let minimumSize=rowCount*columnCount*2; // The two quotes per value give a lower bound for the JSON body.
    if (minimumSize>alignedPasteBudget) return null;
    const values=[],displayValues=[];
    for (const row of table.rows) {
      if (row.cells.length!==columnCount) return null;
      const cells=[],display=[];
      for (const cell of row.cells) {
        const text=cell.getAttribute?.(dropoffClipboardAttribute) ? clipboardDisplayText(cell) : cell.textContent;
        const value=dropoffClipboardValue(cell,text);
        minimumSize+=value.length;
        if (text.length>alignedPasteCellLimit || value.length>alignedPasteCellLimit || minimumSize>alignedPasteBudget) {
          if (formattedDropoff) throw new Error('Диапазон слишком большой. Вставьте его частями.');
          return null;
        }
        cells.push({value});
        display.push(text);
      }
      values.push(cells);
      displayValues.push(display);
    }
    return alignedTextMatches(text,values,displayValues) ? values : null;
  }

  function copiedRowColumns(text,{html='',rowCopy='',fromGrid=false}={}) {
    const id=clipboard?.rowCopyId;
    if (!id || !matchesClipboard(text)) return null;
    if (fromGrid || rowCopy===id) return clipboard.rowColumns;
    if (html && new DOMParser().parseFromString(html,'text/html').querySelector('table.'+rowClipboardClass(id))) {
      return clipboard.rowColumns;
    }
    return null;
  }

  function parse(text,wholeRows=false,provenance=null) {
    if (!wholeRows && hasAlignedClipboard(provenance?.html)) {
      const values=alignedClipboardValues(text,provenance.html);
      if (values) return values;
      provenance={...provenance,html:''};
    }
    let clipboardWithoutLinks;
    if (matchesClipboard(text) && (!clipboard.rowColumns || wholeRows)) {
      if (!provenance || provenance.fromGrid) return clipboard.values;
      if (!clipboard.linkedCopyId) {
        if (!clipboard.displayValues) return clipboard.values;
      } else {
        const {html,copiedCell}=provenance;
        const marker='.dltk-clipboard-linked-'+clipboard.linkedCopyId;
        if ((html && new DOMParser().parseFromString(html,'text/html').querySelector(marker)) ||
          (copiedCell && !isRangeData(clipboard) && copiedCell===JSON.stringify(clipboard.values[0][0].source))) {
          return clipboard.values;
        }
        if (!clipboard.displayValues) clipboardWithoutLinks=clipboard.values.map(row=>row.map(cell=>
          linkedCopyColumns.includes(cell.source?.column) ? {value:cell.value} : cell));
      }
    }
    if (!wholeRows) {
      const listValues=formattedDropoffListValues(text,provenance?.html);
      if (listValues) return listValues;
      if (provenance?.html?.includes(dropoffClipboardListAttribute)) provenance={...provenance,html:''};
    }
    if (!wholeRows && isTripGrid && provenance?.html?.includes(dropoffClipboardAttribute) &&
      provenance.html.length>dropoffClipboardHtmlBudget) throw new Error('Диапазон слишком большой. Вставьте его частями.');
    if (!wholeRows && provenance?.html?.includes('data-dltk-clipboard-dropoff') && isTripGrid) {
      const marker=new DOMParser().parseFromString(provenance.html,'text/html').querySelector('span[data-dltk-clipboard-dropoff]');
      const value=marker?.getAttribute('data-dltk-clipboard-dropoff');
      if (value) {
        let source;
        try { source=JSON.parse(provenance.copiedCell || 'null'); } catch {}
        return [[source?.table==='vyvoz' && source.column==='M' && source.value===value ? {value,source} : {value}]];
      }
    }
    const hasObserverMarkup=isTripGrid && !wholeRows && provenance?.html?.includes(observerClipboardAttribute);
    const hasDropoffMarkup=isTripGrid && !wholeRows && provenance?.html?.includes(dropoffClipboardAttribute);
    const rangeMarkup=hasObserverMarkup || hasDropoffMarkup ? new DOMParser().parseFromString(provenance.html,'text/html') : null;
    if (isTripGrid && !wholeRows) {
      const marker=rangeMarkup?.querySelector('span['+observerClipboardAttribute+']');
      const source=observerClipboardSource(provenance?.copiedCell,text)
        ?? observerClipboardSource(marker?.getAttribute(observerClipboardAttribute),text);
      if (source && ['AE','AG'].includes(source.column)) return [[{value:source.value,source}]];
    }
    if (clipboardWithoutLinks && !hasObserverMarkup) return clipboardWithoutLinks;
    if (!/[\t\r\n]/.test(text)) return [[{value:text}]];
    const input=text.replace(/^\uFEFF/,'').replace(/\r\n?/g,'\n');
    const result=[];
    let line=[], value='', quoted=false, lastBreak=false;
    const add=()=>{line.push({value});value='';};
    for (let i=0;i<input.length;i++) {
      const char=input[i], next=input[i+1];
      lastBreak=false;
      if (quoted) {
        if (char==='"' && next==='"') {value+='"';i++;}
        else if (char==='"' && (!next || next==='\t' || next==='\n')) quoted=false;
        else value+=char;
      } else if (char==='"' && value==='') quoted=true;
      else if (char==='\t') add();
      else if (char==='\n') {add();result.push(line);line=[];lastBreak=true;}
      else value+=char;
    }
    if (quoted) throw new Error('В буфере не завершено значение в кавычках.');
    if (!lastBreak) {add();result.push(line);}
    if (!result.every(row=>row.length===result[0].length)) throw new Error('Вставьте прямоугольный диапазон с одинаковым числом столбцов в каждой строке.');
    const markedRows=rangeMarkup?.querySelector('table.dltk-clipboard-range')?.rows;
    if (markedRows?.length!==result.length || !result.every((row,index)=>row.length===markedRows[index].cells.length)) {
      return clipboardWithoutLinks??result;
    }
    return result.map((row,index)=>row.map((cell,column)=>{
      const marker=markedRows[index].cells[column];
      const source=observerClipboardSource(marker.getAttribute(observerClipboardAttribute),cell.value);
      if (source) return {value:source.value,source};
      if (!hasDropoffMarkup) return cell;
      const dropoffSource=dropoffClipboardSource(marker,cell.value);
      return dropoffSource ? {value:dropoffSource.value,source:dropoffSource} : {value:dropoffClipboardValue(marker,cell.value)};
    }));
  }

  function isWholeRowText(text) {
    const width=rows.visibleColumns().length;
    if (width<2 || !text.includes('\t')) return false;
    try { return parse(text)[0].length===width; }
    catch { return false; }
  }

  function destination(cell,source,allowedRows=null) {
    const selected=addresses(cell);
    const height=source.length, width=source[0].length;
    if (selected.rowKeys.length*selected.columns.length>1) {
      if (allowedRows && selected.rowKeys.some(key=>!allowedRows.includes(key))) {
        throw new Error('Для вставки выберите ячейки одного дня.');
      }
      if (selected.rowKeys.length%height===0 && selected.columns.length%width===0) return selected;
      throw new Error('Размер вставляемого диапазона не совпадает с выделением.');
    }
    const rowKeys=allowedRows??rows.rangeRows(), columns=rows.visibleColumns();
    const r=rowKeys.indexOf(rowKey(cell)), c=columns.indexOf(cell.dataset.column);
    if (r<0 || c<0 || r+height>rowKeys.length || c+width>columns.length) throw new Error('Диапазон выходит за границы таблицы.');
    return {rowKeys:rowKeys.slice(r,r+height),columns:columns.slice(c,c+width)};
  }

  on(document,'input',event=>{
    if (event.inputType==='insertFromPaste') window.VitrineRange.pasted();
  });
  window.VitrineRange=Object.freeze({
    blocksHover:()=>Boolean(drag || range || separateSelection || selectedRows.size), clearSelection, selectContext, focusKeepingSelection, headerRows, rowSelection, deletionRows, rowTarget, clearRows,
    copy, copyAsTable, canCopyAsTable, copyHeader, parse, hasAlignedClipboard, alignedClipboardValues, formattedDropoffListValues, terminalServicesClipboardSource,
    cellText, destination, addresses, transportRevisions,
    pendingRowCopy:()=>rowCopyInFlight,
    clipboardText:()=>clipboard?.text,
    clipboardHtml:()=>clipboard && (clipboard.rowCopyId || clipboard.linkedCopyId || clipboard.alignedTable || clipboard.formattedDropoffList) ? rangeHtml(clipboard) : '',
    restoreClipboard(state,area) {
      showClipboard(state);
      if (state.clipboard && state.view===view) flashCopiedCells(state.copiedRange??area);
    },
    copiedRowColumns,
    isCopiedRange:(text,provenance)=>matchesClipboard(text) && (!clipboard.displayValues || !provenance || provenance.fromGrid ||
      provenance.html?.includes(dropoffClipboardAttribute))
      ? Boolean(clipboard.rowColumns) || isRangeData(clipboard)
      : isWholeRowText(text),
    containsMany:cell=>{const area=addresses(cell);return area.rowKeys.length*area.columns.length>1;},
    pasted(){
      const cleared=removeCopyHighlight();
      if (separateSelection) clearSelection();
      else if (!clearRows() && cleared) draw();
    }
  });
}, ['VitrineRange']);
