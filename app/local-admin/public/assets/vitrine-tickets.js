'use strict';
(() => {
  const trigger = document.querySelector('[data-ticket-open]');
  const adminActions = document.querySelector('[data-ticket-admin-actions]');
  const dialog = document.getElementById('vitrine-ticket-form');
  const endpoint = window.DltkPaths.path('/api/workspace/tickets');
  const colors = document.querySelector('meta[name="workspace-ticket-colors"]');
  const {palette,groups} = JSON.parse(colors.content);
  const baseFills = palette.map(entry => entry.fill);
  const presets = window.VitrineTheme.palettePresets(baseFills);
  const pagePreset = presets.find(preset => preset.id===colors.dataset.preset) ?? presets[0];

  function paintStatus(element) {
    const index = palette.findIndex(entry => entry.name===groups[element.dataset.ticketStatus]);
    if (index<0) return;
    element.dataset.displayColor = baseFills[index];
    if (window.VitrineDisplay && document.querySelector('.vitrine-table, .vitrine-tariff-matrix, [data-tariff-empty-grid]')) {
      window.VitrineDisplay.paint(element, baseFills[index]);
      return;
    }
    const fill = pagePreset.colors[index];
    element.style.setProperty('--vitrine-swatch-fill', fill);
    element.style.setProperty('--vitrine-swatch-ink', window.VitrineTheme.paletteInk(pagePreset.id,fill));
  }
  document.querySelectorAll('[data-ticket-status]').forEach(paintStatus);

  function notice(tone, message) {
    window.PlanexNotifications.show({tone, message});
  }

  async function request(url, payload) {
    const options = {credentials:'same-origin',signal:AbortSignal.timeout(30000)};
    if (payload) {
      const multipart = payload instanceof FormData;
      options.method = 'POST';
      options.headers = {'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};
      if (!multipart) options.headers['Content-Type'] = 'application/json';
      options.body = multipart ? payload : JSON.stringify(payload);
    }
    const response = await fetch(url, options);
    const result = await response.json().catch(() => { throw new Error('Сервер не подтвердил действие. Повторите попытку.'); });
    if (!response.ok) throw new Error(result.error?.message || 'Не удалось сохранить тикет.');
    return result;
  }

  function element(tag, className = '', value = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    node.textContent = value;
    return node;
  }

  function actionButton(label, primary = false) {
    const button = element('button', 'btn '+(primary ? 'btn-primary' : 'btn-secondary'), label);
    button.type = 'button';
    return button;
  }

  function bindActions(container, ticket, account, onSaved) {
    if (!ticket.actions.length) return;
    const buttons = element('div', 'ws-ticket-actions');
    const panel = element('div');
    let saving = false;
    container.replaceChildren(buttons, panel);

    for (const action of ticket.actions) {
      const choose = actionButton(action.label, ['take','reopen','deliver','reply','accept'].includes(action.code));
      const draftName = 'dltk-ticket-action:'+window.DltkPaths.base+':'+account+':'+ticket.id+':'+action.code;
      buttons.append(choose);

      async function send(input) {
        if (saving) return;
        const message = input?.value.trim() ?? '';
        if (input?.required && !message) {
          notice('danger', 'Введите текст.');
          input.focus();
          return;
        }
        saving = true;
        container.setAttribute('aria-busy', 'true');
        const controls = Array.from(container.querySelectorAll('button,textarea'));
        controls.forEach(control => { control.disabled = true; });
        const draft = read(draftName);
        const requestId = draft.message===message && draft.key ? draft.key : requestKey();
        store(draftName, {message, key:requestId});
        let saved = false;
        try {
          await request(endpoint, {action:'transition', id:ticket.id, revision:ticket.revision,
            operation:action.code, key:requestId, message});
          store(draftName, null);
          saved = true;
        } catch (error) {
          notice('danger', error.name==='TimeoutError' || error instanceof TypeError
            ? 'Сервер не ответил. Повторите действие.' : error.message);
        } finally {
          saving = false;
          container.removeAttribute('aria-busy');
          controls.forEach(control => { control.disabled = false; });
        }
        if (saved) {
          notice('success', 'Тикет обновлён.');
          onSaved();
        } else {
          (input ?? choose).focus();
        }
      }

      choose.addEventListener('click', () => {
        if (!action.prompt) {
          void send();
          return;
        }
        const editor = element('form', 'ws-ticket-action-editor');
        const input = element('textarea', 'field-input');
        input.rows = 3;
        input.maxLength = 4000;
        input.required = !action.messageOptional;
        input.value = read(draftName).message ?? '';
        input.id = 'ws-ticket-action-message';
        const label = element('label', 'field-label', action.prompt);
        label.htmlFor = input.id;
        const controls = element('div', 'ws-ticket-actions');
        const cancel = actionButton('Отмена');
        const submit = actionButton(action.submitLabel, true);
        function updateSubmitLabel() {
          submit.textContent = !input.value.trim() && action.emptySubmitLabel
            ? action.emptySubmitLabel : action.submitLabel;
        }
        updateSubmitLabel();
        submit.type = 'submit';
        controls.append(cancel, submit);
        editor.append(label, input, controls);
        panel.replaceChildren(editor);
        input.addEventListener('input', () => {
          store(draftName, {message:input.value});
          updateSubmitLabel();
        });
        cancel.addEventListener('click', () => {
          store(draftName, null);
          editor.remove();
          choose.focus();
        });
        editor.addEventListener('submit', event => { event.preventDefault(); void send(input); });
        input.focus({preventScroll:true});
        editor.scrollIntoView({block:'nearest'});
      });
    }
  }

  if (adminActions) {
    bindActions(adminActions, {
      id:Number(adminActions.dataset.ticket), revision:Number(adminActions.dataset.revision),
      actions:JSON.parse(adminActions.dataset.actions)
    }, adminActions.dataset.account, () => location.reload());
  }

  function ticketStatus(ticket) {
    const status = element('span', 'ws-ticket-status', ticket.label);
    status.dataset.ticketStatus = ticket.status;
    paintStatus(status);
    return status;
  }

  if (!trigger || !dialog) return;
  const form = dialog.querySelector('[data-ticket-create]');
  const description = form.elements.description;
  const submit = form.querySelector('button[type="submit"]');
  const close = dialog.querySelector('[data-ticket-close]');
  const overview = dialog.querySelector('[data-ticket-overview]');
  const detailPanel = dialog.querySelector('[data-ticket-detail-panel]');
  const back = detailPanel.querySelector('[data-ticket-back]');
  const detail = dialog.querySelector('[data-ticket-detail]');
  const badges = [...trigger.querySelectorAll('.ws-ticket-count')];
  const picker = form.elements.attachments;
  const pick = form.querySelector('[data-ticket-file-pick]');
  const dropzone = form.querySelector('[data-ticket-dropzone]');
  const clearFiles = form.querySelector('[data-ticket-file-clear]');
  const fileNames = form.querySelector('[data-ticket-file-names]');
  const mine = dialog.querySelector('[data-ticket-mine]');
  const mineList = mine.querySelector('[data-ticket-mine-list]');
  const mineMessage = mine.querySelector('[data-ticket-mine-message]');
  const more = dialog.querySelector('[data-ticket-mine-more]');
  const base = window.DltkPaths.base;
  const key = 'dltk-ticket:'+base+':'+trigger.dataset.ticketAccount;
  const recentWindow = 1800000;
  const pageKeys = {
    '/vitrine':['table','tripView','catalog','id','tariffs','archive'],
    '/workspace':['section'],
    '/analytics':['date','report'],
    '/system/integrations':[],
    '/system/diagnostics':[]
  };
  const logKey = key+':history';
  const draftKey = key+':draft';
  let history = read(logKey);
  let draft = read(draftKey);
  let context = null;
  let busy = false;
  let attachments = [];
  let nextCursor = null;
  let listRequest = 0;
  let detailRequest = 0;
  let countRequest = 0;
  let currentDetail = null;
  let detailChanged = false;
  const fileIdentity = file => JSON.stringify([file.name,file.size,file.lastModified]);
  const imageExtensions = {'image/png':'png','image/jpeg':'jpg','image/webp':'webp'};

  function read(name) {
    try { return JSON.parse(sessionStorage.getItem(name)) || {}; }
    catch { return {}; }
  }

  function store(name, value) {
    try {
      if (value) sessionStorage.setItem(name, JSON.stringify(value));
      else sessionStorage.removeItem(name);
    } catch { /* The form remains available when session storage is disabled. */ }
  }

  function page() {
    const path = location.pathname.slice(base.length).replace(/\/$/, '');
    const keys = Object.hasOwn(pageKeys, path) ? pageKeys[path] : null;
    if (!keys) return null;
    const source = new URLSearchParams(location.search);
    const query = new URLSearchParams();
    for (const name of keys) {
      const value = source.get(name);
      if (value && /^[a-z0-9-]{1,41}$/.test(value)) query.set(name, value);
    }
    return path+(query.size ? '?'+query.toString() : '');
  }

  function appendRecent(list, field, value, limit) {
    if (value===null) return;
    const now = Date.now();
    const entries = (Array.isArray(history[list]) ? history[list] : [])
      .filter(entry => entry && Number.isFinite(entry.at) && now-entry.at>=0 && now-entry.at<=recentWindow);
    const last = entries.at(-1);
    if (last?.[field]===value && (field==='page' || now-last.at<1000)) last.at = now;
    else entries.push({[field]:value, at:now});
    history[list] = entries.slice(-limit);
    store(logKey, history);
  }

  function rememberPage() { appendRecent('pages','page',page(),8); }

  function relativeTimes(entries, field, now) {
    return (Array.isArray(entries) ? entries : [])
      .filter(entry => entry && now-entry.at>=0 && now-entry.at<=recentWindow)
      .map(entry => ({[field]:entry[field], ageSeconds:Math.floor((now-entry.at)/1000)}));
  }

  function snapshot() {
    rememberPage();
    const cell = document.querySelector('td[data-edit-cell].is-current-cell')
      ?? document.querySelector('td[data-edit-cell][aria-selected="true"]');
    const now = Date.now();
    return {
      page:page(), pages:relativeTimes(history.pages,'page',now),
      errors:relativeTimes(history.errors,'kind',now),
      row:Number(cell?.dataset.row) || null, column:cell?.dataset.column,
      width:innerWidth, height:innerHeight, theme:document.documentElement.dataset.colorPreset, at:now
    };
  }

  function requestKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2,'0')).join('');
  }

  function showPanel(panel) {
    for (const view of [overview, detailPanel]) view.hidden = view!==panel;
    dialog.scrollTop = 0;
  }

  function renderCounts(counts) {
    const labels = ['Тикеты'];
    for (const badge of badges) {
      const status = badge.dataset.ticketStatus;
      const count = counts[status];
      badge.hidden = !count;
      badge.textContent = count>99 ? '99+' : count || '';
      if (count) labels.push((status==='review' ? 'ждут подтверждения ' : 'нужен ответ ')+count);
    }
    trigger.setAttribute('aria-label', labels.join(', '));
  }

  async function refreshCounts() {
    const generation = ++countRequest;
    try {
      const result = await request(endpoint+'?summary=1');
      if (generation===countRequest) renderCounts(result.counts);
    } catch { /* The next visible refresh retries without interrupting work in the table. */ }
  }

  async function loadMine(before = null) {
    const generation = ++listRequest;
    const countGeneration = ++countRequest;
    mine.setAttribute('aria-busy', 'true');
    more.disabled = true;
    if (!mineList.children.length) mineMessage.textContent = 'Загрузка…';
    try {
      const query = before ? '?'+new URLSearchParams({before:before.id,pending:before.pending}) : '';
      const result = await request(endpoint+query);
      if (countGeneration===countRequest) renderCounts(result.counts);
      if (generation!==listRequest || !dialog.open || overview.hidden) return;
      const items = result.tickets.map(ticket => {
        const item = element('li');
        const button = element('button', 'btn btn-ghost ws-ticket-open-detail');
        button.type = 'button';
        button.dataset.ticketId = ticket.id;
        const header = element('span', 'ws-ticket-mine-header');
        header.append(element('strong', '', '№'+ticket.id), ticketStatus(ticket));
        button.append(header, element('span', 'ws-ticket-preview', ticket.preview));
        button.addEventListener('click', () => { if (!busy) void openDetail(ticket.id); });
        item.append(button);
        return item;
      });
      if (before) mineList.append(...items);
      else mineList.replaceChildren(...items);
      nextCursor = result.nextCursor;
      more.hidden = !nextCursor;
      mineMessage.textContent = mineList.children.length ? '' : 'Отправленных тикетов пока нет.';
    } catch (error) {
      if (generation!==listRequest || !dialog.open || overview.hidden) return;
      if (!mineList.children.length) mineMessage.textContent = 'Список пока недоступен.';
      notice('danger', error.name==='TimeoutError' ? 'Не удалось загрузить список тикетов.' : error.message);
    } finally {
      if (generation===listRequest) {
        mine.removeAttribute('aria-busy');
        more.disabled = false;
      }
    }
  }

  async function openDetail(id) {
    const generation = ++detailRequest;
    currentDetail = id;
    showPanel(detailPanel);
    back.focus();
    detail.replaceChildren(element('p', '', 'Загрузка…'));
    try {
      const ticket = await request(endpoint+'?ticket='+id);
      if (generation!==detailRequest || !dialog.open || detailPanel.hidden) return;
      const title = element('h3', '', 'Тикет №'+ticket.id);
      title.tabIndex = -1;
      detail.replaceChildren(title, ticketStatus(ticket));
      if (ticket.description) detail.append(element('p', 'ws-tickets-description', ticket.description));
      if (ticket.files.length) {
        const files = element('ul', 'ws-ticket-files');
        for (const file of ticket.files) {
          const item = element('li');
          const link = element('a', '', file.name);
          link.href = file.url;
          item.append(link);
          files.append(item);
        }
        detail.append(files);
      }
      if (ticket.events.length) {
        const events = element('ol', 'ws-ticket-events');
        for (const event of ticket.events) {
          const item = element('li');
          item.append(element('strong', '', event.label),
            element('div', 'ws-ticket-event-meta', event.author+' · '+event.time+' МСК'));
          if (event.message) item.append(element('p', 'ws-tickets-description', event.message));
          events.append(item);
        }
        detail.append(element('h4', '', 'История тикета'), events);
      }
      const actions = element('div');
      detail.append(actions);
      bindActions(actions, ticket, trigger.dataset.ticketAccount, () => {
        detailChanged = true;
        void refreshCounts();
        void openDetail(id);
      });
      if (document.activeElement===back) title.focus();
    } catch (error) {
      if (generation!==detailRequest || !dialog.open || detailPanel.hidden) return;
      detail.replaceChildren();
      const retry = actionButton('Повторить загрузку');
      retry.addEventListener('click', () => void openDetail(id));
      detail.append(retry);
      notice('danger', error.name==='TimeoutError' ? 'Не удалось открыть тикет.' : error.message);
    }
  }

  async function openList(restoreFocus = false) {
    const previous = currentDetail;
    currentDetail = null;
    ++detailRequest;
    showPanel(overview);
    const previousRow = restoreFocus && previous ? '[data-ticket-id="'+previous+'"]' : null;
    if (previousRow && !detailChanged) {
      const row = mineList.querySelector(previousRow);
      if (row) {
        row.focus();
        return;
      }
    }
    detailChanged = false;
    description.focus();
    await loadMine();
    if (previousRow && dialog.open && document.activeElement===description) {
      mineList.querySelector(previousRow)?.focus();
    }
  }

  function renderFiles() {
    const needsFiles = !attachments.length && draft.files?.length;
    fileNames.textContent = needsFiles ? 'Выберите файлы заново или уберите их.'
      : attachments.map(file => file.name).join(', ');
    fileNames.classList.toggle('is-attached', attachments.length>0);
    fileNames.hidden = !fileNames.textContent;
    clearFiles.hidden = !fileNames.textContent;
  }

  function retainDraft() {
    store(draftKey, draft.text || draft.files?.length ? draft : null);
  }

  function chooseFiles(incoming) {
    const next = new Map(attachments.map(file => [fileIdentity(file),file]));
    for (const file of incoming) next.set(fileIdentity(file),file);
    const chosen = Array.from(next.values());
    if (chosen.length>3 || chosen.reduce((sum,file) => sum+file.size,0)>1800000) {
      notice('danger', 'Прикрепите до трёх файлов общим размером до 1,8 МБ.');
      return;
    }
    if (chosen.some(file => !file.size || !/\.(?:png|jpe?g|webp|pdf|docx|xlsx|csv|txt)$/i.test(file.name))) {
      notice('danger', 'Выберите непустые файлы PNG, JPG, WebP, PDF, DOCX, XLSX, CSV или TXT.');
      return;
    }
    attachments = chosen;
    const files = attachments.map(fileIdentity);
    const sameFiles = JSON.stringify(files)===JSON.stringify(draft.files);
    draft = {text:description.value, context, files, key:sameFiles ? draft.key : undefined};
    retainDraft();
    renderFiles();
  }

  rememberPage();
  window.addEventListener('pageshow', rememberPage);
  window.addEventListener('popstate', rememberPage);
  window.addEventListener('vitrine:view-mounted', rememberPage);
  window.addEventListener('planex:notification-error', () => appendRecent('errors','kind','notice',5));
  window.addEventListener('error', () => appendRecent('errors','kind','script',5));
  window.addEventListener('unhandledrejection', () => appendRecent('errors','kind','promise',5));
  window.addEventListener('offline', () => appendRecent('errors','kind','offline',5));

  trigger.hidden = false;
  description.value = typeof draft.text==='string' ? draft.text : '';
  renderFiles();
  trigger.addEventListener('click', () => {
    context = draft.context ?? snapshot();
    dialog.showModal();
    void openList();
  });
  back.addEventListener('click', () => {
    if (!busy && !detail.querySelector('[aria-busy]')) void openList(true);
  });
  void refreshCounts();
  document.addEventListener('visibilitychange', () => { if (!document.hidden) void refreshCounts(); });
  window.setInterval(() => { if (!document.hidden) void refreshCounts(); }, 20000);
  close.addEventListener('click', () => {
    if (!busy && !detail.querySelector('[aria-busy]')) dialog.close();
  });
  dialog.addEventListener('cancel', event => { if (busy || detail.querySelector('[aria-busy]')) event.preventDefault(); });
  dialog.addEventListener('close', () => { trigger.focus({preventScroll:true}); });
  more.addEventListener('click', () => { if (nextCursor) void loadMine(nextCursor); });
  pick.addEventListener('click', () => picker.click());
  picker.addEventListener('change', () => {
    if (!busy && picker.files.length) chooseFiles(picker.files);
    picker.value = '';
  });
  document.addEventListener('paste', event => {
    if (!dialog.open || overview.hidden || busy) return;
    const images = Array.from(event.clipboardData?.files ?? []).filter(file => Object.hasOwn(imageExtensions,file.type));
    if (!images.length) return;
    event.preventDefault();
    chooseFiles(images.map((file, index) => new File([file],
      'Скриншот '+(attachments.length+index+1)+'.'+imageExtensions[file.type], {type:file.type})));
  });
  dropzone.addEventListener('dragover', event => {
    if (!event.dataTransfer?.types.includes('Files')) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = busy ? 'none' : 'copy';
    dropzone.classList.toggle('is-dragover', !busy);
  });
  dropzone.addEventListener('dragleave', event => {
    if (!dropzone.contains(event.relatedTarget)) dropzone.classList.remove('is-dragover');
  });
  dropzone.addEventListener('drop', event => {
    dropzone.classList.remove('is-dragover');
    const files = event.dataTransfer?.files;
    if (!files?.length) return;
    event.preventDefault();
    if (!busy) chooseFiles(files);
  });
  clearFiles.addEventListener('click', () => {
    attachments = [];
    draft = {text:description.value,context};
    retainDraft();
    renderFiles();
    pick.focus();
  });
  description.addEventListener('input', () => {
    draft = {text:description.value, context, files:draft.files};
    retainDraft();
  });
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const text = description.value.trim();
    if (!attachments.length && draft.files?.length) {
      notice('danger', 'Выберите файлы заново или уберите их.');
      pick.focus();
      return;
    }
    if (!text && !attachments.length) {
      notice('danger', 'Введите описание или прикрепите файл.');
      description.focus();
      return;
    }
    busy = true;
    submit.disabled = true;
    close.disabled = true;
    pick.disabled = true;
    clearFiles.disabled = true;
    description.readOnly = true;
    form.setAttribute('aria-busy', 'true');
    try {
      draft = {text:description.value, key:draft.key || requestKey(), context, files:draft.files};
      store(draftKey, draft);
      const age = Math.max(0, Math.floor((Date.now() - context.at) / 1000));
      const ticket = {action:'create', key:draft.key, description:text,
        context:{...context, captureAgeSeconds:age}};
      let payload = ticket;
      if (attachments.length) {
        payload = new FormData();
        payload.set('ticket', JSON.stringify({...ticket,fileCount:attachments.length}));
        for (const file of attachments) payload.append('attachments[]', file);
      }
      const result = await request(endpoint, payload);
      if (!Number.isSafeInteger(result.id) || result.id<1) throw new Error('Сервер не подтвердил отправку тикета.');
      draft = {};
      store(draftKey, null);
      attachments = [];
      form.reset();
      renderFiles();
      context = snapshot();
      notice('success', 'Тикет №'+result.id+' отправлен.');
      void openList();
    } catch (error) {
      notice('danger', error.name==='TimeoutError' || error instanceof TypeError
        ? 'Сервер не ответил. Повторите отправку.' : error.message);
      description.focus();
    } finally {
      busy = false;
      submit.disabled = false;
      close.disabled = false;
      pick.disabled = false;
      clearFiles.disabled = false;
      description.readOnly = false;
      form.removeAttribute('aria-busy');
    }
  });
})();
