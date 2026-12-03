(() => {
  'use strict';
  const viewButtons = () => ({
    undo:document.querySelector('[data-vitrine-undo]'),
    redo:document.querySelector('[data-vitrine-redo]')
  });
  let buttons = viewButtons();
  if (!buttons.undo || !buttons.redo) return;
  const url = window.DltkPaths.path('/api/workspace/undo');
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
  let remoteRefresh = null;
  let remoteTimer = null;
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

  async function updateView(reload, direction, restoration) {
    if (reload || !window.VitrineRows) {
      if (direction) sessionStorage.setItem('vitrine-undo-success',direction);
      location.reload();
      return;
    }
    if (direction) notice(messages[direction].success,'success');
    try {
      await window.VitrineRows.refreshManifest({keepViewport:true,reloadRows:true,restoration});
    } catch (error) {
      notice(error.message,'warning');
    }
  }

  async function moveHistory(direction) {
    if (saving || pendingCopy || historyAfterWrite || editorBusy()) return;
    const origin=document.activeElement;
    saving = true;
    let cancelled=false;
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
      const table = !document.body.hasAttribute('data-vitrine-catalog')
        ? document.body.dataset.workspaceTable : undefined;
      const values = window.VitrineRows?.captureRestoration?.();
      const options={
        method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:target,direction,table})
      };
      const request=window.fetch.bind(window);
      const response=await (window.VitrineTripDelivered?.write(request,url,options) ?? request(url,options));
      const result = await response.json();
      if (!response.ok) throw Object.assign(new Error(result.error?.message || messages[direction].error),{code:result.error?.code});
      setActions(result);
      const restoration = values ? {values,targets:table ? result.restoredCells : undefined,
        slots:table==='vyvoz' ? result.restoredSlots?.map(target=>target.draft) : undefined} : null;
      if (editorBusy()) {
        notice(messages[direction].success,'success');
        remoteRefresh = {reload:remoteRefresh?.reload || result.reload,restoration};
        scheduleRemoteRefresh();
      } else {
        await updateView(result.reload,direction,restoration);
      }
    } catch (error) {
      cancelled=Boolean(window.VitrineTripDelivered?.cancelled(error));
      if (!cancelled) notice(error.message,error.code==='trip_delivered_locked' ? 'info' : 'warning');
    } finally {
      saving = false;
      updateButtons();
      if (cancelled && origin?.isConnected && !origin.disabled) origin.focus({preventScroll:true});
      await readStatus();
    }
  }

  function scheduleRemoteRefresh() {
    if (remoteTimer!==null) return;
    remoteTimer = setTimeout(() => {
      remoteTimer = null;
      if (!remoteRefresh || document.hidden || document.querySelector('dialog[open]') ||
          window.VitrineGrid?.editing() || document.activeElement?.matches('input, textarea, [contenteditable="true"]')) return;
      if (saving || window.VitrineGrid?.rangeBusy()) {
        scheduleRemoteRefresh();
        return;
      }
      const change = remoteRefresh;
      remoteRefresh = null;
      void updateView(change.reload,undefined,change.restoration);
    },120);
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
    if (type==='undo.available') void readStatus();
    if (type!=='workspace.undo') return;
    void readStatus();
    if (saving && String(data.actorId)===document.querySelector('meta[name="workspace-user"]')?.content) return;
    remoteRefresh = {...remoteRefresh,reload:remoteRefresh?.reload || data.reload};
    scheduleRemoteRefresh();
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
