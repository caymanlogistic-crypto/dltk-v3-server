'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const fetch = scope?.request ?? window.fetch.bind(window);
  const grid=window.VitrineGrid, range=window.VitrineRange, rows=window.VitrineRows;
  if (!grid || !range || !rows) return;
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  let busy=false;
  let retry=null;

  async function transaction(work) {
    if (busy) throw new Error('Дождитесь сохранения диапазона.');
    busy=true;
    try { return await work(); }
    finally { busy=false; }
  }

  function payload(cell,value) {
    const draft=cell.closest('[data-trip-draft]');
    const anchor=draft?.dataset.tripDraftAnchor;
    return {row:Number(cell.dataset.row),column:cell.dataset.column,value,
      revision:Number(cell.dataset.revision),baseHash:cell.dataset.base,
      ...(anchor ? {draftAnchor:Number(anchor)} : {}),
      ...(draft?.hasAttribute('data-trip-day-slot') ? {draftDaySlot:true} : {})};
  }

  function cellAt(row,column) {
    return row?.querySelector('td[data-column="'+column+'"]');
  }

  function requiresForm(cell) {
    return !document.body.dataset.vitrineCatalog && document.body.dataset.workspaceTable==='vyvoz' &&
      cell.dataset.column==='M' && Number(cell.dataset.catalogId)>0;
  }

  function writable(cell) {
    return cell && !cell.matches('[data-readonly-cell],[data-derived-source],[aria-readonly="true"]') &&
      !['client-managers','client-unload-points','unload-contacts'].includes(cell.dataset.kind) &&
      cell.dataset.draftType!=='password' && cell.dataset.kind!=='password';
  }

  function check(cell) {
    if (!writable(cell)) {
      const address=cell ? cell.dataset.column+(cell.closest('tr').querySelector('th')?.firstChild?.textContent??'') : '';
      throw new Error([address,'Ячейка недоступна для вставки.'].filter(Boolean).join(' · '));
    }
    if (Number(cell.dataset.row)<1 && !cell.closest('[data-trip-draft]')) {
      throw new Error('Вставьте диапазон в сохранённые строки справочника.');
    }
  }

  function rememberBefore(cell) {
    return {cell,before:cell.dataset.formula??range.cellText(cell),reset:!cell.classList.contains('local-edited'),
      fieldColorStatus:grid.fieldColorStatus(cell),initial:payload(cell,'')};
  }

  async function send(action,changes,pasteRequestId,{insertBefore,insertAfter,pasteDay}={}) {
    const cells=changes.map(item=>item.payload);
    const signature=JSON.stringify({action,cells,pasteRequestId,insertBefore,insertAfter,pasteDay});
    const requestId=retry?.signature===signature ? retry.id : crypto.randomUUID();
    const body=JSON.stringify({action,cells,requestId,pasteRequestId,insertBefore,insertAfter,pasteDay});
    if (new TextEncoder().encode(body).length>99000) throw new Error('Диапазон слишком большой. Вставьте его частями.');
    retry={signature,id:requestId};
    const scope=window.VitrineGridScope;
    const endpoint=scope.url('/api/vitrine/cell');
    const view=(insertBefore || insertAfter) && scope.currentTripView ? '&tripView='+encodeURIComponent(scope.currentTripView) : '';
    const write=fetch(endpoint+view,{
      method:'POST',credentials:'same-origin',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body
    }).then(async response=>{
      const data=await response.json();
      if (!response.ok || data.error) throw new Error(data.error?.message || 'Не удалось сохранить диапазон.');
      if (!Array.isArray(data.cells) || data.cells.length!==changes.length) throw new Error('Не удалось подтвердить сохранение диапазона. Обновите таблицу.');
      return data;
    });
    rows.trackRowWrite(requestId,write.then(data=>Boolean(data.removedRows?.length || data.restoredRows?.length ||
      Object.keys(data.createdRows??{}).length),()=>false));
    const data=await write;
    const keys=new Set();
    for (const [i,item] of data.cells.entries()) {
      const {cell,payload:target}=changes[i];
      if (item.row!==target.row || item.column!==target.column) throw new Error('Изменился состав диапазона. Обновите таблицу.');
      if (target.row<0 || !cell) continue;
      grid.applyRangeSave(window.VitrineRows.resolveCell(cell),item.result);
      keys.add(String(item.row));
    }
    retry=null;
    rows.invalidateRangeRows(keys);
    const saved=new Map(data.cells.map((item,index)=>[
      item.row+':'+item.column,{cell:changes[index].cell && rows.resolveCell(changes[index].cell),result:item.result}
    ]));
    return {saved,requestId,createdRows:data.createdRows??{},removedRows:data.removedRows??[],restoredRows:data.restoredRows??[]};
  }

  function tripDestination(anchor,source,{columns,selected,shift,contextStart},insertBefore,allowedRows) {
    const visible=rows.visibleColumns();
    const x=!contextStart && selected?.length ? 0 : visible.indexOf(anchor.dataset.column);
    const from=columns??visible.slice(x,x+source[0].length);
    if (from.length!==source[0].length) throw new Error('Вставка выходит за границы столбцов.');
    if (insertBefore) {
      const keys=(allowedRows?.length ? allowedRows : rows.tripDraftKeys()).slice(0,source.length);
      if (keys.length<source.length) throw new Error('Вставьте строки частями.');
      return {rowKeys:keys,columns:from};
    }
    if (!shift && selected?.length>1) {
      if (allowedRows && selected.some(key=>!allowedRows.includes(key))) {
        throw new Error('Для вставки выберите строки одного дня.');
      }
      if (selected.length%source.length!==0) throw new Error('Число строк в буфере не совпадает с выделением.');
      return {rowKeys:selected,columns:from};
    }
    const all=allowedRows??rows.rangeRows();
    const at=all.indexOf(anchor.dataset.row);
    let tail=at<0 ? [] : all.slice(at);
    if (!allowedRows && Number(anchor.dataset.row)>0) tail=tail.filter(id=>Number(id)>0);
    const keys=tail.slice(0,source.length);
    if (keys.length!==source.length) throw new Error('Вставка выходит за границы строк.');
    return {rowKeys:keys,columns:from};
  }

  async function paste(anchor,source,options=null) {
    if (grid.rangeBusy() || grid.editing()) throw new Error('Завершите текущую правку перед вставкой.');
    return transaction(async ()=>{
      const anchorRow=Number(anchor.dataset.row);
      const insertBefore=options?.shift && anchorRow>0 ? anchorRow : undefined;
      const insertAfter=options?.containerSeries ? anchorRow : undefined;
      const scope=rows.dayPasteRows(anchor.dataset.row,source.length-(insertAfter>0 ? 1 : 0),Boolean(insertBefore || insertAfter));
      let destination;
      if (insertAfter) {
        const drafts=(scope?.keys ?? rows.tripDraftKeys()).filter(key=>Number(key)<0 && key!==anchor.dataset.row)
          .slice(0,source.length-1);
        if (drafts.length!==source.length-1) throw new Error('Вставьте строки частями.');
        destination={rowKeys:[anchor.dataset.row,...drafts],columns:[anchor.dataset.column]};
      } else {
        destination=options
          ? tripDestination(anchor,source,options,insertBefore,scope?.keys)
          : range.destination(anchor,source,scope?.keys);
      }
      const {rowKeys,columns}=destination;
      const loaded=await rows.readRangeRows(rowKeys,scope?.extra);
      const delivered=loaded.find(row=>row.hasAttribute('data-trip-delivered'));
      if (delivered) throw new Error(grid.tripDeliveryMessage(delivered));
      const changes=[];
      const addressSnapshots=new Map();
      const priorOrderStatus=new Map();
      const byTarget=new Set();
      for (const [r,row] of loaded.entries()) {
        const copiedRow=source[r%source.length];
        for (const [c,column] of columns.entries()) {
          const cell=cellAt(row,column);
          const {value,source:ref}=copiedRow[c%copiedRow.length];
          if (row.hasAttribute('data-trip-draft') && value.trim()==='') continue;
          if (options?.wholeRows && (!writable(cell) || requiresForm(cell))) continue;
          if (ref?.column===column && cell?.matches('[data-trip-service-result],[data-trip-storage-date]')) {
            const tripInputs=cell.hasAttribute('data-trip-storage-date') ? ['E','I'] : ['E','I','BB'];
            if (copiedRow.some(other=>other.source?.row===ref.row && tripInputs.includes(other.source.column))) continue;
          }
          if (ref?.column===column && cell?.dataset.derivedFrom?.split(' ').some(primary=>{
            const offset=columns.indexOf(primary);
            return offset>=0 && copiedRow[offset%copiedRow.length].source?.column===primary;
          })) continue;
          check(cell);
          const change=rememberBefore(cell);
          if (options?.wholeRows && value===change.before) continue;
          if (value!=='' && requiresForm(cell)) throw new Error('Откройте форму «Сдача» для выбора точки.');
          const key=change.initial.row+':'+column;
          byTarget.add(key);
          if (column==='B' && cell.hasAttribute('data-order-status')) {
            priorOrderStatus.set(key,cell.dataset.orderStatus);
          }
          if (column==='B' && !document.body.dataset.vitrineCatalog) {
            const address=cellAt(row,'K');
            if (address && range.cellText(address)!=='') addressSnapshots.set(key,rememberBefore(address));
          }
          changes.push({...change,payload:{...payload(cell,value),...(ref ? {source:ref} : {})}});
        }
      }
      if (!changes.length) {
        if (options?.wholeRows && loaded.every(row=>!row.hasAttribute('data-trip-draft'))) return;
        throw new Error('В буфере нет данных для новых строк.');
      }
      const pendingCopy=window.VitrineClipboardHistory?.settled();
      if (pendingCopy) await pendingCopy;
      const {saved,requestId,createdRows,removedRows}=await send('pasteRange',changes,undefined,
        {insertBefore,insertAfter,pasteDay:scope?.day});
      const historyRefresh=window.VitrineClipboardHistory?.refresh();
      const history=[];
      let blocked=false;
      for (const change of changes) {
        const {initial,before,reset,fieldColorStatus}=change;
        const key=initial.row+':'+initial.column;
        const {cell,result}=saved.get(key);
        const createdRow=createdRows[initial.row];
        if (createdRow) {
          history.push({row:createdRow,column:initial.column,value:'',reset:false,
            revision:result.revision,baseHash:result.baseHash,beforeRevision:0,beforeHash:result.baseHash});
          continue;
        }
        const orderStatus=priorOrderStatus.get(key);
        history.push({...payload(cell,before),reset,beforeRevision:initial.revision,beforeHash:initial.baseHash,
          ...(orderStatus!==undefined && orderStatus!==cell.dataset.orderStatus && before!=='' ? {orderStatus} : {}),
          ...(fieldColorStatus && result.fieldColorStatus==='' && before!=='' ? {fieldColorStatus} : {}),
          ...(!reset && before!=='' && Object.hasOwn(result,'previousTripChargeOption')
            ? {tripChargeOption:result.previousTripChargeOption} : {})});
        if (requiresForm(cell) && before!=='' && change.payload.value==='') blocked=true;
        const address=addressSnapshots.get(key);
        if (result.unloadChanged && !byTarget.has(initial.row+':K')) {
          const patch=result.unloadCells?.find(item=>item.column==='K');
          if (!patch || !address || address.cell.hasAttribute('data-readonly-cell')) blocked=true;
          else history.push({row:patch.row,column:patch.column,revision:patch.revision,baseHash:patch.baseHash,
            value:address.before,reset:address.reset,beforeRevision:address.initial.revision,beforeHash:address.initial.baseHash});
        }
      }
      grid.rememberRange({cells:history,blocked,requestId,removedRows});
      range.pasted();
      const createdKeys=Object.keys(createdRows);
      if (createdKeys.length) grid.rememberCreatedTripRows(createdRows);
      if (createdKeys.length || removedRows.length) {
        try {
          const filledDrafts=insertAfter ? createdKeys.filter(key=>Number(key)===insertAfter) : createdKeys;
          await rows.refreshManifest({filledDrafts,deletedRows:removedRows,keepViewport:true});
          if (createdKeys.length) rows.reportHiddenPastedRows(Object.values(createdRows));
        } catch (error) {
          window.PlanexNotifications.show({tone:'danger',message:'Рейсы сохранены. Обновите таблицу, чтобы их увидеть.'});
        }
      }
      await historyRefresh;
    });
  }

  function undo(history) {
    if (history.blocked) throw new Error('Связанные поля требуют проверки. Отмена вставки не выполнена.');
    const snapshot=history.cells;
    return transaction(async ()=>{
      const removed=new Set(history.removedRows??[]);
      const keys=[...new Set(snapshot.filter(cell=>!removed.has(cell.row)).map(cell=>String(cell.row)))];
      const loaded=keys.length ? await rows.readRangeRows(keys) : [];
      const byId=new Map(loaded.map(row=>[row.dataset.rowNumber,row]));
      const changes=snapshot.map(item=>{
        if (removed.has(item.row)) return {cell:null,payload:item};
        const cell=cellAt(byId.get(String(item.row)),item.column);
        check(cell);
        if (Number(cell.dataset.revision)!==item.revision || cell.dataset.base!==item.baseHash) {
          throw new Error('После вставки диапазон изменился. Отмена не выполнена.');
        }
        return {cell,payload:item};
      });
      const {saved:restored,restoredRows}=await send('undoRange',changes,removed.size ? history.requestId : undefined);
      if (restoredRows.length) {
        try { await rows.refreshManifest({keepViewport:true}); }
        catch(error) { window.PlanexNotifications.show({tone:'danger',message:'Рейсы восстановлены. Обновите таблицу, чтобы их увидеть.'}); }
      }
      return snapshot.map(item=>{
        const {revision,baseHash}=restored.get(item.row+':'+item.column).result;
        return {row:item.row,column:item.column,beforeRevision:item.beforeRevision,beforeHash:item.beforeHash,revision,baseHash};
      });
    });
  }
  window.VitrineRangePaste=Object.freeze({busy:()=>busy,paste,undo,requiresForm});
}, ['VitrineRangePaste']);
