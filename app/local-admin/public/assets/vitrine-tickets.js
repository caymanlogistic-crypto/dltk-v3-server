'use strict';
(() => {
  const trigger = document.querySelector('[data-ticket-open]');
  const updateForm = document.querySelector('[data-ticket-update]');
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

  if (updateForm) {
    const controls = Array.from(updateForm.querySelectorAll('button'));
    updateForm.addEventListener('submit', async event => {
      event.preventDefault();
      const button = event.submitter;
      if (!button || updateForm.hasAttribute('aria-busy')) return;
      updateForm.setAttribute('aria-busy', 'true');
      controls.forEach(control => { control.disabled = true; });
      try {
        await request(endpoint, {action:'update', id:Number(updateForm.dataset.ticket),
          expected:updateForm.dataset.status, status:button.value});
        location.reload();
      } catch (error) {
        notice('danger', error.name==='TimeoutError' ? 'Сервер не ответил. Повторите действие.' : error.message);
        updateForm.removeAttribute('aria-busy');
        controls.forEach(control => { control.disabled = false; });
        button.focus();
      }
    });
    controls.forEach(control => { control.disabled = false; });
  }

  if (!trigger || !dialog) return;
  const form = dialog.querySelector('[data-ticket-create]');
  const description = form.elements.description;
  const submit = form.querySelector('button[type="submit"]');
  const close = form.querySelector('[data-ticket-close]');
  const picker = form.elements.attachments;
  const pick = form.querySelector('[data-ticket-file-pick]');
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

  async function loadMine(before = null) {
    const generation = ++listRequest;
    mine.setAttribute('aria-busy', 'true');
    more.disabled = true;
    if (!mineList.children.length) mineMessage.textContent = 'Загрузка…';
    try {
      const result = await request(endpoint+(before ? '?before='+before : ''));
      if (generation!==listRequest || !dialog.open) return;
      const items = result.tickets.map(ticket => {
        const item = document.createElement('li');
        const header = document.createElement('div');
        const number = document.createElement('strong');
        const status = document.createElement('span');
        const preview = document.createElement('span');
        header.className = 'ws-ticket-mine-header';
        number.textContent = '№'+ticket.id;
        status.className = 'ws-ticket-status';
        status.dataset.ticketStatus = ticket.status;
        status.textContent = ticket.label;
        paintStatus(status);
        preview.textContent = ticket.preview;
        header.append(number, status);
        item.append(header, preview);
        return item;
      });
      if (before) mineList.append(...items);
      else mineList.replaceChildren(...items);
      nextCursor = result.nextCursor;
      more.hidden = !nextCursor;
      mineMessage.textContent = mineList.children.length ? '' : 'Отправленных тикетов пока нет.';
    } catch (error) {
      if (generation!==listRequest || !dialog.open) return;
      if (!mineList.children.length) mineMessage.textContent = 'Список пока недоступен.';
      notice('danger', error.name==='TimeoutError' ? 'Не удалось загрузить список тикетов.' : error.message);
    } finally {
      if (generation===listRequest) {
        mine.removeAttribute('aria-busy');
        more.disabled = false;
      }
    }
  }

  function renderFiles() {
    const needsFiles = !attachments.length && draft.files?.length;
    fileNames.textContent = needsFiles ? 'Выберите файлы заново или уберите их.'
      : attachments.map(file => file.name).join(', ');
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
    void loadMine();
  });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
  dialog.addEventListener('close', () => { trigger.focus({preventScroll:true}); });
  more.addEventListener('click', () => { if (nextCursor) void loadMine(nextCursor); });
  pick.addEventListener('click', () => picker.click());
  picker.addEventListener('change', () => {
    if (!busy && picker.files.length) chooseFiles(picker.files);
    picker.value = '';
  });
  description.addEventListener('paste', event => {
    if (busy) return;
    const images = Array.from(event.clipboardData?.files ?? []).filter(file => Object.hasOwn(imageExtensions,file.type));
    if (!images.length) return;
    event.preventDefault();
    chooseFiles(images.map((file, index) => new File([file],
      'Скриншот '+(attachments.length+index+1)+'.'+imageExtensions[file.type], {type:file.type})));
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
      void loadMine();
      description.focus({preventScroll:true});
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
