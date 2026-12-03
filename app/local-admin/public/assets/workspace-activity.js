(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  const clockMeta = document.querySelector('meta[name="workspace-activity-clock"]');
  const serverClock = Number(clockMeta?.content);
  if (!csrf || !serverClock) return;

  const base = document.querySelector('meta[name="app-base-path"]')?.content || '';
  const responseStart = performance.getEntriesByType('navigation')[0]?.responseStart || performance.now();
  const clockOffset = serverClock + performance.now() - responseStart - Date.now();
  const clock = () => Date.now() + clockOffset;
  const interval = 60000;
  const pending = new Map();
  const storageKey = window.top === window ? 'dltk-workspace-activity:' + base : null;
  const sessionKey = clockMeta.dataset.session;
  const legacyRoot = ['history','reports','catalogs'].includes(document.body.dataset.workspaceSection)
    ? document.getElementById('ws-content') : null;
  let readingUntil = 0, activeUntil = 0, sampleTimer = 0, sendTimer = 0;
  let openedTable = null, lastPointer = null, inFlight = false, stopped = false, lastTransfer = 0;

  function restorePending() {
    if (!storageKey) return;
    try {
      const state = JSON.parse(sessionStorage.getItem(storageKey));
      if (state?.session !== sessionKey) {
        sessionStorage.removeItem(storageKey);
        return;
      }
      if (Number.isFinite(state.lastTransfer)) lastTransfer = Math.max(lastTransfer,state.lastTransfer);
      for (const [minute, reading, active] of state.minutes.slice(-6)) {
        const row = pending.get(minute) || {reading: 0n,active: 0n};
        row.reading |= BigInt('0x'+reading);
        row.active |= BigInt('0x'+active);
        pending.set(minute,row);
      }
    } catch { /* Activity can still be counted in this document. */ }
  }

  function savePending() {
    if (!storageKey) return;
    try {
      sessionStorage.setItem(storageKey,JSON.stringify({
        session:sessionKey,lastTransfer,
        minutes:[...pending].slice(-6).map(([minute,{reading,active}])=>[minute,reading.toString(16),active.toString(16)]),
      }));
    } catch { /* Private browsing can disable session storage. */ }
  }

  function hasFocus() {
    return !stopped && document.visibilityState === 'visible' && document.hasFocus()
      && (!window.VitrineTabGate || window.VitrineTabGate.active());
  }

  function isVisible(table) {
    return table.checkVisibility?.({visibilityProperty:true}) ?? Boolean(table.getClientRects().length);
  }

  function visibleTable() {
    if (document.querySelector('dialog[open]')) return null;
    if (legacyRoot) {
      // Automatic refresh replaces table nodes without opening a different section.
      return [...legacyRoot.querySelectorAll('.ws-table')].some(isVisible) ? legacyRoot : null;
    }
    const table = document.querySelector('.vitrine-table, .vitrine-tariff-matrix');
    return table && isVisible(table) ? table : null;
  }

  function mark(now, active) {
    const second = Math.floor(now / 1000);
    const minute = second - second % 60;
    const mask = 1n << BigInt(second - minute);
    const row = pending.get(minute) || {reading: 0n, active: 0n};
    if (active) row.active |= mask;
    else row.reading |= mask;
    pending.set(minute, row);
    scheduleFlush(interval);
  }

  function sample() {
    sampleTimer = 0;
    if (!hasFocus()) return;

    const now = clock();
    const table = visibleTable();
    if (table && openedTable !== table) readingUntil = now + interval;
    if (table || !legacyRoot) openedTable = table;

    if (now < activeUntil) mark(now, true);
    else if (table && now < readingUntil) mark(now, false);

    if (now < activeUntil || (table && now < readingUntil)) {
      sampleTimer = window.setTimeout(sample, 1005 - now % 1000);
    }
  }

  function resume() {
    if (!sampleTimer) sample();
  }

  function pause() {
    window.clearTimeout(sampleTimer);
    sampleTimer = 0;
    activeUntil = 0;
    lastPointer = null;
  }

  function interaction(event) {
    if (!event.isTrusted || !hasFocus()) return;
    const now = clock();
    if (event.type === 'pointermove') {
      if (!lastPointer) {
        lastPointer = [event.clientX, event.clientY];
        return;
      }
      if (Math.abs(event.clientX - lastPointer[0]) + Math.abs(event.clientY - lastPointer[1]) < 8) return;
      lastPointer = [event.clientX, event.clientY];
    }
    activeUntil = now + 2000;
    readingUntil = now + interval;
    mark(now, true);
    resume();
  }

  function packet() {
    const now = Math.floor(clock() / 1000);
    const minutes = [];
    for (const [minute, row] of pending) {
      if (minute + 60 <= now - 5 * 60) {
        pending.delete(minute);
        continue;
      }
      const completed = Math.min(60, Math.max(0, now - minute));
      const allowed = (1n << BigInt(completed)) - 1n;
      const active = row.active & allowed;
      const reading = row.reading & allowed & ~active;
      if (reading || active) minutes.push({minute, reading, active});
    }
    return minutes.sort((a,b)=>a.minute-b.minute);
  }

  function scheduleFlush(delay) {
    if (!sendTimer && !inFlight && !stopped && pending.size) {
      sendTimer = window.setTimeout(flush,Math.max(delay,lastTransfer+interval-clock()));
    }
  }

  function flush() {
    window.clearTimeout(sendTimer);
    sendTimer = 0;
    if (inFlight) return;
    if (clock() < lastTransfer+interval) {
      scheduleFlush(10);
      return;
    }
    const batch = packet();
    if (!batch.length) {
      scheduleFlush(interval);
      return;
    }

    inFlight = true;
    lastTransfer = clock();
    fetch(base + '/api/workspace/activity-sample', {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
      body: JSON.stringify({minutes: batch.map(({minute, reading, active}) =>
        [minute, reading.toString(16), active.toString(16)])}),
    }).then(response => {
      if (response.status === 401 || response.status === 403) {
        stopped = true;
        pending.clear();
        pause();
      }
      if (!response.ok) return;
      for (const {minute, reading, active} of batch) {
        const row = pending.get(minute);
        if (!row) continue;
        row.reading &= ~(reading | active);
        row.active &= ~active;
        if (!row.reading && !row.active) pending.delete(minute);
      }
    }).catch(() => {
      // The endpoint merges repeated batches, so a failed delivery can be retried.
    }).finally(() => {
      inFlight = false;
      scheduleFlush(10);
    });
  }

  for (const type of ['pointerdown', 'pointermove', 'wheel', 'touchmove', 'keydown', 'input']) {
    window.addEventListener(type, interaction, {capture: true, passive: true});
  }
  window.addEventListener('focus', resume);
  window.addEventListener('blur', pause);
  window.addEventListener('vitrine:view-mounted', resume);
  window.addEventListener('pagehide', () => {
    stopped = true;
    pause();
    flush();
    savePending();
  });
  window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    stopped = false;
    restorePending();
    scheduleFlush(10);
    resume();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') resume();
    else pause();
  });

  const workspace = document.querySelector('[data-vitrine-tab-workspace]');
  if (legacyRoot) {
    new MutationObserver(resume).observe(legacyRoot, {childList:true,subtree:true});
  }
  restorePending();
  scheduleFlush(10);
  if (workspace?.hidden) {
    const observer = new MutationObserver(() => {
      if (workspace.hidden) return;
      observer.disconnect();
      resume();
    });
    observer.observe(workspace, {attributes: true, attributeFilter: ['hidden']});
  } else {
    resume();
  }
})();
