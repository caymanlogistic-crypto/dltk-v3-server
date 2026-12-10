(() => {
  'use strict';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  if (!csrf || !window.PerformanceObserver || !window.crypto?.getRandomValues) return;
  const base = document.querySelector('meta[name="app-base-path"]')?.content || '';
  const endpoint = base + '/api/diagnostics/client';
  const pending = [];
  const supported = PerformanceObserver.supportedEntryTypes || [];
  const recentInteractions = new Set();
  let lastFlush = -2000;
  let editorAttempt = null;
  let liveSince = null;
  let disconnected = false;
  let sending = false;
  let navigationMeasured = false;
  const gridOpenings = new Set();
  const viewCodes = {'main':'trips', 'terminal-expenses':'terminal_expenses',
    'counterparty-settlements':'settlements'};
  const gridSelector = '#workspace .vitrine-table';

  function id() {
    const bytes = crypto.getRandomValues(new Uint8Array(12));
    return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
  }

  function rounded(value) {
    return Math.max(0, Math.min(180000, Math.round(value * 10) / 10));
  }

  function queue(record) {
    if (pending.length === 72) pending.shift();
    pending.push(record);
  }

  function flush(final = false) {
    if (!pending.length || (!final && (sending || performance.now() - lastFlush < 2000))) return;
    lastFlush = performance.now();
    const limit = pending.slice(0,24).some(record => record.opening_kind) ? 12 : 24;
    const records = pending.splice(0, limit);
    sending = true;
    fetch(endpoint, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
      body: JSON.stringify(records)
    }).catch(() => {}).finally(() => { sending = false; });
  }

  function observe(type, callback, options = {}) {
    if (!supported.includes(type)) return;
    try {
      new PerformanceObserver(entries => {
        for (const entry of entries.getEntries()) callback(entry);
      }).observe({type, buffered: true, ...options});
    } catch (error) {
      // Timing APIs can be unavailable in the user's browser.
    }
  }

  function resource(entry, visibleAfter = null) {
    const tag = entry.serverTiming?.find(item => item.name === 'dltk');
    const match = tag?.description.match(/^([a-f0-9]{24})\.[a-z_]+$/);
    if (!entry.responseEnd) return;
    if (!match) {
      // Only count missing timing on approved same-origin requests. No URL is sent.
      const watched = ['/api/vitrine/rows', '/api/vitrine/cell', '/api/vitrine/paste-check',
        '/api/workspace/manifest', '/api/workspace/column-filters', '/api/workspace/events'];
      if (typeof entry.responseStatus === 'number' && (entry.responseStatus === 0 || entry.responseStatus >= 500)) {
        const address = new URL(entry.name, location.href);
        if (address.origin === location.origin && watched.includes(address.pathname.slice(base.length))) {
          recordBrowser('request_incomplete', entry.duration, {outcome: entry.responseStatus ? 'error' : 'ok'});
        }
      }
      return;
    }
    const record = {
      source: 'resource', id: match[1], ms: rounded(entry.responseEnd - entry.startTime),
      ttfb: rounded(entry.responseStart - entry.requestStart),
      download: rounded(entry.responseEnd - entry.responseStart),
      wait: rounded(entry.requestStart - entry.startTime)
    };
    if (entry.transferSize > 0) record.wire_kib = rounded(entry.transferSize / 1024);
    if (entry.decodedBodySize > 0) record.decoded_kib = rounded(entry.decodedBodySize / 1024);
    if (visibleAfter !== null) {
      record.paint = rounded(visibleAfter - entry.startTime);
      record.paint_after = rounded(visibleAfter - entry.responseEnd);
    }
    queue(record);
  }

  function afterPaint(callback) {
    if (document.hidden) return;
    requestAnimationFrame(() => requestAnimationFrame(() => {
      if (!document.hidden) callback(performance.now());
    }));
  }

  function recordBrowser(operation, elapsed, stages = {}) {
    queue({source: 'browser', id: id(), op: operation, ms: rounded(elapsed), ...stages});
  }

  function startGridOpening(kind, started, view) {
    if (!Object.hasOwn(viewCodes, view)) return null;
    if (kind === 'grid_view_switch') {
      for (const opening of gridOpenings) {
        if (opening.kind === kind) opening.stop('aborted');
      }
    }
    let pending = true;
    let trace = null;
    let longestFrame = null;
    let timer;
    function finish(time, result, phases = {}) {
      if (!pending) return;
      pending = false;
      clearTimeout(timer);
      gridOpenings.delete(opening);
      const grid = result ? null : document.querySelector(gridSelector);
      queue({
        source:'browser', id:trace || id(), op:result ? 'grid_open_incomplete' : kind,
        ms:rounded(time-started), opening_kind:kind, grid_section:viewCodes[view],
        ...(result ? {opening_result:result} : {}),
        ...phases,
        ...(grid ? {open_row_count:grid.querySelectorAll('tr[data-vitrine-row]').length,
          open_cell_count:grid.querySelectorAll('tr[data-vitrine-row] > td[data-column]').length} : {}),
        ...(longestFrame?.operation ? {script_group:longestFrame.operation,
          browser_script:rounded(longestFrame.duration)} : {})
      });
    }
    const opening = {
      kind, started,
      link(tag) {
        if (pending && /^[a-f0-9]{24}\.[a-z_]+$/.test(tag ?? '')) trace = tag.split('.')[0];
      },
      frame(entry, group, scriptTime) {
        if (pending && entry.startTime >= started && scriptTime > (longestFrame?.duration ?? 0)) {
          longestFrame = {operation:group,duration:scriptTime};
        }
      },
      stop(result) { finish(performance.now(),result); },
      ready(phases, readyAt) {
        if (document.hidden) this.stop('hidden');
        else afterPaint(time => finish(time, null, {...phases, open_paint:rounded(time-readyAt),
          ...(phases.open_response === undefined ? {} : {open_after_response:rounded(time-started-phases.open_response)})}));
      }
    };
    timer = setTimeout(() => opening.stop('timeout'), Math.max(0, 30000-(performance.now()-started)));
    gridOpenings.add(opening);
    if (document.hidden) opening.stop('hidden');
    return opening;
  }

  function timingMark(name) {
    return performance.getEntriesByName(name,'mark').at(-1)?.startTime;
  }

  function elapsedStage(start, end) {
    return Number.isFinite(start) && Number.isFinite(end) && end >= start ? rounded(end-start) : undefined;
  }

  function tagFor(entry) {
    return entry.serverTiming?.find(item => item.name === 'dltk')?.description;
  }

  const navigationEntry = performance.getEntriesByType('navigation')[0];
  const navigationView = document.querySelector('meta#vitrine-trip-startup')?.dataset.view;
  const navigationOpening = navigationEntry && document.body.dataset.workspaceTable === 'vyvoz'
    ? startGridOpening(navigationEntry.type === 'reload' ? 'grid_reload' : 'grid_interactive',
      navigationEntry.startTime, navigationView === '' ? 'main' : navigationView) : null;

  observe('resource', entry => {
    if (entry.initiatorType === 'fetch' || entry.initiatorType === 'xmlhttprequest') resource(entry);
  });

  observe('event', entry => {
    if (!entry.interactionId || recentInteractions.has(entry.interactionId) || document.hidden) return;
    if (recentInteractions.size >= 128) recentInteractions.delete(recentInteractions.values().next().value);
    recentInteractions.add(entry.interactionId);
    recordBrowser('interaction', entry.duration, {
      input: rounded(entry.processingStart - entry.startTime),
      render: rounded(entry.duration - (entry.processingEnd - entry.startTime))
    });
  }, {durationThreshold: 40});

  const scriptOperations = {
    'vitrine-rows.js':'long_frame_rows',
    'vitrine-editor.js':'long_frame_editor',
    'vitrine-column-filters.js':'long_frame_filters',
    'workspace-live.js':'long_frame_live'
  };

  observe('long-animation-frame', entry => {
    if (entry.duration < 80 || document.hidden) return;
    const top = entry.scripts?.reduce((longest, script) => script.duration > (longest?.duration || 0) ? script : longest, null);
    let operation = 'long_frame';
    let group;
    if (top?.sourceURL) {
      try {
        const source = new URL(top.sourceURL, location.href);
        if (source.origin === location.origin && source.pathname.startsWith(base + '/assets/')) {
          const script = source.pathname.split('/').pop();
          operation = scriptOperations[script] || operation;
          group = {'long_frame_rows':'rows','long_frame_editor':'editor',
            'long_frame_filters':'filters','long_frame_live':'live'}[operation];
          if (['vitrine-tab-gate.js', 'vitrine-page-navigation.js', 'vitrine-view-switch.js'].includes(script)) {
            group = 'startup';
          }
        }
      } catch (error) {
        // Script attribution is optional and its source is never exported.
      }
    }
    if (group && top.duration > 0) {
      for (const opening of gridOpenings) opening.frame(entry,group,top.duration);
    }
    const stages = {};
    if (top) stages.browser_script = rounded(top.duration);
    if (entry.styleAndLayoutStart) stages.browser_layout = rounded(entry.startTime + entry.duration - entry.styleAndLayoutStart);
    recordBrowser(operation, entry.duration, stages);
  });

  function abandonEditor(attempt) {
    if (!editorAttempt || editorAttempt.opening !== attempt) return;
    clearTimeout(editorAttempt.timer);
    recordBrowser('editor_incomplete',performance.now()-editorAttempt.time);
    editorAttempt=null;
  }
  window.addEventListener('vitrine-editor-starting', ({detail:{opening}}) => {
    if (!opening) return;
    if (editorAttempt) abandonEditor(editorAttempt.opening);
    editorAttempt={opening,time:opening.startedAt,timer:setTimeout(()=>abandonEditor(opening),30000)};
  });
  window.addEventListener('vitrine-editor-opened', ({detail:{opening}}) => {
    if (!editorAttempt || editorAttempt.opening !== opening) return;
    const {time,timer}=editorAttempt;
    clearTimeout(timer);
    editorAttempt=null;
    afterPaint(visible => recordBrowser('open_editor',visible-time));
  });

  window.addEventListener('vitrine-tab-startup-failed', () => navigationOpening?.stop('failed'), {once:true});
  window.addEventListener('vitrine-document-revealed', async () => {
    try { await window.VitrineRows?.ready(); }
    catch { navigationOpening?.stop('failed'); return; }
    if (!navigationOpening) {
      if (document.body.dataset.workspaceTable !== 'vyvoz' || navigationView === undefined) {
        afterPaint(visible=>recordBrowser('grid_interactive',visible));
      }
      return;
    }
    const ready = performance.now();
    const response = navigationEntry.responseEnd || undefined;
    const acquired = timingMark('vitrine-tab-acquired');
    const session = timingMark('vitrine-session-checked');
    const assets = timingMark('vitrine-tab-ready');
    navigationOpening.link(tagFor(navigationEntry));
    navigationOpening.ready({
      open_response:elapsedStage(navigationEntry.startTime,response),
      open_tab:elapsedStage(response,acquired),
      open_session:elapsedStage(acquired,session),
      open_assets:elapsedStage(session,assets),
      open_rows:elapsedStage(assets,ready)
    },ready);
  },{once:true});

  window.addEventListener('vitrine-tab-ready', () => {
    const mark=performance.getEntriesByName('vitrine-tab-ready','mark').at(-1);
    if (!mark) return;
    const assets=performance.getEntriesByType('resource').filter(entry=>{
      if (!['link','script','css'].includes(entry.initiatorType) || entry.responseEnd>mark.startTime) return false;
      const url=new URL(entry.name,location.href);
      return url.origin===location.origin && url.pathname.startsWith(base+'/assets/') && /\.(css|js)$/.test(url.pathname);
    });
    if (assets.length) recordBrowser('startup_assets',
      Math.max(...assets.map(entry=>entry.responseEnd))-Math.min(...assets.map(entry=>entry.startTime)),
      {asset_kib:rounded(assets.reduce((total,entry)=>total+entry.transferSize,0)/1024)});
  },{once:true});

  function measureNavigation(time) {
    if (navigationMeasured) return;
    const entry = performance.getEntriesByType('navigation')[0];
    if (!entry?.responseEnd) return;
    navigationMeasured = true;
    resource(entry, time);
  }

  window.addEventListener('vitrine-rows-updated', () => afterPaint(measureNavigation), {once:true});
  if (document.readyState === 'complete') afterPaint(measureNavigation);
  else window.addEventListener('load', () => afterPaint(measureNavigation), {once:true});

  window.addEventListener('workspace:connection', ({detail}) => {
    if (detail?.state === 'online') {
      if (disconnected && liveSince !== null) recordBrowser('live_disconnect', performance.now() - liveSince);
      liveSince = performance.now();
      disconnected = false;
    } else if (liveSince !== null && !disconnected) {
      liveSince = performance.now();
      disconnected = true;
    }
  });

  window.DltkPerformance = Object.freeze({
    startGridOpening,
    readyGridSwitch(opening, started, viewStarted, ready, response, parsedAt) {
      if (!opening) return;
      const tag = response.headers.get('Server-Timing')?.match(/(?:^|,)\s*dltk;desc="([a-f0-9]{24}\.[a-z_]+)"/)?.[1];
      opening.link(tag);
      const timing = tag && performance.getEntriesByName(response.url, 'resource')
        .find(entry => tagFor(entry) === tag);
      const received = timing?.responseEnd || parsedAt;
      opening.ready({open_response:elapsedStage(started,received),
        open_prepare:elapsedStage(received,viewStarted), open_rows:elapsedStage(viewStarted,ready)},ready);
    },
    visible(operation, started, trace) {
      if (operation !== 'live_apply') return;
      const correlation = typeof trace === 'string' && /^[a-f0-9]{24}$/.test(trace) ? trace : id();
      afterPaint(time => queue({source: 'browser', id: correlation, op: operation, ms: rounded(time - started)}));
    }
  });
  setInterval(flush, 30000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) return;
    for (const opening of gridOpenings) opening.stop('hidden');
    flush();
  });
  window.addEventListener('pagehide', () => {
    if (editorAttempt) abandonEditor(editorAttempt.opening);
    for (const opening of gridOpenings) opening.stop('aborted');
    flush(true);
  });
})();
