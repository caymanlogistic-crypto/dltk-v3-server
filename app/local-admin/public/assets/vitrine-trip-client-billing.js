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
  const selectionColumns = dialog.querySelectorAll('[data-billing-selection-column]');
  const groupChoice = dialog.querySelector('[data-billing-group-choice]');
  const manual = dialog.querySelector('[data-billing-manual]');
  const manualFields = manual.querySelector('[data-billing-manual-fields]');
  const manualAdd = manual.querySelector('[data-billing-manual-add]');
  const saveButton = dialog.querySelector('[data-billing-save]');
  const templateLink = dialog.querySelector('[data-billing-template]');
  const templatePath = templateLink?.getAttribute('href');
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
  const discard = dialog.querySelector('[data-billing-discard]');
  const discardDialog = document.querySelector('#trip-client-billing-discard');
  const discardDescription = discardDialog.querySelector('[data-billing-discard-description]');
  const discardCancel = discardDialog.querySelector('[data-billing-discard-cancel]');
  const discardSubmit = discardDialog.querySelector('[type="submit"]');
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
  let removedDraft = false;
  let queueFocusAfterRefresh = null;
  let busy = false;
  let refreshRequired = false;
  let scheduleFilteredSearch;
  let searchPending = false;
  let resume = {};
  let chosen = new Set();
  let compositionSelection = new Set();
  let manualRows = [];
  let compositionChanged = false;
  let invoiceRows = [];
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
    manual.inert = value;
    groupChoice.inert = value;
    requisites.inert = value;
    dateField.inert = value;
    if (value) dateCalendar.close();
    primary.disabled = value;
    saveButton.disabled = value;
    close.disabled = value;
    back.disabled = value;
    rollback.disabled = value;
    discard.disabled = value;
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
      if (state.diadocOnly && !state.draftLocked && !confirmingRollback) activity.hidden = true;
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
      confirmingRollback = false;
      editing = state.diadocOnly && state.canPrepare && !state.draftLocked && state.diadoc === 'ready';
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
      if (confirming && editing && state.diadocOnly && !state.draftLocked) {
        confirming = false;
        render();
      }
      const activeRows = invoiceRows.filter(line => !line.manual && isIncluded(line));
      const field = activeRows[error.line]?.element.querySelector('[data-billing-field="' + CSS.escape(error.field) + '"]');
      if (field && !field.disabled) {
        field.setAttribute('aria-invalid','true');
        field.focus();
      } else {
        title.focus();
      }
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

  function unitPriceMinor(net, quantity) {
    return quantity ? (net * 1000n + quantity / 2n) / quantity : net;
  }

  const editingComposition = () => editing && !confirming && Boolean(state.composition);
  const isIncluded = item => !editingComposition() || (item.manual
    ? !item.sourceKey || compositionSelection.has(item.sourceKey)
    : compositionSelection.has(item.key));

  function allocatedGross(key) {
    return manualRows.reduce((sum, item) => item.sourceKey === key ? sum + asDecimal(item.gross, 2) : sum, 0n);
  }

  function lineAmounts(item) {
    if (item.manual) {
      const gross = asDecimal(item.gross, 2);
      const factor = 100n + BigInt(Number(item.option.vat) || 0);
      const net = (gross * 100n + factor / 2n) / factor;
      return {net, vat:gross - net, gross};
    }
    const {base, sourceLine, key} = item;
    const current = {...base, ...edits.get(key)};
    const price = asDecimal(current.price, 2);
    const count = asDecimal(current.quantity, 3);
    if (price === null || !count || !current.vat) return null;
    const rate = BigInt(Number(current.vat) || 0);
    const factor = 100n + rate;
    const savedGross = Number.isSafeInteger(base.sourceGross) ? BigInt(base.sourceGross) : null;
    const original = Number.isSafeInteger(sourceLine.original) ? BigInt(sourceLine.original) : 0n;
    const sameBasis = price === asDecimal(base.price,2) && count === asDecimal(base.quantity,3)
      && current.vat === base.vat;
    let gross = savedGross;
    if (editing && !confirming && (!sameBasis || savedGross === null)) {
      const sourceQuantity = asDecimal(sourceLine.sourceQuantity ?? '',3);
      const sourceNet = (original * 100n + factor / 2n) / factor;
      const unitPrice = unitPriceMinor(sourceNet, sourceQuantity);
      if (original <= 0n || price !== unitPrice) gross = null;
      else if (!sourceQuantity) gross = (original * count + 500n) / 1000n;
      else gross = count === sourceQuantity ? original : null;
    }
    const allocation = editingComposition() ? allocatedGross(key) : 0n;
    if (allocation > 0n) {
      if (gross === null) return null;
      gross -= allocation;
      if (gross <= 0n) return null;
    }
    const net = gross === null ? (price * count + 500n) / 1000n : (gross * 100n + factor / 2n) / factor;
    const tax = gross === null ? (net * rate + 50n) / 100n : gross - net;
    return {net, vat:tax, gross:net + tax};
  }

  function updateAmounts() {
    let gross = 0n;
    let vat = 0n;
    let valid = true;
    for (const item of invoiceRows) {
      const included = isIncluded(item);
      const amount = lineAmounts(item);
      item.element.lastElementChild.textContent = amount ? formatMinor(amount.gross) : '—';
      if (item.manual) item.element.cells[0].textContent = included ? 'Да' : '—';
      for (const field of item.element.querySelectorAll('[data-billing-field]')) field.disabled = !included;
      if (!included) continue;
      if (!amount) valid = false;
      else {
        vat += amount.vat;
        gross += amount.gross;
      }
    }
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

  function selectionBox(label, change) {
    const box = document.createElement('input');
    box.type = 'checkbox';
    box.className = 'ui-checkbox';
    box.setAttribute('aria-label', label);
    box.addEventListener('change', () => change(box.checked));
    return box;
  }

  function setIncluded(keys, included) {
    for (const key of keys) {
      if (included) compositionSelection.add(key);
      else compositionSelection.delete(key);
    }
    refreshSelections();
  }

  function refreshSelections() {
    compositionChanged = true;
    for (const {key, checkbox} of invoiceRows) {
      if (checkbox) checkbox.checked = compositionSelection.has(key);
    }
    for (const group of lines.querySelectorAll('[data-billing-group-toggle]')) {
      const members = invoiceRows.filter(line => !line.manual && line.group === group.dataset.billingGroupToggle);
      const selected = members.filter(line => compositionSelection.has(line.key)).length;
      group.checked = selected === members.length;
      group.indeterminate = selected > 0 && selected < members.length;
    }
    updateAmounts();
    showCompositionRecheck();
  }

  function showCompositionRecheck() {
    if (!state.compositionCanChangeRoute || !compositionChanged || confirming || confirmingRollback) return;
    primary.textContent = 'Проверить и продолжить';
    stage.textContent = 'Способ выставления уточнится по выбранным услугам.';
  }

  function renderInvoiceLine(item, index) {
    const {base, sourceLine, key} = item;
    const line = {...base, ...edits.get(key)};
    const row = item.element = lines.insertRow();
    if (editingComposition()) {
      item.checkbox = selectionBox('В счёт: ' + line.text + ', рейс ' + sourceLine.row,
        included => setIncluded([key], included));
      item.checkbox.checked = isIncluded(item);
      row.insertCell().append(item.checkbox);
    }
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
      service.append(entry('text', line.text, key, number), code);
    } else {
      service.append(document.createTextNode(line.text), code);
    }
    const split = editingComposition() && allocatedGross(key) > 0n;
    if (editing && !confirming && !split) {
      quantity.append(entry('quantity', line.quantity, key, number, 'decimal'));
      price.append(entry('price', line.price, key, number, 'decimal'));
      const options = Object.entries(vatOptions).map(([value, label]) => ({value, label}));
      const select = window.VitrineSelect.create(options,line.vat,{
        showLabels:true, floating:true, onSelect:value=>{
          select.field.removeAttribute('aria-invalid');
          edit(key,'vat',value);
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
      quantity.textContent = split ? '1' : sourceLine.manual ? line.quantity.replace('.', ',') : line.quantity;
      const amount = split ? lineAmounts(item) : null;
      price.textContent = amount ? formatMinor(amount.net) : line.price;
      vat.textContent = vatOptions[line.vat] || '—';
    }
  }

  function renderManualLine(item) {
    const row = item.element = lines.insertRow();
    row.insertCell().textContent = isIncluded(item) ? 'Да' : '—';
    const service = row.insertCell();
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-secondary';
    remove.textContent = 'Удалить';
    remove.setAttribute('aria-label','Удалить услугу: ' + item.option.label);
    remove.addEventListener('click', () => {
      manualRows = manualRows.filter(entry => entry !== item.entry);
      compositionChanged = true;
      renderLines();
      showCompositionRecheck();
      manual.querySelector('summary').focus();
    });
    const label = document.createElement('div');
    label.textContent = item.option.label;
    service.append(label,remove);
    row.insertCell().textContent = item.row;
    const quantity = item.quantity ?? '1';
    row.insertCell().textContent = quantity.replace('.', ',');
    row.insertCell().textContent = formatMinor(unitPriceMinor(lineAmounts(item).net, asDecimal(quantity, 3)));
    row.insertCell().textContent = vatOptions[item.option.vat] || '—';
    row.insertCell();
  }

  function renderLines() {
    lines.replaceChildren();
    if (!editingComposition()) {
      invoiceRows = state.details.lines.map((base, index) => {
        const sourceLine = state.details.tripSources[index];
        return {base, sourceLine, key:sourceLine.key};
      });
      invoiceRows.forEach(renderInvoiceLine);
      updateAmounts();
      return;
    }
    const composition = state.composition;
    const services = composition.rows.map(item => ({
      base:item.line,
      sourceLine:item,
      key:item.key,
      group:item.group
    }));
    const rowsByRecord = new Map((composition.records ?? composition.rows).map(row => [row.record, row.row]));
    const options = new Map(composition.manualOptions.map(option => [option.key, option]));
    const manualServices = manualRows.map(entry => ({
      ...entry, entry, manual:true,
      row:rowsByRecord.get(entry.record) ?? entry.record,
      option:options.get(entry.templateKey) ?? {label:entry.templateKey},
      group:services.find(item => item.key === entry.sourceKey)?.group ?? 'other'
    }));
    const groups = new Map(composition.groups.map(group => [group.id, group.label]));
    invoiceRows = [];
    for (const group of new Set([
      ...groups.keys(), ...services.map(item => item.group), ...manualServices.map(item => item.group)
    ])) {
      const members = services.filter(item => item.group === group);
      const manualMembers = manualServices.filter(item => item.group === group);
      if (members.length === 0 && manualMembers.length === 0) continue;
      const heading = document.createElement('th');
      heading.colSpan = 7;
      heading.scope = 'row';
      const label = document.createElement('label');
      label.className = 'checkbox-inline';
      const groupLabel = groups.get(group) ?? 'Прочие расходы';
      if (members.length > 0) {
        const box = selectionBox('В счёт: ' + groupLabel, included => setIncluded(members.map(item => item.key), included));
        const selected = members.filter(isIncluded).length;
        box.checked = selected === members.length;
        box.indeterminate = selected > 0 && selected < members.length;
        box.dataset.billingGroupToggle = group;
        label.append(box);
      }
      label.append(groupLabel);
      heading.append(label);
      lines.insertRow().append(heading);
      for (const item of members) {
        renderInvoiceLine(item, invoiceRows.length);
        invoiceRows.push(item);
      }
      manualMembers.forEach(renderManualLine);
      invoiceRows.push(...manualMembers);
    }
    updateAmounts();
  }

  function manualPicker(caption, options, value, onSelect) {
    const box = document.createElement('div');
    box.className = 'field';
    const label = document.createElement('span');
    label.className = 'field-label';
    label.textContent = caption;
    const select = window.VitrineSelect.create(options,value,{
      showLabels:true, floating:true, onSelect
    });
    select.field.setAttribute('aria-label',caption);
    select.field.addEventListener('keydown',event => {
      if (event.key === 'Enter' && !event.defaultPrevented) {
        event.preventDefault();
        select.open();
      }
    });
    box.append(label,select.element);
    return {box, field:select.field};
  }

  function manualDecimal(caption, value, next) {
    const input = document.createElement('input');
    input.className = 'field-input';
    input.inputMode = 'decimal';
    input.autocomplete = 'off';
    input.value = value;
    input.addEventListener('input', () => input.removeAttribute('aria-invalid'));
    input.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        next.focus();
      }
    });
    const box = document.createElement('label');
    box.className = 'field';
    const label = document.createElement('span');
    label.className = 'field-label';
    label.textContent = caption;
    box.append(label,input);
    return {box,input};
  }

  function renderManualPicker() {
    manual.hidden = !editingComposition() || state.composition.manualOptions.length === 0;
    if (manual.hidden) {
      manualFields.replaceChildren();
      return;
    }
    const {rows, sources, manualOptions} = state.composition;
    const records = new Map((state.composition.records ?? rows).map(item => [item.record, item.row]));
    let record = records.size === 1 ? records.keys().next().value : null;
    let templateKey = '';
    let sourceKey = '';
    const {box:amountField,input:amount} = manualDecimal('Сумма с НДС','',manualAdd);
    const {box:quantityField,input:quantity} = manualDecimal('Количество','1',amount);
    quantity.addEventListener('focus', () => quantity.select());
    quantity.dataset.billingManualQuantity = '';
    amount.dataset.billingManualAmount = '';
    const choose = {value:'',label:'Выберите'};
    const separate = '@separate';
    const sourceField = document.createElement('div');
    let sourcePicker;
    function renderSources() {
      const options = sources.filter(item => item.record === record).map(item => ({
        value:item.key,
        label:(rows.find(line => line.key === item.key)?.line.text ?? item.key) + ' · ' + item.original + ' ₽'
      }));
      sourcePicker = manualPicker('Источник суммы',[
        choose, {value:separate,label:'Отдельная услуга'}, ...options
      ],sourceKey,value => { sourceKey = value; });
      sourcePicker.field.disabled = !record;
      sourceField.replaceChildren(sourcePicker.box);
    }
    const trip = manualPicker('Рейс',[
      choose, ...Array.from(records, ([value, row]) => ({value:String(value),label:'Рейс ' + row}))
    ],String(record ?? ''), value => {
      record = Number(value) || null;
      sourceKey = '';
      renderSources();
    });
    const service = manualPicker('Услуга из шаблона',[
      choose, ...manualOptions.map(option => ({value:option.key,label:option.label}))
    ],templateKey,value => { templateKey = value; });
    renderSources();
    const numbers = document.createElement('div');
    numbers.className = 'form-grid-2';
    numbers.append(quantityField,amountField);
    manualFields.replaceChildren(trip.box,service.box,sourceField,numbers);
    manualAdd.onclick = () => {
      if (!record || !templateKey || !sourceKey) {
        notices('Выберите рейс, услугу и источник суммы.');
        (!record ? trip.field : !templateKey ? service.field : sourcePicker.field).focus();
        return;
      }
      const value = quantity.value.trim().replace(',', '.');
      const count = /^\d{1,6}(?:\.\d{1,3})?$/.test(value) && asDecimal(value,3);
      if (!count) {
        notices('Укажите количество от 0,001 до 999 999,999. После запятой можно ввести до трёх цифр.');
        quantity.setAttribute('aria-invalid','true');
        quantity.focus();
        return;
      }
      const gross = asDecimal(amount.value,2);
      if (!gross || gross > 999999999n) {
        notices('Укажите сумму услуги с НДС от 0,01 до 9 999 999,99 ₽.');
        amount.setAttribute('aria-invalid','true');
        amount.focus();
        return;
      }
      const option = manualOptions.find(item => item.key === templateKey);
      const net = lineAmounts({manual:true, gross:amount.value, option}).net;
      if (unitPriceMinor(net,count) > 999999999n) {
        notices('Цена без НДС превышает 9 999 999,99 ₽. Проверьте количество и сумму услуги.');
        quantity.setAttribute('aria-invalid','true');
        quantity.focus();
        return;
      }
      if (manualRows.some(item => item.record === record && item.templateKey === templateKey)) {
        notices('Эта ручная услуга уже есть в счёте для выбранного рейса.');
        service.field.focus();
        return;
      }
      if (sourceKey !== separate) {
        const source = rows.find(item => item.key === sourceKey);
        const original = Number.isSafeInteger(source?.line.sourceGross) ? BigInt(source.line.sourceGross) : null;
        if (original === null || allocatedGross(sourceKey) + gross >= original) {
          notices('После выделения ручной строки должна остаться положительная сумма исходной услуги.');
          amount.focus();
          return;
        }
        const text = edits.get(sourceKey)?.text;
        if (text === undefined) edits.delete(sourceKey);
        else edits.set(sourceKey,{text});
        compositionSelection.add(sourceKey);
      }
      manualRows.push({
        record, templateKey, quantity:value, gross:formatMinor(gross), ...(sourceKey === separate ? {} : {sourceKey})
      });
      compositionChanged = true;
      renderLines();
      showCompositionRecheck();
      quantity.value = '1';
      amount.value = '';
      quantity.focus();
    };
  }

  function renderGroupChoice() {
    const composition = state.composition;
    const byId = new Map(composition?.groups.map(group => [group.id,group.label]) ?? []);
    const activeGroups = new Set(composition?.rows.map(item => item.group));
    const groupIds = [...new Set([...byId.keys(),...activeGroups])].filter(id => activeGroups.has(id));
    groupChoice.hidden = !editingComposition() || groupIds.length < 2;
    groupChoice.replaceChildren();
    if (groupChoice.hidden) return;
    const picker = manualPicker('Быстрый выбор услуг',[
      {value:'',label:'Выберите группу'}, {value:'@all',label:'Все услуги'},
      ...groupIds.map(value => ({value,label:byId.get(value) ?? 'Прочие расходы'}))
    ],'',value => {
      if (!value) return;
      compositionSelection = new Set(composition.rows.filter(row => value === '@all' || row.group === value)
        .map(row => row.key));
      refreshSelections();
      renderGroupChoice();
      groupChoice.querySelector('input')?.focus();
    });
    groupChoice.append(picker.box);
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
      picker.field.value = current?.display || '';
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
    field.lastChild.replaceWith(picker.element);
    return field;
  }

  function render() {
    const {buyerDetails = {}, sellerLabel, currencyLabel} = state.details;
    title.textContent = state.diadocOnly ? 'Черновик счёта' : state.onecNumber ? 'Счёт ' + state.onecNumber
      : 'Черновик счёта' + (state.id ? ' №' + state.id : '');
    requisites.replaceChildren(
      label('Покупатель 1С', [buyerDetails.name, buyerDetails.inn, buyerDetails.kpp && 'КПП ' + buyerDetails.kpp].filter(Boolean).join(' · ')),
      label('Поставщик', sellerLabel),
      renderContract(),
      label('Валюта', currencyLabel)
    );
    const templateNames = {base:'Базовый', individual:'Индивидуальный', history:'По истории 1С'};
    requisites.append(label('Шаблон счёта', templateNames[state.templateKind]));
    if (templateLink) {
      templateLink.hidden = !editing || confirming;
      const url = new URL(templatePath, location.href);
      if (state.templateKind === 'individual') url.searchParams.set('client',client);
      else url.searchParams.set('tab','base');
      templateLink.href = url.href;
    }
    dateField.hidden = !confirming;
    if (dateField.hidden) dateCalendar.close();
    if (dateField.hidden && state.invoiceDate) requisites.append(label('Дата счёта',formatDate(state.invoiceDate)));
    const onec = {
      ready:'', pending:'Результат выставления в 1С уточняется.',
      rejected:'1С отклонила сохранение счёта.', saved:state.combined ? 'Счёт и УПД созданы в 1С.' : 'Счёт в 1С создан.'
    };
    const diadoc = {
      ready:'Черновик Диадока ожидает сохранения.', pending:'Результат сохранения черновика Диадока уточняется.',
      rejected:'Ошибка сохранения черновика Диадока.', saved:'Черновик Диадока сохранён.'
    };
    const external = state.demoTransport || state.liveTransport;
    const rollbackConfirmation = state.diadocOnly
      ? 'Черновик Диадока будет убран в корзину. Рейсы вернутся в очередь.'
      : state.combined
      ? 'Счёт, реализация и УПД будут полностью удалены из 1С. Удаление необратимо. Черновик Диадока будет убран. Начисления освободятся после подтверждения отката.'
      : external
      ? (state.diadocId && state.rollback !== 'onec' ? 'Черновик Диадока попадёт в корзину. ' : '')
        + 'Счёт будет полностью удалён из 1С. Отменить удаление нельзя.'
      : 'Черновик Диадока и счёт 1С будут отменены. После этого рейсы вернутся в очередь.';
    const rollbackOnec = state.combined ? 'Осталось подтвердить удаление комплекта из 1С.' : external
      ? (state.diadocId
        ? 'Черновик Диадока уже в корзине. Осталось полностью удалить счёт из 1С.'
        : 'Осталось полностью удалить счёт из 1С.')
      : 'Черновик Диадока уже убран. Осталось отменить счёт в 1С.';
    const draftStatus = state.rollback || confirmingRollback || state.diadoc === 'saved' ? ''
      : state.transport ? 'В черновике Диадока сохранятся счёт без номера и УПД с отметкой «б/н».' : 'Сохранение черновика сейчас недоступно.';
    const combinedTransport = '1С ДЛТК (Боевая).' + (!state.rollback && !confirmingRollback && state.diadoc !== 'saved'
      ? ' Счёт и УПД в 1С, черновик в Диадоке без отправки.' : '');
    const status = [
      state.diadocOnly ? draftStatus
        : state.combined && state.transport ? combinedTransport
        : state.liveTransport ? '1С ДЛТК (Боевая). Счёт без проведения. Черновик Диадока без отправки.'
        : state.demoTransport ? '1С ДЛТК (Демо). Черновик Диадока без отправки.'
        : state.transport ? 'Учебное подключение.' : 'Выставление через это подключение недоступно.',
      state.rollbackBlocked ? (state.rollback === 'onec' && state.diadocId ? 'Черновик Диадока уже в корзине. ' : '')
        + state.rollbackBlockReason
        : confirmingRollback ? rollbackConfirmation
        : state.rollback === 'done' && state.diadocOnly ? 'Черновик убран в корзину Диадока. Рейсы вернутся в очередь.'
        : state.rollback === 'done' ? 'Откат завершён. Рейсы вернутся в очередь.'
        : state.rollback === 'onec' ? rollbackOnec
        : confirming && state.diadocOnly ? 'Проверьте реквизиты и итог перед сохранением.'
        : confirming ? 'Проверьте реквизиты и итог перед выставлением.' : state.diadocOnly ? '' : onec[state.onec],
      state.sourcesChanged ? 'Состав и суммы изменённых рейсов пересчитаны.' : '',
      (state.onec === 'saved' || state.draftLocked) && !state.rollback && !confirmingRollback
        && !(state.diadocOnly && state.diadoc === 'saved' && !activity.hidden) ? diadoc[state.diadoc] : ''
    ];
    stage.hidden = false;
    stage.textContent = status.filter(Boolean).join(' ');
    for (const column of selectionColumns) column.hidden = !editingComposition();
    renderLines();
    renderGroupChoice();
    renderManualPicker();
    saveButton.hidden = !editingComposition();
    saveButton.textContent = state.diadocOnly ? 'Сохранить в ЛК' : 'Сохранить черновик';
    back.hidden = !editing && !confirming && !confirmingRollback;
    close.hidden = editing || confirming || confirmingRollback;
    const rollbackReady = state.onec === 'saved' || state.draftLocked || (state.combined && state.onec === 'pending');
    rollback.hidden = state.rollbackBlocked || !state.canIssue || !state.transport || !rollbackReady || state.diadoc === 'pending'
      || state.rollback === 'done' || confirmingRollback;
    rollback.textContent = state.diadocOnly ? 'Убрать черновик Диадока' : state.rollback ? 'Продолжить откат' : 'Откатить счёт';
    diadocPdf.hidden = (!state.diadocPdf && !state.trainingPdf) || confirmingRollback;
    if (diadocPdf.hidden) diadocPdf.removeAttribute('href');
    else {
      diadocPdf.textContent = state.diadocOnly ? 'Открыть PDF черновика' : state.trainingPdf ? 'Скачать учебный PDF' : 'Посмотреть счёт в Диадоке';
      diadocPdf.target = state.trainingPdf ? '_self' : '_blank';
      const format = state.trainingPdf ? 'training-pdf' : 'diadoc-pdf';
      diadocPdf.href = endpoint + '?' + new URLSearchParams({client, id:state.id, format});
    }
    discard.hidden = !state.id || !editing || confirming || confirmingRollback;
    resultActions.hidden = rollback.hidden && diadocPdf.hidden && discard.hidden;
    primary.hidden = !state.canIssue || !state.transport || (!confirmingRollback && (state.diadoc === 'saved' || state.rollback));
    primary.classList.toggle('btn-primary',!confirmingRollback);
    primary.classList.toggle('btn-danger',confirmingRollback);
    if (state.diadocOnly && !state.draftLocked) {
      primary.textContent = confirming ? 'Сохранить в Диадоке' : 'Подготовить для Диадока';
    } else if (state.combined) {
      primary.textContent = ['pending','saved'].includes(state.onec) ? 'Продолжить выставление' : 'Выставить счёт';
    } else if (state.onec === 'saved' || state.diadocOnly) {
      primary.textContent = state.diadoc === 'pending' ? 'Проверить черновик Диадока' : 'Сохранить черновик Диадока';
    } else {
      primary.textContent = state.onec === 'pending' ? 'Проверить счёт в 1С' : 'Выставить счёт';
    }
    if (confirmingRollback) {
      primary.textContent = state.diadocOnly ? 'Убрать в корзину' : 'Подтвердить откат';
      back.textContent = 'К счёту';
    } else if (confirming) back.textContent = 'К черновику';
    else back.textContent = 'К отбору';
    showCompositionRecheck();
  }

  function restoreComposition() {
    compositionSelection = new Set(state.composition?.rows.filter(item => item.selected).map(item => item.key));
    manualRows = state.composition?.manualRows ?? [];
    compositionChanged = false;
  }

  function draftRecords() {
    return [...new Set((state.composition?.records ?? state.composition?.rows ?? state.details.tripSources)
      .map(line => line.record))];
  }

  async function persistDraft() {
    const pendingQuantity = manualFields.querySelector('[data-billing-manual-quantity]');
    const pendingAmount = manualFields.querySelector('[data-billing-manual-amount]');
    if (pendingAmount?.value.trim() || (pendingQuantity && pendingQuantity.value.trim() !== '1')) {
      manual.open = true;
      showError(new Error('Добавьте ручную услугу или верните количество 1 и очистите сумму.'));
      (pendingAmount.value.trim() ? manualAdd : pendingQuantity).focus();
      return false;
    }
    if (state.id && !edits.size && !compositionChanged && contractChoice === null) return;
    const trips = draftRecords();
    const values = {
      action:'save', id:state.id, revision:state.revision, request:state.id ? null : resume.request,
      trips, edits:Object.fromEntries(edits), billingGroup,
      contract:contractChoice ?? undefined
    };
    if (state.composition) {
      values.selectedKeys = [...compositionSelection];
      values.manualRows = manualRows.filter(item => !item.sourceKey || compositionSelection.has(item.sourceKey));
      if (values.selectedKeys.length === 0 && values.manualRows.length === 0) {
        showError(new Error('Отметьте хотя бы одну услугу для счёта.'));
        lines.querySelector('input[type="checkbox"]')?.focus();
        return false;
      }
      values.edits = Object.fromEntries([...edits].filter(([key]) => compositionSelection.has(key)));
      values.editBases = Object.fromEntries(state.composition.rows.filter(row => row.key in values.edits)
        .map(row => [row.key,row.basis]));
    }
    state = await request(values);
    const replayed = Boolean(state.replayed);
    if (values.selectedKeys && !state.composition) state = await request({action:'preview',id:state.id});
    edits.clear();
    contractChoice = null;
    restoreComposition();
    resume.id = state.id;
    resume.revision = state.revision;
    resume.draftTrips = trips;
    delete resume.request;
    remember();
    setPageDraft(state.id);
    refreshRequired = true;
    if (replayed) {
      render();
      notices('Черновик уже сохранён. Проверьте состав перед выставлением.','warning');
      title.focus();
      return false;
    }
  }

  function activate(documentState, opener, fromSelection = false) {
    state = documentState;
    dateInput.value = state.invoiceDate ? formatDate(state.invoiceDate) : '';
    dateInput.removeAttribute('aria-invalid');
    source = opener;
    removedDraft = false;
    edits.clear();
    contractChoice = null;
    manual.open = false;
    restoreComposition();
    confirming = false;
    confirmingRollback = false;
    activity.hidden = true;
    editing = !state.draftLocked && state.canPrepare && ['ready','rejected'].includes(state.onec);
    if (state.id && !state.draftLocked && (fromSelection || editing)) {
      resume.id = state.id;
      resume.revision = state.revision;
      resume.draftTrips = draftRecords();
    }
    if (editing) {
      const visible = new Set(checks.filter(check=>check.isConnected && rowClient(check)===client)
        .map(check=>Number(check.value)));
      chosen = new Set(draftRecords().filter(id=>visible.has(id)));
      remember();
    }
    setPageDraft(state.id);
    render();
    if (!dialog.open) dialog.showModal();
    title.focus();
  }

  function markIssued(previousStatus) {
    if (state.draftLocked) {
      editing = false;
      refreshRequired = true;
      if (resume.id === state.id) resume = {};
      for (const id of draftRecords()) chosen.delete(id);
      remember();
      return;
    }
    if (['ready','rejected'].includes(state.onec)) return;
    editing = false;
    if (resume.id === state.id) {
      delete resume.id;
      delete resume.revision;
      delete resume.request;
    }
    const newIssue = ['ready','rejected'].includes(previousStatus);
    if (newIssue || (state.onec === 'saved' && previousStatus !== 'saved')) refreshRequired = true;
    const diadocStates = {ready:'Ожидает',pending:'Проверяем результат',rejected:'Ошибка сохранения',saved:'Сохранён',recycled:'В корзине'};
    for (const id of new Set(state.details.tripSources.map(line => line.record))) {
      if (newIssue || state.onec === 'saved') chosen.delete(id);
      const row = grid.querySelector('[data-trip-billing-row="' + id + '"]');
      if (!row) continue;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'vitrine-client-relations-cell vitrine-cell-link';
      button.dataset.billingOpen = state.id;
      button.dataset.billingOpenClient = client;
      button.setAttribute('aria-haspopup','dialog');
      button.setAttribute('aria-controls',dialog.id);
      if (state.onec === 'pending') button.dataset.billingReserved = '';
      if (state.onec === 'saved') button.dataset.billingDiadoc = state.diadocGridStatus ?? state.diadoc;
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
      const trips = [...chosen];
      const saved = new Set(resume.draftTrips ?? []);
      const id = saved.size === trips.length && trips.every(trip => saved.has(trip)) ? resume.id : null;
      let documentState;
      try {
        documentState = id ? await draftForEditing(id) : await request({action:'preview',trips,billingGroup});
      } catch (error) {
        if (!id || !['rolled_back_invoice','not_found'].includes(error.code)) throw error;
        resume = {};
        documentState = await request({action:'preview',trips,billingGroup});
      }
      if (!documentState.id && !resume.request) {
        resume.request = makeRequestId();
        remember();
      }
      activate(documentState,prepare,true);
    } catch (error) {
      showError(error);
    } finally { setBusy(false); }
  });

  async function draftForEditing(id) {
    const documentState = await request(null,id);
    if (documentState.draftLocked || !documentState.canPrepare || !['ready','rejected'].includes(documentState.onec)) return documentState;
    try { return await request({action:'preview',id}); }
    catch (error) {
      if (error.field !== 'contract') throw error;
      return documentState;
    }
  }

  async function open(id, opener) {
    if (busy) return;
    setBusy(true);
    try {
      activate(await draftForEditing(id),opener);
    }
    catch (error) {
      if (filteredClient && client !== filteredClient) switchClient(filteredClient);
      showError(error);
    }
    finally { setBusy(false); }
  }

  const amountDialog = document.querySelector('#trip-client-billing-amount');
  const amountDetails = amountDialog.querySelector('[data-billing-amount-details]');
  let amountOpener;
  amountDialog.addEventListener('close', () => {
    amountDetails.replaceChildren();
    if (amountOpener?.isConnected) amountOpener.focus();
    amountOpener = null;
  });
  grid.addEventListener('click', event => {
    const amountButton = event.target.closest('[data-billing-amount-open]');
    if (amountButton && !amountDialog.open) {
      amountOpener = amountButton;
      amountDetails.replaceChildren(amountButton.closest('td').querySelector('template').content.cloneNode(true));
      amountDialog.showModal();
      return;
    }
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
      if (editing && state.id && await persistDraft() === false) {
        return;
      }
      dialog.close();
    } catch (error) { showError(error); }
    finally { setBusy(false); }
  }

  back.addEventListener('click',returnToSelection);
  close.addEventListener('click',returnToSelection);
  saveButton.addEventListener('click',async () => {
    if (busy) return;
    setBusy(true);
    try {
      if (await persistDraft() === false) {
        return;
      }
      render();
      notices('Черновик сохранён.','success');
      saveButton.focus();
    } catch (error) { showError(error); }
    finally { setBusy(false); }
  });
  rollback.addEventListener('click',() => {
    if (busy || rollback.hidden) return;
    activity.hidden = true;
    confirmingRollback = true;
    render();
    back.focus();
  });
  discard.addEventListener('click', () => {
    if (busy || discard.hidden) return;
    discardDescription.textContent = 'Удаляется черновик №' + state.id + '. Его услуги снова будут доступны для выставления.';
    discardDialog.showModal();
  });
  discardCancel.addEventListener('click',() => discardDialog.close());
  discardDialog.addEventListener('close',() => {
    if (dialog.open) discard.focus();
  });
  discardDialog.addEventListener('cancel',event => {
    if (busy) event.preventDefault();
  });
  discardDialog.querySelector('form').addEventListener('submit',async event => {
    event.preventDefault();
    if (busy || !state.id) return;
    setBusy(true);
    discardSubmit.disabled = discardCancel.disabled = true;
    try {
      await request({action:'discard',id:state.id,revision:state.revision});
      if (resume.id === state.id) resume = {};
      removedDraft = true;
      refreshRequired = true;
      discardDialog.close();
      dialog.close();
      notices('Черновик удалён.','success');
    } catch (error) {
      showError(error);
      discardSubmit.disabled = false;
      discardSubmit.focus();
    } finally {
      discardSubmit.disabled = discardCancel.disabled = false;
      setBusy(false);
    }
  });
  dialog.addEventListener('keydown',event=>{
    if (event.key !== 'Escape' || event.defaultPrevented || (!confirming && !confirmingRollback && !event.repeat)) return;
    event.preventDefault();
    event.stopPropagation();
    if (!event.repeat) returnToSelection();
  });
  dialog.addEventListener('cancel',event=>{
    event.preventDefault();
    returnToSelection();
  });

  function focusQueue(record,bill,excludedBill=null) {
    const row = record ? grid.querySelector('[data-trip-billing-row="' + record + '"]') : null;
    const exactBill = bill && row?.querySelector('[data-billing-open="' + bill + '"]');
    const openers = [...(row?.querySelectorAll('[data-billing-open]') ?? [])]
      .filter(button => button.dataset.billingOpen !== excludedBill);
    const target = [exactBill,row?.querySelector('[data-billing-select]'),...openers,prepare,search]
      .find(element => element?.isConnected && !element.disabled && !element.hidden);
    target?.focus({preventScroll:true});
    return target;
  }

  dialog.addEventListener('close',()=>{
    setPageDraft(null);
    if (filteredClient && client !== filteredClient) {
      switchClient(filteredClient);
      remember();
    }
    const record = source?.closest('[data-trip-billing-row]')?.dataset.tripBillingRow ?? draftRecords()[0];
    const excludedBill = removedDraft || state.rollback === 'done' ? String(state.id) : null;
    const bill = !excludedBill ? source?.dataset.billingOpen : null;
    if (!refreshRequired && source?.isConnected && !source.disabled && !excludedBill) source.focus();
    else {
      const focus = focusQueue(record,bill,excludedBill);
      if (refreshRequired) queueFocusAfterRefresh = {focus,record,bill,excludedBill};
    }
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
        const external = state.demoTransport || state.liveTransport;
        // Send the decision the current dialog actually described, including on resume.
        const rollbackConsent = {action:'rollback',id:state.id,confirmed:true,
          rollbackContract:state.combined ? 'onec-diadoc-package-v1' : state.diadocOnly ? 'draft-trash-v1' : external ? 'physical-delete-v1' : 'fixture-v1'};
        const onecRollback = external ? 'Удаляем счёт из 1С и проверяем результат' : 'Отменяем счёт в 1С';
        const diadocRollback = external && !state.diadocId ? 'Начинаем откат' : 'Убираем черновик Диадока';
        const rollbackLabel = state.combined ? 'Откатываем комплект в 1С и Диадоке'
          : state.rollback === 'onec' ? onecRollback : diadocRollback;
        await runOperation(state.rollback === 'onec' ? 1 : 0,rollbackLabel,async()=>{
            if (state.combined) {
              state = await request({...rollbackConsent,revision:state.revision});
            } else if (!state.rollback || state.rollback === 'diadoc') {
              state = await request({...rollbackConsent,step:'diadoc',revision:state.revision});
            }
            if (!state.combined && !state.diadocOnly && state.rollback === 'onec') {
              operationStep(1,onecRollback);
              state = await request({...rollbackConsent,step:'onec',revision:state.revision});
            }
            if (state.rollback === 'done') {
              editing = false;
              if (resume.id === state.id) resume = {};
              refreshRequired = true;
              operationStep(2,state.combined ? '' : 'Откат завершён');
            }
          });
        confirmingRollback = false;
        render();
        title.focus();
        return;
      }
      if (!state.draftLocked && ['ready','rejected'].includes(state.onec) && !confirming) {
        if (await persistDraft() === false) {
          return;
        }
        if (!dateInput.value) dateInput.value = formatDate(window.VitrineCalendar.todayKey());
        confirming = true;
        render();
        title.focus();
        return;
      }
      if (state.diadocOnly) {
        const label = state.diadoc === 'pending' ? 'Проверяем черновик Диадока' : 'Сохраняем черновик Диадока';
        await runOperation(1,label,async()=>{
          state = await request({action:'diadoc',diadocOnly:true,id:state.id,revision:state.revision,
            confirmed:confirming,confirmedTotals:state.totals,invoiceDate});
          operationStep(state.diadoc === 'saved' ? 2 : 1,
            state.diadoc === 'saved' ? 'Черновик Диадока сохранён без отправки' : 'Проверьте результат сохранения черновика');
        });
      } else if (state.combined) {
        await runOperation(state.onec === 'saved' ? 1 : 0,'Выставляем комплект в 1С и Диадоке',async()=>{
          state = await request({action:'issue',issueContract:'onec-diadoc-package-v1',id:state.id,
            revision:state.revision,confirmed:confirming,liveConfirmed:state.liveTransport === true,
            confirmedTotals:state.totals,invoiceDate});
          operationStep(2,'');
        });
      } else await runOperation(state.onec === 'saved' ? 1 : 0,
        state.onec === 'saved' ? 'Проверяем черновик Диадока'
          : state.onec === 'pending' ? 'Проверяем счёт в 1С' : 'Создаём счёт в 1С',async()=>{
          const issue = state.onec !== 'saved';
          if (issue) state = await request({action:'issue',onecOnly:true,id:state.id,revision:state.revision,
            confirmed:confirming,liveConfirmed:state.liveTransport === true,confirmedTotals:state.totals,invoiceDate});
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
      if (state.diadocOnly && confirming && !state.draftLocked && !rollingBack) {
        render();
        title.focus();
      }
      if (rollingBack || (!activity.hidden && (state.onec === 'saved' || state.draftLocked))) {
        confirmingRollback = false;
        confirming = false;
        if (!rollingBack || state.rollback === 'onec') markIssued(previousStatus);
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
      const queuedFocus = queueFocusAfterRefresh?.focus === active ? queueFocusAfterRefresh : null;
      queueFocusAfterRefresh = null;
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
      if (queuedFocus) focusQueue(queuedFocus.record,queuedFocus.bill,queuedFocus.excludedBill);
      else if (activeRow) focusQueue(activeRow,activeBill);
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
