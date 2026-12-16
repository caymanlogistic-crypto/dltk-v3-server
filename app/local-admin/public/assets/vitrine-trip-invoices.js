'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target, ...args) => target.addEventListener(...args));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const dialogs = [...document.querySelectorAll('[data-trip-invoices-dialog]')];
  if (!dialogs.length) return;

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
  const wholeRubles = new Intl.NumberFormat('ru-RU', {maximumFractionDigits:0});
  const formatMoney = minor => {
    const fraction = Math.abs(minor % 100);
    return `${minor < 0 ? '-' : ''}${wholeRubles.format(Math.trunc(Math.abs(minor) / 100))}${fraction ? ',' + String(fraction).padStart(2, '0') : ''}`;
  };
  const rubles = minor => `${formatMoney(minor)}\u00a0₽`;
  const fieldValue = (side, field) => {
    if (field === 'number') return side.number ?? '';
    const minor = side[field + 'Minor'];
    return minor == null ? side[field + 'Text'] ?? '' : formatMoney(minor);
  };
  const notify = (message, tone = 'danger') => window.PlanexNotifications.show({tone, message});
  let active = null;

  function readAmount(value) {
    const raw = value.trim();
    if (!raw) return null;
    const parts = raw.match(/^([+-]?)([0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,]([0-9]{1,2}))?$/u);
    if (!parts) return undefined;
    const digits = parts[2].replace(/\s/gu, '');
    if (digits.length > 12) return undefined;
    const amount = Number(digits) * 100 + Number((parts[3] ?? '').padEnd(2, '0'));
    return parts[1] === '-' && amount ? -amount : amount;
  }

  async function post(body, signal) {
    const url = window.VitrineGridScope.url('/api/vitrine/cell', {rowFilters:body.action === 'readTripInvoices', search:null});
    const response = await fetch(url, {
      method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify(body), signal
    });
    const data = await response.json();
    if (!response.ok || data.error) {
      const error = new Error(data.error?.message ?? 'Не удалось обработать счёт.');
      error.status = response.status;
      throw error;
    }
    return data;
  }

  function fields(party) {
    const agreedIdle = party.querySelector('[data-trip-invoice-agreed-idle]');
    return {
      number:party.querySelector('[data-trip-invoice-number]'),
      amount:party.querySelector('[data-trip-invoice-amount]'),
      ...(agreedIdle ? {agreedIdle} : {})
    };
  }

  function difference(party, side) {
    const output = party.querySelector('[data-trip-invoice-difference]');
    output.hidden = !side.canViewAmount || !side.canViewExpected;
    if (output.hidden) return;
    delete output.dataset.tone;
    const actual = readAmount(fields(party).amount.value);
    if (side.expectedMinor == null) {
      output.textContent = 'Расчётной суммы пока нет';
    } else if (actual == null) {
      output.textContent = 'Укажите сумму счёта';
    } else {
      const delta = actual - side.expectedMinor;
      output.dataset.tone = delta ? 'warning' : 'success';
      output.textContent = delta === 0 ? 'Совпало с расчётом'
        : `${delta > 0 ? 'Выше' : 'Ниже'} расчёта на ${rubles(Math.abs(delta))}`;
    }
  }

  function changes(context) {
    const payload = {};
    for (const [name, party] of context.parties) {
      const side = context.data.sides[name] ?? {};
      for (const [field, input] of Object.entries(fields(party))) {
        if (input.readOnly || input.parentElement.hidden) continue;
        const value = input.value.trim();
        const storedText = side[field + 'Text'];
        const changed = field === 'number' ? (value || null) !== (side.number ?? null)
          : storedText != null ? value !== storedText.trim() : readAmount(value) !== (side[field + 'Minor'] ?? null);
        if (changed) (payload[name] ??= {})[field] = value || null;
      }
    }
    return payload;
  }

  function render(context, drafts = {}) {
    let visible = false;
    let editable = false;
    for (const [name, party] of context.parties) {
      const side = context.data.sides[name] ?? {};
      party.hidden = !side.canViewNumber && !side.canViewAmount && !side.canViewExpected;
      visible ||= !party.hidden;
      for (const [field, input] of Object.entries(fields(party))) {
        const suffix = field[0].toUpperCase() + field.slice(1);
        input.parentElement.hidden = !side[`canView${suffix}`];
        input.readOnly = !side[`canEdit${suffix}`];
        input.value = !input.readOnly && Object.hasOwn(drafts[name] ?? {}, field)
          ? drafts[name][field] ?? '' : fieldValue(side, field);
        editable ||= !input.parentElement.hidden && !input.readOnly;
      }
      party.querySelector('[data-trip-invoice-expected]').hidden = !side.canViewExpected;
      party.querySelector('[data-trip-invoice-expected-amount]').textContent = side.expectedMinor == null
        ? '—' : rubles(side.expectedMinor);
      difference(party, side);
    }
    context.status.hidden = visible;
    context.status.textContent = visible ? '' : 'Счета недоступны для просмотра.';
    context.billing.replaceChildren(...(context.data.billingLinks ?? []).map(item => {
      const link = document.createElement('a');
      link.className = 'vitrine-tariff-back analytics-tab';
      link.href = item.url;
      link.textContent = item.label;
      link.addEventListener('click', event => {
        if (!Object.keys(changes(context)).length) return;
        event.preventDefault();
        notify('Сначала сохраните введённые данные.', 'warning');
        context.save.focus();
      });
      return link;
    }));
    context.billing.hidden = !context.billing.childElementCount;
    context.save.hidden = !editable;
    context.save.disabled = !Object.keys(changes(context)).length;
    context.close.textContent = editable ? 'Отмена' : 'Закрыть';
  }

  function stillActive(context) {
    return active === context && context.dialog.open && !scope?.inactive;
  }

  async function open(cell) {
    const group = cell.dataset.tripInvoiceGroup;
    const row = Number(cell.dataset.row);
    const dialog = dialogs.find(node => node.dataset.tripInvoicesDialog === group);
    const button = cell.querySelector('[data-trip-invoice-open]');
    if (!dialog || !Number.isSafeInteger(row) || row < 1 || active || !button) return;
    if (window.VitrineGrid?.editing()) {
      notify('Сначала сохраните правку в таблице или нажмите «Отмена».', 'warning');
      return;
    }
    const context = {
      dialog, group, row, cell, button, controller:new AbortController(),
      parties:[...dialog.querySelectorAll('[data-trip-invoice-party]')].map(party => [party.dataset.tripInvoiceParty, party]),
      status:dialog.querySelector('[data-trip-invoices-status]'),
      billing:dialog.querySelector('[data-trip-invoices-billing]'),
      save:dialog.querySelector('[data-trip-invoices-save]'), close:dialog.querySelector('[data-trip-invoices-close]'), busy:false
    };
    active = context;
    context.status.hidden = false;
    context.status.textContent = 'Загрузка…';
    context.billing.hidden = true;
    context.save.hidden = true;
    context.save.disabled = true;
    context.close.textContent = 'Закрыть';
    for (const [, party] of context.parties) party.hidden = true;
    context.button.setAttribute('aria-expanded', 'true');
    dialog.showModal();
    try {
      context.data = await post({action:'readTripInvoices', row, group}, context.controller.signal);
      if (!stillActive(context)) return;
      render(context);
      if (document.activeElement === context.close) {
        const first = dialog.querySelector('[data-trip-invoice-party]:not([hidden]) label:not([hidden]) input:not([readonly])');
        (first ?? context.close).focus({preventScroll:true});
      }
    } catch (error) {
      if (!stillActive(context)) return;
      context.status.textContent = error.message;
      notify(error.message);
    }
  }

  function busy(context, saving) {
    context.busy = saving;
    context.close.disabled = saving;
    context.save.disabled = saving || !Object.keys(changes(context)).length;
    for (const [, party] of context.parties) {
      for (const input of Object.values(fields(party))) input.disabled = saving;
    }
  }

  async function save(context) {
    const sides = changes(context);
    if (!Object.keys(sides).length) return;
    for (const [name, party] of context.parties) {
      for (const [field, input] of Object.entries(fields(party))) {
        if (field === 'number' || sides[name]?.[field] == null) continue;
        const value = readAmount(input.value);
        if (value === undefined || (field === 'agreedIdle' && value < 0)) {
          notify(field === 'agreedIdle' ? 'Укажите неотрицательную сумму простоя с точностью до копеек.'
            : 'Введите сумму счёта в рублях. Допускается до 12 цифр и двух знаков после запятой.', 'warning');
          input.focus();
          return;
        }
      }
    }
    const body = {action:'saveTripInvoices', row:context.row, group:context.group, version:context.data.version, sides};
    const signature = JSON.stringify(body);
    if (context.retry?.signature !== signature) context.retry = {signature, id:crypto.randomUUID()};
    body.requestId = context.retry.id;
    const returnFocus = document.activeElement;
    busy(context, true);
    const sending = post(body, context.controller.signal);
    window.VitrineRows?.trackRowWrite(body.requestId, sending.then(() => true, () => false));
    try {
      const result = await sending;
      if (!stillActive(context)) return;
      for (const patch of result.changedCells ?? []) window.VitrineRows?.patch(patch);
      window.VitrineRows?.patchInvoiceResults(result.derivedCells);
      window.VitrineRows?.patchInvoiceComparison(context.row,context.group,result.comparison,result.rowVersion);
      context.dialog.close();
      if (result.changed) {
        notify('Счета сохранены.', 'success');
        window.VitrineClipboardHistory?.refreshAfterWrite();
      }
    } catch (error) {
      if (!stillActive(context)) return;
      notify(error.message);
      if (error.status === 409) {
        try {
          context.data = await post({action:'readTripInvoices', row:context.row, group:context.group}, context.controller.signal);
          if (stillActive(context)) render(context, sides);
        } catch (readError) {
          if (stillActive(context)) notify(readError.message);
        }
      }
      if (stillActive(context)) {
        busy(context, false);
        (returnFocus?.isConnected && !returnFocus.disabled ? returnFocus : context.close).focus({preventScroll:true});
      }
    }
  }

  for (const dialog of dialogs) {
    for (const input of dialog.querySelectorAll('[data-trip-invoice-amount]')) {
      window.VitrineCompactInput.decimalMoney.bind(input, {allowSign:true});
    }
    for (const input of dialog.querySelectorAll('[data-trip-invoice-agreed-idle]')) {
      window.VitrineCompactInput.decimalMoney.bind(input, {allowSign:false});
    }
    on(dialog, 'input', event => {
      if (!active?.data || active.dialog !== dialog) return;
      const party = event.target.closest('[data-trip-invoice-party]');
      if (!party) return;
      difference(party, active.data.sides[party.dataset.tripInvoiceParty] ?? {});
      active.save.disabled = !Object.keys(changes(active)).length;
    });
    on(dialog.querySelector('form'), 'submit', event => {
      event.preventDefault();
      if (active?.data && active.dialog === dialog && !active.busy) save(active);
    });
    on(dialog.querySelector('[data-trip-invoices-close]'), 'click', () => dialog.close());
    on(dialog, 'cancel', event => { if (active?.busy) event.preventDefault(); });
    on(dialog, 'close', () => {
      if (active?.dialog !== dialog) return;
      const context = active;
      active = null;
      if (context.data) busy(context, false);
      context.controller.abort();
      context.button.setAttribute('aria-expanded', 'false');
      if (context.cell.isConnected && !context.cell.hidden) context.cell.focus({preventScroll:true});
    });
  }
  on(document, 'click', event => {
    const button = event.target.closest('[data-trip-invoice-open]');
    if (!button) return;
    event.preventDefault();
    open(button.closest('td'));
  });
  window.VitrineTripInvoices = {open};
}, ['VitrineTripInvoices']);
