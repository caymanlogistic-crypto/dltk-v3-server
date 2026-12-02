(() => {
  'use strict';
  const button = document.querySelector('[data-vitrine-undo]');
  if (!button) return;
  const url = window.DltkPaths.path('/api/workspace/undo');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const notice = (message,tone) => window.PlanexNotifications.show({message,tone});
  const success = 'Последнее действие отменено.';
  let action = null;
  let supported = false;
  let saving = false;
  let statusRequest;
  let statusGeneration = 0;
  let statusQueued = false;
  let remoteRefresh = null;
  let remoteTimer = null;

  function updateButton() {
    button.disabled = !action || saving;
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
      action = state.action;
      updateButton();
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

  async function updateView(reload, local) {
    if (reload || !window.VitrineRows) {
      if (local) sessionStorage.setItem('vitrine-undo-success','1');
      location.reload();
      return;
    }
    if (local) notice(success,'success');
    try {
      await window.VitrineRows.refreshManifest({keepViewport:true,reloadRows:true});
    } catch (error) {
      notice(error.message,'warning');
    }
  }

  async function undo() {
    if (saving || editorBusy()) return;
    saving = true;
    const expected = action;
    updateButton();
    try {
      if (!expected) await readStatus();
      if (!action) {
        notice('Нет сохранённого действия для отмены.','info');
        return;
      }
      const target = expected ?? action;
      statusGeneration++;
      const response = await fetch(url,{
        method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:target})
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error?.message || 'Не удалось отменить действие.');
      action = null;
      if (editorBusy()) {
        notice(success,'success');
        remoteRefresh = {reload:remoteRefresh?.reload || result.reload};
        scheduleRemoteRefresh();
      } else {
        await updateView(result.reload,true);
      }
    } catch (error) {
      notice(error.message,'warning');
    } finally {
      saving = false;
      updateButton();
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
      void updateView(change.reload,false);
    },120);
  }

  window.VitrineUndo = Object.freeze({
    handleKey() {
      if (!supported) return false;
      void undo();
      return true;
    }
  });
  button.addEventListener('click',undo);
  if (document.getElementById('ws-content')) {
    document.addEventListener('keydown',event => {
      if ((event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey && event.code==='KeyZ' &&
          !event.target.closest('input, textarea, [contenteditable="true"], dialog') && window.VitrineUndo.handleKey()) {
        event.preventDefault();
      }
    });
  }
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
    remoteRefresh = {reload:remoteRefresh?.reload || data.reload};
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
  if (sessionStorage.getItem('vitrine-undo-success')) {
    sessionStorage.removeItem('vitrine-undo-success');
    notice(success,'success');
  }
  void readStatus();
})();
