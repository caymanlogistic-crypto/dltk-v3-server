'use strict';

(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const table = document.querySelector('[data-vitrine-catalog="integrations"] .vitrine-table');
  if (!table) return;

  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const base = document.querySelector('meta[name="app-base-path"]').content;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const endpoint = base + '/api/system/integrations';
  const notice = (message,tone) => window.PlanexNotifications.show({message,tone});
  const active = () => !scope?.inactive && (!window.VitrineTabGate || window.VitrineTabGate.active());
  const liveRows = new Map(), drafts = new Map(), pendingWrites = new Set(), latest = new Map();
  let disclosed = null;

  async function request(url,body,signal) {
    const response = await fetch(url,{
      method:'POST', credentials:'same-origin', cache:'no-store', signal,
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify(body),
    });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error?.message || 'Не удалось выполнить действие.');
    return result;
  }

  function controller(row) {
    const provider = row.dataset.integrationProvider;
    const toggle = row.querySelector('[data-integration-toggle]');
    const save = row.querySelector('[data-integration-save]');
    const check = row.querySelector('[data-integration-check]');
    const cancel = row.querySelector('[data-integration-cancel]');
    const status = row.querySelector('[data-integration-status]');
    const controls = new AbortController();
    const listen = (element,type,handler) => element.addEventListener(type,handler,{signal:controls.signal});
    let enabled = toggle.getAttribute('aria-pressed')==='true';
    let canCheck = !check.disabled;

    function update() {
      const busy = pendingWrites.has(provider);
      const dirty = Boolean(drafts.get(provider)?.size);
      save.disabled = cancel.disabled = busy || !dirty;
      check.disabled = busy || dirty || !canCheck;
      toggle.disabled = busy;
      if (busy) row.setAttribute('aria-busy','true');
      else row.removeAttribute('aria-busy');
      for (const field of fields) field.update();
    }

    const fields = Array.from(row.querySelectorAll('[data-integration-key]'),input => {
      const key = input.dataset.integrationKey;
      const label = input.dataset.integrationKeyLabel;
      const eye = input.parentElement.querySelector('.auth-password-toggle');
      let showingSaved = false;
      let pending = null;
      input.value = drafts.get(provider)?.get(key) ?? '';

      function updateField() {
        const busy = pendingWrites.has(provider);
        const showing = input.type==='text' || pending!==null;
        input.readOnly = showingSaved || busy;
        eye.disabled = busy || (!showing && input.value==='' && input.placeholder!=='Сохранён');
        eye.setAttribute('aria-label',(showing ? 'Скрыть значение: ' : 'Показать значение: ')+label);
        eye.setAttribute('aria-busy',String(pending!==null));
      }

      const field = {
        input,key,update:updateField,
        hide() {
          pending?.abort();
          pending = null;
          if (showingSaved) input.value = '';
          showingSaved = false;
          input.type = 'password';
          if (disclosed===field) disclosed = null;
          updateField();
        },
      };
      eye.hidden = false;
      listen(eye,'click',async () => {
        if (pendingWrites.has(provider) || !active()) return;
        if (disclosed===field) { field.hide(); return; }
        disclosed?.hide();
        disclosed = field;
        if (input.value!=='') {
          input.type = 'text';
          updateField();
          return;
        }
        const operation = new AbortController();
        pending = operation;
        updateField();
        try {
          const result = await request(endpoint+'/reveal',{
            provider,field:key,version:Number(row.dataset.integrationVersion),
          },operation.signal);
          if (pending!==operation || !active() || !row.isConnected || input.closest('[hidden]') || document.hidden) return;
          if (typeof result.value!=='string') throw new Error('Не удалось показать значение.');
          showingSaved = true;
          input.value = result.value;
          input.type = 'text';
        } catch (error) {
          if (pending===operation && active()) notice(error.message,'danger');
        } finally {
          if (pending===operation) {
            pending = null;
            if (!showingSaved && disclosed===field) disclosed = null;
          }
          updateField();
        }
      });
      listen(input,'input',() => {
        if (showingSaved) return;
        if (pending) field.hide();
        const draft = drafts.get(provider) ?? new Map();
        const usable = key==='password' ? input.value : input.value.trim();
        if (usable!=='') draft.set(key,input.value);
        else draft.delete(key);
        if (draft.size) drafts.set(provider,draft);
        else drafts.delete(provider);
        update();
      });
      listen(input,'keydown',event => {
        if (event.key!=='Enter' || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
        event.preventDefault();
        event.stopPropagation();
        if (!save.disabled) input.form?.requestSubmit();
      });
      return field;
    });

    function render(settings,clearDrafts=false) {
      row.dataset.integrationVersion = String(settings.version);
      enabled = settings.enabled;
      toggle.dataset.employeeAccessIndicator = enabled ? 'active' : 'paused';
      toggle.setAttribute('aria-pressed',String(enabled));
      toggle.setAttribute('aria-label',(enabled ? 'Отключить ' : 'Включить ')+row.dataset.integrationTitle);
      for (const {input,key} of fields) {
        if (clearDrafts) input.value = '';
        input.placeholder = settings.saved[key] ? 'Сохранён' : 'Не задан';
      }
      canCheck = settings.canCheck;
      status.textContent = status.title = settings.checkText;
    }

    async function send(action,changes={}) {
      if (pendingWrites.has(provider) || !active()) return;
      const previousCheckText = status.textContent;
      const submittedDraft = action==='save' ? new Map(drafts.get(provider)) : null;
      let restoreAddressFocus = false;
      disclosed?.hide();
      pendingWrites.add(provider);
      update();
      try {
        const result = await request(endpoint,{
          provider,version:Number(row.dataset.integrationVersion),action,...changes,
        });
        if (!active()) return;
        latest.set(provider,result.settings);
        if (action==='save') drafts.delete(provider);
        liveRows.get(provider)?.render(result.settings,action==='save');
        if (previousCheckText!==result.settings.checkText) {
          try {
            await window.VitrineRows.refreshManifest({keepViewport:true,filtersChanged:true});
          } catch {
            if (active()) notice('Изменение сохранено. Не удалось обновить список интеграций.','danger');
            return;
          }
        }
        if (!active()) return;
        if (action==='check') {
          const last = result.settings.lastCheck;
          notice(last.message,last.outcome==='ok' ? 'success' : 'danger');
        } else {
          notice('Настройки сохранены.','success');
        }
      } catch (error) {
        if (active()) {
          if (submittedDraft?.size) {
            drafts.set(provider,submittedDraft);
            liveRows.get(provider)?.restoreDraft(submittedDraft);
            restoreAddressFocus = provider==='onec-live' && submittedDraft.has('apiUrl');
          }
          notice(error.message,'danger');
        }
      } finally {
        pendingWrites.delete(provider);
        const current = liveRows.get(provider);
        current?.update();
        if (restoreAddressFocus) current?.focusAddress();
      }
    }

    const form = document.getElementById('integration-'+provider);
    listen(form,'submit',event => {
      event.preventDefault();
      if (save.disabled) return;
      const keys = Object.fromEntries([...drafts.get(provider)].map(([key,value])=>[key,key==='password' ? value : value.trim()]));
      void send('save',{enabled,keys});
    });
    listen(form,'reset',() => {
      const editedField = fields.find(({key}) => drafts.get(provider)?.has(key));
      disclosed?.hide();
      drafts.delete(provider);
      for (const {input} of fields) input.value = '';
      update();
      editedField?.input.focus({preventScroll:true});
    });
    listen(toggle,'click',() => void send('toggle',{enabled:!enabled}));
    listen(check,'click',() => void send('check'));
    if (Number(latest.get(provider)?.version) >= Number(row.dataset.integrationVersion)) render(latest.get(provider));
    update();
    return {
      row,render,update,
      restoreDraft(draft) {
        for (const {input,key} of fields) input.value = draft.get(key) ?? '';
      },
      focusAddress() {
        const focused = document.activeElement;
        if (!focused || focused===document.body || row.contains(focused)) {
          fields.find(({key}) => key==='apiUrl')?.input.focus({preventScroll:true});
        }
      },
      clear() {
        controls.abort();
        for (const field of fields) {
          field.hide();
          field.input.value = '';
        }
      },
    };
  }

  function mountRows() {
    for (const [provider,state] of liveRows) {
      if (state.row.isConnected) continue;
      state.clear();
      liveRows.delete(provider);
    }
    for (const row of table.querySelectorAll('[data-integration-provider]')) {
      const provider = row.dataset.integrationProvider;
      if (!liveRows.has(provider)) liveRows.set(provider,controller(row));
    }
  }

  on(window,'vitrine-rows-updated',mountRows);
  on(window,'vitrine-columns-updated',() => {
    if (disclosed?.input.closest('[hidden]')) disclosed.hide();
  });
  on(table,'keydown',event => {
    if (!event.altKey && ['Enter',' ','Tab'].includes(event.key)
        && event.target.closest('[data-integration-check], [data-integration-save], [data-integration-cancel], [data-integration-toggle], [data-integration-provider="onec-live"] .auth-password-toggle')) {
      event.stopPropagation();
      return;
    }
    if (event.key!=='Enter' || !event.altKey) return;
    const cell = event.target.closest('td[data-edit-cell]');
    const control = cell?.querySelector('[data-integration-key], [data-integration-toggle], [data-integration-check], [data-integration-save]');
    if (!control || control.disabled) return;
    event.preventDefault();
    event.stopPropagation();
    if (control.matches('input')) control.focus({preventScroll:true});
    else control.click();
  });
  on(document,'focusin',event => {
    if (disclosed && !disclosed.input.parentElement.contains(event.target)) disclosed.hide();
  });
  on(document,'keydown',event => { if (event.key==='Escape') disclosed?.hide(); });
  for (const event of ['copy','cut','dragstart']) {
    on(table,event,interaction => {
      if (!interaction.target.closest('[data-integration-key]')) return;
      interaction.preventDefault();
      interaction.stopImmediatePropagation();
    },true);
  }
  on(document,'visibilitychange',() => { if (document.hidden) disclosed?.hide(); });
  function clear() {
    for (const state of liveRows.values()) state.clear();
    liveRows.clear();
    drafts.clear();
  }
  on(window,'pagehide',clear);
  on(window,'pageshow',event => { if (event.persisted) mountRows(); });
  scope?.cleanup(clear);
  mountRows();
}, []);
