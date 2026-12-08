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
  let editorInput = null;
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
    return Math.max(0, Math.min(3600000, Math.round(value * 10) / 10));
  }

  function queue(record) {
    if (pending.length === 72) {
      const routine = pending.findIndex(item => !(item.source === 'client_http' && item.failure && item.failure !== 'cancelled'));
      if (routine < 0 && !(record.source === 'client_http' && record.failure && record.failure !== 'cancelled')) return;
      pending.splice(Math.max(0, routine), 1);
    }
    pending.push(record);
  }

  function flush() {
    if (!pending.length || sending || performance.now() - lastFlush < 2000) return;
    lastFlush = performance.now();
    const records = pending.splice(0, 24);
    records[0] = {...records[0], device};
    sending = true;
    fetch(endpoint, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
      body: JSON.stringify(records)
    }).then(response => {
      if (response.status < 500) return;
      for (const record of records) if (record.source === 'client_http' && record.failure) queue(record);
    }, () => {
      for (const record of records) if (record.source === 'client_http' && record.failure) queue(record);
    }).finally(() => { sending = false; });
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
    for (const [field, bytes] of [['wire_kib', entry.transferSize], ['encoded_kib', entry.encodedBodySize],
      ['decoded_kib', entry.decodedBodySize]]) {
      if (Number.isFinite(bytes) && bytes > 0) record[field] = rounded(bytes / 1024);
    }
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

  function editorStarted(event) {
    if (event.target instanceof Element && event.target.closest('.vitrine-table')) {
      editorInput = event.timeStamp;
    }
  }

  window.addEventListener('keydown', editorStarted, {capture:true, passive:true});
  window.addEventListener('dblclick', editorStarted, {capture:true, passive:true});
  window.addEventListener('vitrine-editor-opened', () => {
    const started = editorInput;
    editorInput = null;
    if (started !== null && performance.now() - started <= 1000) {
      afterPaint(time => recordBrowser('open_editor', time - started));
    }
  });

  window.addEventListener('vitrine-document-revealed', async () => {
    if (!window.VitrineRows) return;
    const mark = performance.getEntriesByName('vitrine-tab-ready', 'mark').at(-1);
    if (mark) {
      const assets = performance.getEntriesByType('resource').filter(entry => {
        if (!['link', 'script', 'css'].includes(entry.initiatorType) || entry.responseEnd > mark.startTime) return false;
        const url = new URL(entry.name, location.href);
        return url.origin === location.origin && url.pathname.startsWith(base + '/assets/') && /\.(css|js)$/.test(url.pathname);
      });
      if (assets.length) recordBrowser('startup_assets',
        Math.max(...assets.map(entry => entry.responseEnd)) - Math.min(...assets.map(entry => entry.startTime)),
        {asset_kib: rounded(assets.reduce((total, entry) => total + entry.transferSize, 0) / 1024)});
    }
    try { await window.VitrineRows.ready(); }
    catch { return; }
    afterPaint(time => recordBrowser('grid_interactive', time));
  }, {once: true});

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
      recordBrowser('live_disconnect_start', 0);
    }
  });

  window.DltkPerformance = Object.freeze({
    reportPaint(response, started, renderStarted, current) {
      const correlation = response?.headers.get('Server-Timing')?.match(/\bdltk;desc="([a-f0-9]{24})\.[a-z_]+"/)?.[1];
      if (!correlation) return;
      afterPaint(time => {
        if (current()) queue({source: 'client_paint', id: correlation, ms: rounded(time - started),
          paint_after: rounded(time - renderStarted)});
      });
    },
    http(op, trigger) {
      const started = performance.now();
      let response, headersAt, finished = false;
      const record = failure => {
        if (finished) return;
        finished = true;
        const now = performance.now();
        const elapsed = now - started;
        if (!failure && elapsed < 500) return;
        const header = response?.headers.get('Server-Timing');
        const correlation = header?.match(/\bdltk;desc="([a-f0-9]{24})\.[a-z_]+"/)?.[1];
        const sample = {source: 'client_http', id: correlation || id(), op, trigger, ms: rounded(elapsed)};
        if (response?.status) sample.status = response.status;
        if (headersAt !== undefined) sample.body_read = rounded(now - headersAt);
        if (failure) sample.failure = failure;
        queue(sample);
      };
      return {
        headers(value) { response = value; headersAt = performance.now(); },
        complete(valid = true) { record(!response?.ok ? 'http' : valid ? null : 'invalid_response'); },
        failed(error) { record(error?.name === 'AbortError' ? 'cancelled' : response ? 'body' : 'network'); }
      };
    },
    visible(operation, started, trace) {
      if (operation !== 'live_apply') return;
      const correlation = typeof trace === 'string' && /^[a-f0-9]{24}$/.test(trace) ? trace : id();
      afterPaint(time => queue({source: 'browser', id: correlation, op: operation, ms: rounded(time - started)}));
    }
  });
  setInterval(flush, 30000);
  window.addEventListener('online', () => flush());
  document.addEventListener('visibilitychange', () => { if (document.hidden) flush(); });
  window.addEventListener('pagehide', flush);
})();
