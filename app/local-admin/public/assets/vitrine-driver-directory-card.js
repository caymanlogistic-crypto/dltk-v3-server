'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const card = document.querySelector('[data-driver-directory-card], [data-client-directory-card]');
  if (!card) return;
  const isClient = card.hasAttribute('data-client-directory-card');
  const title = card.querySelector('.modal-title');
  const labels = isClient
    ? {view:'Клиент', add:'Добавить клиента', unavailable:'Карточка клиента недоступна.'}
    : {view:'Водитель', add:'Добавить водителя', unavailable:'Карточка водителя недоступна.'};
  const on = scope?.on ?? ((target, ...args) => target.addEventListener(...args));
  const request = scope?.request ?? window.fetch.bind(window);
  const form = card.querySelector('form');
  const fields = card.querySelector(isClient ? '[data-client-fields]' : '[data-driver-fields]');
  const inputs = Array.from(fields.querySelectorAll('input'));
  const closeButtons = [...card.querySelectorAll('[data-close]')];
  const save = card.querySelector('[type=submit]');
  const fill = card.querySelector('[data-client-fill]');
  const actions = card.querySelector('[data-card-actions]');
  const discardMessage = card.querySelector('[data-discard-message]');
  const discardActions = card.querySelector('[data-discard-actions]');
  const keepEditing = card.querySelector('[data-continue]');
  let current, returnFocus, lastFocus, calendars;
  let busy = false;

  let clientNotice;

  function clearNotice() {
    clientNotice?.close();
    clientNotice = null;
  }

  function notify(message, tone = 'danger') {
    clearNotice();
    const notice = window.PlanexNotifications.show({message, tone});
    if (isClient) clientNotice = notice;
  }

  function closeCard() {
    clearNotice();
    card.close();
  }

  async function send(row, body) {
    const url = new URL(card.dataset.url, location.href);
    if (row) url.searchParams.set('row', String(row));
    const headers = {Accept:'application/json'};
    if (body) {
      headers['Content-Type'] = 'application/json';
      headers['X-CSRF-Token'] = document.querySelector('meta[name=csrf-token]').content;
    }
    const response = await request(url, {method:body ? 'POST' : 'GET', headers, body:body && JSON.stringify(body)});
    const result = await response.json().catch(() => null);
    if (!response.ok || !result) {
      const error = result?.error;
      throw Object.assign(new Error(error?.message ?? result?.message ?? labels.unavailable), {field:error?.details?.field});
    }
    return result;
  }

  function changes() {
    return Object.fromEntries(inputs.filter(field => !field.disabled && field.value !== current.values[field.name])
      .map(field => [field.name, field.value]));
  }

  async function open(row, trigger, keyboard) {
    if (busy || card.open) return;
    busy = true;
    try {
      const state = await send(row);
      if (scope?.inactive) return;
      current = {...state, row};
      returnFocus = trigger;
      card.toggleAttribute('data-tab-focus', keyboard);
      title.textContent = row ? labels.view : labels.add;
      for (const field of inputs) {
        field.value = state.values[field.name] ?? '';
        field.readOnly = !state.canEdit;
        if (isClient && field.name === 'B') {
          field.disabled = !Object.hasOwn(state.values,'B');
          field.closest('label').hidden = field.disabled;
        }
      }
      if (!isClient && state.canEdit && !calendars) calendars = window.VitrineDriverFields.bind(card, fields);
      current.values = Object.fromEntries(inputs.map(field => [field.name, field.value]));
      for (const button of fields.querySelectorAll('.ui-date-toggle')) button.hidden = !state.canEdit;
      save.hidden = !state.canEdit;
      if (fill) fill.hidden = !state.canEdit;
      closeButtons[1].textContent = state.canEdit ? 'Отмена' : 'Закрыть';
      discardMessage.hidden = discardActions.hidden = true;
      actions.hidden = false;
      clearNotice();
      card.showModal();
      (state.canEdit ? inputs[0] : closeButtons[1]).focus();
    } catch (error) {
      if (!scope?.inactive) notify(error.message);
    } finally {
      busy = false;
    }
  }

  function resume() {
    discardMessage.hidden = discardActions.hidden = true;
    fields.inert = false;
    actions.hidden = false;
    (lastFocus?.isConnected ? lastFocus : inputs[0]).focus();
  }

  function askToClose() {
    if (busy) return;
    if (!discardActions.hidden) return resume();
    if (current.canEdit && Object.keys(changes()).length) {
      for (const calendar of calendars ?? []) calendar?.close();
      fields.inert = true;
      actions.hidden = true;
      discardMessage.hidden = discardActions.hidden = false;
      keepEditing.focus();
    } else closeCard();
  }

  function openCell(event) {
    const cell = event.target.closest('td[data-edit-cell]');
    const row = Number(cell?.dataset.row);
    if (!Number.isSafeInteger(row) || row <= 0 || card.open || !cell.closest('.vitrine-table')) return;
    if (isClient && (cell.dataset.column === 'C' || (cell.dataset.column === 'B' &&
      (!inputs.some(field => field.name === 'B') || cell.dataset.kind === 'client-managers')))) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    void open(row, cell, event.type === 'keydown');
  }

  const add = document.querySelector(isClient ? '[data-client-add]' : '[data-driver-add]');
  if (add) {
    on(add, 'click', event => open(0, add, event.detail === 0));
    on(document, 'pointerdown', () => add.removeAttribute('data-tab-focus'), true);
  }
  on(document, 'dblclick', openCell, true);
  on(document, 'keydown', event => {
    if (event.key === 'Tab' && !event.repeat) add?.setAttribute('data-tab-focus', '');
    if (['Enter','F2'].includes(event.key) && !event.repeat && event.target.matches('td[data-edit-cell]')) openCell(event);
  }, true);
  on(card, 'keydown', event => {
    if (['Tab','Escape'].includes(event.key)) card.setAttribute('data-tab-focus', '');
  }, true);
  on(card, 'pointerdown', () => card.removeAttribute('data-tab-focus'), true);
  on(fields, 'focusin', event => { lastFocus = event.target; });
  for (const button of closeButtons) on(button, 'click', askToClose);
  on(card, 'cancel', event => { event.preventDefault(); askToClose(); });
  on(keepEditing, 'click', resume);
  on(card.querySelector('[data-discard]'), 'click', closeCard);
  on(card, 'close', () => {
    card.removeAttribute('data-tab-focus');
    for (const calendar of calendars ?? []) calendar?.close();
    fields.inert = false;
    returnFocus?.focus({preventScroll:true});
  });

  if (fill) on(fill, 'click', async () => {
    if (busy || !current.canEdit) return;
    const clientFields = ['A','D','E'].map(name => form.elements.namedItem(name));
    const input = clientFields.map(field => field.value);
    busy = fill.disabled = save.disabled = true;
    clearNotice();
    try {
      const result = await send(current.row, {action:'dadata', inn:input[1]});
      if (scope?.inactive) return;
      if (clientFields.some((field,index) => field.value !== input[index])) {
        notify('Реквизиты изменились во время поиска. Нажмите «Заполнить» ещё раз.', 'info');
        return;
      }
      for (const [name,value] of Object.entries(result.values)) form.elements.namedItem(name).value = value;
      notify('Реквизиты подставлены.', 'success');
    } catch (error) {
      if (scope?.inactive) return;
      notify(error.message);
      if (error.field) form.elements.namedItem(error.field)?.focus();
    } finally {
      busy = fill.disabled = save.disabled = false;
      if (!scope?.inactive && document.activeElement === document.body) fill.focus();
    }
  });

  on(form, 'submit', async event => {
    event.preventDefault();
    if (busy || !current.canEdit || !discardActions.hidden) return;
    const values = changes();
    if (current.row && !Object.keys(values).length) return closeCard();
    busy = true;
    for (const control of [...closeButtons, save]) control.disabled = true;
    fields.inert = true;
    try {
      const result = await send(current.row, {values, revision:current.revision, documentRevision:current.documentRevision});
      closeCard();
      await window.VitrineRows.refreshManifest({keepViewport:true, rowIds:[result.id]});
      if (returnFocus !== add && !returnFocus?.isConnected) {
        const column = returnFocus?.dataset.column;
        document.querySelector('.vitrine-table td[data-row="' + result.id + '"][data-column="' + column + '"]:not([hidden])')
          ?.focus({preventScroll:true});
      }
      notify('Карточка сохранена.', 'success');
    } catch (error) {
      if (scope?.inactive) return;
      if (card.open) {
        notify(error.message);
        fields.inert = false;
        (inputs.find(field => field.name === error.field) ?? lastFocus ?? inputs[0]).focus();
      } else {
        notify('Карточка сохранена. Обновите таблицу.', 'info');
      }
    } finally {
      busy = false;
      fields.inert = false;
      for (const control of [...closeButtons, save]) control.disabled = false;
    }
  });
});
