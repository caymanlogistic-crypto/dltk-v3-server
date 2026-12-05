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

  function deviceProfile() {
    const platform = navigator.userAgentData?.platform || navigator.userAgent || navigator.platform || '';
    const families = [['Android', /android/i], ['iOS', /ios|iphone|ipad|ipod/i],
      ['ChromeOS', /chrome\s?os|cros/i], ['Windows', /windows|^win32$/i],
      ['macOS', /macintosh|mac os|macos|^macintel$/i], ['Linux', /linux/i]];
    const os = families.find(([, match]) => match.test(platform))?.[0];
    const bucket = (value, limits) => Number.isFinite(value) && value > 0
      ? limits.find(limit => value <= limit) ?? limits.at(-1) : undefined;
    return {os, cores: bucket(navigator.hardwareConcurrency, [2, 4, 8, 16, 32]),
      memory: bucket(navigator.deviceMemory, [2, 4, 8, 16])};
  }

  const device = deviceProfile();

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
    const records = pending.splice(0, 24);
    records[0] = {...records[0], device};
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
    if (top?.sourceURL) {
      try {
        const source = new URL(top.sourceURL, location.href);
        if (source.origin === location.origin && source.pathname.startsWith(base + '/assets/')) {
          operation = scriptOperations[source.pathname.split('/').pop()] || operation;
        }
      } catch (error) {
        // Script attribution is optional and its source is never exported.
      }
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

  window.addEventListener('vitrine-document-revealed', async () => {
    try { await window.VitrineRows?.ready(); }
    catch { return; }
    afterPaint(visible=>recordBrowser('grid_interactive',visible));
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
    visible(operation, started, trace) {
      if (operation !== 'live_apply') return;
      const correlation = typeof trace === 'string' && /^[a-f0-9]{24}$/.test(trace) ? trace : id();
      afterPaint(time => queue({source: 'browser', id: correlation, op: operation, ms: rounded(time - started)}));
    }
  });
  setInterval(flush, 30000);
  document.addEventListener('visibilitychange', () => { if (document.hidden) flush(); });
  window.addEventListener('pagehide', () => {
    if (editorAttempt) abandonEditor(editorAttempt.opening);
    flush(true);
  });
})();
