(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  const serverClock = Number(document.querySelector('meta[name="workspace-activity-clock"]')?.content);
  if (!csrf || !serverClock) return;

  const base = document.querySelector('meta[name="app-base-path"]')?.content || '';
  const responseStart = performance.getEntriesByType('navigation')[0]?.responseStart || performance.now();
  const clockOffset = serverClock + performance.now() - responseStart - Date.now();
  const clock = () => Date.now() + clockOffset;
  const interval = 60000;
  const pending = new Map();
  let readingUntil = 0, activeUntil = 0, sampleTimer = 0, sendTimer = 0;
  let openedTable = null, lastPointer = null, inFlight = false, stopped = false;

  function hasFocus() {
    return !stopped && document.visibilityState === 'visible' && document.hasFocus()
      && (!window.VitrineTabGate || window.VitrineTabGate.active());
  }

  function visibleTable() {
    if (document.querySelector('dialog[open]')) return null;
    const table = document.querySelector('.vitrine-table, .vitrine-tariff-matrix');
    return table?.getClientRects().length ? table : null;
  }

  function mark(now, active) {
    const second = Math.floor(now / 1000);
    const minute = second - second % 60;
    const mask = 1n << BigInt(second - minute);
    const row = pending.get(minute) || {reading: 0n, active: 0n};
    if (active) row.active |= mask;
    else row.reading |= mask;
    pending.set(minute, row);
    if (!sendTimer && !inFlight) sendTimer = window.setTimeout(flush, interval);
  }

  function sample() {
    sampleTimer = 0;
    if (!hasFocus()) return;

    const now = clock();
    const table = visibleTable();
    if (table && openedTable !== table) readingUntil = now + interval;
    openedTable = table;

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
    return minutes;
  }

  function flush() {
    window.clearTimeout(sendTimer);
    sendTimer = 0;
    if (inFlight && !stopped) return;
    const batch = packet();
    if (!batch.length) {
      if (pending.size && !stopped) sendTimer = window.setTimeout(flush, interval);
      return;
    }

    inFlight = true;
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
      if (pending.size && !stopped && !sendTimer) sendTimer = window.setTimeout(flush, interval);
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
  });
  window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    stopped = false;
    resume();
  });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') resume();
    else pause();
  });

  const workspace = document.querySelector('[data-vitrine-tab-workspace]');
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
