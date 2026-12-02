(() => {
  'use strict';
  const buttons = {
    undo:document.querySelector('[data-vitrine-undo]'),
    redo:document.querySelector('[data-vitrine-redo]')
  };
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

  function updateButtons() {
    for (const [direction,button] of Object.entries(buttons)) button.disabled = !actions[direction] || saving;
  }

  function setActions(state) {
    actions = {undo:state.action,redo:state.redo};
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
    if (saving || editorBusy()) return;
    saving = true;
    const expected = actions[direction];
    updateButtons();
    try {
      if (!expected) await readStatus();
      const target = expected ?? actions[direction];
      if (!target) {
        notice(messages[direction].empty,'info');
        return;
      }
      statusGeneration++;
      const table = direction==='redo' && !document.body.hasAttribute('data-vitrine-catalog')
        ? document.body.dataset.workspaceTable : undefined;
      const values = direction==='redo' ? window.VitrineRows?.captureRestoration?.() : null;
      const response = await fetch(url,{
        method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:target,direction,table})
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error?.message || messages[direction].error);
      setActions(result);
      const restoration = values ? {values,targets:table ? result.restoredCells : undefined} : null;
      if (editorBusy()) {
        notice(messages[direction].success,'success');
        remoteRefresh = {reload:remoteRefresh?.reload || result.reload,restoration};
        scheduleRemoteRefresh();
      } else {
        await updateView(result.reload,direction,restoration);
      }
    } catch (error) {
      notice(error.message,'warning');
    } finally {
      saving = false;
      updateButtons();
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
  for (const [direction,button] of Object.entries(buttons)) button.addEventListener('click',() => moveHistory(direction));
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
