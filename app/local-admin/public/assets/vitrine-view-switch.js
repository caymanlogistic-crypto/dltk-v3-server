'use strict';
(() => {
  const lifecycle = window.VitrineViewLifecycle;
  const viewLink = '[data-trip-view-link]';
  const fragments = 'application/vnd.dltk.trip-view+json';
  const metadata = 'meta[id^="vitrine-"],meta#workspace-preferences';
  const path = location.pathname;
  const ownsTab = () => !window.VitrineTabGate || window.VitrineTabGate.active();
  if (!ownsTab() || !lifecycle || document.body.dataset.workspaceTable !== 'vyvoz' || document.body.dataset.vitrineCatalog
      || !document.querySelector(viewLink)) return;
  const userId = Number(document.body.dataset.workspaceUser);
  const session = document.getElementById('workspace-view-session')?.content;

  let navigation, transition, commits = Promise.resolve();
  let index = 0, restoringIndex = null;
  let current = {index, href: location.href};
  history.replaceState({...history.state, vitrineViewIndex: index}, '', location.href);
  lifecycle.bindHistory(index);

  const info = message => window.PlanexNotifications.show({tone: 'info', message});
  const error = message => window.PlanexNotifications.show({tone: 'danger', message});
  const guards = () => window.VitrineGrid?.editing() || window.VitrineGrid?.rangeBusy() ||
    document.querySelector('dialog[open],#vitrine-column-filter-editor,[data-quick-order-saving],[data-vitrine-export]:disabled,[data-terminal-pickup-filter] input[aria-busy]') ||
    window.VitrineClipboardHistory?.busy?.() || lifecycle.busy;

  function withSearch(href, root) {
    const url = new URL(href);
    const field = root.querySelector('.vitrine-catalog-search input[type="search"]');
    if (field) {
      const query = field.value.trim();
      if (query) url.searchParams.set('q',query);
      else url.searchParams.delete('q');
    }
    return url;
  }

  function linkTarget(link) {
    if (history.state?.vitrineViewIndex === index) current.href = location.href;
    const target = window.VitrineGridScope.viewUrl(link.href,withSearch(current.href,document));
    link.href = target.href;
    return target;
  }

  function belongsToVitrine(url) {
    const table = url.searchParams.get('table');
    return url.origin === location.origin && url.pathname === path && (table === null || table === 'vyvoz')
      && !url.searchParams.has('catalog') && !url.searchParams.has('quickCatalog');
  }

  function capturePage() {
    const main = document.getElementById('workspace');
    const scroll = main.querySelector('.vitrine-table-scroll');
    const focused = document.activeElement;
    return {
      main, scroll, x:scroll?.scrollLeft, y:scroll?.scrollTop,
      href:history.state?.vitrineViewIndex === index ? withSearch(location.href,main).href : null,
      focus:main.contains(focused) ? focused : null,
      preset: document.documentElement.dataset.colorPreset,
      meta: [...document.head.querySelectorAll(metadata)],
    };
  }

  function parsePage(data, expected) {
    if (data?.version !== 1 || data.view !== expected
        || typeof data.head !== 'string' || typeof data.workspace !== 'string'
        || !Number.isSafeInteger(data.cursor)) return null;
    const parsed = new DOMParser().parseFromString(data.head+'<body>'+data.workspace+'</body>', 'text/html');
    const main = parsed.getElementById('workspace');
    if (!main?.querySelector('.vitrine-table') || !parsed.head.querySelector('#workspace-preferences')
        || main.querySelector(viewLink+'[aria-current="page"]')?.dataset.tripViewLink !== expected) return null;
    return {main, meta: [...parsed.head.querySelectorAll(metadata)], cursor:data.cursor};
  }

  function replacePage(page) {
    document.getElementById('workspace').replaceWith(page.main);
    for (const meta of document.head.querySelectorAll(metadata)) meta.remove();
    document.head.append(...page.meta);
    if (page.preset) window.VitrineTheme?.apply(page.preset);
  }

  function restorePage(page) {
    replacePage(page);
    if (page.scroll) {
      page.scroll.scrollLeft = page.x;
      page.scroll.scrollTop = page.y;
    }
    page.focus?.focus({preventScroll:true});
  }

  function restoreHistory(job) {
    if (job.destinationIndex === null || history.state?.vitrineViewIndex !== job.destinationIndex) return;
    if (job.destinationIndex === index) {
      history.replaceState(history.state, '', current.href);
      syncRestoredHistory();
      return;
    }
    restoringIndex = index;
    history.go(index - job.destinationIndex);
  }

  function syncRestoredHistory() {
    window.VitrineRows?.syncSearchHistory();
    current.href = location.href;
  }

  function ensureCurrent(job) {
    job.abort.signal.throwIfAborted();
    if (!ownsTab() || navigation !== job) throw new DOMException('Переход отменён.', 'AbortError');
  }

  async function untilCurrent(job, work) {
    const {signal} = job.abort;
    ensureCurrent(job);
    let cancel;
    const aborted = new Promise((resolve,reject) => {
      cancel = () => reject(signal.reason);
      signal.addEventListener('abort',cancel,{once:true});
    });
    try {
      const result = await Promise.race([work(),aborted]);
      ensureCurrent(job);
      return result;
    } finally {
      signal.removeEventListener('abort',cancel);
    }
  }

  async function commit(job, page) {
    ensureCurrent(job);
    if (guards()) throw Error('Завершите редактирование перед сменой вида.');
    const copy = window.VitrineClipboardHistory?.settled();
    if (copy) await untilCurrent(job,() => copy);
    if (!(await untilCurrent(job,() => lifecycle.prepareLeave()))) {
      restoreHistory(job);
      return;
    }
    window.VitrineClipboardMenu?.close();
    const targetIndex = job.destinationIndex ?? (history.state?.vitrineViewIndex ?? index) + 1;
    const apply = async () => {
      ensureCurrent(job);
      if (guards()) throw Error('Завершите редактирование перед сменой вида.');
      const previous = capturePage();
      const moveFocus = !job.fromHistory || previous.focus !== null;
      let stage;
      if (job.opening) job.viewStarted = performance.now();
      try {
        stage = lifecycle.stage(job.target, () => replacePage(page), () => restorePage(previous), targetIndex);
        const rows = window.VitrineRows;
        await untilCurrent(job,() => rows.ready());
        if ((window.WorkspaceLive?.cursor ?? 0) > page.cursor) {
          await untilCurrent(job,() => rows.refreshManifest({reloadRows:true, keepViewport:true}));
          await untilCurrent(job,() => rows.ready());
        }
        ensureCurrent(job);
        if (!job.fromHistory) {
          if (previous.href && previous.href !== location.href) history.replaceState(history.state,'',previous.href);
          history.pushState({vitrineViewIndex:targetIndex}, '', job.target);
        }
      } catch (failure) {
        if (ownsTab()) {
          stage?.rollback();
          window.VitrineRows?.refreshAfterViewRollback().catch(() => {});
        } else {
          stage?.discard();
        }
        throw failure;
      }
      index = targetIndex;
      current = {index, href:location.href};
      stage.commit();
      window.VitrineRows?.finishViewMount();
      window.dispatchEvent(new CustomEvent('vitrine:view-mounted'));
      if (moveFocus) page.main.querySelector(viewLink+'[aria-current="page"]')?.focus({preventScroll:true});
      if (job.opening) job.ready = performance.now();
    };

    // Preserve the last painted grid while the new virtual window restores its position.
    if (!document.startViewTransition) {
      await apply();
      return;
    }
    transition?.skipTransition();
    document.documentElement.classList.add('vitrine-view-switching');
    let nextTransition;
    try { nextTransition = document.startViewTransition(apply); }
    catch (failure) {
      document.documentElement.classList.remove('vitrine-view-switching');
      throw failure;
    }
    transition = nextTransition;
    nextTransition.ready.catch(() => {});
    nextTransition.finished.catch(() => {}).then(() => {
      if (transition === nextTransition) {
        transition = null;
        document.documentElement.classList.remove('vitrine-view-switching');
      }
    });
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      nextTransition.updateCallbackDone.then(() => nextTransition.skipTransition(), () => {});
    }
    await nextTransition.updateCallbackDone;
  }

  function queueCommit(job, page) {
    const work = commits.then(() => commit(job,page));
    commits = work.catch(() => {});
    return work;
  }

  function loadDocument(job) {
    ensureCurrent(job);
    if (guards()) throw Error('Завершите редактирование перед сменой вида.');
    if (job.fromHistory) location.reload();
    else location.assign(job.target.href);
  }

  async function navigate(target, expected, destinationIndex = null) {
    if (!ownsTab()) return;
    const fromHistory = destinationIndex !== null;
    navigation?.abort.abort();
    const job = {target,destinationIndex,fromHistory,abort:new AbortController()};
    navigation = job;

    if (guards()) {
      restoreHistory(job);
      info('Завершите редактирование перед сменой вида.');
      navigation = null;
      document.querySelector(viewLink)?.closest('nav')?.removeAttribute('aria-busy');
      return;
    }

    const nav = document.querySelector(viewLink)?.closest('nav');
    nav?.setAttribute('aria-busy', 'true');
    const opening = window.DltkPerformance?.startGridOpening?.('grid_view_switch',performance.now(),expected || 'main');
    job.opening = opening;
    let outcome = 'aborted';
    try {
      const requestUrl = new URL(target);
      requestUrl.searchParams.set('table','vyvoz');
      requestUrl.searchParams.set('tripView',expected || 'main');
      const height = document.querySelector('.vitrine-table-scroll')?.clientHeight;
      if (height > 0) requestUrl.searchParams.set('viewport',String(height));
      const response = await fetch(requestUrl, {
        credentials:'same-origin', cache:'no-store', signal:job.abort.signal,
        headers:{Accept:fragments},
      });
      ensureCurrent(job);
      if (response.redirected) {
        loadDocument(job);
        return;
      }
      if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/json')) {
        throw Error('Не удалось открыть выбранный вид. Повторите попытку.');
      }
      const data = await response.json();
      ensureCurrent(job);
      if (data?.version === 1 && (!session || data.session !== session || data.userId !== userId)) {
        loadDocument(job);
        return;
      }
      const parsed = opening ? performance.now() : undefined;
      const page = parsePage(data, expected);
      if (!page) throw Error('Не удалось открыть выбранный вид. Повторите попытку.');
      await queueCommit(job,page);
      if (opening && job.ready !== undefined) {
        outcome = null;
        window.DltkPerformance?.readyGridSwitch?.(opening,opening.started,job.viewStarted,job.ready,response,parsed);
      }
    } catch (failure) {
      if (ownsTab() && navigation === job && !job.abort.signal.aborted) {
        outcome = 'failed';
        restoreHistory(job);
        error(failure.message || 'Не удалось открыть выбранный вид. Повторите попытку.');
      }
    } finally {
      if (outcome) opening?.stop(outcome);
      if (navigation === job) {
        navigation = null;
        nav?.removeAttribute('aria-busy');
        document.querySelector(viewLink)?.closest('nav')?.removeAttribute('aria-busy');
      }
    }
  }

  function fromLink(event) {
    const link = event.target.closest?.(viewLink);
    if (!link || link.closest('#workspace') === null || !belongsToVitrine(new URL(link.href))) return;
    if (!ownsTab()) {
      if (event.type === 'click') event.preventDefault();
      return;
    }
    const target = linkTarget(link);
    if (event.type !== 'click' || event.defaultPrevented || event.button !== 0 || event.metaKey
        || event.ctrlKey || event.shiftKey || event.altKey || link.target || link.hasAttribute('download')
        || !belongsToVitrine(target)) return;
    event.preventDefault();
    if (!navigation && link.matches('[aria-current="page"]')) return;
    navigate(target, link.dataset.tripViewLink);
  }

  for (const type of ['pointerdown', 'contextmenu', 'click']) document.addEventListener(type, fromLink);
  window.addEventListener('popstate', event => {
    if (!ownsTab()) return;
    const targetIndex = event.state?.vitrineViewIndex;
    const restored = restoringIndex === index && targetIndex === index;
    restoringIndex = null;
    if (restored) {
      syncRestoredHistory();
      return;
    }
    const target = new URL(location.href);
    if (!Number.isInteger(targetIndex) || !belongsToVitrine(target)) return;
    const view = target.searchParams.get('tripView');
    navigate(target, view === 'main' || view === null ? '' : view, targetIndex);
  });
})();
