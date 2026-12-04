'use strict';
(() => {
  const trigger = document.querySelector('[data-ticket-open]');
  const updateForm = document.querySelector('[data-ticket-update]');
  const dialog = document.getElementById('vitrine-ticket-form');
  const endpoint = window.DltkPaths.path('/api/workspace/tickets');

  function notice(tone, message) {
    window.PlanexNotifications.show({tone, message});
  }

  async function send(payload) {
    const response = await fetch(endpoint, {
      method:'POST',
      credentials:'same-origin',
      headers:{
        'Content-Type':'application/json',
        'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content
      },
      body:JSON.stringify(payload),
      signal:AbortSignal.timeout(15000)
    });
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
        await send({action:'update', id:Number(updateForm.dataset.ticket),
          expected:updateForm.dataset.status, status:button.value});
        location.reload();
      } catch (error) {
        notice('danger', error.name==='TimeoutError' ? 'Сервер не ответил. Повторите действие.' : error.message);
        updateForm.removeAttribute('aria-busy');
        controls.forEach(control => { control.disabled = false; });
        button.focus();
      }
    });
  }

  if (!trigger || !dialog) return;
  const form = dialog.querySelector('[data-ticket-create]');
  const description = form.elements.description;
  const submit = form.querySelector('button[type="submit"]');
  const close = form.querySelector('[data-ticket-close]');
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
  trigger.addEventListener('click', () => {
    context = draft.context ?? snapshot();
    dialog.showModal();
  });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
  dialog.addEventListener('close', () => { trigger.focus({preventScroll:true}); });
  description.addEventListener('input', () => {
    draft = {text:description.value, context};
    store(draftKey, draft.text ? draft : null);
  });
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const text = description.value.trim();
    if (!text) {
      notice('danger', 'Введите описание тикета.');
      description.focus();
      return;
    }
    busy = true;
    submit.disabled = true;
    close.disabled = true;
    description.readOnly = true;
    form.setAttribute('aria-busy', 'true');
    try {
      draft = {text:description.value, key:draft.key || requestKey(), context};
      store(draftKey, draft);
      const age = Math.max(0, Math.floor((Date.now() - context.at) / 1000));
      const result = await send({action:'create', key:draft.key, description:text,
        context:{...context, captureAgeSeconds:age}});
      if (!Number.isSafeInteger(result.id) || result.id<1) throw new Error('Сервер не подтвердил отправку тикета.');
      draft = {};
      store(draftKey, null);
      form.reset();
      dialog.close();
      notice('success', 'Тикет №'+result.id+' отправлен.');
    } catch (error) {
      notice('danger', error.name==='TimeoutError' || error instanceof TypeError
        ? 'Сервер не ответил. Повторите отправку.' : error.message);
      description.focus();
    } finally {
      busy = false;
      submit.disabled = false;
      close.disabled = false;
      description.readOnly = false;
      form.removeAttribute('aria-busy');
    }
  });
})();
