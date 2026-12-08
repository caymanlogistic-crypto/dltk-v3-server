(() => {
  for (const column of document.querySelectorAll('col[data-report-column-width]')) {
    const width = Number(column.dataset.reportColumnWidth);
    if (Number.isInteger(width) && width > 0) column.style.setProperty('--analytics-column-width', width+'rem');
  }
  const button = document.querySelector('[data-live-open]');
  const dialog = document.querySelector('#diagnostics-live');
  if (!button || !dialog) return;

  const prefix = document.querySelector('meta[name="app-base-path"]')?.content ?? '';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
  const cpu = dialog.querySelector('[data-live-cpu]');
  const memory = dialog.querySelector('[data-live-memory]');
  const status = dialog.querySelector('[data-live-status]');
  const stamp = dialog.querySelector('[data-live-time]');
  const numbers = new Intl.NumberFormat('ru-RU', {maximumFractionDigits: 1});
  const clock = new Intl.DateTimeFormat('ru-RU', {timeZone:'Europe/Moscow', timeStyle:'medium'});
  let active = null;

  function setText(element, value) {
    if (element.textContent !== value) element.textContent = value;
  }

  function show(message, sample = null) {
    setText(status, message);
    setText(cpu, typeof sample?.cpu === 'number' ? 'Загрузка ' + numbers.format(sample.cpu) + ' %' : 'Нет замера');
    const ram = sample?.memory;
    setText(memory, ram ? [
      'Занято ' + numbers.format(ram.used) + ' из ' + numbers.format(ram.total) + ' МиБ (' + ram.percent + ' %)',
      'доступно ' + numbers.format(ram.available) + ' МиБ'
    ].join(', ') : 'Нет замера');
    setText(stamp, sample ? 'Замер в ' + clock.format(sample.sampledAt * 1000) + ' МСК' : 'Время замера неизвестно');
  }

  function closed(run) {
    return active !== run || !dialog.open;
  }

  function stop() {
    if (!active) return;
    clearTimeout(active.timer);
    active.controller.abort();
    active = null;
  }

  async function get(run, path, options = {}) {
    const controller = new AbortController();
    const abort = () => controller.abort();
    run.controller.signal.addEventListener('abort', abort, {once:true});
    const timeout = setTimeout(abort, 2500);
    try {
      const response = await fetch(prefix + '/api/diagnostics/live' + path,
        {...options, cache:'no-store', credentials:'same-origin', signal:controller.signal});
      if (response.status === 401 || response.status === 403) return {state:'denied'};
      if (!response.ok) return {state:'unavailable'};
      return await response.json();
    } finally {
      clearTimeout(timeout);
      run.controller.signal.removeEventListener('abort', abort);
    }
  }

  async function tick(run) {
    const started = performance.now();
    try {
      if (started >= run.renewAt) {
        const authorization = await get(run, '/authorize', {method:'POST', headers:{'X-CSRF-Token':csrf}});
        if (closed(run)) return;
        if (authorization.state === 'denied') {
          show('Доступ подтверждается только для суперадминистратора. Откройте окно заново.');
          return;
        }
        if (authorization.state === 'disabled') {
          show('Сбор отключён в настройках экземпляра.');
          return;
        }
        if (!authorization.grant) throw new Error('Сбор недоступен');
        run.grant = authorization.grant;
        run.renewAt = started + authorization.renewAfter * 1000;
      }

      const sample = await get(run, '', {headers:{'X-DLTK-Diagnostics-Grant':run.grant}});
      if (closed(run)) return;
      if (sample.state === 'denied') {
        show('Доступ закончился. Откройте окно заново.');
        return;
      }
      if (sample.state === 'fresh') {
        run.missing = 0;
        show('Свежий замер.', sample);
      } else if (sample.state === 'stale') {
        show('Последний замер устарел. Ждём новый.');
      } else if (sample.state === 'waiting' && ++run.missing < 4) {
        show('Ждём первый замер.');
      } else {
        show('Источник текущих показателей недоступен.');
      }
    } catch (error) {
      if (closed(run)) return;
      show('Источник текущих показателей недоступен.');
    }
    if (!closed(run)) run.timer = setTimeout(() => tick(run), Math.max(0, 1000 - (performance.now() - started)));
  }

  button.addEventListener('click', () => {
    if (dialog.open) return;
    show('Ждём первый замер.');
    dialog.showModal();
    const run = {controller:new AbortController(), renewAt:0, missing:0, timer:null};
    active = run;
    tick(run);
  });
  dialog.addEventListener('submit', stop);
  dialog.addEventListener('cancel', stop);
  dialog.addEventListener('close', () => {
    if (dialog.open) return;
    stop();
    button.focus({preventScroll:true});
  });
  window.addEventListener('pagehide', stop);
})();
