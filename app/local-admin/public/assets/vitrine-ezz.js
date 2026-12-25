(() => {
  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;
  const controls = new WeakMap();
  const fieldHelp = new WeakMap();

  function createFieldHelp(dialog) {
    let open;
    function clearButton(button) {
      button.setAttribute('aria-expanded', 'false');
      button.removeAttribute('aria-controls');
    }
    function close(restoreFocus = false) {
      if (!open) return;
      const {button, balloon} = open;
      open = null;
      clearButton(button);
      balloon.close();
      if (restoreFocus && button.getClientRects().length) button.focus({preventScroll:true});
    }
    function field(label, help, id) {
      if (!help) return null;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'vitrine-field-icon';
      button.textContent = '?';
      button.dataset.ezzFieldHelpControl = '';
      button.setAttribute('aria-label', 'Как заполняется поле «' + label + '»');
      button.setAttribute('aria-expanded', 'false');
      button.addEventListener('click', () => {
        const wasOpen = open?.button === button;
        close();
        if (wasOpen) return;

        const content = document.createElement('div');
        content.id = id + '-help';
        const lines = [help.source && 'Источник — ' + help.source, help.text].filter(Boolean);
        for (const text of lines) {
          const line = document.createElement('div');
          line.textContent = text;
          content.append(line);
        }
        const balloon = window.PlanexNotifications?.show({
          tone:'info', title:label, message:lines.join(' '), content,
          persistent:true,
          onDismiss() {
            if (open?.button !== button) return;
            open = null;
            clearButton(button);
          },
        });
        if (!balloon) return;
        open = {button, balloon};
        button.setAttribute('aria-expanded', 'true');
        button.setAttribute('aria-controls', content.id);
      });
      return button;
    }
    dialog.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !event.defaultPrevented && open) {
        event.preventDefault();
        close(true);
      }
    });
    dialog.addEventListener('beforetoggle', event => {
      if (event.target === dialog && event.newState === 'closed') close();
    });
    return {field, close};
  }

  function helpForField(dialog, label, key, id) {
    const {helper, tips} = fieldHelp.get(dialog);
    return helper.field(label, tips[key.replace(/^points\.[1-9]\d*\./,'points.unload.')], id);
  }

  function closeDialog(dialog) {
    fieldHelp.get(dialog)?.helper.close();
    dialog.close();
  }

  function fieldControl(element, helpButton) {
    if (!helpButton) return element;
    const wrapper = document.createElement('div');
    wrapper.className = 'vitrine-ezz-field-control';
    wrapper.append(element, helpButton);
    return wrapper;
  }
  const canChangeForm = model => model.editable || model.preview;
  const request = async (url, body, signal) => {
    const options = {headers: {'Accept': 'application/json'}, cache: 'no-store', signal};
    if (body) {
      options.method = 'POST';
      options.headers['Content-Type'] = 'application/json';
      options.headers['X-CSRF-Token'] = csrf();
      options.body = JSON.stringify(body);
    }
    const response = await fetch(url, options);
    const result = await response.json();
    if (!response.ok) {
      const error = result.error;
      throw Object.assign(new Error(error?.message || 'Не удалось прочитать данные ЭЗЗ.'), error?.details, {code:error?.code});
    }
    return result;
  };
  const tripButtons = id => [...document.querySelectorAll('[data-ezz-open]')]
    .filter(button => button.dataset.ezzOpen === String(id));
  function showStatusColor(button,color) {
    const cell=button.closest('td[data-column="EZS"]');
    if (!cell) return;
    button.toggleAttribute('data-ezz-document',Boolean(color));
    button.classList.toggle('vitrine-tariff-back',!color);
    paintStatusColor(cell,color);
  }
  function paintStatusColor(cell,color) {
    cell.classList.toggle('has-status-color',Boolean(color));
    if (color) {
      cell.dataset.statusColor=color;
      cell.style.setProperty('--status-fill',color);
    } else {
      delete cell.dataset.statusColor;
      cell.style.removeProperty('--status-fill');
    }
    window.VitrineDisplay?.paintCell(cell);
  }
  function showDocumentStatus(button, label, color, code) {
    if (button.textContent !== label) button.textContent = label;
    button.removeAttribute('data-ezz-complete');
    button.removeAttribute('aria-label');
    button.toggleAttribute('data-ezz-discrepancy', code==='discrepancy');
    showStatusColor(button,color);
  }
  function showReadiness(button,percent) {
    const label=percent+'%';
    button.removeAttribute('data-ezz-discrepancy');
    showStatusColor(button,null);
    if (button.textContent!==label) button.textContent=label;
    button.setAttribute('aria-label','Готовность ЭЗЗ '+label+', открыть карточку');
    button.toggleAttribute('data-ezz-complete',percent===100);
  }
  const detailUrl = (dialog, id, repeatToken) => dialog.dataset.endpoint + '?recordId=' + encodeURIComponent(id)
    + (repeatToken ? '&repeat=' + encodeURIComponent(repeatToken) : '');
  const notify = message => window.PlanexNotifications?.show({tone: 'danger', message});
  const eventTime = new Intl.DateTimeFormat('ru-RU', {dateStyle:'short',timeStyle:'medium',timeZone:'Europe/Moscow'});
  const sourceFields = {
    carrier:['carrierName','carrierInn','carrierBox','recipientParticipant','carrierPhone'],
    loading:['supplyAddress','supplyTime','points.0.address','points.0.owner','points.0.ownerInn','points.0.time'],
    loadingOwner:['points.0.owner','points.0.ownerInn'],
    planDate:['supplyTime','points.0.time'],
    container:['number'],
    cargo:['cargoName','cargoPlaces','cargoGross','cargoNet','cargoPackaging'],
    shipper:['creator','shipperName','shipperInn','shipperBox','senderParticipant','shipperPhone'],
    vehicle:['vehicleType','vehicleWeight','vehicleVolume','sanitary','food','other']
  };
  const carrierContract = ['contractName','contractNumber','contractDate'];
  const duplicateLabels = {
    number:'Этот номер ЭЗЗ уже занят. Укажите свободный номер.',
    container:'По этому контейнеру найдена заявка с другим номером. Сверьте перевозку.'
  };
  const placeDimensions = ['cargoLength','cargoWidth','cargoHeight'];
  const reviewHint = 'Сверьте обновлённое поле.';
  const requiredHint = 'Заполните поле.';

  function carrierFieldChanged(previous, current, key) {
    if (previous?.revision.carrier === current.revision.carrier) return false;
    if (!previous || previous.carrier !== current.carrier) return true;
    if (previous.carrierFields) return previous.carrierFields[key] !== current.carrierFields?.[key];
    if (previous.revision.carrier === current.nativeCarrierRevision) return current.archiveCarrierFields?.includes(key) ?? true;
    return true;
  }

  function showHistory(dialog, history) {
    const control = controls.get(dialog);
    const snapshot=JSON.stringify(history);
    if (control.historySnapshot===snapshot) return;
    control.historySnapshot=snapshot;
    const rows = history.map(event => {
      const row = document.createElement('tr');
      row.insertCell().textContent = event.title;
      const description=row.insertCell();
      if (event.comparison) {
        const label=document.createElement('strong');
        label.dataset.ezzHistoryDiscrepancy='';
        label.textContent=event.label;
        description.append(label);
        for (const {field,assigned,confirmed} of event.comparison) {
          const difference=document.createElement('div');
          const name=document.createElement('b');
          name.textContent=field;
          difference.append(name,' · Ждали ',assigned || 'не указано');
          difference.append(confirmed ? ' · Получили '+confirmed : ' · В ответе не указано');
          description.append(difference);
        }
      } else {
        description.textContent=event.reason ? event.label + ' · ' + event.reason : event.label;
      }
      const cell = row.insertCell();
      const timestamp = event.signedAt === undefined ? event.observedAt : event.signedAt;
      if (timestamp) {
        const time = document.createElement('time');
        time.dateTime = timestamp;
        time.textContent = eventTime.format(new Date(timestamp));
        cell.append(time);
      } else {
        cell.textContent = '—';
      }
      return row;
    });
    dialog.querySelector('[data-ezz-events]').replaceChildren(...rows);
    dialog.querySelector('[data-ezz-history]').hidden = rows.length===0;
  }

  function setStatus(dialog, message, detail = '') {
    const status = dialog.querySelector('[data-ezz-status]');
    const text = status.querySelector('[data-ezz-status-text]');
    const tail = status.querySelector('[data-ezz-status-detail]');
    status.hidden = !message;
    if (text.textContent !== message) text.textContent = message;
    const suffix = detail ? ' · ' + detail : '';
    if (tail.textContent !== suffix) tail.textContent = suffix;
  }

  function showGridState(model) {
    if (model.repeatPreparation) return;
    for (const button of tripButtons(model.recordId)) {
      button.toggleAttribute('data-ezz-replacement',model.statusCode==='replacement');
      if (model.state || model.pendingRemote || model.pendingSend || model.statusCode==='replacement') {
        showDocumentStatus(button,model.label,model.statusColor,model.statusCode);
      }
      else if (Number.isInteger(model.readiness)) showReadiness(button,model.readiness);
    }
  }

  function showState(dialog, model, opening = false) {
    const control = controls.get(dialog);
    const showHistoryStatus = !model.reconciliation && !model.editable && !model.pendingRemote && !model.pendingSend
      && ['accepted','sent','discrepancy'].includes(model.statusCode) && model.history.length > 0;
    const label = model.statusCode!=='discrepancy' && (model.state || model.pendingRemote) ? model.label : '';
    const link = dialog.querySelector('[data-ezz-provider]');
    const opensLogistics = model.providerUrl === 'https://logist.kontur.ru/';
    link.hidden = !model.providerUrl || Boolean(control.sourceChanges);
    const inline = !showHistoryStatus && !link.hidden && model.statusCode === 'accepted' && opensLogistics;
    const inlineSlot = dialog.querySelector('[data-ezz-provider-inline]');
    const close = dialog.querySelector('[data-ezz-close]');
    const error = dialog.querySelector('[data-ezz-error]');
    if (showHistoryStatus && link.nextElementSibling !== close) close.before(link);
    if (inline && link.parentElement !== inlineSlot) inlineSlot.append(link);
    if (!showHistoryStatus && !inline && link.previousElementSibling !== error) error.after(link);
    if (model.providerUrl) {
      link.href = model.providerUrl;
      link.textContent = model.state === 'archived' ? 'Скачать оригинал из архива'
        : model.providerUrl === 'https://diadoc.kontur.ru/' ? 'Открыть Диадок'
        : opensLogistics ? 'Открыть Контур.Логистику'
        : model.state === 'draft' ? 'Открыть учебный черновик' : 'Открыть учебный документ';
    }
    else link.removeAttribute('href');
    if (opening || !control.sourceChanges || !model.editable) {
      const duplicate = duplicateLabels[model.duplicate] ?? '';
      const detail = [model.reason, model.sourceMessage, duplicate].filter(Boolean).join(' · ');
      const message = showHistoryStatus ? ''
        : model.preview ? duplicate : [label, inline ? '' : detail].filter(Boolean).join(' · ');
      setStatus(dialog, message, inline ? detail : '');
    }
    showGridState(model);
    const repeat = dialog.querySelector('[data-ezz-repeat]');
    repeat.hidden = !model.repeatToken;
    repeat.textContent = model.reconciliation ? 'Оформить замену' : 'Повторная отправка';
    const rollback = dialog.querySelector('[data-ezz-rollback]');
    rollback.hidden = !model.canRollback || Boolean(control.confirmSend);
    rollback.textContent = control.confirmRollback ? 'Подтвердить удаление' : (model.pendingSend ? 'Отменить черновик' : 'Откатить черновик');
    const send=dialog.querySelector('[data-ezz-send]');
    send.hidden = (!model.editable && !model.pendingSend) || Boolean(control.confirmRollback);
    send.textContent=model.sendRequiresReview ? 'Отправка после сверки ЭЗЗ'
      : model.pendingSend ? (control.confirmSend ? 'Подтвердить повтор' : 'Повторить отправку')
      : (control.confirmSend ? 'Подписать и отправить' : 'Отправить');
    dialog.querySelector('[data-ezz-action-cancel]').hidden = !control.confirmRollback && !control.confirmSend;
    showHistory(dialog, model.history);
  }

  function setFieldError({hint}, issue) {
    hint.textContent = issue || '';
    hint.hidden = !issue;
  }

  function updateProgress(dialog) {
    const control=controls.get(dialog);
    const {fields, sections, model, validationGroups} = control;
    const counts = new Map([...sections.keys()].map(group => [group, {filled:0, total:0, invalidOptional:false}]));
    for (const {field, group, required, read, hint} of fields.values()) {
      const count = counts.get(group);
      const filled = Boolean(String(read() ?? '').trim());
      const missing = field.hasAttribute('aria-required') && !filled;
      field.toggleAttribute('data-ezz-missing', missing);
      if (missing || hint.textContent) field.setAttribute('aria-invalid', 'true');
      else field.removeAttribute('aria-invalid');
      const invalid = hint.textContent && hint.textContent !== reviewHint;
      if (!required) {
        if (invalid) count.invalidOptional = true;
        continue;
      }
      count.total += 1;
      if (filled && !invalid) count.filled += 1;
    }
    for (const [group, {indicator}] of sections) {
      const {filled,total,invalidOptional} = counts.get(group);
      const checking = validationGroups?.has(group);
      const complete = filled === total && !invalidOptional && !checking;
      const percent = complete ? 100 : total ? Math.min(99, Math.floor(100 * filled / total)) : 99;
      indicator.hidden = !canChangeForm(model);
      indicator.textContent = percent + '%';
      indicator.setAttribute('aria-label', 'Заполнено ' + filled + ' из ' + total + ' обязательных полей, ' + percent + '%' +
        (checking ? ', проверка полей' : invalidOptional ? ', проверьте необязательные поля' : ''));
      indicator.classList.toggle('is-complete', complete);
    }
    const allReady = [...counts].every(([group,{filled,total,invalidOptional}]) =>
      filled===total && !invalidOptional && !validationGroups?.has(group));
    const save = dialog.querySelector('[data-ezz-save]');
    save.disabled = Boolean(control.saving || control.confirmRollback || control.confirmSend || (model.editable && !control.sourceChanges
      && !model.pendingRemote && (!allReady || (!model.state && model.duplicate==='number'))));
    const send=dialog.querySelector('[data-ezz-send]');
    send.disabled = Boolean(control.saving || control.confirmRollback || !model.sendEnabled || (!model.pendingSend && (!allReady || control.sourceChanges
      || model.pendingRemote || (!model.state && model.duplicate==='number'))));
    if (model.editable && !allReady && !control.saving && !control.confirmSend && !control.confirmRollback && !control.sourceChanges) {
      send.title='Заполните обязательные поля до 100%';
      save.title='Заполните обязательные поля до 100%';
    } else {
      save.title='';
      send.title=model.sendEnabled ? '' : 'Подписание и отправка ЭЗЗ ещё не подключены';
    }
    if (model.sendRequiresReview) send.title='Сверьте ЭЗЗ с текущим назначением рейса';
    if (!model.state && model.duplicate==='number' && !control.sourceChanges) {
      save.title=send.title=duplicateLabels.number;
    }
    const status=dialog.querySelector('[data-ezz-status-text]');
    const readinessHint='Заполните обязательные поля до 100%';
    if (model.editable && !model.state && !control.sourceChanges && !control.saving && !control.confirmSend && !control.confirmRollback) {
      if (!allReady && !status.textContent) setStatus(dialog,readinessHint);
      else if (allReady && status.textContent===readinessHint) setStatus(dialog,'');
    }
    dialog.querySelector('[data-ezz-rollback]').disabled=control.saving;
  }

  function renderErrors(dialog, errors, focus = false) {
    const {fields, model, sourcePickers}=controls.get(dialog);
    let first;
    for (const [key, item] of fields) {
      const issue = key==='number' && !model.state && model.duplicate==='number'
        ? duplicateLabels.number : errors?.[key];
      const visibleIssue = !focus && issue === requiredHint ? '' : issue;
      setFieldError(item, visibleIssue);
      if (visibleIssue) first ??= item.field;
    }
    updateProgress(dialog);
    for (const sync of sourcePickers) sync();
    if (focus && first) {
      first.closest('details').open = true;
      first.focus();
    }
  }

  function fieldValue(data, key) {
    const [name, index, fieldName] = key.split('.');
    return index === undefined ? data[name] : data[name]?.[index]?.[fieldName];
  }

  function appendSourcePicker(dialog, anchor, title, helpKey, choices, eligible, selectable = () => true) {
    if (!choices?.length) return;
    const control = controls.get(dialog);
    const {fields} = control;
    const contractOptions = new Map();
    if (anchor === 'contractNumber') {
      const formatDate = date => date.split('-').reverse().join('.');
      const labelCount = new Map();
      const labels = choices.map(({id,label,expires,fields:{contractName,contractNumber,contractDate}}) => {
        if (!contractNumber || !contractDate) return {id,label};
        const short = contractNumber + ' от ' + formatDate(contractDate);
        const name = contractName && contractName !== short && contractName !== contractNumber ? contractName : '';
        const full = [short,name,expires && 'до ' + formatDate(expires)].filter(Boolean).join(' · ');
        labelCount.set(short,(labelCount.get(short) ?? 0) + 1);
        return {id,label:contractName ? full : label,short};
      });
      const usedDisplays = new Set();
      for (const {id,label,short} of labels) {
        const base = labelCount.get(short) === 1 ? short : label;
        let display = base, version = 1;
        while (usedDisplays.has(display)) display = base + ' (' + (++version) + ')';
        usedDisplays.add(display);
        contractOptions.set(id,{value:id,label:version === 1 ? label : label + ' (' + version + ')',display});
      }
    }
    const valueOf = key => String(fields.get(key)?.read() ?? '').trim();
    const write = values => {
      const changed = Object.entries(values).map(([key,value]) => {
        const input = fields.get(key).field;
        input.value = value;
        return input;
      });
      for (const input of changed) input.dispatchEvent(new Event('input',{bubbles:true}));
    };
    const reset = () => {
      const current = control.selectedSources[anchor];
      if (!current) return;
      delete control.selectedSources[anchor];
      const keys = Object.keys(current.values).filter(key => valueOf(key) === current.values[key]);
      const highDefaults=anchor==='cargoLength' && control.model.context?.containerType==='40' ? control.model.sourceData : null;
      write(Object.fromEntries(keys.map(key => [key,highDefaults && placeDimensions.includes(key) ? highDefaults[key]??'' : ''])));
    };
    const getOptions = () => {
      const current = control.selectedSources[anchor];
      return [{value:'',label:current ? 'Сбросить выбор' : 'Выберите'},
        ...choices.filter(selectable).map(({id,label}) => contractOptions.get(id) ?? {value:id,label})];
    };
    let options = getOptions();
    const selected = () => {
      const current = control.selectedSources[anchor];
      if (anchor === 'contractNumber' && current && Object.keys(current.values).length < 2) return '';
      if (options.some(option => option.value === current?.id)) return current.id;
      if (anchor !== 'cargoLength' || control.model.context?.containerType !== '40') return '';
      // Display the applied default without recording a manual selection or changing the number of places.
      const high = choices.find(option => option.id === '40-2.896');
      return high && placeDimensions.every(key => valueOf(key) === high.fields[key]) ? high.id : '';
    };
    const picker = VitrineSelect.create(options, selected(), {searchable:false,showLabels:true,floating:true,onSelect(value) {
      if (control.sourceChanges) return;
      if (!value) {
        reset();
        return;
      }
      const option = choices.find(choice => choice.id === value);
      if (!option || !eligible() || !selectable(option)) return;
      const values = {...option.fields};
      // An existing AJ value belongs to the trip even when choosing its container subtype.
      if (anchor === 'cargoLength' && valueOf('cargoPlaces') === option.fields.cargoPlaces
        && !control.selectedSources[anchor]?.values.cargoPlaces) delete values.cargoPlaces;
      control.selectedSources[anchor] = {id:option.id,values,chosen:true};
      write(option.fields);
    }});
    const wrapper = document.createElement('div');
    wrapper.className = 'vitrine-invoice-field vitrine-ezz-source-picker';
    wrapper.toggleAttribute('data-ezz-contract-picker', anchor === 'contractNumber');
    const label = document.createElement('label');
    label.className = 'field-label';
    label.textContent = title;
    picker.field.id = 'ezz-source-' + anchor;
    label.htmlFor = picker.field.id;
    const helpButton = helpForField(dialog, title, helpKey, picker.field.id);
    const entry = document.createElement('div');
    entry.className = 'vitrine-ezz-field-entry';
    entry.append(fieldControl(picker.element, helpButton));
    wrapper.append(label,entry);
    fields.get(anchor).field.closest('.vitrine-invoice-party-fields').append(wrapper);
    control.sourcePickers.push(() => {
      const current = control.selectedSources[anchor];
      const canChooseSource = canChangeForm(control.model) && !control.sourceChanges;
      const active = canChooseSource && eligible();
      if (canChooseSource && current && (!active || !choices.some(option => option.id === current.id && selectable(option)))) {
        reset();
      }
      const next = getOptions();
      const different = next.length !== options.length
        || next.some((option,index) => option.label !== options[index]?.label || option.value !== options[index]?.value);
      options = next;
      const value = selected();
      if (different || picker.resolveValue() !== value) picker.replaceOptions(options,value);
      const visible = active && options.length > 1;
      if (!visible && wrapper.contains(document.activeElement)) {
        dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
      }
      wrapper.hidden = !visible;
      if (anchor === 'contractNumber') {
        picker.field.title = value ? options.find(option => option.value === value)?.label ?? '' : '';
        const displaySelection = visible && Boolean(value) && carrierContract.every(key =>
          valueOf(key) && !fields.get(key).field.hasAttribute('aria-invalid'));
        wrapper.toggleAttribute('data-ezz-contract-selected', displaySelection);
        for (const key of carrierContract) fields.get(key).container.hidden = displaySelection;
      }
    });
  }

  function renderComparison(dialog, model) {
    const review = model.reconciliation;
    const section = dialog.querySelector('[data-ezz-compare-template]').content.firstElementChild.cloneNode(true);
    dialog.querySelector('[data-ezz-fields]').append(section);
    const table = section.querySelector('table');
    const header = table.tHead.insertRow();
    const heading = (row, label, scope) => {
      const th = document.createElement('th');
      th.scope = scope;
      th.textContent = label;
      row.append(th);
      return th;
    };
    heading(header,'Данные','col');
    heading(header,'Рейс №' + model.rowNumber,'col');
    for (const doc of review.documents) heading(header,doc.active ? 'Актуальная · ' + doc.number : doc.number,'col');
    const addRow = (label, current, getValue, field) => {
      const row = table.tBodies[0].insertRow();
      heading(row,label,'row');
      row.insertCell().textContent = current || '—';
      for (const doc of review.documents) {
        const cell = row.insertCell();
        const value = getValue(doc);
        cell.textContent = value || 'Нет данных';
        if (doc.different.includes(field)) cell.dataset.ezzHistoryDiscrepancy = '';
      }
    };
    addRow('Статус','',doc => doc.status);
    addRow('Отправлена, МСК','',doc => doc.issuedAt ? eventTime.format(new Date(doc.issuedAt)) : '');
    addRow('Источник назначения','Текущий рейс',doc => doc.fromTrip ? 'Рейс при отправке'
      : doc.values.driver || doc.values.tractor ? 'Ответ перевозчика' : 'Нет сведений о назначении');
    for (const [field,label] of Object.entries(review.labels)) {
      addRow(label,review.current[field],doc => doc.values[field],field);
    }
  }

  function renderFields(dialog, model) {
    const host = dialog.querySelector('[data-ezz-fields]');
    const control = controls.get(dialog);
    const {fields, sections} = control;
    const editableFields = canChangeForm(model);
    control.sourcePickers = [];
    const opening = sections.size === 0;
    for (const {calendar} of fields.values()) calendar?.close();
    const expanded = [...sections].find(([, item]) => item.section.open)?.[0];
    fields.clear();
    sections.clear();
    fieldHelp.get(dialog).helper.close();
    host.replaceChildren();
    if (model.reconciliation) {
      renderComparison(dialog,model);
      return;
    }
    for (const definition of model.fields) {
      const {key, group, label, type, max, required, options} = definition;
      const value = fieldValue(model.data, key);
      if (!editableFields && !value) continue;
      if (!sections.has(group)) {
        const section = document.createElement('details');
        section.className = 'vitrine-invoice-party';
        section.name = 'ezz-draft-section';
        section.open = opening ? sections.size === 0 : group === expanded;
        const summary = document.createElement('summary');
        summary.tabIndex = 0;
        summary.textContent = group;
        const indicator = document.createElement('strong');
        indicator.dataset.ezzProgress = '';
        indicator.hidden = true;
        const block = document.createElement('div');
        block.className = 'vitrine-invoice-party-fields';
        block.toggleAttribute('data-ezz-party', group === 'Контрагенты');
        summary.append(' ', indicator);
        section.append(summary, block);
        host.append(section);
        sections.set(group, {section, block, indicator});
      }
      const container = document.createElement('div');
      container.className = 'vitrine-invoice-field';
      if (['uuid','participant'].includes(type) || ['creator','shipperName','carrierName'].includes(key)) {
        container.toggleAttribute('data-ezz-wide', true);
      }
      const caption = document.createElement('label');
      caption.className = 'field-label';
      const hint = document.createElement('small');
      hint.className = 'vitrine-invoice-difference';
      const id = 'ezz-' + key;
      caption.htmlFor = id;
      caption.textContent = label + (editableFields ? (required ? ' *' : ' (необязательно)') : '');
      const helpKey = model.state === 'archived' && ['number','date'].includes(key) ? 'archive.' + key : key;
      const helpButton = helpForField(dialog, label, helpKey, id);
      hint.id = id + '-error';
      const sourceValue = fieldValue(model.sourceData ?? {}, key);
      const boxConfirmed = key === 'carrierBox' && model.state && (!model.sourceReview
        || !carrierFieldChanged(model.draftSourceStamp, model.sourceStamp, key));
      const note = key === 'carrierBox' && editableFields && sourceValue && model.sourceNotes?.carrierBox && !boxConfirmed
        ? document.createElement('small') : null;
      if (note) {
        note.id = id + '-source';
        note.className = 'vitrine-invoice-difference';
        note.textContent = model.sourceNotes[key];
        note.hidden = sourceValue !== value;
      }
      const entry = document.createElement('div');
      entry.className = 'vitrine-ezz-field-entry';
      container.append(caption, entry);
      let field;
      let element;
      let read;
      const editable = editableFields && !(model.state && key === 'shipperBox');
      if (options && editable) {
        const choices = [{value:'', label:'Выберите'}, ...Object.entries(options).map(([code, title]) => ({
          value:code, label:title
        }))];
        const select = VitrineSelect.create(choices, value || '', {searchable:false,showLabels:true,floating:true});
        field = select.field;
        read = select.resolveValue;
        element = select.element;
      } else {
        field = document.createElement('input');
        field.className = 'field-input';
        field.type = editable && ['date','datetime-local'].includes(type) ? type : 'text';
        field.value = options && !editable ? options[value] || value || '' : value || '';
        field.maxLength = ['integer','decimal'].includes(type) ? max+Math.floor(max/3) : max;
        field.readOnly = !editable;
        if (type === 'integer' || type === 'decimal') field.inputMode = type === 'integer' ? 'numeric' : 'decimal';
        read = () => field.value;
        if (field.value.length > 35) field.title = field.value;
        element = field;
      }
      entry.append(fieldControl(element, helpButton));
      field.id = id;
      field.setAttribute('aria-describedby', note && !note.hidden ? hint.id + ' ' + note.id : hint.id);
      if (required && editable) field.setAttribute('aria-required', 'true');
      if (note) entry.append(note);
      entry.append(hint);
      sections.get(group).block.append(container);
      const calendar = ['date','datetime-local'].includes(field.type)
        ? window.VitrineCalendar?.attach(dialog, field, {required, canOpen:() => !field.readOnly})
        : null;
      if (calendar) calendar.toggle.setAttribute('aria-label', 'Открыть календарь — ' + label);
      fields.set(key, {field, hint, read, group, required, note, sourceValue, container, calendar});
    }
    if (editableFields) {
      const value = key => String(fields.get(key)?.read() ?? '').trim();
      appendSourcePicker(dialog,'contractNumber','Договор перевозки из 1С','contractSelection',model.contractChoices,
        () => ['shipperInn','shipperBox','carrierInn'].every(key => value(key) === model.sourceData?.[key]),
        option => option.fields.contractDate <= value('date') && (!option.expires || option.expires >= value('date')));
      appendSourcePicker(dialog,'cargoLength','Грузовое место по маркировке контейнера','containerSelection',model.containerPlaceChoices,
        () => ['', '1'].includes(value('cargoPlaces')) && value('cargoPackaging') === 'CN');
    }
    renderErrors(dialog, canChangeForm(model) ? model.errors : {});
    if (!model.state && model.duplicate==='number' && fields.has('number')) {
      fields.get('number').field.closest('details').open=true;
    }
    const saveButton=dialog.querySelector('[data-ezz-save]');
    saveButton.hidden = model.preview || (!model.editable && !model.pendingRemote);
    saveButton.textContent = model.pendingRemote ? 'Проверить сохранение' : model.state==='draft' ? 'Сохранить черновик' : 'Черновик';
    updateProgress(dialog);
  }

  function showSourceReview(dialog, changes, message) {
    const error = dialog.querySelector('[data-ezz-error]');
    error.hidden = false;
    error.textContent = message + ' Где проверить: ' + Object.values(changes).join('; ') + '.';
    dialog.querySelector('[data-ezz-provider]').hidden = true;
    dialog.querySelector('[data-ezz-save]').textContent = 'Обновить данные рейса';
    for (const sync of controls.get(dialog).sourcePickers) sync();
    return error.textContent;
  }

  function render(dialog, model, reviewed = false) {
    const control = controls.get(dialog);
    control.model = model;
    control.confirmRollback = false;
    control.confirmSend = false;
    clearTimeout(control.validationTimer);
    control.validationFailed=false;
    control.validationGroups = new Set();
    control.validationRevision = (control.validationRevision ?? 0) + 1;
    control.selectedSources = Object.fromEntries(Object.entries(model.selectedSources ?? {}).map(([name,{id,keys,chosen}]) =>
      [name,{id,chosen,values:Object.fromEntries(keys.map(key => [key,fieldValue(model.data,key)]))}]));
    control.sourceStamp = !reviewed && model.sourceReview ? model.draftSourceStamp ?? {revision:{},points:[]} : model.sourceStamp;
    control.sourceChanges = !reviewed ? model.sourceReview?.changes : null;
    control.reviewToken = reviewed ? model.sourceReview?.token : null;
    control.verifiedFields = new Set();
    const date = model.planDate?.split('-').reverse().join('.');
    const displayed = ['Рейс ' + model.rowNumber, model.container, date];
    if (model.context?.containerType) displayed.push('Тип КТК ' + model.context.containerType);
    if (model.context?.slot) displayed.push('Слот рейса ' + model.context.slot);
    if (model.context?.time) displayed.push('Время рейса ' + model.context.time);
    if (model.context?.driver) displayed.push(model.context.driver);
    if (model.context?.vehicle) displayed.push(model.context.vehicle);
    const summary = dialog.querySelector('[data-ezz-summary]');
    summary.textContent = displayed.filter(Boolean).join(' · ');
    summary.hidden = false;
    const error = dialog.querySelector('[data-ezz-error]');
    error.hidden = true;
    error.textContent = '';
    showState(dialog, model, true);
    renderFields(dialog, model);
    if (control.sourceChanges) {
      showSourceReview(dialog, control.sourceChanges, model.draftSourceStamp
        ? 'Рейс изменился после сохранения этой версии.' : 'У этой версии нет сохранённой сверки с рейсом.');
    }
    if ((model.carrierNameLookup || model.carrierBoxLookup) && !control.lookupCarrierFields) {
      control.lookupCarrierFields = true;
      void resolveCarrierFields(dialog, control, model);
    }
  }

  async function open(dialog, button) {
    if (dialog.open) return;
    if (!fieldHelp.has(dialog)) {
      let tips;
      try {
        tips = JSON.parse(dialog.dataset.ezzHelp || '{}');
      } catch {
        tips = {};
      }
      fieldHelp.set(dialog, {helper:createFieldHelp(dialog), tips:tips ?? {}});
    }
    const previous = controls.get(dialog);
    clearTimeout(previous?.validationTimer);
    previous?.load.abort();
    for (const {calendar} of previous?.fields.values() ?? []) calendar?.close();
    fieldHelp.get(dialog).helper.close();
    const control = {id: button.dataset.ezzOpen, button, load:new AbortController(), fields:new Map(), sections:new Map(), saving:false};
    controls.set(dialog, control);
    dialog.querySelector('[data-ezz-fields]').replaceChildren();
    const summary = dialog.querySelector('[data-ezz-summary]');
    summary.textContent = '';
    summary.hidden = true;
    const errorBox = dialog.querySelector('[data-ezz-error]');
    errorBox.hidden = true;
    errorBox.textContent = '';
    setStatus(dialog, 'Загрузка…');
    dialog.querySelector('[data-ezz-provider]').hidden = true;
    dialog.querySelector('[data-ezz-history]').hidden = true;
    dialog.querySelector('[data-ezz-save]').hidden = true;
    dialog.querySelector('[data-ezz-rollback]').hidden = true;
    dialog.querySelector('[data-ezz-action-cancel]').hidden = true;
    dialog.querySelector('[data-ezz-send]').hidden = true;
    dialog.querySelector('[data-ezz-repeat]').hidden = true;
    let shown=false;
    const isCurrent=()=>dialog.isConnected && controls.get(dialog)===control && !control.load.signal.aborted && (!shown || dialog.open);
    const show=()=>{
      if (!isCurrent() || shown) return;
      dialog.showModal();
      shown=true;
    };
    const loadingTimer=setTimeout(show,200);
    try {
      const model = await request(detailUrl(dialog, control.id), undefined, control.load.signal);
      if (isCurrent()) {
        show();
        render(dialog, model);
        if (model.preview && model.loadingOwnerLookup && model.data.points[0]?.ownerInn && !model.data.points[0]?.owner) scheduleLoadingOwners();
        if (model.remoteRefresh) void refresh();
      }
    } catch (error) {
      if (isCurrent()) {
        setStatus(dialog, error.message);
        show();
      }
    } finally {
      clearTimeout(loadingTimer);
    }
  }

  async function repeatAfterRefusal(dialog) {
    const control = controls.get(dialog);
    const button = dialog.querySelector('[data-ezz-repeat]');
    if (!control?.model?.repeatToken || control.saving) return;
    control.saving = button.disabled = true;
    const errorBox = dialog.querySelector('[data-ezz-error]');
    errorBox.hidden = true;
    try {
      const model = await request(detailUrl(dialog, control.id, control.model.repeatToken), undefined, control.load.signal);
      if (!dialog.open || controls.get(dialog) !== control) return;
      control.lookupCarrierFields = false;
      render(dialog, model);
      dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
    } catch (error) {
      if (dialog.open && controls.get(dialog) === control) {
        errorBox.textContent = error.message;
        errorBox.hidden = false;
      }
    } finally {
      control.saving = button.disabled = false;
      if (dialog.open && controls.get(dialog) === control) updateProgress(dialog);
    }
  }

  function readFields(control) {
    const data = {points: control.model.data.points.map(() => ({}))};
    for (const [key, {read}] of control.fields) {
      const [name, index, fieldName] = key.split('.');
      if (index === undefined) data[name] = read();
      else data.points[index][fieldName] = read();
    }
    return data;
  }

  function schedulePreviewValidation(dialog, control, group, numberChanged) {
    (control.validationGroups ??= new Set()).add(group);
    control.checkDuplicate ||= numberChanged;
    clearTimeout(control.validationTimer);
    const revision = control.validationRevision = (control.validationRevision ?? 0) + 1;
    const isCurrent = () => dialog.open && controls.get(dialog) === control && control.validationRevision === revision;
    control.validationTimer = setTimeout(async () => {
      if (!isCurrent()) return;
      try {
        const checkDuplicate = control.checkDuplicate;
        const result = await request(dialog.dataset.endpoint, {recordId:control.id, action:'validatePreview',
          data:readFields(control), checkDuplicate, repeat:control.model.repeatPreparation ? control.model.replacementToken : undefined});
        if (!isCurrent()) return;
        control.validationGroups.clear();
        control.validationFailed=false;
        control.checkDuplicate = false;
        for (const [key,value] of Object.entries(result.defaults??{})) {
          const item=control.fields.get(key);
          if (item && !String(item.read()??'').trim()) item.field.value=value;
        }
        if (checkDuplicate) {
          control.model.duplicate = result.duplicate;
          showState(dialog, control.model);
        }
        renderErrors(dialog, result.errors);
      } catch (error) {
        if (isCurrent()) {
          if (!control.validationFailed) notify(error.message);
          control.validationFailed=true;
          control.validationTimer=setTimeout(()=>{if (isCurrent()) schedulePreviewValidation(dialog,control,group,numberChanged);},1000);
        }
      }
    }, 250);
  }

  async function refreshSources(dialog, control, data) {
    const enteredNumber=data.number;
    const validationRevision=control.validationRevision;
    const latest = await request(detailUrl(dialog, control.id,
      control.model.repeatPreparation ? control.model.replacementToken : null));
    if (!latest.editable || latest.revision !== control.model.revision) {
      throw new Error('Черновик уже изменился. Откройте актуальный документ.');
    }
    if (control.validationRevision!==validationRevision) throw new Error('Поля изменились. Обновите данные рейса ещё раз.');
    const current = latest.sourceStamp;
    const previous = control.sourceStamp;
    const changed = key => current.revision[key] !== previous.revision[key];
    const changeCarrier = changed('carrier') && previous.carrier !== current.carrier;
    const contractChanged = previous.contractParties
      ? Object.keys(current.contractParties).some(key => previous.contractParties[key] !== current.contractParties[key])
      : changeCarrier || (changed('carrier') && carrierFieldChanged(previous,current,'carrierInn'))
        || (changed('shipper') && (control.model.data.shipperInn || '') !== (latest.sourceData.shipperInn || ''));
    const placesChanged = changed('cargo') && previous.cargo?.cargoPlaces !== current.cargo?.cargoPlaces;
    if (changed('container') || changed('containerCatalog') || placesChanged) {
      const formerDefaults=previous.placeDefaults??{};
      const copied=control.selectedSources.cargoLength?.values ?? (!previous.placeDefaults ? Object.values(previous.containerProfiles??{}).find(profile=>
        Object.entries(profile).every(([key,value])=>data[key]===value)) : null);
      for (const key of placeDimensions) {
        if (copied?.[key] && copied[key]===data[key]) data[key]=latest.context?.containerType==='40' ? latest.sourceData[key] : '';
        else if (formerDefaults[key] && formerDefaults[key]===data[key]) data[key]=latest.sourceData[key] || '';
      }
      if (copied && copied.cargoPlaces===data.cargoPlaces) data.cargoPlaces=latest.sourceData.cargoPlaces || '';
      delete control.selectedSources.cargoLength;
    }
    if (contractChanged) {
      for (const key of carrierContract) data[key] = '';
      delete control.selectedSources.contractNumber;
    }
    const changedVehicleDefaults = new Set(sourceFields.vehicle.filter(key =>
      previous.vehicleDefaults?.[key] && previous.vehicleDefaults[key] === data[key]
      && previous.vehicleDefaults[key] !== current.vehicleDefaults?.[key]));
    const formerShipperInn = control.model.data.shipperInn || '';
    const shipperIdentityChanged = previous.shipperFields
      ? previous.shipperFields.shipperInn !== current.shipperFields?.shipperInn
      : formerShipperInn !== '' && formerShipperInn !== (latest.sourceData.shipperInn || '');
    const changedShipperDefaults = new Set(sourceFields.shipper.filter(key => {
      const formerValue = previous.shipperFields?.[key];
      const currentValue = current.shipperFields?.[key];
      return currentValue !== formerValue && (!data[key] || data[key] === formerValue);
    }));
    const changedPlanDefaults = new Set(['number','supplyTime','points.0.time'].filter(key => {
      const defaultKey = key === 'number' ? 'number' : 'supplyTime';
      const former = previous.planDefaults?.[defaultKey];
      const value = fieldValue(data,key);
      return former !== current.planDefaults?.[defaultKey] && (!value || value === former);
    }));
    const fieldChanged = (group, key) => {
      if (!changed(group)) return false;
      if (group === 'container' || group === 'planDate') return changedPlanDefaults.has(key);
      if (group === 'cargo') return previous.cargo?.[key] !== current.cargo?.[key];
      if (group === 'vehicle') return changedVehicleDefaults.has(key);
      if (group === 'shipper') return shipperIdentityChanged || changedShipperDefaults.has(key);
      return group !== 'carrier' || carrierFieldChanged(previous, current, key);
    };
    for (const [group, keys] of Object.entries(sourceFields)) {
      for (const key of keys) {
        if (!fieldChanged(group,key) || key.startsWith('points.') || (key === 'shipperBox' && latest.state)
          || (key==='number' && latest.replacementToken)) continue;
        data[key] = latest.sourceData[key] || '';
      }
    }
    if (changed('loading')) data.points[0] = latest.sourceData.points[0];
    else {
      if (changed('loadingOwner')) {
        data.points[0].owner = latest.sourceData.points[0].owner || '';
        data.points[0].ownerInn = latest.sourceData.points[0].ownerInn || '';
      }
      if (fieldChanged('planDate','points.0.time')) data.points[0].time = latest.sourceData.points[0].time;
    }
    const replacedStops = new Set();
    if (changed('unloading')) {
      const bySignature = new Map(previous.points.slice(1).map((key, index) => [key, data.points[index+1]]));
      const stops = latest.sourceData.points.slice(1).map((point, index) => {
        const key = current.points[index+1];
        if (key && bySignature.get(key)) return bySignature.get(key);
        replacedStops.add(String(index+1));
        return point;
      });
      data.points = [data.points[0], ...stops];
    }
    if (latest.replacementNumber && !control.numberEdited) data.number=latest.replacementNumber;
    if (data.number!==enteredNumber || data.number!==latest.data.number || data.shipperBox!==latest.data.shipperBox) {
      const checked=await request(dialog.dataset.endpoint,{recordId:control.id,action:'validatePreview',data,checkDuplicate:true,
        repeat:control.model.repeatPreparation ? control.model.replacementToken : undefined});
      if (control.validationRevision!==validationRevision) throw new Error('Поля изменились. Обновите данные рейса ещё раз.');
      latest.duplicate=checked.duplicate;
    }
    const fields = changed('unloading') ? latest.sourceFields : control.model.fields;
    const errors = Object.fromEntries(fields.filter(field => field.required && !fieldValue(data, field.key))
      .map(field => [field.key, requiredHint]));
    const reviewFields = Object.fromEntries(fields.filter(field => {
      const key = field.key;
      const pointIndex = key.match(/^points\.(\d+)\./)?.[1];
      return (pointIndex && replacedStops.has(pointIndex))
        || (contractChanged && carrierContract.includes(key))
        || Object.entries(sourceFields).some(([group, keys]) => keys.includes(key) && fieldChanged(group,key)
          && !(key === 'shipperBox' && latest.state));
    }).map(field => [field.key, reviewHint]));
    render(dialog, {...latest,data,fields,errors:{...reviewFields,...errors},selectedSources:selectedSources(control)}, true);
    setStatus(dialog, 'Данные рейса обновлены. Сверьте поля перед сохранением.');
    renderErrors(dialog, {...reviewFields,...errors}, true);
    if (!Object.keys(reviewFields).length && !Object.keys(errors).length) dialog.querySelector('[data-ezz-close]').focus();
  }

  function selectedSources(control) {
    return Object.fromEntries(Object.entries(control.selectedSources)
      .map(([name,{id,values,chosen}]) => [name,{id,chosen,keys:Object.keys(values)}]));
  }

  async function save(dialog) {
    const control = controls.get(dialog);
    if (!control?.model || control.model.preview || (!control.model.editable && !control.model.pendingRemote) || control.saving
      || dialog.querySelector('[data-ezz-save]').disabled) return;
    const data = readFields(control);
    const button = dialog.querySelector('[data-ezz-save]');
    control.saving = true;
    if (document.activeElement === button) dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
    button.disabled = true;
    try {
      if (control.sourceChanges) {
        await refreshSources(dialog, control, data);
        return;
      }
      const recordId=Number(control.id);
      const checkingSave = control.model.pendingRemote;
      const previousRevision = control.model.revision;
      const body=checkingSave ? {action:'refresh',recordId}
        : draftBody(control,data);
      const model = await request(dialog.dataset.endpoint, body);
      if (dialog.open) {
        if (model.state === 'draft' && !model.pendingRemote && !model.pendingSend && !model.remoteReview
          && (!checkingSave || model.revision > previousRevision)) {
          showGridState(model);
          closeDialog(dialog);
          window.PlanexNotifications?.show({tone:'warning',title:'Черновик ЭЗЗ',message:'Данные сохранены в черновике.'});
          return;
        }
        render(dialog, model);
        const link = dialog.querySelector('[data-ezz-provider]');
        (link.hidden ? dialog.querySelector('[data-ezz-close]') : link).focus();
      }
    } catch (error) {
      if (dialog.open) {
        if (['ezz_pending','ezz_external_version'].includes(error.code)) {
          control.awaitingSave = true;
          control.model.remoteRefresh = true;
        }
        if (error.sourceChanges) {
          control.sourceChanges = error.sourceChanges;
          showSourceReview(dialog, error.sourceChanges, error.message);
          button.disabled = false;
          button.focus();
        } else {
          const errorBox = dialog.querySelector('[data-ezz-error]');
          errorBox.hidden = false;
          errorBox.textContent = error.message;
          if (error.fields) renderErrors(dialog, error.fields, true);
          else notify(error.message);
        }
      }
    } finally {
      control.saving = false;
      if (dialog.open) updateProgress(dialog);
    }
  }

  function draftBody(control,data) {
    return {recordId:Number(control.id),revision:control.model.revision,sourceRevision:control.model.sourceRevision,
      replacementToken:control.model.replacementToken,
      replacementNumber:control.numberEdited ? null : control.model.replacementNumber,
      sourceReview:control.reviewToken,verifiedFields:[...control.verifiedFields],selectedSources:selectedSources(control),data};
  }

  const signingErrorDescriptions = new Map([
    ['800704C7', 'Операция подписания отменена.'],
    ['80090016', 'КриптоПро не нашёл контейнер закрытого ключа.'],
    ['800B0101', 'Срок действия сертификата истёк или ещё не наступил.'],
    ['800B0109', 'Не подтверждена цепочка доверия сертификата.'],
    ['8010006B', 'Неверный PIN-код токена.'],
    ['8010006C', 'Токен заблокирован после нескольких неверных вводов PIN-кода.'],
    ['8010006E', 'Операция подписания отменена.'],
  ]);

  function signingErrorMessage(error, fallback) {
    let message=typeof error==='string' ? error : '';
    let detail='';
    let number;
    try {
      number=error?.number;
      if (typeof error?.message==='string') message=error.message;
      const decoded=window.cadesplugin?.getLastError?.(error);
      if (typeof decoded==='string') detail=decoded;
    } catch { /* The plugin may not be ready to describe its own error. */ }

    // Show only a recognized reason and HRESULT. The message can include local certificate or key data.
    const hresult=Number.isInteger(number) && number>=-0x80000000 && number<=0xFFFFFFFF && (number>>>0)>=0x80000000
      ? (number>>>0).toString(16) : '';
    const terminalCode=/\b0x([\da-f]{8})\b[\])\s.!]*$/i;
    const code=(hresult || terminalCode.exec(detail)?.[1] || terminalCode.exec(message)?.[1] || '').toUpperCase();
    if (code) return `${signingErrorDescriptions.get(code) ?? fallback} Код КриптоПро 0x${code}.`;
    if ([detail,message].some(value=>value.trim()==='Истекло время ожидания загрузки плагина')) {
      return 'КриптоПро не ответил в браузере за отведённое время.';
    }
    return fallback;
  }

  let signingPlugin;
  async function signWithToken(dialog,prepared) {
    let failure='Не удалось подключить КриптоПро в браузере. Проверьте расширение и плагин.';
    try {
      if (!window.cadesplugin) {
        signingPlugin ??= new Promise((resolve,reject)=>{
          const script=document.createElement('script');
          script.src=dialog.dataset.ezzSigningSrc;
          script.onload=resolve;
          script.onerror=()=>{
            signingPlugin=null;
            script.remove();
            reject(new Error('Не удалось загрузить КриптоПро.'));
          };
          document.head.append(script);
        });
        await signingPlugin;
      }
      await window.cadesplugin;
      const plugin=window.cadesplugin;
      if (!plugin?.CreateObjectAsync) throw new Error('Плагин недоступен.');
      failure='Не удалось открыть хранилище сертификатов КриптоПро.';
      const store=await plugin.CreateObjectAsync('CAdESCOM.Store');
      await store.Open(plugin.CAPICOM_CURRENT_USER_STORE,plugin.CAPICOM_MY_STORE,plugin.CAPICOM_STORE_OPEN_MAXIMUM_ALLOWED);
      let signedSuccessfully=false;
      try {
        failure='Не удалось найти сертификат ДЛТК в хранилище КриптоПро.';
        const certificates=await store.Certificates;
        const selected=await certificates.Find(plugin.CAPICOM_CERTIFICATE_FIND_SHA1_HASH,prepared.thumbprint);
        const count=await selected.Count;
        if (count!==1) {
          failure=count===0 ? 'Сертификат ДЛТК не найден. Проверьте токен КЭП.'
            : 'В хранилище КриптоПро несколько копий сертификата ДЛТК.';
          throw new Error(failure);
        }
        const certificate=await selected.Item(1);
        failure='Не удалось подготовить данные к подписанию в КриптоПро.';
        const signer=await plugin.CreateObjectAsync('CAdESCOM.CPSigner');
        await signer.propset_Certificate(certificate);
        const signed=await plugin.CreateObjectAsync('CAdESCOM.CadesSignedData');
        await signed.propset_ContentEncoding(plugin.CADESCOM_BASE64_TO_BINARY);
        await signed.propset_Content(prepared.content);
        failure='КриптоПро не смог создать подпись.';
        const signature=(await signed.SignCades(signer,plugin.CADESCOM_CADES_BES,true)).replace(/\s/g,'');
        signedSuccessfully=true;
        return signature;
      } finally {
        try { await store.Close(); } catch (error) {
          if (signedSuccessfully) {
            failure='Не удалось закрыть хранилище сертификатов КриптоПро.';
            throw error;
          }
        }
      }
    } catch (error) {
      throw new Error('Черновик сохранён. '+signingErrorMessage(error,failure));
    }
  }

  async function sendDraft(dialog) {
    const control=controls.get(dialog);
    const button=dialog.querySelector('[data-ezz-send]');
    if (!control?.model.sendEnabled || button.disabled || control.saving) return;
    const cancel=dialog.querySelector('[data-ezz-action-cancel]');
    if (!control.confirmSend) {
      fieldHelp.get(dialog).helper.close();
      control.confirmSend=true;
      showState(dialog,control.model);
      setStatus(dialog,control.model.pendingSend
        ? 'Диадок повторно получит тот же подписанный запрос. Проверьте отправку этой ЭЗЗ.'
        : 'ЭЗЗ будет подписана и отправлена перевозчику. После отправки откат недоступен.');
      updateProgress(dialog);
      cancel.focus();
      return;
    }
    control.saving=true;
    dialog.querySelector('[data-ezz-fields]').inert=true;
    button.disabled=cancel.disabled=true;
    updateProgress(dialog);
    dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
    try {
      const resume=control.model.pendingSend;
      const draft=resume ? control.model : await request(dialog.dataset.endpoint,draftBody(control,readFields(control)));
      render(dialog,draft);
      if (draft.state!=='draft') throw new Error('Контур уже изменил заявку. Проверьте её статус.');
      setStatus(dialog,'Подготовка черновика к подписанию…');
      const prepared=resume ? {pending:true} : await request(dialog.dataset.endpoint,{recordId:draft.recordId,revision:draft.revision,
        action:'prepareSend',confirmed:true});
      const signature=prepared.fixture || prepared.pending ? null : await signWithToken(dialog,prepared);
      setStatus(dialog,control.model.sendingLabel);
      const result=await request(dialog.dataset.endpoint,{recordId:draft.recordId,revision:draft.revision,
        action:'send',confirmed:true,token:prepared.token,signature,resume:Boolean(prepared.pending)});
      render(dialog,result);
      if (result.state==='sent') window.PlanexNotifications?.show({tone:'success',message:'ЭЗЗ отправлена перевозчику.'});
    } catch (error) {
      control.confirmSend=false;
      dialog.querySelector('[data-ezz-fields]').inert=false;
      if (error.code==='ezz_pending' || error.code==='ezz_external_version') control.model.remoteRefresh=true;
      if (error.code==='ezz_pending' || error.code==='ezz_external_version') {
        try { render(dialog,await request(detailUrl(dialog,control.id))); } catch { /* Refresh can recover later. */ }
      }
      showState(dialog,control.model);
      if (error.sourceChanges) {
        control.sourceChanges=error.sourceChanges;
        showSourceReview(dialog,error.sourceChanges,error.message);
      } else {
        const errorBox=dialog.querySelector('[data-ezz-error]');
        errorBox.textContent=error.message;
        errorBox.hidden=false;
      }
      if (error.fields) renderErrors(dialog,error.fields,true);
      notify(error.message);
    } finally {
      control.saving=false;
      dialog.querySelector('[data-ezz-fields]').inert=false;
      cancel.disabled=false;
      updateProgress(dialog);
    }
  }

  async function rollbackDraft(dialog) {
    const control=controls.get(dialog);
    if (!control?.model.canRollback || control.saving) return;
    const button=dialog.querySelector('[data-ezz-rollback]');
    const cancel=dialog.querySelector('[data-ezz-action-cancel]');
    if (!control.confirmRollback) {
      fieldHelp.get(dialog).helper.close();
      control.confirmRollback=true;
      showState(dialog,control.model);
      setStatus(dialog,control.model.pendingSend
        ? 'Диадок проверит и удалит черновик, если он ещё не отправлен. Данные останутся в ЛК.'
        : 'Черновик будет удалён. Последние сохранённые в ЛК данные останутся. Несохранённые изменения формы будут потеряны.');
      updateProgress(dialog);
      cancel.focus();
      return;
    }
    control.saving=true;
    dialog.querySelector('[data-ezz-fields]').inert=true;
    button.disabled=cancel.disabled=true;
    dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
    try {
      const model=await request(dialog.dataset.endpoint,{action:'rollback',recordId:Number(control.id),
        revision:control.model.revision,confirmed:true,recoverSend:Boolean(control.model.pendingSend)});
      render(dialog,model);
      if (model.state!=='archived') setStatus(dialog,'Черновик удалён. ЭЗЗ можно создать заново.');
      window.PlanexNotifications?.show({tone:'success',message:'Черновик ЭЗЗ удалён.'});
    } catch (error) {
      control.confirmRollback=false;
      showState(dialog,control.model);
      const errorBox=dialog.querySelector('[data-ezz-error]');
      errorBox.textContent=error.message;
      errorBox.hidden=false;
      notify(error.message);
    } finally {
      control.saving=false;
      dialog.querySelector('[data-ezz-fields]').inert=false;
      button.disabled=cancel.disabled=false;
      updateProgress(dialog);
    }
  }

  function cancelConfirmedAction(dialog) {
    const control=controls.get(dialog);
    const wasSend=control.confirmSend;
    control.confirmRollback=false;
    control.confirmSend=false;
    showState(dialog,control.model);
    updateProgress(dialog);
    dialog.querySelector(wasSend ? '[data-ezz-send]' : '[data-ezz-rollback]').focus();
  }

  async function refresh(checkClient = false) {
    const dialog = document.querySelector('[data-ezz-dialog]');
    const control = controls.get(dialog);
    if (!dialog?.open || !control?.model) return;
    if (checkClient) control.checkClient = true;
    const verifyClient = control.checkClient;
    if (control.saving || control.refreshing || (!verifyClient &&
      ((!control.model.state && !control.model.remoteRefresh) || control.confirmRollback || control.confirmSend))) return;
    control.checkClient = false;
    control.refreshing = true;
    const displayed = control.model;
    try {
      const model = control.model.remoteRefresh && !verifyClient
        ? await request(dialog.dataset.endpoint, {action:'refresh',recordId:Number(control.id)})
        : await request(detailUrl(dialog, control.id, displayed.repeatPreparation ? displayed.replacementToken : null));
      if (!dialog.open || controls.get(dialog) !== control || control.saving || control.model !== displayed
        || control.confirmRollback || control.confirmSend) return;
      if (Boolean(model.pendingRemote)!==Boolean(control.model.pendingRemote)
        || Boolean(model.pendingSend)!==Boolean(control.model.pendingSend)
        || Boolean(model.remoteReview)!==Boolean(control.model.remoteReview)
        || model.repeatToken!==control.model.repeatToken
        || model.reconciliation?.token!==control.model.reconciliation?.token
        || (control.awaitingSave && model.revision > control.model.revision)) {
        control.awaitingSave = false;
        render(dialog, model);
        return;
      }
      showState(dialog, model);
      control.model.remoteRefresh = model.remoteRefresh;
      if (model.sendEnabled!==control.model.sendEnabled || model.sendRequiresReview!==control.model.sendRequiresReview) {
        control.model.sendEnabled = model.sendEnabled;
        control.model.sendRequiresReview = model.sendRequiresReview;
        updateProgress(dialog);
      }
      if (!model.editable && control.model.editable) {
        control.model = {...control.model, editable:false};
        dialog.querySelector('[data-ezz-save]').hidden = true;
        for (const {field, calendar} of control.fields.values()) {
          field.readOnly = true;
          field.removeAttribute('aria-required');
          if (calendar) {
            const focused = document.activeElement === calendar.toggle
              || (calendar.toggle.getAttribute('aria-expanded') === 'true'
                && document.activeElement?.closest('.ui-calendar'));
            calendar.close();
            calendar.toggle.disabled = true;
            if (focused) field.focus({preventScroll:true});
          }
          if (field.getAttribute('role') !== 'combobox') continue;
          const select = field.closest('.vitrine-select');
          if (select?.contains(document.activeElement)) dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
          if (select) select.inert = true;
          field.disabled = true;
        }
        renderErrors(dialog, {});
      }
    } catch {
      // Keep the open form and retry status refresh on the next grid update.
    } finally {
      control.refreshing = false;
      if (control.checkClient) scheduleLiveRefresh();
    }
  }
  let gridRefreshing = false;
  let liveRefreshTimer=null, liveRefreshRequested=false;
  const liveSourceColumns=new Set(['A','B','C','E','F','G','H','I','J','K','O','P','S','AI','AJ','AK']);
  function scheduleLiveRefresh() {
    if (liveRefreshTimer!==null || document.hidden) return;
    if (gridRefreshing) { liveRefreshRequested=true; return; }
    liveRefreshTimer=setTimeout(()=>{liveRefreshTimer=null;void refreshView();},200);
  }
  async function refreshView() {
    if (document.hidden || gridRefreshing) return;
    scheduleLoadingOwners();
    const dialog = document.querySelector('[data-ezz-dialog]');
    if (dialog?.open) {
      await refresh();
      return;
    }
    const cells = [...document.querySelectorAll('td[data-ezz-record]:not([hidden])')].slice(0,100);
    if (!dialog || cells.length===0) return;
    gridRefreshing = true;
    try {
      const ids=cells.map(cell=>cell.dataset.ezzRecord);
      const inline=dialog.hasAttribute('data-ezz-inline') ? '&inline=1' : '';
      const result=await request(dialog.dataset.endpoint+'?live=1'+inline+'&statuses='+ids.join(','));
      if (!result.rows) {
        for (const cell of cells) {
          const button=cell.querySelector('[data-ezz-open]');
          const label=result.statuses?.[cell.dataset.ezzRecord];
          if (button && label) showDocumentStatus(button,label,result.colors?.[cell.dataset.ezzRecord]);
        }
        return;
      }
      const reload=[];
      for (const cell of cells) {
        if (!cell.isConnected) continue;
        const id=cell.dataset.ezzRecord, state=result.rows?.[id];
        const button=cell.querySelector('[data-ezz-open]');
        if (!state || Boolean(button)!==state.action) {
          const row=Number(cell.dataset.row);
          if (row>0) reload.push(row);
          continue;
        }
        button?.toggleAttribute('data-ezz-replacement',state.state==='replacement');
        if (button && Number.isInteger(state.readiness)) showReadiness(button,state.readiness);
        else if (button) showDocumentStatus(button,state.label,state.color,state.state);
        else {
          if (cell.textContent.trim()!==state.label) cell.textContent=state.label;
          paintStatusColor(cell,state.color);
        }
        const values=state.sourceValues??{};
        for (const column of result.sourceColumns??Object.keys(values)) {
          const sourceCell=cell.parentElement.querySelector(`td[data-readonly-cell][data-column="${column}"]`);
          if (!sourceCell || sourceCell.querySelector('button')) continue;
          const value=String(column==='NET' ? (state.calculatedNet??'') : (values[column]??''));
          if (sourceCell.textContent.trim()===value.trim()) continue;
          sourceCell.textContent=value;
          if (column==='F') reload.push(Number(cell.dataset.row));
        }
      }
      if (reload.length) await window.VitrineRows?.refreshManifest({rowIds:[...new Set(reload)],keepViewport:true,keepVisible:true});
    } catch {
      // The next refresh can recover without replacing the table.
    } finally {
      gridRefreshing = false;
      if (liveRefreshRequested) { liveRefreshRequested=false;scheduleLiveRefresh(); }
    }
  }
  window.setInterval(refreshView, 12000);
  window.addEventListener('focus', refreshView);
  window.addEventListener('workspace:event',({detail})=>{
    if (detail?.data?.tableSlug==='vyvoz' && detail.event==='cell.changed' && detail.data.column==='B') {
      const dialog=document.querySelector('[data-ezz-dialog][open]');
      const control=controls.get(dialog);
      if (control?.model?.rowNumber===Number(detail.data.row)) void refresh(true);
    }
    if (detail?.data?.tableSlug==='vyvoz' && (['row.changed','trip.row.reordered'].includes(detail.event)
      || (detail.event==='cell.changed' && liveSourceColumns.has(detail.data.column)))) scheduleLiveRefresh();
    else if (['catalog.changed','directory.changed','roles.permissions.changed'].includes(detail?.event)) scheduleLiveRefresh();
  });

  function wrapTab(dialog, event) {
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    const stops = [...dialog.querySelectorAll('button,input,select,textarea,a[href],summary,[tabindex]')]
      .filter(field => {
        const closed = field.closest('details:not([open])');
        return field.tabIndex >= 0 && !field.matches(':disabled') && !field.closest('[hidden],[inert]') &&
          (!closed || field === closed.querySelector('summary')) && field.getClientRects().length > 0;
      });
    const current = stops.indexOf(document.activeElement);
    if (!stops.length || (current >= 0 && (event.shiftKey ? current > 0 : current < stops.length-1))) return;
    event.preventDefault();
    (event.shiftKey ? stops.at(-1) : stops[0]).focus();
  }

  function cancelPendingOpen(dialog) {
    const control=controls.get(dialog);
    if (!control || control.model) return false;
    control.load.abort();
    if (dialog.open) dialog.close();
    else controls.delete(dialog);
    return true;
  }

  window.addEventListener('pagehide',()=>cancelPendingOpen(document.querySelector('[data-ezz-dialog]')));
  window.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      const dialog=document.querySelector('[data-ezz-dialog]');
      if (dialog && !dialog.open && cancelPendingOpen(dialog)) {
        event.preventDefault();
        event.stopPropagation();
      }
      return;
    }
    if (event.key === 'Tab') {
      const dialog = document.querySelector('[data-ezz-dialog][open]');
      if (dialog) wrapTab(dialog, event);
      return;
    }
    const button = event.target.closest?.('[data-ezz-open]');
    if (!button || !['Enter', ' '].includes(event.key)) return;
    const dialog = document.querySelector('[data-ezz-dialog]');
    if (!dialog) return;
    event.preventDefault();
    event.stopPropagation();
    open(dialog, button);
  }, true);
  document.addEventListener('click', event => {
    // The grid activates the button on double-click or Enter/F2. Keep native button and touch activation.
    const replacement=event.target.closest('td[data-ezz-record]')?.querySelector(':scope > [data-ezz-replacement]');
    if ((replacement || event.detail === 0 || event.pointerType === 'touch') && !event.defaultPrevented && !event.ctrlKey
        && !event.metaKey && !event.shiftKey && !event.altKey && !window.VitrineRangePaste?.busy()) {
      const button = replacement ?? event.target.closest('[data-ezz-open]')
        ?? (event.pointerType === 'touch' ? event.target.closest('td[data-ezz-record]')?.querySelector(':scope > [data-ezz-open]') : null);
      if (button && !button.disabled) {
        const dialog = document.querySelector('[data-ezz-dialog]');
        if (dialog) open(dialog, button);
        return;
      }
    }
    const dialog = event.target.closest('[data-ezz-dialog][open]');
    if (!dialog) return;
    if (event.target.closest('[data-ezz-close]') && !controls.get(dialog)?.saving) closeDialog(dialog);
    if (event.target.closest('[data-ezz-rollback]')) void rollbackDraft(dialog);
    if (event.target.closest('[data-ezz-repeat]')) void repeatAfterRefusal(dialog);
    if (event.target.closest('[data-ezz-send]')) void sendDraft(dialog);
    if (event.target.closest('[data-ezz-action-cancel]')) cancelConfirmedAction(dialog);
  });
  document.addEventListener('cancel', event => {
    if (!event.target.matches('[data-ezz-dialog]')) return;
    const control=controls.get(event.target);
    if (control?.saving) event.preventDefault();
    else if (control?.confirmSend || control?.confirmRollback) {
      event.preventDefault();
      cancelConfirmedAction(event.target);
    }
  }, true);
  function updateFieldFeedback(event) {
    const dialog = event.target.closest?.('[data-ezz-dialog]');
    const control = controls.get(dialog);
    const key = event.target.id?.replace(/^ezz-/,'');
    const item = control?.fields.get(key);
    if (!control?.model || !canChangeForm(control.model) || !item) return;
    if (control.reviewToken) control.verifiedFields.add(key);
    if (key==='carrierName') control.carrierNameEdited=true;
    if (key==='carrierBox') control.carrierBoxEdited=true;
    if (key==='number') control.numberEdited=true;
    const input = String(item.read() ?? '').trim();
    for (const [name,selection] of Object.entries(control.selectedSources)) {
      if (!Object.hasOwn(selection.values,key) || selection.values[key] === input) continue;
      delete selection.values[key];
      if (Object.keys(selection.values).length === 0) delete control.selectedSources[name];
    }
    if (item.note) {
      item.note.hidden = input !== item.sourceValue;
      item.field.setAttribute('aria-describedby', item.note.hidden ? item.hint.id : item.hint.id + ' ' + item.note.id);
    }
    if (item.field.matches('input:not([role="combobox"])')) item.field.title = input.length > 35 ? input : '';
    if (item.required && !input && !item.hint.hidden) setFieldError(item, requiredHint);
    else if (item.hint.textContent === requiredHint || item.hint.textContent === reviewHint) setFieldError(item, '');
    if (canChangeForm(control.model)) schedulePreviewValidation(dialog, control, item.group, key==='number' || key==='shipperBox');
    updateProgress(dialog);
    for (const sync of control.sourcePickers) sync();
  }
  document.addEventListener('input', updateFieldFeedback);
  document.addEventListener('change', updateFieldFeedback);
  document.addEventListener('close', event => {
    if (!event.target.matches('[data-ezz-dialog]') || event.target.open) return;
    fieldHelp.get(event.target)?.helper.close();
    const control = controls.get(event.target);
    if (!control) return;
    for (const {calendar} of control.fields.values()) calendar?.close();
    clearTimeout(control.validationTimer);
    control.load.abort();
    const opener = control.button.isConnected ? control.button : tripButtons(control.id)[0];
    (opener ?? document.querySelector('#workspace'))?.focus({preventScroll:true});
    controls.delete(event.target);
    scheduleLiveRefresh();
  }, true);
  document.addEventListener('submit', event => {
    const form = event.target;
    if (form.matches('[data-ezz-form]')) {
      event.preventDefault();
      const dialog = form.closest('dialog');
      if (dialog?.open && !controls.get(dialog)?.model?.reconciliation) save(dialog);
    }
    if (form.matches('[data-ezz-fixture-form]')) {
      event.preventDefault();
      const button = event.submitter;
      if (!button || button.disabled) return;
      const status = document.querySelector('[data-ezz-fixture-status]');
      const buttons = [...form.querySelectorAll('button[type="submit"]')];
      buttons.forEach(action => { action.disabled = true; });
      request(location.pathname, {recordId:Number(form.dataset.recordId), action:button.value,
        expectedRevision:Number(form.dataset.revision), expectedMessageId:form.dataset.messageId,
        reason:form.elements.reason?.value || ''})
        .then(() => location.reload()).catch(error => {
          status.textContent = error.message;
          if (error.code === 'ezz_fixture_version_changed') {
            const reload = document.querySelector('[data-ezz-fixture-reload]');
            reload.hidden = false;
            reload.focus();
          } else {
            buttons.forEach(action => { action.disabled = false; });
            button.focus();
          }
        });
    }
  });
  document.querySelectorAll('[data-ezz-fixture-form] button[type="submit"]').forEach(button => { button.disabled = false; });

  const attemptedContractDefaults = new Set();
  let contractDefaultsTimer;
  function scheduleContractDefaults() {
    clearTimeout(contractDefaultsTimer);
    contractDefaultsTimer = setTimeout(async () => {
      const dialog = document.querySelector('[data-ezz-dialog]');
      if (!dialog) return;
      const candidates = [...document.querySelectorAll('[data-ezz-contract-default]')]
        .map(row => row.dataset.ezzContractDefault).filter(key => !attemptedContractDefaults.has(key));
      for (const key of candidates) attemptedContractDefaults.add(key);
      const recordIds = [...new Set(candidates.map(key => Number(key.split(':',1)[0])))];
      for (let start=0; start<recordIds.length; start+=100) {
        const batch=recordIds.slice(start,start+100);
        try {
          await request(dialog.dataset.endpoint, {action:'rememberSoleContracts', recordIds:batch});
        } catch (error) {
          notify(error.message);
        }
      }
    }, 250);
  }
  window.addEventListener('vitrine-rows-updated',scheduleContractDefaults);
  scheduleContractDefaults();

  async function resolveCarrierFields(dialog, control, model) {
    if (model.carrierBoxLookup) {
      await resolveCarrierField(dialog, control, model, 'carrierBox', {
        action:'resolveCarrierBox', edoId:model.sourceData.recipientParticipant
      });
    }
    if (model.carrierNameLookup && dialog.open && controls.get(dialog)===control && control.model===model) {
      await resolveCarrierField(dialog, control, model, 'carrierName', {
        action:'resolveCarrierName', inn:model.sourceData.carrierInn
      });
    }
  }

  async function resolveCarrierField(dialog, control, model, key, lookup) {
    try {
      const latest = await request(detailUrl(dialog, control.id), {...lookup, recordId:Number(control.id),
        carrierId:model.sourceCarrier, repeat:model.repeatPreparation ? model.replacementToken : undefined});
      if (!dialog.open || controls.get(dialog)!==control || control.model!==model || control.saving
          || latest.revision!==model.revision || latest.preview!==model.preview || latest.editable!==model.editable
          || latest.sourceCarrier!==model.sourceCarrier) return;
      const value = latest.sourceData?.[key];
      if (!value || latest.sourceData.carrierInn!==model.sourceData?.carrierInn
          || control.fields.get('carrierInn')?.read()!==latest.sourceData.carrierInn) return;
      if (key==='carrierBox' && (latest.sourceData.recipientParticipant!==lookup.edoId
          || control.fields.get('recipientParticipant')?.read()!==lookup.edoId)) return;
      if (key==='carrierBox') showGridState(latest);
      const previous = control.sourceStamp, current = latest.sourceStamp;
      if (previous && (!current || previous.carrier!==current.carrier
          || Object.keys(previous.contractParties).some(key=>previous.contractParties[key]!==current.contractParties[key])
          || Object.keys(previous.carrierFields).some(field=>field!==key && previous.carrierFields[field]!==current.carrierFields[field]))) return;
      if (previous) {
        previous.revision.carrier = current.revision.carrier;
        if (model.sourceRevision) model.sourceRevision.carrier = current.revision.carrier;
        previous.carrierFields[key] = current.carrierFields[key];
        previous.nativeCarrierRevision = current.nativeCarrierRevision;
        previous.archiveCarrierFields = current.archiveCarrierFields;
      }
      const item = control.fields.get(key);
      if (!item || control[`${key}Edited`] || item.read()!==model.data[key] || item.read()===value) return;
      item.field.value = value;
      if (key==='carrierName') item.field.title = value.length>35 ? value : '';
      model.data[key] = model.sourceData[key] = value;
      setFieldError(item, '');
      schedulePreviewValidation(dialog, control, item.group, false);
      updateProgress(dialog);
    } catch {
      // Ошибка фонового поиска оставляет поле доступным для ввода.
    }
  }

  const attemptedOwners = new Map();
  const resolvedOwners = new Map();
  const refreshedOwnerRows = new Set();
  let loadingOwnersTimer, loadingOwnersBusy = false;
  const canLookUpOwner = inn => !resolvedOwners.has(inn) && Date.now() - (attemptedOwners.get(inn) ?? 0) >= 300000;

  function loadingOwnerCandidates(dialog) {
    const candidates = new Map();
    for (const row of document.querySelectorAll('[data-ezz-owner-default]')) {
      const [id, inn] = row.dataset.ezzOwnerDefault.split(':');
      if (canLookUpOwner(inn)) candidates.set(inn, Number(id));
    }
    const control = controls.get(dialog);
    const point = control?.model?.preview && control.model.data.points[0];
    if (dialog.open && control?.model?.loadingOwnerLookup && point?.ownerInn && !point.owner
        && !candidates.has(point.ownerInn) && canLookUpOwner(point.ownerInn)) {
      candidates.set(point.ownerInn, Number(control.id));
    }
    return candidates;
  }

  function applyResolvedOwner(dialog) {
    const control = controls.get(dialog);
    const point = control?.model?.preview && control.model.data.points[0];
    const name = resolvedOwners.get(point?.ownerInn);
    if (!dialog.open || !point || point.owner || !name) return;
    const owner = control.fields.get('points.0.owner');
    if (!owner || owner.read() || control.fields.get('points.0.ownerInn')?.read() !== point.ownerInn
        || control.fields.get('points.0.address')?.read() !== point.address) return;
    owner.field.value = name;
    owner.field.title = name;
    point.owner = name;
    if (control.model.sourceData?.points[0]) control.model.sourceData.points[0].owner = name;
    if (control.model.errors) delete control.model.errors['points.0.owner'];
    setFieldError(owner, '');
    updateProgress(dialog);
  }

  function scheduleLoadingOwners() {
    clearTimeout(loadingOwnersTimer);
    loadingOwnersTimer = setTimeout(async () => {
      const dialog = document.querySelector('[data-ezz-dialog]');
      if (!dialog || loadingOwnersBusy) return;
      loadingOwnersBusy = true;
      try {
        let candidates;
        while ((candidates = [...loadingOwnerCandidates(dialog)]).length) {
          const batch = candidates.slice(0,4);
          for (const [inn] of batch) attemptedOwners.set(inn, Date.now());
          try {
            const result = await request(dialog.dataset.endpoint, {action:'rememberLoadingOwners', recordIds:batch.map(([, id]) => id)});
            for (const [inn, name] of Object.entries(result.names ?? {})) resolvedOwners.set(inn, name);
            applyResolvedOwner(dialog);
          } catch (error) {
            notify(error.message);
          }
        }
        applyResolvedOwner(dialog);
        const rowIds = [];
        const rowKeys = [];
        for (const row of document.querySelectorAll('[data-ezz-owner-default]')) {
          const key = row.dataset.ezzOwnerDefault;
          const rowId = Number(row.dataset.rowNumber);
          if (!Number.isInteger(rowId) || rowId < 1 || !resolvedOwners.has(key.split(':')[1]) || refreshedOwnerRows.has(key)) continue;
          rowKeys.push(key);
          rowIds.push(rowId);
        }
        if (rowIds.length) await window.VitrineRows?.refreshManifest({keepViewport:true,keepVisible:true,rowIds});
        for (const key of rowKeys) refreshedOwnerRows.add(key);
      } catch (error) {
        notify(error.message);
      } finally {
        loadingOwnersBusy = false;
      }
    }, 250);
  }
  window.addEventListener('vitrine-rows-updated',scheduleLoadingOwners);
  scheduleLoadingOwners();
})();
