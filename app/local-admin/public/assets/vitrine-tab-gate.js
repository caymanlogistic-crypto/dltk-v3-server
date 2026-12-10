(() => {
  'use strict';
  const workspace = document.querySelector('[data-vitrine-tab-workspace]');
  const assets = document.getElementById('vitrine-startup-scripts');
  const skip = document.querySelector('[data-vitrine-tab-skip]');
  const message = document.querySelector('[data-vitrine-tab-message]');
  const title = document.getElementById('vitrine-tab-message-title');
  const description = message.querySelector('[data-vitrine-tab-description]');
  const retry = message.querySelector('[data-vitrine-tab-retry]');
  const base = document.querySelector('meta[name="app-base-path"]').content;
  const key = document.querySelector('meta[name="vitrine-tab-key"]').content;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const channelName = 'dltk-vitrine-session:' + base;
  const handoffKey = 'dltk-vitrine-handoff:' + base;
  const handoffTimeout = 1500;
  const framed = window.parent !== window;
  const analyticsFrame = workspace.dataset?.vitrineTabEmbedded === 'analytics';
  const chrome = !framed && window.VitrinePageNavigation?.awaiting() ? document.documentElement : null;
  message.hidden = true;
  chrome?.setAttribute('data-vitrine-tab-checking','');
  let phase = 'waiting';
  let release = null;
  let reloadOnReturn = false;
  let sessionCheck = null;
  let sessionGeneration = 0;
  let retirementUrl = null;
  let resumingHandoff = false;
  let acquiring = null;

  function closeDiscardedDialogs() {
    // Discard the old dialogs without invoking their application close handlers.
    for (const dialog of document.querySelectorAll('dialog[open]')) dialog.remove();
    for (const popover of document.querySelectorAll('[popover]')) {
      if (typeof popover.hidePopover === 'function' && popover.matches(':popover-open')) popover.hidePopover();
    }
  }

  function lockMessage(heading, detail) {
    chrome?.removeAttribute('data-vitrine-tab-checking');
    workspace.hidden = workspace.inert = true;
    if (skip) skip.hidden = true;
    closeDiscardedDialogs();
    title.textContent = heading;
    description.textContent = detail;
    message.hidden = false;
    window.VitrinePageNavigation?.reveal();
  }

  function unavailable() {
    if (phase === 'left') return;
    phase = 'blocked';
    window.WorkspaceLive?.stop();
    lockMessage('Витрина недоступна', 'Не удалось получить доступ к рабочей вкладке. Для работы нужен браузер с поддержкой блокировки вкладок.');
  }

  function ownerValid() {
    try {
      return workspace.hasAttribute('data-vitrine-tab-embedded')
        && window.frameElement?.closest('dialog[data-vitrine-quick-catalog][open]')
        && window.parent.VitrineTabGate?.owns(key, csrf) === true;
    } catch {
      return false;
    }
  }

  function analyticsDialog() {
    try {
      return window.frameElement?.closest('dialog[data-vitrine-quick-catalog][data-analytics-margin-catalog][open]');
    } catch { return null; }
  }

  function active() {
    return (phase === 'starting' || phase === 'ready')
      && (analyticsFrame ? Boolean(analyticsDialog()) : !framed || ownerValid());
  }

  function rememberHandoff({activation}) {
    if (framed || (!resumingHandoff && (!release || !active()))) return;
    const from = activation?.from?.id;
    const to = activation?.entry?.id;
    if (!from || !to) return;
    try {
      window.sessionStorage.setItem(handoffKey, JSON.stringify([key, from, to, Date.now()]));
    } catch { /* The lock still governs access when session storage is disabled. */ }
  }

  function comesFromHandoff() {
    try {
      const saved = window.sessionStorage.getItem(handoffKey);
      if (!saved) return false;
      window.sessionStorage.removeItem(handoffKey);
      const [account, from, to, time] = JSON.parse(saved);
      const activation = window.navigation?.activation;
      const age = Date.now() - time;
      // The browser reports both entries only for a navigation inside this context.
      return account === key && Boolean(from && to) && from === activation?.from?.id
        && to === activation?.entry?.id && age >= 0 && age < handoffTimeout;
    } catch { return false; }
  }

  function checkSession() {
    if (!sessionCheck) {
      const generation = sessionGeneration;
      sessionCheck = fetch(base + '/api/vitrine/tab-session', {
        credentials: 'same-origin', cache: 'no-store', headers: {'X-CSRF-Token': csrf}
      }).then(response => response.status === 204 ? 'current'
        : [401, 403].includes(response.status) ? 'changed' : 'unavailable',
      () => 'unavailable').then(status => ({status, generation})).finally(() => { sessionCheck = null; });
    }
    return sessionCheck.then(({status, generation}) => generation !== sessionGeneration && active() ? checkSession() : status);
  }

  function retireDocument(issue, heading, detail) {
    if (phase === 'left' || phase === 'retiring') return;
    phase = 'retiring';
    window.WorkspaceLive?.stop();
    lockMessage(heading, detail);
    for (const element of document.body.children) {
      if (element !== message) element.hidden = element.inert = true;
    }
    const url = new URL(location.href);
    url.searchParams.set('tabIssue', issue);
    retirementUrl = url;
    // Keep ownership until pagehide retires the document and its pending work together.
    location.replace(retirementUrl);
  }

  function sessionChanged() {
    retireDocument('session-changed', 'Сеанс Витрины изменился', 'Нажмите «Повторить», чтобы открыть Витрину с текущим входом.');
  }

  function startupFailed() {
    window.dispatchEvent(new Event('vitrine-tab-startup-failed'));
    retireDocument('startup-failed', 'Не удалось загрузить Витрину', 'Нажмите «Повторить», чтобы загрузить страницу снова.');
  }

  async function recheckSession() {
    if (!active()) return;
    if (await checkSession() === 'changed' && active()) sessionChanged();
  }

  function loadAsset(resource) {
    return new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.async = false;
      script.onload = resolve;
      script.onerror = reject;
      script.src = resource.dataset.src;
      document.head.append(script);
    });
  }

  async function start() {
    performance.mark('vitrine-tab-acquired');
    phase = 'starting';
    if (!framed || analyticsFrame) {
      const session = await checkSession();
      if (!active()) return;
      if (session === 'changed') { sessionChanged(); return; }
      if (session !== 'current') {
        phase = 'blocked';
        lockMessage('Не удалось открыть Витрину', 'Нажмите «Повторить», чтобы загрузить страницу снова.');
        release?.();
        return;
      }
    }
    performance.mark('vitrine-session-checked');
    workspace.hidden = false;
    chrome?.removeAttribute('data-vitrine-tab-checking');
    await Promise.all([...assets.content.querySelectorAll('script[data-src]')].map(loadAsset));
    if (!active()) return;
    phase = 'ready';
    workspace.inert = false;
    if (skip) skip.hidden = false;
    performance.mark('vitrine-tab-ready');
    window.dispatchEvent(new Event('vitrine-tab-ready'));
    window.VitrinePageNavigation?.waitFor(window.VitrineRows?.ready());
    window.VitrinePageNavigation?.ready();
  }

  function announceSessionChange() {
    try {
      const channel = new BroadcastChannel(channelName);
      channel.postMessage(null);
      channel.close();
    } catch { /* The next focus still verifies the active session. */ }
  }

  window.VitrineTabGate = Object.freeze({
    active,
    owns: (account, token) => !framed && phase === 'ready' && account === key && token === csrf,
    usesParentLive: () => framed && !analyticsFrame && ownerValid(),
    announceSessionChange
  });
  retry.addEventListener('click', event => { event.preventDefault(); location.reload(); });
  for (const type of ['keydown', 'copy', 'cut', 'paste']) {
    window.addEventListener(type, event => {
      if (phase !== 'ready') event.stopImmediatePropagation();
    }, true);
  }
  window.addEventListener('pageswap', rememberHandoff);
  window.addEventListener('pagehide', () => {
    chrome?.removeAttribute('data-vitrine-tab-checking');
    reloadOnReturn = active() || phase === 'waiting' || phase === 'blocked';
    if (phase === 'blocked') message.hidden = true;
    phase = 'left';
    acquiring?.abort();
    workspace.inert = true;
    if (skip) skip.hidden = true;
    window.WorkspaceLive?.stop();
    release?.();
  });
  window.addEventListener('pageshow', event => {
    if (!event.persisted || (!reloadOnReturn && !retirementUrl)) return;
    workspace.hidden = true;
    closeDiscardedDialogs();
    if (retirementUrl) location.replace(retirementUrl);
    else {
      resumingHandoff = !analyticsFrame && comesFromHandoff();
      location.reload();
    }
  });

  if (!/^[0-9a-f]{64}$/.test(key) || !('inert' in workspace)) { unavailable(); return; }
  if (analyticsFrame && (!framed || !analyticsDialog())) { unavailable(); return; }
  if (framed && !analyticsFrame) {
    if (ownerValid()) void start().catch(startupFailed);
    else unavailable();
    return;
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) void recheckSession(); });
  window.addEventListener('focus', recheckSession);
  try {
    const channel = new BroadcastChannel(channelName);
    channel.addEventListener('message', () => {
      sessionGeneration++;
      void recheckSession();
    });
    window.addEventListener('pagehide', () => channel.close(), {once: true});
  } catch { /* The next focus still verifies the active session. */ }

  async function acquire() {
    if (!window.isSecureContext || typeof navigator.locks?.request !== 'function') return unavailable();
    const name = (analyticsFrame ? 'dltk-vitrine-margin-rules:' : 'dltk-vitrine:') + key;
    const lockGranted = held => {
      if (phase !== 'waiting') return;
      if (!held) {
        phase = 'blocked';
        if (analyticsFrame) {
          lockMessage('Редактор минимальной маржи уже открыт', 'Закройте окно редактора в другой вкладке и нажмите «Повторить».');
        } else {
          lockMessage('Витрина уже открыта в другой вкладке', 'Закройте рабочую вкладку и нажмите «Повторить».');
        }
        return;
      }
      const lifetime = new Promise(resolve => { release = resolve; });
      void start().catch(startupFailed);
      return lifetime;
    };
    if (!analyticsFrame && comesFromHandoff()) {
      const controller = new AbortController();
      acquiring = controller;
      const timeout = window.setTimeout(() => controller.abort(), handoffTimeout);
      try {
        return await navigator.locks.request(name, {mode:'exclusive', signal:controller.signal}, held => {
          window.clearTimeout(timeout);
          acquiring = null;
          return lockGranted(held);
        });
      } catch (error) {
        if (error.name !== 'AbortError' || !controller.signal.aborted) throw error;
      } finally {
        window.clearTimeout(timeout);
        acquiring = null;
      }
    }
    if (phase === 'waiting') await navigator.locks.request(name, {mode:'exclusive', ifAvailable:true}, lockGranted);
  }

  void acquire().catch(unavailable);
})();
