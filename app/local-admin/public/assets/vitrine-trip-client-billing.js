(() => {
  'use strict';
  const grid = document.querySelector('[data-trip-billing]');
  if (!grid) return;
  const filter = document.querySelector('[data-trip-billing-filter]');
  const client = Number(grid.dataset.client);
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
  const lines = dialog.querySelector('[data-billing-lines]');
  const requisites = dialog.querySelector('[data-billing-requisites]');
  const total = dialog.querySelector('[data-billing-totals]');
  const back = dialog.querySelector('[data-billing-back]');
  const close = dialog.querySelector('[data-billing-close]');
  const primary = dialog.querySelector('[data-billing-primary]');
  const prepare = filter.querySelector('[data-trip-billing-prepare]');
  const checks = [...grid.querySelectorAll('[data-billing-select]')];
  const vatOptions = JSON.parse(document.querySelector('#trip-billing-vat-options').textContent);
  const storageKey = 'vitrine-billing:' + actor + ':' + client + (billingGroup ? ':' + billingGroup : '');
  let state = null;
  let source = null;
  let editing = false;
  let confirming = false;
  let busy = false;
  let refreshSelection = false;
  let resume = {};
  const edits = new Map();
  const notices = (message, tone = 'danger') => window.PlanexNotifications.show({message, tone});

  try { resume = JSON.parse(sessionStorage.getItem(storageKey)) || {}; } catch {}
  const chosen = new Set((resume.trips || []).map(Number));
  for (const row of grid.querySelectorAll('[data-trip-billing-row]')) {
    if (!row.querySelector('[data-billing-select]')) chosen.delete(Number(row.dataset.tripBillingRow));
  }
  for (const check of checks) check.checked = chosen.has(Number(check.value));
  const makeRequestId = () => crypto.randomUUID();

  function remember() {
    resume.trips = [...chosen];
    try { sessionStorage.setItem(storageKey, JSON.stringify(resume)); } catch {}
    if (prepare) prepare.disabled = busy || chosen.size === 0;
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
    if (id) url.searchParams.set('bill', id);
    else url.searchParams.delete('bill');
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
      error.field = data.error?.details?.field;
      error.line = data.error?.details?.line;
      error.row = data.error?.details?.row;
      if (data.error?.code === 'billing_requisites_changed') error.updatedDraft = data.error.details?.draft;
      throw error;
    }
    return data;
  }

  function setBusy(value) {
    busy = value;
    lines.inert = value;
    primary.disabled = value;
    close.disabled = value;
    back.disabled = value;
    remember();
  }

  function showError(error) {
    setBusy(false);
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
    if (error.field && Number.isInteger(error.line)) {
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
      const key = state.details.tripSources[index].key;
      const current = {...base, ...edits.get(key)};
      const price = asDecimal(current.price, 2);
      const count = asDecimal(current.quantity, 3);
      if (price === null || !count || !current.vat) {
        row.lastElementChild.textContent = '—';
        valid = false;
        return;
      }
      const net = (price * count + 500n) / 1000n;
      const tax = (net * BigInt(Number(current.vat) || 0) + 50n) / 100n;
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

  function render() {
    const {buyerDetails, sellerLabel, contractLabel, currencyLabel} = state.details;
    title.textContent = (state.onecNumber ? 'Счёт ' + state.onecNumber : 'Черновик счёта №' + state.id);
    requisites.replaceChildren(
      label('Покупатель 1С', [buyerDetails.name, buyerDetails.inn, buyerDetails.kpp && 'КПП ' + buyerDetails.kpp].filter(Boolean).join(' · ')),
      label('Поставщик', sellerLabel),
      label('Договор', contractLabel),
      label('Валюта', currencyLabel)
    );
    const templateNames = {base:'Базовый', individual:'Индивидуальный', history:'По истории 1С'};
    requisites.append(label('Шаблон счёта', templateNames[state.templateKind]));
    const onec = {
      ready:'', pending:'Результат выставления в 1С уточняется.',
      rejected:'1С отклонила сохранение счёта.', saved:'Счёт в 1С создан.'
    };
    const diadoc = {
      ready:'Черновик Диадока ожидает сохранения.', pending:'Результат сохранения черновика Диадока уточняется.',
      rejected:'Ошибка сохранения черновика Диадока.', saved:'Черновик Диадока сохранён.'
    };
    const status = [
      state.transport ? 'Учебное подключение.' : 'Испытательное подключение для записи не настроено.',
      confirming ? 'Проверьте реквизиты и итог перед выставлением.' : onec[state.onec],
      state.sourcesChanged ? 'Состав и суммы изменённых рейсов пересчитаны.' : '',
      state.onec === 'saved' ? diadoc[state.diadoc] : ''
    ];
    stage.hidden = false;
    stage.textContent = status.filter(Boolean).join(' ');
    renderLines();
    back.hidden = !editing && !confirming;
    close.hidden = editing || confirming;
    primary.hidden = !state.canIssue || !state.transport || state.diadoc === 'saved';
    if (state.onec === 'saved') {
      primary.textContent = state.diadoc === 'pending' ? 'Проверить черновик Диадока' : 'Сохранить черновик Диадока';
    } else {
      primary.textContent = state.onec === 'pending' ? 'Проверить счёт в 1С' : 'Выставить счёт';
    }
    if (confirming) back.textContent = 'К черновику';
    else back.textContent = 'К отбору';
  }

  async function saveDraft(id, revision, requestId, tripIds) {
    return request({action:'save', id, revision, request:requestId, trips:tripIds, edits:Object.fromEntries(edits), billingGroup});
  }

  function activate(documentState, opener, fromSelection = false) {
    state = documentState;
    source = opener;
    edits.clear();
    confirming = false;
    editing = state.canPrepare && ['ready','rejected'].includes(state.onec);
    if (fromSelection || editing) {
      resume.id = state.id;
      resume.revision = state.revision;
    }
    if (editing) {
      chosen.clear();
      for (const sourceLine of state.details.tripSources) chosen.add(sourceLine.record);
      for (const check of checks) check.checked = chosen.has(Number(check.value));
      remember();
    }
    setPageDraft(state.id);
    render();
    if (!dialog.open) dialog.showModal();
    title.focus();
  }

  function markIssued(previousStatus) {
    if (['ready','rejected'].includes(state.onec)) return;
    if (resume.id === state.id) {
      delete resume.id;
      delete resume.request;
    }
    const newIssue = ['ready','rejected'].includes(previousStatus);
    const diadocStates = {ready:'Ожидает',pending:'Проверяем результат',rejected:'Ошибка сохранения',saved:'Сохранён'};
    for (const id of new Set(state.details.tripSources.map(line => line.record))) {
      const row = grid.querySelector('[data-trip-billing-row="' + id + '"]');
      if (!row) continue;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'vitrine-client-relations-cell';
      button.dataset.billingOpen = state.id;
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
        if (check) check.closest('label').replaceWith(document.createTextNode(check.closest('label').textContent.trim()));
        status.textContent = reserved ? 'Услуги зарезервированы' : 'Счёт выставлен';
        row.querySelector('[data-column="F"]').textContent = '—';
        chosen.delete(id);
      } else if (previousStatus === 'pending' && !reserved && status.textContent.trim() === 'Услуги зарезервированы') {
        status.textContent = 'Счёт выставлен';
      }
    }
    remember();
  }

  prepare?.addEventListener('click',async () => {
    if (busy) return;
    setBusy(true);
    try {
      if (!resume.request) {
        resume.request = makeRequestId();
        remember();
      }
      activate(await saveDraft(resume.id,resume.revision,resume.request,[...chosen]),prepare,true);
    } catch (error) {
      showError(error);
    } finally { setBusy(false); }
  });

  async function open(id, opener) {
    if (busy) return;
    setBusy(true);
    try { activate(await request(null,id),opener); }
    catch (error) { showError(error); }
    finally { setBusy(false); }
  }

  grid.addEventListener('click', event => {
    const button = event.target.closest('[data-billing-open]');
    if (button) open(button.dataset.billingOpen,button);
  });
  grid.addEventListener('change', event => {
    const check = event.target.closest('[data-billing-select]');
    if (!check) return;
    const id = Number(check.value);
    if (check.checked) chosen.add(id);
    else chosen.delete(id);
    remember();
  });

  async function returnToSelection() {
    if (busy) return;
    if (confirming) {
      confirming = false;
      render();
      primary.focus();
      return;
    }
    setBusy(true);
    try {
      if (editing && edits.size) {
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
  dialog.addEventListener('cancel',event=>{
    event.preventDefault();
    returnToSelection();
  });
  dialog.addEventListener('close',()=>{
    setPageDraft(null);
    if (refreshSelection) {
      resume.restoreSelection = true;
      remember();
      location.reload();
      return;
    }
    if (source?.isConnected && !source.disabled) source.focus();
    else if (source === prepare && chosen.size) prepare.focus();
    else grid.querySelector('[data-billing-open="' + state.id + '"]')?.focus();
  });

  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (!state || busy || primary.hidden || event.submitter !== primary) return;
    setBusy(true);
    try {
      if (['ready','rejected'].includes(state.onec) && !confirming) {
        if (edits.size) {
          const ids = [...new Set(state.details.tripSources.map(line => line.record))];
          state = await saveDraft(state.id,state.revision,null,ids);
          edits.clear();
        }
        confirming = true;
        render();
        title.focus();
        return;
      }
      const previousStatus = state.onec;
      state = await request({action:state.onec === 'saved' ? 'diadoc' : 'issue',id:state.id,
        revision:state.revision,confirmed:confirming});
      confirming = false;
      editing = state.canPrepare && state.onec === 'rejected';
      if (editing && previousStatus==='pending') {
        refreshSelection = true;
        resume.id = state.id;
        resume.revision = state.revision;
        chosen.clear();
        for (const item of state.details.tripSources) chosen.add(item.record);
        remember();
      }
      markIssued(previousStatus);
      render();
      title.focus();
    } catch (error) { showError(error); }
    finally { setBusy(false); }
  });

  const nativeClient = filter.querySelector('select[name="billingClient"]');
  const clientOptions = [...nativeClient.options].map(option=>({value:option.value,label:option.textContent}));
  const picker = window.VitrineSelect.create(clientOptions,nativeClient.value,{
    searchable:true, showLabels:true, floating:true, onSelect:value=>{
      nativeClient.value = value;
      filter.querySelector('input[name="q"]').value = '';
      filter.requestSubmit();
    }
  });
  picker.field.setAttribute('aria-label','Клиент');
  nativeClient.hidden = true;
  nativeClient.after(picker.element);
  if (resume.restoreSelection) {
    delete resume.restoreSelection;
    const target = checks.find(check=>check.checked) || picker.field;
    const workspace = grid.closest('[data-vitrine-tab-workspace]');
    const restoreFocus = () => target.focus({preventScroll:true});
    if (workspace?.inert || workspace?.hidden) {
      const observer = new MutationObserver(() => {
        if (workspace.inert || workspace.hidden) return;
        observer.disconnect();
        restoreFocus();
      });
      observer.observe(workspace,{attributes:true,attributeFilter:['inert','hidden']});
    } else {
      restoreFocus();
    }
  }
  remember();
  if (Number(grid.dataset.draft)) open(grid.dataset.draft,null);
})();
