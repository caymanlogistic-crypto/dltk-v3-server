'use strict';

(() => {
  const base = document.querySelector('meta[name="app-base-path"]').content;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const endpoint = base + '/api/system/integrations';
  const date = new Intl.DateTimeFormat('ru-RU', {timeZone:'Europe/Moscow', dateStyle:'short', timeStyle:'short'});
  const gate = () => !window.VitrineTabGate || window.VitrineTabGate.active();
  const notice = (message, tone) => window.PlanexNotifications.show({message, tone});
  const hideFields = [];
  const grid = document.querySelector('[data-integration-grid]');
  if (grid) window.VitrineGridLayout?.finishInitial(grid);

  async function request(url, body, signal) {
    const response = await fetch(url, {
      method:'POST', credentials:'same-origin', cache:'no-store', signal,
      headers:{'Content-Type':'application/json', 'X-CSRF-Token':csrf},
      body:JSON.stringify(body),
    });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error?.message || 'Не удалось выполнить действие.');
    return result;
  }

  for (const row of document.querySelectorAll('[data-integration-provider]')) {
    const provider = row.dataset.integrationProvider;
    const form = document.getElementById('integration-' + provider);
    const toggle = row.querySelector('[data-integration-toggle]');
    const save = row.querySelector('[data-integration-save]');
    const check = row.querySelector('[data-integration-check]');
    const cancel = row.querySelector('[data-integration-cancel]');
    const status = row.querySelector('[data-integration-status]');
    const fields = [];
    let enabled = toggle.getAttribute('aria-pressed') === 'true';
    let canCheck = !check.disabled;
    let busy = false;

    function update() {
      const dirty = fields.some(field => field.draft() !== '');
      save.disabled = cancel.disabled = busy || !dirty;
      check.disabled = busy || dirty || !canCheck;
      toggle.disabled = busy;
      for (const field of fields) field.update();
    }

    for (const input of row.querySelectorAll('[data-integration-key]')) {
      const key = input.dataset.integrationKey;
      const label = input.dataset.integrationKeyLabel;
      const eye = input.parentElement.querySelector('.auth-password-toggle');
      let showingSaved = false;
      let pending = null;
      const draft = () => showingSaved ? '' : (key === 'password' ? input.value : input.value.trim());

      function updateField() {
        const showing = input.type === 'text' || pending !== null;
        input.readOnly = showingSaved || busy;
        eye.disabled = busy || (!showing && draft() === '' && input.placeholder !== 'Сохранён');
        eye.setAttribute('aria-label', (showing ? 'Скрыть значение: ' : 'Показать значение: ') + label);
        eye.setAttribute('aria-busy', String(pending !== null));
      }

      function hide() {
        pending?.abort();
        pending = null;
        if (showingSaved) input.value = '';
        showingSaved = false;
        input.type = 'password';
        updateField();
      }

      eye.hidden = false;
      eye.addEventListener('click', async () => {
        if (busy || !gate()) return;
        if (pending || input.type === 'text') {
          hide();
          return;
        }
        for (const other of hideFields) if (other !== hide) other();
        if (draft() !== '') {
          input.type = 'text';
          updateField();
          return;
        }
        const operation = new AbortController();
        pending = operation;
        updateField();
        try {
          const result = await request(endpoint + '/reveal', {
            provider, field:key, version:Number(row.dataset.integrationVersion)
          }, operation.signal);
          if (pending !== operation || !gate() || !row.isConnected || draft() !== '') return;
          if (typeof result.value !== 'string') throw new Error('Не удалось показать значение.');
          showingSaved = true;
          input.value = result.value;
          input.type = 'text';
        } catch (error) {
          if (pending === operation && gate()) notice(error.message, 'danger');
        } finally {
          if (pending === operation) pending = null;
          updateField();
        }
      });
      input.addEventListener('input', () => {
        if (pending) hide();
        update();
      });
      document.addEventListener('focusin', event => {
        if ((pending || input.type === 'text') && !input.parentElement.contains(event.target)) hide();
      });
      fields.push({input, key, draft, update:updateField});
      hideFields.push(hide);
    }

    function render(settings, clearDrafts) {
      row.dataset.integrationVersion = String(settings.version);
      enabled = settings.enabled;
      toggle.dataset.employeeAccessIndicator = enabled ? 'active' : 'paused';
      toggle.setAttribute('aria-pressed', String(enabled));
      toggle.setAttribute('aria-label', (enabled ? 'Отключить ' : 'Включить ') + row.dataset.integrationTitle);
      for (const {input, key} of fields) {
        if (clearDrafts) input.value = '';
        input.placeholder = settings.saved[key] ? 'Сохранён' : 'Не задан';
      }
      canCheck = settings.canCheck;
      const result = settings.lastCheck;
      const description = result ? result.message + ' ' + date.format(new Date(result.checkedAt)) + ' МСК'
        : 'Проверка ещё не проводилась.';
      status.textContent = status.title = description;
    }

    async function send(action, changes = {}) {
      if (busy || !gate()) return;
      hideAll();
      busy = true;
      update();
      row.setAttribute('aria-busy', 'true');
      try {
        const result = await request(endpoint, {
          provider, version:Number(row.dataset.integrationVersion), action, ...changes,
        });
        if (!gate()) return;
        render(result.settings, action === 'save');
        if (action === 'check') {
          const last = result.settings.lastCheck;
          notice(last.message, last.outcome === 'ok' ? 'success' : 'danger');
        } else {
          notice('Настройки сохранены.', 'success');
        }
      } catch (error) {
        if (gate()) notice(error.message, 'danger');
      } finally {
        busy = false;
        row.removeAttribute('aria-busy');
        update();
      }
    }

    form.addEventListener('submit', event => {
      event.preventDefault();
      if (!save.disabled) void send('save', {
        enabled, keys:Object.fromEntries(fields.map(field => [field.key, field.draft()])),
      });
    });
    form.addEventListener('reset', () => {
      hideAll();
      queueMicrotask(update);
    });
    toggle.addEventListener('click', () => void send('toggle', {enabled:!enabled}));
    check.addEventListener('click', () => void send('check'));
    update();
  }

  function hideAll() {
    for (const hide of hideFields) hide();
  }
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') hideAll();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) hideAll();
  });
  window.addEventListener('pagehide', hideAll);
})();
