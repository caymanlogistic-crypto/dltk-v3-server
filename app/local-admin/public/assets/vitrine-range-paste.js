'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const fetch = scope?.request ?? window.fetch.bind(window);
  const grid=window.VitrineGrid, range=window.VitrineRange, rows=window.VitrineRows;
  if (!grid || !range || !rows) return;
  const tripGrid=document.body.dataset.workspaceTable==='vyvoz' && !document.body.dataset.vitrineCatalog;
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  let busy=false;
  let retry=null;

  async function transaction(work) {
    if (busy) throw new Error('Дождитесь сохранения диапазона.');
    busy=true;
    try { return await work(); }
    finally { busy=false; }
  }

  function payload(cell,value,allowTransitDraft=true) {
    const draft=cell.closest('[data-trip-draft]');
    const anchor=draft?.dataset.tripDraftAnchor;
    return {row:Number(cell.dataset.row),column:cell.dataset.column,value,
      revision:Number(cell.dataset.revision),baseHash:cell.dataset.base,
      ...(anchor ? {draftAnchor:Number(anchor)} : {}),
      ...(draft?.hasAttribute('data-trip-day-slot') ? {draftDaySlot:true} : {}),
      ...(allowTransitDraft && draft?.hasAttribute('data-trip-transit-draft') ? {draftTransit:true} : {})};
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

  function check(cell,allowedCopy=false) {
    const delivered=window.VitrineTripDelivered;
    if (delivered?.blocked(cell,false)) throw Object.assign(new Error(delivered.message),{code:'trip_delivered_locked'});
    if (!writable(cell) && !allowedCopy) {
      if (cell?.dataset.readonlyCell && (cell.hasAttribute('data-expense-carrier-message') ||
        (document.body.dataset.workspaceTable==='vyvoz' && !document.body.dataset.vitrineCatalog && cell.dataset.column==='P'))) {
        const tripOrderExplained=delivered?.tripOrderHint(cell.dataset.readonlyCell);
        throw Object.assign(new Error(cell.dataset.readonlyCell),{tripOrderExplained});
      }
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

  async function send(action,changes,pasteRequestId,{insertBefore,insertBeforeDraftAnchor,insertRows,pasteDay}={}) {
    const cells=changes.map(item=>item.payload);
    const operation={action,cells,pasteRequestId,insertBefore,insertBeforeDraftAnchor,insertRows,pasteDay};
    const signature=JSON.stringify(operation);
    const requestId=retry?.signature===signature ? retry.id : crypto.randomUUID();
    const body=JSON.stringify({...operation,requestId});
    const clearing=action==='clearRange';
    if (new TextEncoder().encode(body).length>99000) {
      throw new Error(clearing ? 'Диапазон слишком большой. Выберите меньше ячеек.' : 'Диапазон слишком большой. Вставьте его частями.');
    }
    retry={signature,id:requestId};
    const scope=window.VitrineGridScope;
    const endpoint=scope.url('/api/vitrine/cell');
    const options={
      method:'POST',credentials:'same-origin',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body
    };
    const write=(window.VitrineTripDelivered?.write(fetch,endpoint,options) ?? fetch(endpoint,options)).then(async response=>{
      const data=await response.json();
      if (!response.ok || data.error) throw Object.assign(new Error(data.error?.message || 'Не удалось сохранить диапазон.'),{code:data.error?.code});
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
      grid.applyRangeSave(rows.resolveCell(cell),item.result,clearing ? 'clear' : undefined);
      keys.add(String(item.row));
    }
    retry=null;
    const rowsWithExpense=new Set(data.cells.filter(item=>item.column==='Y' && item.result.value!=='').map(item=>item.row));
    const removedRows=new Set(data.removedRows??[]);
    const expenseResets=data.cells.filter(item=>!rowsWithExpense.has(item.row) && !removedRows.has(item.row))
      .map(item=>item.result.carrierExpenseReset);
    window.VitrineTripDelivered?.notifyCarrierExpenseReset(expenseResets);
    rows.invalidateRangeRows(keys);
    const saved=new Map(data.cells.map((item,index)=>[
      item.row+':'+item.column,{cell:changes[index].cell && rows.resolveCell(changes[index].cell),result:item.result}
    ]));
    return {saved,requestId,createdRows:data.createdRows??{},removedRows:data.removedRows??[],restoredRows:data.restoredRows??[]};
  }

  function tripRowInsertion(anchor,source,columns,slots) {
    if (columns.length!==source[0].length) throw new Error('Вставка выходит за границы столбцов.');
    const rowKeys=slots.filter(key=>Number(key)<0 && key!==anchor.dataset.row).slice(0,source.length);
    if (rowKeys.length!==source.length) throw new Error('Вставьте строки частями.');
    return {rowKeys,columns};
  }

  async function prepareClear({rowKeys,columns}) {
    const loaded=await rows.readRangeRows(rowKeys.filter(key=>Number(key)>0));
    const changes=[];
    for (const row of loaded) {
      for (const column of columns) {
        const cell=cellAt(row,column);
        if (!cell) throw new Error('Состав таблицы изменился. Выберите диапазон заново.');
        if (!(cell.dataset.formula ?? range.cellText(cell)) && !grid.fieldColorStatus(cell)) continue;
        const delivered=window.VitrineTripDelivered;
        if (delivered?.blocked(cell,false)) throw Object.assign(new Error(delivered.message),{code:'trip_delivered_locked'});
        const terminalBlocked=cell.hasAttribute('data-trip-terminal-field') && row.hasAttribute('data-trip-terminal-fields-blocked');
        if (terminalBlocked || !cell.hasAttribute('data-edit-cell') || !writable(cell)) {
          const label=cell.dataset.readonlyCell || (terminalBlocked ? cell.dataset.emptyLabel : '');
          const message=label || 'Ячейка доступна только для просмотра.';
          throw Object.assign(new Error(`${column}${row.dataset.rowNumber} · ${message}`),{code:'readonly'});
        }
        changes.push({cell,payload:payload(cell,'')});
      }
    }
    return changes;
  }

  function clear(changes) {
    if (!changes.length) return;
    return transaction(()=>send('clearRange',changes));
  }

  async function paste(anchor,source,options=null) {
    if (grid.rangeBusy() || grid.editing()) throw new Error('Завершите текущую правку перед вставкой.');
    return transaction(async ()=>{
      const anchorRow=Number(anchor.dataset.row);
      const wholeRows=options?.wholeRows===true;
      const transitAnchor=Boolean(anchor.closest('tr')?.matches('[data-trip-transit-draft],[data-trip-date="transit"]'));
      const insertBefore=wholeRows ? anchorRow : undefined;
      const draftAnchor=wholeRows && anchorRow<0 ? anchor.closest('[data-trip-draft]')?.dataset.tripDraftAnchor : null;
      const insertBeforeDraftAnchor=draftAnchor ? Number(draftAnchor) : undefined;
      // These IDs match VitrineRange.php and stay separate from the visible draft slots.
      const flatRowKeys=wholeRows && !tripGrid ? source.map((_,index)=>String(-1001-index)) : null;
      if (flatRowKeys?.length>100 || (flatRowKeys && !rows.tripDraftKeys().length)) {
        throw new Error('Вставьте до 100 строк в таблицу с правом добавления заявок.');
      }
      const scope=rows.dayPasteRows(anchor.dataset.row,source.length+(wholeRows && anchorRow<0 ? 1 : 0),wholeRows);
      const destination=flatRowKeys ? {rowKeys:flatRowKeys,columns:options.columns}
        : wholeRows ? tripRowInsertion(anchor,source,options.columns,scope?.keys ?? rows.tripDraftKeys())
        : range.destination(anchor,source,scope?.keys);
      const {rowKeys,columns}=destination;
      const extraDrafts=flatRowKeys ? new Map(flatRowKeys.map(key=>[key,{key:null,anchor:null}])) : scope?.extra;
      const loaded=await rows.readRangeRows(rowKeys,extraDrafts);
      const changes=[];
      const addressSnapshots=new Map();
      const priorOrderStatus=new Map();
      const byTarget=new Set();
      for (const [r,row] of loaded.entries()) {
        const copiedRow=source[r%source.length];
        const copiedField=column=>{
          const offset=columns.indexOf(column);
          return offset>=0 ? copiedRow[offset%copiedRow.length] : null;
        };
        const copiedVehicle=copiedField('O');
        const copiedCarrier=copiedField('S');
        const withExpense=tripGrid && Boolean(copiedField('Y')?.value && copiedCarrier?.value &&
          (writable(cellAt(row,'S')) || copiedCarrier.source?.column==='S'));
        for (const [c,column] of columns.entries()) {
          const cell=cellAt(row,column);
          const {value,source:ref}=copiedRow[c%copiedRow.length];
          const carrierCopy=tripGrid && value!=='' && column==='S' && ref?.column==='S' && cell?.hasAttribute('data-trip-transport-editor');
          const transportCopy=tripGrid && value!=='' && ['O','S'].includes(column) && ref?.column===column;
          const expenseCopy=withExpense && column==='Y' && cell?.hasAttribute('data-expense-carrier-message');
          const dropoffCopy=column==='M' && ref?.column==='M' && value!=='' && cell && requiresForm(cell);
          const allowedCopy=carrierCopy || expenseCopy;
          if (row.hasAttribute('data-trip-draft') && value.trim()==='') continue;
          if (wholeRows && ((!allowedCopy && !writable(cell)) || (requiresForm(cell) && ref?.column!==column))) continue;
          if (tripGrid && ['P','Q','R','S'].includes(column) && !(withExpense && column==='S') && ref?.column===column &&
              copiedVehicle?.value && copiedVehicle.source?.column==='O' && copiedVehicle.source.row===ref.row) continue;
          if (ref?.column===column && cell?.matches('[data-trip-service-result],[data-trip-storage-date]')) {
            const tripInputs=cell.hasAttribute('data-trip-storage-date') ? ['E','I'] : ['E','I','BB'];
            if (copiedRow.some(other=>other.source?.row===ref.row && tripInputs.includes(other.source.column))) continue;
          }
          if (ref?.column===column && cell?.dataset.derivedFrom?.split(' ').some(primary=>{
            const offset=columns.indexOf(primary);
            return offset>=0 && copiedRow[offset%copiedRow.length].source?.column===primary;
          })) continue;
          check(cell,allowedCopy);
          const change=rememberBefore(cell);
          if (wholeRows && value===change.before && !(transportCopy && column==='O') && !dropoffCopy &&
              !(tripGrid && column==='Y' && ref?.column==='Y' && value!=='')) continue;
          if (value!=='' && requiresForm(cell) && ref?.column!==column) {
            throw new Error('Откройте форму «Сдача» для выбора точки.');
          }
          const key=change.initial.row+':'+column;
          byTarget.add(key);
          if (column==='B' && cell.hasAttribute('data-order-status')) {
            priorOrderStatus.set(key,cell.dataset.orderStatus);
          }
          if (tripGrid && column==='B') {
            const address=cellAt(row,'K');
            if (address && range.cellText(address)!=='') addressSnapshots.set(key,rememberBefore(address));
          }
          changes.push({...change,payload:{...payload(cell,value,!wholeRows || transitAnchor),...(ref ? {source:ref} : {}),
            ...(transportCopy ? {transportRevisions:range.transportRevisions(row)} : {})}});
        }
      }
      if (!changes.length && (!wholeRows || flatRowKeys)) {
        throw new Error('В буфере нет данных для новых строк.');
      }
      const pendingCopy=window.VitrineClipboardHistory?.settled();
      if (pendingCopy) await pendingCopy;
      const insertRows=wholeRows ? rowKeys.map(Number) : undefined;
      const {saved,requestId,createdRows,removedRows}=await send('pasteRange',changes,undefined,
        {insertBefore,insertBeforeDraftAnchor,insertRows,pasteDay:scope?.day});
      const historyRefresh=window.VitrineClipboardHistory?.refresh();
      const history=[];
      let blocked=false;
      for (const change of changes) {
        const {initial,before,reset,fieldColorStatus}=change;
        const key=initial.row+':'+initial.column;
        const {cell,result}=saved.get(key);
        if (result.transportCopied || (Array.isArray(result.tripObservers) || Array.isArray(result.tripConsignees)) || (tripGrid && initial.column==='Y' && change.payload.source?.column==='Y')) blocked=true;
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
          const filledDrafts=wholeRows ? [] : createdKeys;
          await rows.refreshManifest({filledDrafts,deletedRows:removedRows,keepViewport:true});
          if (createdKeys.length) rows.reportHiddenPastedRows(Object.values(createdRows));
        } catch (error) {
          window.PlanexNotifications.show({tone:'danger',message:'Строки сохранены. Обновите таблицу, чтобы их увидеть.'});
        }
      }
      await historyRefresh;
    });
  }

  function undo(history) {
    if (history.blocked) throw new Error('Используйте общую историю для отмены вставки со связанными полями.');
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
  window.VitrineRangePaste=Object.freeze({busy:()=>busy,paste,prepareClear,clear,undo});
}, ['VitrineRangePaste']);
