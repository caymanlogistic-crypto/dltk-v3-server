(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  'use strict';
  const grid = document.querySelector('[data-trip-billing]');
  if (!grid) return;
  const filter = document.querySelector('[data-trip-billing-filter]');
  const filteredClient = Number(grid.dataset.client);
  let client = filteredClient;
  const actor = Number(grid.dataset.actor);
  const billingGroup = grid.dataset.billingGroup || null;
  const endpoint = (document.querySelector('meta[name="app-base-path"]')?.content || '') + '/api/workspace/trip-client-billing';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  const dialog = document.querySelector('#trip-client-billing-dialog');
  dialog.style.setProperty('--vitrine-editor-left','0px');
  dialog.style.setProperty('--vitrine-editor-top','0px');
  const title = dialog.querySelector('h2');
  const form = dialog.querySelector('form');
  const stage = dialog.querySelector('[data-billing-stage]');
  const activity = dialog.querySelector('[data-billing-progress]');
  const activityLabel = activity.querySelector('[data-billing-operation]');
  const meter = activity.querySelector('progress');
  const elapsed = activity.querySelector('[data-billing-elapsed]');
  const lines = dialog.querySelector('[data-billing-lines]');
  const requisites = dialog.querySelector('[data-billing-requisites]');
  const dateField = dialog.querySelector('[data-billing-invoice-date]');
  const dateInput = dateField.querySelector('input');
  window.VitrineCompactInput.documentDate.bind(dateInput);
  const dateCalendar = window.VitrineCalendar.attach(dialog,dateInput,{kind:'date',fullYear:true,required:true});
  const formatDate = date => date.split('-').reverse().join('.');
  dateInput.addEventListener('input',()=>dateInput.removeAttribute('aria-invalid'));
  const total = dialog.querySelector('[data-billing-totals]');
  const back = dialog.querySelector('[data-billing-back]');
  const close = dialog.querySelector('[data-billing-close]');
  const primary = dialog.querySelector('[data-billing-primary]');
  const rollback = dialog.querySelector('[data-billing-rollback]');
  const resultActions = dialog.querySelector('[data-billing-result-actions]');
  const diadocPdf = dialog.querySelector('[data-billing-diadoc-pdf]');
  const prepare = filter.querySelector('[data-trip-billing-prepare]');
  const table = grid.querySelector('table');
  let checks = [...grid.querySelectorAll('[data-billing-select]')];
  const vatOptions = JSON.parse(document.querySelector('#trip-billing-vat-options').textContent);
  const storageKey = id => 'vitrine-billing:' + actor + ':' + id + (billingGroup ? ':' + billingGroup : '');
  const activeQueueKey = storageKey('queue-client');
  let state = null;
  let source = null;
  let editing = false;
  let confirming = false;
  let confirmingRollback = false;
  let contractChoice = null;
  let busy = false;
  let refreshRequired = false;
  let scheduleFilteredSearch;
  let searchPending = false;
  let resume = {};
  let chosen = new Set();
  const edits = new Map();
  const notices = (message, tone = 'danger') => window.PlanexNotifications.show({message, tone});

  dateInput.addEventListener('keydown',event=>{
    if (event.key !== 'Enter') return;
    event.preventDefault();
    primary.focus();
  });

  const rowClient = node => Number(node?.closest('[data-billing-client]')?.dataset.billingClient);
  const makeRequestId = () => crypto.randomUUID();

  function syncGroupWidths() {
    const span = table.querySelectorAll('thead th:not([hidden])').length;
    for (const cell of table.querySelectorAll('tbody td[colspan]')) cell.colSpan = span;
  }
  window.addEventListener('vitrine-columns-updated',syncGroupWidths);
  scope?.cleanup(() => window.removeEventListener('vitrine-columns-updated',syncGroupWidths));
  syncGroupWidths();

  function refreshChecks() {
    for (const check of checks) {
      const currentClient = rowClient(check) === client;
      check.checked = currentClient && chosen.has(Number(check.value));
      check.disabled = busy || (chosen.size > 0 && !currentClient);
    }
  }

  function switchClient(id) {
    client = id;
    resume = {};
    try {
      resume = JSON.parse(sessionStorage.getItem(storageKey(id))) || {};
    } catch {}
    const available = new Set(checks.filter(check=>rowClient(check) === id).map(check=>Number(check.value)));
    chosen = new Set((resume.trips || []).map(Number).filter(recordId=>available.has(recordId)));
    refreshChecks();
  }

  let rememberedClient = 0;
  try { rememberedClient = Number(sessionStorage.getItem(activeQueueKey)); } catch {}
  const draftClient = Number(grid.dataset.draftClient);
  switchClient(draftClient || filteredClient || rememberedClient);

  function remember() {
    resume.trips = [...chosen];
    if (client) {
      try {
        sessionStorage.setItem(storageKey(client), JSON.stringify(resume));
        if (!filteredClient) sessionStorage.setItem(activeQueueKey, String(client));
      } catch {}
    }
    refreshChecks();
    if (prepare) prepare.disabled = busy || searchPending || chosen.size === 0;
  }

  function label(text, value) {
    const element = document.createElement('div');
    const caption = document.createElement('span');
    caption.className = 'field-label';
    caption.textContent = text;
    const content = document.createElement('strong');
    content.textContent = value || '—';
    element.append(caption, content);
    return element;
  }

  function setPageDraft(id) {
    const url = new URL(location.href);
    if (id) {
      url.searchParams.set('bill', id);
      if (client !== filteredClient) url.searchParams.set('billClient', client);
      else url.searchParams.delete('billClient');
    } else {
      url.searchParams.delete('bill');
      url.searchParams.delete('billClient');
    }
    history.replaceState(history.state, '', url);
  }

  async function request(values = null, id = null) {
    const query = new URLSearchParams({client, id});
    const options = values ? {
      method: 'POST',
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
      body: JSON.stringify({client, ...values})
    } : {};
    const response = await fetch(values ? endpoint : endpoint + '?' + query, options);
    const data = await response.json();
    if (!response.ok) {
      const error = new Error(data.error?.message || 'Не удалось обработать счёт.');
      error.code = data.error?.code;
      error.field = data.error?.details?.field;
      error.line = data.error?.details?.line;
      error.row = data.error?.details?.row;
      if (data.error?.code === 'billing_requisites_changed') error.updatedDraft = data.error.details?.draft;
      if (data.error?.code === 'billing_provider') error.providerDraft = data.error.details?.draft;
      throw error;
    }
    return data;
  }

  function setBusy(value) {
    busy = value;
    lines.inert = value;
    requisites.inert = value;
    dateField.inert = value;
    if (value) dateCalendar.close();
    primary.disabled = value;
    close.disabled = value;
    back.disabled = value;
    rollback.disabled = value;
    diadocPdf.inert = value;
    remember();
    if (!value && !dialog.open) {
      if (refreshRequired) applySearch();
      else scheduleFilteredSearch?.();
    }
  }

  function operationStep(value,text) {
    meter.value = value;
    activityLabel.textContent = text;
  }

  async function runOperation(completed, text, run) {
    const started = performance.now();
    const tick = () => {
      const seconds = Math.floor((performance.now() - started)/1000);
      elapsed.textContent = 'Прошло ' + Math.floor(seconds/60) + ':' + String(seconds%60).padStart(2,'0');
    };
    operationStep(completed,text);
    tick();
    activity.hidden = false;
    title.focus();
    const timer = window.setInterval(tick,250);
    try { await run(); }
    catch (error) {
      activityLabel.textContent = 'Операция остановлена.';
      throw error;
    } finally {
      window.clearInterval(timer);
      tick();
    }
  }

  function showError(error) {
    setBusy(false);
    if (error.providerDraft) {
      const previousStatus = state.onec;
      state = error.providerDraft;
      confirming = false;
      editing = false;
      markIssued(previousStatus);
      render();
      title.focus();
    }
    if (error.updatedDraft) {
      state = error.updatedDraft;
      confirming = true;
      if (resume.id === state.id) {
        resume.revision = state.revision;
        remember();
      }
      render();
      title.focus();
      notices(error.message, 'warning');
      return;
    }
    notices(error.message);
    if (error.field === 'invoiceDate') {
      dateInput.setAttribute('aria-invalid','true');
      dateInput.focus();
    } else if (error.field === 'contract') {
      if (confirming && editing) {
        confirming = false;
        render();
      }
      const field = requisites.querySelector('[data-billing-contract]');
      if (field) {
        field.setAttribute('aria-invalid','true');
        field.focus();
      } else {
        title.focus();
      }
    } else if (error.field && Number.isInteger(error.line)) {
      const field = lines.rows[error.line]?.querySelector('[data-billing-field="' + CSS.escape(error.field) + '"]');
      field?.setAttribute('aria-invalid','true');
      field?.focus();
    } else if (error.row) {
      grid.querySelector('[data-trip-billing-row="' + Number(error.row) + '"] input')?.focus();
    }
  }

  function asDecimal(value, places) {
    const normalized = value.replace(/[\s\u00a0\u202f]/g, '').replace(',', '.');
    if (!new RegExp('^\\d{1,9}(?:\\.\\d{1,' + places + '})?$').test(normalized)) return null;
    const [int, fraction = ''] = normalized.split('.');
    return BigInt(int) * 10n ** BigInt(places) + BigInt(fraction.padEnd(places, '0'));
  }

  function formatMinor(minor) {
    return (minor / 100n).toLocaleString('ru-RU') + ',' + (minor % 100n).toString().padStart(2,'0');
  }

  function updateAmounts() {
    let gross = 0n;
    let vat = 0n;
    let valid = true;
    state.details.lines.forEach((base, index) => {
      const row = lines.rows[index];
      const sourceLine = state.details.tripSources[index];
      const current = {...base, ...edits.get(sourceLine.key)};
      const price = asDecimal(current.price, 2);
      const count = asDecimal(current.quantity, 3);
      if (price === null || !count || !current.vat) {
        row.lastElementChild.textContent = '—';
        valid = false;
        return;
      }
      const rate = BigInt(Number(current.vat) || 0);
      const factor = 100n + rate;
      let sourceGross = Number.isSafeInteger(base.sourceGross) ? BigInt(base.sourceGross) : null;
      if (editing && !confirming) {
        const original = Number.isSafeInteger(sourceLine.original) ? BigInt(sourceLine.original) : 0n;
        sourceGross = original > 0n && price === (original * 100n + factor / 2n) / factor
          ? (original * count + 500n) / 1000n : null;
      }
      const net = sourceGross === null ? (price * count + 500n) / 1000n : (sourceGross * 100n + factor / 2n) / factor;
      const tax = sourceGross === null ? (net * rate + 50n) / 100n : sourceGross - net;
      row.lastElementChild.textContent = formatMinor(net + tax);
      vat += tax;
      gross += net + tax;
    });
    const saved = state.totals;
    total.textContent = (!editing || confirming) && saved
      ? 'Итого ' + saved.gross + ' ₽ · НДС ' + saved.vat + ' ₽'
      : (valid ? 'Итого ' + formatMinor(gross) + ' ₽ · НДС ' + formatMinor(vat) + ' ₽' : '');
  }

  function edit(key, field, value) {
    edits.set(key, {...edits.get(key), [field]: value});
    updateAmounts();
  }

  function entry(name, value, key, index, mode) {
    const control = document.createElement(name === 'text' ? 'textarea' : 'input');
    control.className = 'field-input';
    if (mode) control.inputMode = mode;
    if (name === 'text') control.rows = 2;
    control.value = value;
    control.setAttribute('aria-label', ({text:'Услуга',quantity:'Количество',price:'Цена без НДС'})[name] + ', строка ' + index);
    control.dataset.billingField = name;
    control.autocomplete = 'off';
    control.addEventListener('input', () => {
      control.removeAttribute('aria-invalid');
      edit(key, name, control.value);
    });
    return control;
  }

  function renderLines() {
    lines.replaceChildren();
    state.details.lines.forEach((base, index) => {
      const sourceLine = state.details.tripSources[index];
      const line = {...base, ...edits.get(sourceLine.key)};
      const row = lines.insertRow();
      const service = row.insertCell();
      const trip = row.insertCell();
      const quantity = row.insertCell();
      const price = row.insertCell();
      const vat = row.insertCell();
      const sum = row.insertCell();
      const number = index + 1;
      const code = document.createElement('small');
      code.className = 'vitrine-trip-tariff-source';
      code.textContent = [line.code, line.unit].filter(Boolean).join(' · ');
      trip.textContent = String(sourceLine.row);
      sum.className = price.className = 'registry-ui-number';
      if (editing && !confirming) {
        service.append(entry('text', line.text, sourceLine.key, number), code);
        quantity.append(entry('quantity', line.quantity, sourceLine.key, number, 'decimal'));
        price.append(entry('price', line.price, sourceLine.key, number, 'decimal'));
        const options = Object.entries(vatOptions).map(([value, label]) => ({value, label}));
        const select = window.VitrineSelect.create(options,line.vat,{
          showLabels:true, floating:true, onSelect:value=>{
            select.field.removeAttribute('aria-invalid');
            edit(sourceLine.key,'vat',value);
          }
        });
        select.field.dataset.billingField = 'vat';
        select.field.setAttribute('aria-label','НДС, строка ' + number);
        select.field.addEventListener('keydown', event => {
          if (event.key === 'Enter' && !event.defaultPrevented) {
            event.preventDefault();
            select.open();
          }
        });
        vat.append(select.element);
      } else {
        service.append(document.createTextNode(line.text), code);
        quantity.textContent = line.quantity;
        price.textContent = line.price;
        vat.textContent = vatOptions[line.vat] || '—';
      }
    });
    updateAmounts();
  }

  function renderContract() {
    const choices = state.contractChoices || [];
    const contract = contractChoice ?? state.details.contract;
    const selected = choices.find(option => option.value === contract);
    const field = label('Договор',selected?.label || state.details.contractLabel);
    if (!editing || confirming || !choices.some(option => option.value !== state.details.contract)) return field;

    const picker = window.VitrineSelect.create(choices,selected?.value ?? '',{
      searchable:true, showLabels:true, floating:true,
      onSelect:value=>{
        contractChoice = value === state.details.contract ? null : value;
        picker.field.removeAttribute('aria-invalid');
      }
    });
    const restoreLabel = () => {
      const current = choices.find(option => option.value === (contractChoice ?? state.details.contract));
      picker.field.value = current?.label || '';
    };
    picker.field.dataset.billingContract = '';
    picker.field.setAttribute('aria-label','Договор');
    picker.field.placeholder = 'Выберите договор';
    picker.field.addEventListener('blur',restoreLabel);
    picker.field.addEventListener('keydown',event=>{
      if (event.key === 'Escape' && event.defaultPrevented) restoreLabel();
      if (event.key !== 'Enter' || event.defaultPrevented || event.isComposing) return;
      event.preventDefault();
      picker.open();
    });
    field.className = 'vitrine-invoice-field';
    field.style.flexBasis = '220px';
    field.lastChild.replaceWith(picker.element);
    return field;
  }

  function render() {
    const {buyerDetails, sellerLabel, currencyLabel} = state.details;
    title.textContent = (state.onecNumber ? 'Счёт ' + state.onecNumber : 'Черновик счёта №' + state.id);
    requisites.replaceChildren(
      label('Покупатель 1С', [buyerDetails.name, buyerDetails.inn, buyerDetails.kpp && 'КПП ' + buyerDetails.kpp].filter(Boolean).join(' · ')),
      label('Поставщик', sellerLabel),
      renderContract(),
      label('Валюта', currencyLabel)
    );
    const templateNames = {base:'Базовый', individual:'Индивидуальный', history:'По истории 1С'};
    requisites.append(label('Шаблон счёта', templateNames[state.templateKind]));
    dateField.hidden = !confirming;
    if (dateField.hidden) dateCalendar.close();
    if (dateField.hidden && state.invoiceDate) requisites.append(label('Дата счёта',formatDate(state.invoiceDate)));
    const onec = {
      ready:'', pending:'Результат выставления в 1С уточняется.',
      rejected:'1С отклонила сохранение счёта.', saved:'Счёт в 1С создан.'
    };
    const diadoc = {
      ready:'Черновик Диадока ожидает сохранения.', pending:'Результат сохранения черновика Диадока уточняется.',
      rejected:'Ошибка сохранения черновика Диадока.', saved:'Черновик Диадока сохранён.'
    };
    const rollbackConfirmation = state.demoTransport
      ? (state.diadocId
        ? 'Черновик Диадока будет убран в корзину, а счёт 1С помечен на удаление. Затем рейсы вернутся в очередь.'
        : 'Счёт 1С будет помечен на удаление. Затем рейсы вернутся в очередь.')
      : 'Черновик Диадока и счёт 1С будут отменены. После этого рейсы вернутся в очередь.';
    const rollbackOnec = state.demoTransport
      ? (state.diadocId
        ? 'Черновик Диадока уже в корзине. Осталось пометить счёт 1С на удаление.'
        : 'Осталось пометить счёт 1С на удаление.')
      : 'Черновик Диадока уже убран. Осталось отменить счёт в 1С.';
    const status = [
      state.demoTransport ? '1С ДЛТК (Демо). Черновик Диадока без отправки.'
        : state.transport ? 'Учебное подключение.' : 'Испытательное подключение для записи не настроено.',
      confirmingRollback ? rollbackConfirmation
        : state.rollback === 'done' ? 'Счёт отменён. Рейсы вернутся в очередь.'
        : state.rollback === 'onec' ? rollbackOnec
        : confirming ? 'Проверьте реквизиты и итог перед выставлением.' : onec[state.onec],
      state.sourcesChanged ? 'Состав и суммы изменённых рейсов пересчитаны.' : '',
      state.onec === 'saved' && !state.rollback && !confirmingRollback ? diadoc[state.diadoc] : ''
    ];
    stage.hidden = false;
    stage.textContent = status.filter(Boolean).join(' ');
    renderLines();
    back.hidden = !editing && !confirming && !confirmingRollback;
    close.hidden = editing || confirming || confirmingRollback;
    rollback.hidden = !state.canIssue || !state.transport || state.onec !== 'saved' || state.diadoc === 'pending'
      || state.rollback === 'done' || confirmingRollback;
    rollback.textContent = state.rollback ? 'Продолжить откат' : 'Откатить счёт';
    diadocPdf.hidden = (!state.diadocPdf && !state.trainingPdf) || confirmingRollback;
    if (diadocPdf.hidden) diadocPdf.removeAttribute('href');
    else {
      diadocPdf.textContent = state.trainingPdf ? 'Скачать учебный PDF' : 'Посмотреть счёт в Диадоке';
      diadocPdf.target = state.trainingPdf ? '_self' : '_blank';
      const format = state.trainingPdf ? 'training-pdf' : 'diadoc-pdf';
      diadocPdf.href = endpoint + '?' + new URLSearchParams({client, id:state.id, format});
    }
    resultActions.hidden = rollback.hidden && diadocPdf.hidden;
    primary.hidden = !state.canIssue || !state.transport || (!confirmingRollback && (state.diadoc === 'saved' || state.rollback));
    primary.classList.toggle('btn-primary',!confirmingRollback);
    primary.classList.toggle('btn-danger',confirmingRollback);
    if (state.onec === 'saved') {
      primary.textContent = state.diadoc === 'pending' ? 'Проверить черновик Диадока' : 'Сохранить черновик Диадока';
    } else {
      primary.textContent = state.onec === 'pending' ? 'Проверить счёт в 1С' : 'Выставить счёт';
    }
    if (confirmingRollback) {
      primary.textContent = 'Подтвердить откат';
      back.textContent = 'К счёту';
    } else if (confirming) back.textContent = 'К черновику';
    else back.textContent = 'К отбору';
  }

  async function saveDraft(id, revision, requestId, tripIds) {
    return request({action:'save',id,revision,request:requestId,trips:tripIds,edits:Object.fromEntries(edits),billingGroup,
      contract:contractChoice ?? undefined});
  }

  function activate(documentState, opener, fromSelection = false) {
    state = documentState;
    dateInput.value = state.invoiceDate ? formatDate(state.invoiceDate) : '';
    dateInput.removeAttribute('aria-invalid');
    source = opener;
    edits.clear();
    contractChoice = null;
    confirming = false;
    confirmingRollback = false;
    activity.hidden = true;
    editing = state.canPrepare && ['ready','rejected'].includes(state.onec);
    if (fromSelection || editing) {
      resume.id = state.id;
      resume.revision = state.revision;
    }
    if (editing) {
      const visible = new Set(checks.filter(check=>check.isConnected && rowClient(check)===client)
        .map(check=>Number(check.value)));
      chosen = new Set(state.details.tripSources.map(line=>line.record).filter(id=>visible.has(id)));
      remember();
    }
    setPageDraft(state.id);
    render();
    if (!dialog.open) dialog.showModal();
    title.focus();
  }

  function markIssued(previousStatus) {
    if (['ready','rejected'].includes(state.onec)) return;
    editing = false;
    if (resume.id === state.id) {
      delete resume.id;
      delete resume.revision;
      delete resume.request;
    }
    const newIssue = ['ready','rejected'].includes(previousStatus);
    if (state.onec === 'saved' && previousStatus !== 'saved') refreshRequired = true;
    const diadocStates = {ready:'Ожидает',pending:'Проверяем результат',rejected:'Ошибка сохранения',saved:'Сохранён'};
    for (const id of new Set(state.details.tripSources.map(line => line.record))) {
      if (newIssue || state.onec === 'saved') chosen.delete(id);
      const row = grid.querySelector('[data-trip-billing-row="' + id + '"]');
      if (!row) continue;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'vitrine-client-relations-cell';
      button.dataset.billingOpen = state.id;
      button.dataset.billingOpenClient = client;
      button.setAttribute('aria-haspopup','dialog');
      button.setAttribute('aria-controls',dialog.id);
      if (state.onec === 'pending') button.dataset.billingReserved = '';
      if (state.onec === 'saved') button.dataset.billingDiadoc = state.diadoc;
      button.textContent = state.onecNumber || 'Черновик №' + state.id;
      const billCell = row.querySelector('[data-column="G"]');
      const previous = billCell.querySelector('[data-billing-open="' + state.id + '"]');
      if (previous) previous.replaceWith(button);
      else {
        if (billCell.textContent.trim() === '—') billCell.textContent = '';
        billCell.prepend(button);
      }
      const diadoc = [...billCell.querySelectorAll('[data-billing-diadoc]')].map(item => diadocStates[item.dataset.billingDiadoc]);
      row.querySelector('[data-column="H"]').textContent = diadoc.join(' · ') || '—';
      const status = row.querySelector('[data-column="E"]');
      const reserved = billCell.querySelector('[data-billing-reserved]');
      if (newIssue) {
        const check = row.querySelector('[data-billing-select]');
        if (check) {
          const label = check.closest('label');
          const number = document.createElement('span');
          number.className = label.className;
          number.append(label.querySelector('span'));
          label.replaceWith(number);
        }
        status.textContent = reserved ? 'Услуги зарезервированы' : 'Счёт выставлен';
        const gross = state.tripGross?.[row.dataset.tripBillingRow];
        row.querySelector('[data-column="F"]').textContent = gross == null ? '—' : gross + ' ₽';
      } else if (previousStatus === 'pending' && !reserved && status.textContent.trim() === 'Услуги зарезервированы') {
        status.textContent = 'Счёт выставлен';
      }
    }
    remember();
  }

  prepare?.addEventListener('click',async () => {
    if (busy || searchPending) return;
    setBusy(true);
    try {
      if (!resume.request) {
        resume.request = makeRequestId();
        remember();
      }
      let documentState;
      try {
        documentState = await saveDraft(resume.id,resume.revision,resume.request,[...chosen]);
      } catch (error) {
        if (error.code !== 'rolled_back_invoice') throw error;
        resume = {request:makeRequestId()};
        edits.clear();
        remember();
        documentState = await saveDraft(null,null,resume.request,[...chosen]);
      }
      activate(documentState,prepare,true);
    } catch (error) {
      showError(error);
    } finally { setBusy(false); }
  });

  async function open(id, opener) {
    if (busy) return;
    setBusy(true);
    try { activate(await request(null,id),opener); }
    catch (error) {
      if (filteredClient && client !== filteredClient) switchClient(filteredClient);
      showError(error);
    }
    finally { setBusy(false); }
  }

  grid.addEventListener('click', event => {
    const button = event.target.closest('[data-billing-open]');
    if (!button || busy) return;
    const id = Number(button.dataset.billingOpenClient) || rowClient(button);
    if (id !== client) switchClient(id);
    open(button.dataset.billingOpen,button);
  });
  grid.addEventListener('change', event => {
    const check = event.target.closest('[data-billing-select]');
    if (!check) return;
    if (busy) {
      refreshChecks();
      return;
    }
    const id = Number(check.value);
    const checked = check.checked;
    const account = rowClient(check);
    if (account !== client) switchClient(account);
    if (checked) chosen.add(id);
    else chosen.delete(id);
    remember();
  });

  async function returnToSelection() {
    if (busy) return;
    if (confirmingRollback) {
      confirmingRollback = false;
      render();
      rollback.focus();
      return;
    }
    if (confirming) {
      confirming = false;
      render();
      primary.focus();
      return;
    }
    setBusy(true);
    try {
      if (editing && (edits.size || contractChoice !== null)) {
        const ids = [...new Set(state.details.tripSources.map(line => line.record))];
        state = await saveDraft(state.id,state.revision,null,ids);
      }
      if (editing) {
        resume.id = state.id;
        resume.revision = state.revision;
        remember();
      }
      dialog.close();
    } catch (error) { showError(error); }
    finally { setBusy(false); }
  }

  back.addEventListener('click',returnToSelection);
  close.addEventListener('click',returnToSelection);
  rollback.addEventListener('click',() => {
    if (busy || rollback.hidden) return;
    activity.hidden = true;
    confirmingRollback = true;
    render();
    back.focus();
  });
  dialog.addEventListener('cancel',event=>{
    event.preventDefault();
    returnToSelection();
  });
  dialog.addEventListener('close',()=>{
    setPageDraft(null);
    if (filteredClient && client !== filteredClient) {
      switchClient(filteredClient);
      remember();
    }
    if (source?.isConnected && !source.disabled) source.focus();
    else if (source === prepare && chosen.size) prepare.focus();
    else (grid.querySelector('[data-billing-open="' + state.id + '"]') || search).focus({preventScroll:true});
    if (refreshRequired) applySearch();
    else scheduleFilteredSearch?.();
  });

  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (!state || busy || primary.hidden || event.submitter !== primary) return;
    const invoiceDate = confirming ? dateCalendar.value() : null;
    if (confirming && !invoiceDate) {
      showError(Object.assign(new Error('Введите действительную дату счёта в формате ДД.ММ.ГГГГ.'),{field:'invoiceDate'}));
      return;
    }
    const previousStatus = state.onec;
    const rollingBack = confirmingRollback;
    setBusy(true);
    try {
      if (confirmingRollback) {
        const onecRollback = state.demoTransport ? 'Помечаем счёт на удаление в 1С' : 'Отменяем счёт в 1С';
        const diadocRollback = state.demoTransport && !state.diadocId ? 'Начинаем откат' : 'Убираем черновик Диадока';
        await runOperation(state.rollback === 'onec' ? 1 : 0,state.rollback === 'onec' ? onecRollback : diadocRollback,async()=>{
            if (!state.rollback || state.rollback === 'diadoc') {
              state = await request({action:'rollback',step:'diadoc',id:state.id,revision:state.revision,confirmed:true});
            }
            if (state.rollback === 'onec') {
              operationStep(1,onecRollback);
              state = await request({action:'rollback',step:'onec',id:state.id,revision:state.revision,confirmed:true});
            }
            if (state.rollback === 'done') {
              editing = false;
              if (resume.id === state.id) resume = {};
              refreshRequired = true;
              operationStep(2,'Откат завершён');
            }
          });
        confirmingRollback = false;
        render();
        title.focus();
        return;
      }
      if (['ready','rejected'].includes(state.onec) && !confirming) {
        if (edits.size || contractChoice !== null) {
          const ids = [...new Set(state.details.tripSources.map(line => line.record))];
          state = await saveDraft(state.id,state.revision,null,ids);
          edits.clear();
          contractChoice = null;
        }
        if (!dateInput.value) dateInput.value = formatDate(window.VitrineCalendar.todayKey());
        confirming = true;
        render();
        title.focus();
        return;
      }
      await runOperation(state.onec === 'saved' ? 1 : 0,
        state.onec === 'saved' ? 'Проверяем черновик Диадока'
          : state.onec === 'pending' ? 'Проверяем счёт в 1С' : 'Создаём счёт в 1С',async()=>{
          const issue = state.onec !== 'saved';
          if (issue) state = await request({action:'issue',onecOnly:true,id:state.id,revision:state.revision,
            confirmed:confirming,confirmedTotals:state.totals,invoiceDate});
          if (state.onec === 'saved' && (!issue || state.diadoc === 'ready')) {
            operationStep(1,state.diadoc === 'pending' ? 'Проверяем черновик Диадока' : 'Сохраняем черновик Диадока');
            state = await request({action:'diadoc',id:state.id,revision:state.revision});
          }
          if (state.diadoc === 'saved') operationStep(2,'Счёт создан, черновик Диадока сохранён');
          else if (state.onec === 'saved') operationStep(1,'Счёт в 1С создан. Черновик Диадока требует проверки.');
          else operationStep(0,'Счёт в 1С пока не подтверждён');
        });
      confirming = false;
      editing = state.canPrepare && state.onec === 'rejected';
      if (editing && previousStatus==='pending') {
        refreshRequired = true;
        resume.id = state.id;
        resume.revision = state.revision;
        chosen.clear();
        for (const item of state.details.tripSources) chosen.add(item.record);
        remember();
      }
      markIssued(previousStatus);
      render();
      title.focus();
    } catch (error) {
      if (rollingBack || (!activity.hidden && state.onec === 'saved')) {
        confirmingRollback = false;
        confirming = false;
        if (!rollingBack) markIssued(previousStatus);
        render();
      }
      showError(error);
    }
    finally { setBusy(false); }
  });

  const search = filter.elements.q;
  const progress = filter.querySelector('[data-vitrine-search-progress]');
  const fetchPage = scope?.request ?? window.fetch.bind(window);
  const schedule = scope?.delay ?? window.setTimeout.bind(window);
  const cancel = scope?.clearDelay ?? window.clearTimeout.bind(window);
  let timer, sequence = 0;
  const setSearching = value => {
    progress.hidden = !value;
    for (const element of [search,grid]) {
      if (value) element.setAttribute('aria-busy','true');
      else element.removeAttribute('aria-busy');
    }
  };
  async function applySearch() {
    cancel(timer);
    const query = search.value.trim();
    const url = new URL(location.href);
    if (dialog.open || busy) return;
    const current = ++sequence;
    const originalQuery = url.searchParams.get('q') || '';
    const updating = refreshRequired;
    if (!updating && query === originalQuery) {
      searchPending = false;
      remember();
      setSearching(false);
      return;
    }
    if (query) url.searchParams.set('q',query);
    else url.searchParams.delete('q');
    url.searchParams.delete('bill');
    url.searchParams.delete('billClient');
    searchPending = true;
    remember();
    setSearching(true);
    const isCurrent = () => !scope?.inactive && current === sequence && search.value.trim() === query;
    try {
      const options = {headers:{Accept:'text/html'}};
      let response = await fetchPage(url,options).catch(error=>{
        if (!updating || !isCurrent()) throw error;
        return null;
      });
      if (updating && isCurrent() && (!response || response.status >= 500)) {
        response = await fetchPage(url,options);
      }
      if (!isCurrent()) return;
      if (!response.ok) throw new Error('Не удалось обновить список рейсов.');
      const page = new DOMParser().parseFromString(await response.text(),'text/html');
      const result = page.querySelector('[data-trip-billing] tbody');
      if (!result) throw new Error('Не удалось обновить список рейсов.');
      if (!isCurrent() || busy || dialog.open) return;
      const active = document.activeElement;
      const activeRow = active?.closest('[data-trip-billing-row]')?.dataset.tripBillingRow;
      const activeBill = active?.dataset.billingOpen;
      const rows = [...result.rows];
      window.VitrineDisplay?.prepareRows?.(rows);
      const scroller = table.parentElement;
      const scrollTop = scroller.scrollTop;
      table.tBodies[0].replaceChildren(...rows);
      scroller.scrollTop = scrollTop;
      if (billingGroup) {
        const pages = document.querySelector('[data-trip-billing-pages]');
        const updated = page.querySelector('[data-trip-billing-pages]');
        pages.replaceChildren(...updated.children);
        pages.hidden = updated.hidden;
      }
      checks = [...grid.querySelectorAll('[data-billing-select]')];
      const visible = new Set(checks.map(check=>Number(check.value)));
      chosen = new Set([...chosen].filter(id=>visible.has(id)));
      syncGroupWidths();
      history.replaceState(history.state,'',url);
      refreshRequired = false;
      if (activeRow) {
        const row = grid.querySelector('[data-trip-billing-row="' + activeRow + '"]');
        const target = activeBill && row?.querySelector('[data-billing-open="' + activeBill + '"]')
          || row?.querySelector('[data-billing-select],[data-billing-open]') || search;
        target.focus({preventScroll:true});
      }
    } catch (error) {
      if (isCurrent()) {
        search.value = originalQuery;
        notices(error.message);
      }
    } finally {
      if (current === sequence) {
        setSearching(false);
        searchPending = search.value.trim() !== (new URL(location.href).searchParams.get('q') || '');
        remember();
      }
    }
  }
  if (!billingGroup) {
    const scheduleSearch = () => {
      cancel(timer);
      searchPending = search.value.trim() !== (new URL(location.href).searchParams.get('q') || '');
      remember();
      timer = schedule(applySearch,220);
    };
    scheduleFilteredSearch = () => {
      if (search.value.trim() !== (new URL(location.href).searchParams.get('q') || '')) scheduleSearch();
    };
    search.addEventListener('input',event=>{ if (!event.isComposing) scheduleSearch(); });
    search.addEventListener('compositionstart',()=>cancel(timer));
    search.addEventListener('compositionend',scheduleSearch);
    filter.addEventListener('submit',event=>{
      event.preventDefault();
      applySearch();
    });
  }
  let repairedRow;
  try {
    repairedRow=sessionStorage.getItem('vitrine-billing-repair-row');
    sessionStorage.removeItem('vitrine-billing-repair-row');
  } catch {}
  if (repairedRow) {
    const row=grid.querySelector(`[data-trip-billing-row="${CSS.escape(repairedRow)}"]`);
    const target=row?.querySelector('[data-billing-repair],[data-billing-readiness] a,[data-billing-select]')||search;
    const restoreRepair=()=>target.focus();
    if (grid.closest('[data-vitrine-tab-workspace]')?.inert) {
      window.addEventListener('vitrine-tab-ready',restoreRepair,{once:true});
    } else restoreRepair();
  }
  remember();
  if (Number(grid.dataset.draft) && client) open(grid.dataset.draft,null);
}, []);
