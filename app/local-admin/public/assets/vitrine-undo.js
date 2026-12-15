(() => {
  'use strict';
  const viewButtons = () => ({
    undo:document.querySelector('[data-vitrine-undo]'),
    redo:document.querySelector('[data-vitrine-redo]')
  });
  let buttons = viewButtons();
  if (!buttons.undo || !buttons.redo) return;
  const historyTable = document.body.hasAttribute('data-vitrine-catalog') ? undefined : document.body.dataset.workspaceTable;
  const endpoint = '/api/workspace/undo';
  const url = window.DltkPaths.path(historyTable ? endpoint+'?'+new URLSearchParams({table:historyTable}) : endpoint);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const notice = (message,tone) => window.PlanexNotifications.show({message,tone});
  const messages = {
    undo:{success:'Последнее действие отменено.',empty:'Нет сохранённого действия для отмены.',error:'Не удалось отменить действие.'},
    redo:{success:'Отменённое действие возвращено.',empty:'Нет отменённого действия для возврата.',error:'Не удалось вернуть действие.'}
  };
  let actions = {undo:null,redo:null};
  let supported = false;
  let saving = false;
  let statusRequest;
  let statusGeneration = 0;
  let statusQueued = false;
  const remoteRefresh = new Map();
  let remoteTimer = null;
  const acknowledgedEvents = new Set();
  let pendingOwnEvents = null;
  let pendingStatusRefresh = false;
  let latestBatch = 0n;
  let cursor = 0n;
  let expiredUndo = 0n;
  const abandonedRedo = new Set();
  let historyLimit = 20;
  let batches = [];
  let copies = [];
  let pendingCopy = null;
  let historyAfterWrite = null;

  const batchId = token => BigInt(token?.split(':',1)[0] ?? 0);

  function trimHistory() {
    // Copies follow their anchor batch. A trimmed server step stays hidden in this tab.
    const saved = batches.filter(batch=>batch.id>expiredUndo && !abandonedRedo.has(batch.id));
    const entries = [...saved,...copies].sort((a,b)=>a.id===b.id
      ? Number(Boolean(a.restore))-Number(Boolean(b.restore)) : a.id<b.id ? -1 : 1);
    for (const entry of entries.slice(0,Math.max(0,entries.length-historyLimit))) {
      if (entry.restore) copies.splice(copies.indexOf(entry),1);
      else expiredUndo = entry.id;
    }
  }

  function clipboardStep(direction) {
    const atCursor = copy => copy.id===cursor && copy.undone===(direction==='redo');
    return direction==='undo' ? copies.findLast(atCursor) : copies.find(atCursor);
  }

  function savedStep(direction) {
    const token = actions[direction];
    const id = batchId(token);
    return id>expiredUndo && !abandonedRedo.has(id) ? token : null;
  }

  function updateButtons() {
    for (const [direction,button] of Object.entries(buttons)) {
      if (button) button.disabled = saving || Boolean(pendingCopy || historyAfterWrite) || !(clipboardStep(direction) || savedStep(direction));
    }
  }

  function setActions(state) {
    actions = {undo:state.action,redo:state.redo};
    batches = (state.history??[]).map(batch=>({...batch,id:BigInt(batch.id)}));
    cursor = batches.find(batch=>!batch.undone)?.id ?? 0n;
    const head = batches[0]?.id ?? 0n;
    const newSave = head>latestBatch;
    if (newSave) latestBatch = head;
    const anchors = new Set(batches.map(batch=>batch.id));
    for (const id of abandonedRedo) if (!anchors.has(id)) abandonedRedo.delete(id);
    copies = copies.filter(copy=>(!newSave || !copy.undone) && (copy.id===0n || anchors.has(copy.id)));
    historyLimit = state.limit ?? historyLimit;
    trimHistory();
    updateButtons();
  }

  function readStatus() {
    if (statusRequest) {
      statusQueued = true;
      return statusRequest;
    }
    const generation = statusGeneration;
    statusRequest = fetch(url,{credentials:'same-origin'}).then(async response => {
      if (!response.ok || generation!==statusGeneration) return;
      const state = await response.json();
      if (generation!==statusGeneration) return;
      supported = state.supported;
      if (!supported) copies = [];
      setActions(state);
    }).catch(() => {}).finally(() => {
      statusRequest = null;
      if (statusQueued) {
        statusQueued = false;
        return readStatus();
      }
    });
    return statusRequest;
  }

  function trackCopy(restore) {
    const previous = pendingCopy;
    const commit = async () => {
      await previous;
      await readStatus();
      if (!supported) return;
      copies = copies.filter(copy=>!copy.undone && copy.id<=cursor);
      for (const batch of batches) if (batch.undone) abandonedRedo.add(batch.id);
      copies.push({id:cursor,undone:false,restore});
      trimHistory();
    };
    const task = commit().finally(() => {
      if (pendingCopy===task) pendingCopy = null;
      updateButtons();
    });
    pendingCopy = task;
    updateButtons();
    return task;
  }

  function refreshAfterWrite() {
    const request = readStatus();
    historyAfterWrite = request;
    updateButtons();
    return request.finally(() => {
      if (historyAfterWrite===request) historyAfterWrite = null;
      updateButtons();
    });
  }

  window.VitrineClipboardHistory = Object.freeze({
    trackCopy, settled:()=>pendingCopy, refresh:readStatus, refreshAfterWrite,
    busy:()=>Boolean(saving || historyAfterWrite),
  });

  function editorBusy() {
    return Boolean(document.querySelector('dialog[open]') || window.VitrineGrid?.editing()
      || window.VitrineGrid?.rangeBusy());
  }

  function currentViewUpdates(changes) {
    const user = document.body.dataset.workspaceUser;
    const catalog = document.body.dataset.vitrineCatalog;
    const table = catalog ? null : document.body.dataset.workspaceTable;
    const params = new URLSearchParams(location.search);
    const catalogId = Number(params.get('id'));
    const tariffMatrix = document.querySelector('[data-terminal-tariff-filters]');
    const layout = window.VitrineDisplay?.layoutDefaultsKey;
    const update = {rows:false,reloadRows:false,rowIds:new Set(),rowRangeSets:[],keepViewport:true,keepVisible:false,preferences:false,
      statuses:false,statusDirectories:new Set(),reload:false,restoration:undefined};
    for (const change of changes) {
      const {viewChange:scope,actorId,restoration,refreshRows} = change;
      if (!scope) {
        // Events already stored in the outbox have no view scope.
        update.rows = update.reloadRows = true;
        update.preferences ||= Boolean(change.reload);
        update.reload ||= Boolean(change.reload && tariffMatrix);
        if (restoration) update.restoration = restoration;
        continue;
      }
      const own = String(actorId)===user;
      update.preferences ||= scope.systemColor || scope.systemLayouts.includes(layout) ||
        (own && (scope.personalColor || scope.personalLayouts.includes(layout)));
      update.statuses ||= scope.statusTables?.includes(table) ?? false;
      for (const directory of scope.statusDirectories??[]) update.statusDirectories.add(directory);
      const tariffGrid = scope.tariffs.includes(catalogId) &&
        ['terminals-main','terminal-discounts'].includes(document.body.dataset.vitrineCatalogKind);
      const tariffData = scope.tariffs.length>0 && (table==='vyvoz' || tariffGrid);
      const tableChange = scope.tables.find(change=>change.slug===table && (change.rowsChanged || params.get('archive')!=='1'));
      const statusDirectoryChanged=scope.statusDirectories?.includes(catalog);
      if (scope.grid || tariffData || tableChange || statusDirectoryChanged) {
        update.rows = true;
        if (tableChange && table==='vyvoz') update.keepViewport = false;
        if (tableChange && table==='vyvoz' && !restoration) update.keepVisible = true;
        const affectedRows = refreshRows ?? (table==='vyvoz' ? tableChange?.rowIds : undefined);
        const rowRanges=table==='vyvoz' && !affectedRows?.length
          ? window.VitrineRows?.readRowIdRanges?.(tableChange?.rowIdRanges) : null;
        update.reloadRows ||= scope.grid || tariffData || statusDirectoryChanged ||
          (tableChange?.rowsChanged && !affectedRows?.length && !rowRanges);
        for (const id of affectedRows??[]) update.rowIds.add(id);
        if (rowRanges) update.rowRangeSets.push(rowRanges);
        if (restoration) update.restoration = restoration;
      }
      update.reload ||= Boolean(tariffMatrix && (scope.grid || tariffGrid));
    }
    return update;
  }

  async function updateView(changes, direction) {
    const {rows,reloadRows,rowIds,rowRangeSets,keepViewport,keepVisible,preferences,statuses,statusDirectories,reload,restoration} = currentViewUpdates(changes);
    if (reload) {
      if (direction) sessionStorage.setItem('vitrine-undo-success',direction);
      location.reload();
      return;
    }
    if (direction) notice(messages[direction].success,'success');
    try {
      if (statusDirectories.size) window.VitrineGrid?.invalidateOrderStatusOptions?.(statusDirectories);
      const refreshPreferences = preferences && window.VitrineDisplay?.refreshPreferences?.();
      const refreshRows = rows && window.VitrineRows?.refreshManifest({
        keepViewport,keepVisible,reloadRows,rowIds:[...rowIds],rowRangeSets,restoration
      });
      const refreshStatuses = statuses && window.VitrineStatuses?.refresh();
      await Promise.all([refreshPreferences,refreshRows,refreshStatuses]);
    } catch (error) {
      if (error.name!=='AbortError') notice(error.message,'warning');
    }
  }

  async function moveHistory(direction) {
    if (saving || pendingCopy || historyAfterWrite || editorBusy()) return;
    const origin=document.activeElement;
    const fallbackFocus=origin===buttons[direction] ? document.querySelector('.vitrine-table td.is-current-cell') : null;
    saving = true;
    let cancelled=false;
    let acknowledgedEvent;
    let statusCurrent=false;
    const copy = clipboardStep(direction);
    const expected = savedStep(direction);
    updateButtons();
    try {
      if (copy) {
        await copy.restore(direction);
        copy.undone = direction==='undo';
        notice(messages[direction].success,'success');
        return;
      }
      if (!expected) await readStatus();
      const target = expected ?? savedStep(direction);
      if (!target) {
        notice(messages[direction].empty,'info');
        return;
      }
      statusGeneration++;
      const table = historyTable;
      const values = window.VitrineRows?.captureRestoration?.();
      const options={
        method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:target,direction,table})
      };
      const request=window.fetch.bind(window);
      pendingOwnEvents = [];
      const response=await (window.VitrineTripDelivered?.write(request,url,options) ?? request(url,options));
      const result = await response.json();
      if (!response.ok) throw Object.assign(new Error(result.error?.message || messages[direction].error),{code:result.error?.code});
      acknowledgedEvent = result.eventId;
      const realtimeCursor = window.WorkspaceLive?.cursor??0;
      for (const id of acknowledgedEvents) if (id<=realtimeCursor) acknowledgedEvents.delete(id);
      if (Number.isSafeInteger(acknowledgedEvent) && acknowledgedEvent>realtimeCursor) {
        acknowledgedEvents.add(acknowledgedEvent);
      }
      statusGeneration++;
      setActions(result);
      statusCurrent=true;
      // The calculation may disappear while only its stored fields are listed as restored.
      const focus = table==='vyvoz' && origin?.dataset.column==='BL' &&
        result.restoredCells?.some(cell=>String(cell.row)===origin.dataset.row) ? origin : null;
      const restoration = values ? {values,targets:table ? result.restoredCells : undefined,
        slots:table==='vyvoz' ? result.restoredSlots?.map(target=>target.draft) : undefined,focus,fallbackFocus} : null;
      const change = {...result,actorId:document.body.dataset.workspaceUser,restoration};
      const expenseReset=window.VitrineTripDelivered?.notifyCarrierExpenseReset(result.carrierExpenseResets??[]);
      if (editorBusy()) {
        if (!expenseReset) notice(messages[direction].success,'success');
        remoteRefresh.set(Symbol(),change);
        scheduleRemoteRefresh();
      } else {
        await updateView([change],expenseReset ? undefined : direction);
      }
    } catch (error) {
      cancelled=Boolean(window.VitrineTripDelivered?.cancelled(error));
      if (!cancelled) notice(error.message,error.code==='trip_delivered_locked' ? 'info' : 'warning');
    } finally {
      saving = false;
      const queuedEvents = pendingOwnEvents ?? [];
      pendingOwnEvents = null;
      for (const event of queuedEvents) {
        if (event.id===acknowledgedEvent) acknowledgedEvents.delete(event.id);
        else acceptUndoEvent(event);
      }
      updateButtons();
      if (cancelled && origin?.isConnected && !origin.disabled) origin.focus({preventScroll:true});
      const refreshStatus = !statusCurrent || pendingStatusRefresh;
      pendingStatusRefresh = false;
      if (refreshStatus) await readStatus();
    }
  }

  function scheduleRemoteRefresh() {
    if (remoteTimer!==null || !remoteRefresh.size) return;
    remoteTimer = setTimeout(() => {
      remoteTimer = null;
      if (!remoteRefresh.size || document.hidden || document.querySelector('dialog[open]') ||
          window.VitrineGrid?.editing() || document.activeElement?.matches('input, textarea, [contenteditable="true"]')) return;
      if (saving || window.VitrineGrid?.rangeBusy()) {
        scheduleRemoteRefresh();
        return;
      }
      const changes = [...remoteRefresh.values()];
      remoteRefresh.clear();
      void updateView(changes);
    },120);
  }

  function acceptUndoEvent({id,data}) {
    const acknowledged = acknowledgedEvents.delete(id);
    for (const eventId of acknowledgedEvents) if (eventId<id) acknowledgedEvents.delete(eventId);
    if (acknowledged) return;
    const own = String(data.actorId)===document.body.dataset.workspaceUser;
    if (own || data.viewChange?.permissions || !data.viewChange) scheduleStatusRefresh();
    const update = currentViewUpdates([data]);
    if (update.statusDirectories.size) {
      window.VitrineGrid?.invalidateOrderStatusOptions?.(update.statusDirectories);
    }
    if (!update.rows && !update.preferences && !update.statuses && !update.reload) return;
    remoteRefresh.set(JSON.stringify([own,data.viewChange??data.reload]),data);
    scheduleRemoteRefresh();
  }

  function scheduleStatusRefresh() {
    if (pendingOwnEvents) pendingStatusRefresh = true;
    else void readStatus();
  }

  document.addEventListener('keydown',event => {
    if (!supported || (!event.ctrlKey && !event.metaKey) || event.altKey || event.defaultPrevented || editorBusy() ||
        event.target.closest?.('input, textarea, [contenteditable="true"], dialog')) return;
    const direction = event.code==='KeyZ' ? (event.shiftKey ? 'redo' : 'undo')
      : (event.code==='KeyY' && event.ctrlKey && !event.shiftKey ? 'redo' : null);
    if (!direction) return;
    event.preventDefault();
    if (!event.repeat) void moveHistory(direction);
  });
  document.addEventListener('click',event => {
    const button = event.target.closest?.('[data-vitrine-undo],[data-vitrine-redo]');
    if (button && !button.disabled) void moveHistory(button.hasAttribute('data-vitrine-undo') ? 'undo' : 'redo');
  });
  window.addEventListener('vitrine:view-mounted',() => {
    buttons = viewButtons();
    updateButtons();
  });
  document.addEventListener('close',() => {
    void readStatus();
    scheduleRemoteRefresh();
  },true);
  document.addEventListener('focusout',scheduleRemoteRefresh);
  window.addEventListener('vitrine-editor-closed',() => {
    void readStatus();
    scheduleRemoteRefresh();
  });
  window.addEventListener('workspace:event',event => {
    const {event:type,data} = event.detail;
    if (type==='undo.available') scheduleStatusRefresh();
    if (type!=='workspace.undo' || !data) return;
    const own = String(data.actorId)===document.body.dataset.workspaceUser;
    if (pendingOwnEvents && own) {
      pendingOwnEvents.push(event.detail);
      return;
    }
    acceptUndoEvent(event.detail);
  });
  document.addEventListener('visibilitychange',() => {
    if (document.hidden) return;
    void readStatus();
    scheduleRemoteRefresh();
  });
  window.addEventListener('pageshow',readStatus);
  setInterval(() => {
    if (supported && !document.hidden && document.documentElement.dataset.liveState!=='online') void readStatus();
  },2500);
  const previous = sessionStorage.getItem('vitrine-undo-success');
  if (previous) {
    sessionStorage.removeItem('vitrine-undo-success');
    notice((messages[previous]??messages.undo).success,'success');
  }
  void readStatus();
})();
