(() => {
  const card = document.getElementById('edo-party-card');
  if (!card) return;
  const form = card.querySelector('[data-edo-party-form]');
  const carrier = form.hasAttribute('data-carrier-card');
  const links = form.querySelector('[data-carrier-links]');
  let fleetRevision, openedKpp, autoName, carrierOperators;
  const formBody = card.querySelector('.modal-body');
  const fields = Object.fromEntries([...form.querySelectorAll('input[name]')].map(field => [field.name, field]));
  const status = card.querySelector('[data-edo-status]');
  const kppNote = card.querySelector('#edo-party-kpp-note');
  const lookup = card.querySelector('[data-edo-fill]');
  const picker = card.querySelector('[data-edo-operator]');
  const idNote = document.getElementById('edo-party-id-note');
  const save = form.querySelector('button[type="submit"]');
  const close = card.querySelector('[data-edo-close]');
  const closeIcon = card.querySelector('[data-edo-close-icon]');
  const leave = card.querySelector('[data-edo-leave]');
  const actions = card.querySelector('[data-edo-actions]');
  const discard = card.querySelector('[data-edo-discard]');
  const stay = card.querySelector('[data-edo-stay]');
  const labels = document.getElementById('edo-party-title');
  let row, revision, original, returnFocus, lastFieldFocus, operator, boundId;
  function openRelation(column, editor) {
    if (busy || !leave.hidden) return;
    if (canEdit && JSON.stringify(values()) !== original) {
      message('Сохраните изменения перед переходом к логистам или транспорту.');
      return;
    }
    const cell = returnFocus.closest('tr')?.querySelector('td[data-column="'+column+'"]');
    if (!cell?.isConnected || Number(cell.dataset.row) !== row || !editor) {
      message('Откройте запись заново из таблицы.');
      return;
    }
    card.close();
    editor.open(cell);
  }

  if (carrier) {
    links.querySelector('[data-carrier-logists]').addEventListener('click', () => openRelation('E',window.VitrineClientManagers));
    links.querySelector('[data-carrier-vehicles]').addEventListener('click', () => openRelation('F',window.VitrineCarrierFleet));
  }
  let canEdit = false;
  let busy = false;
  let phoneBound = false;

  function message(text, tone = 'info') {
    kppNote.hidden = true;
    status.textContent = text;
    status.hidden = !text;
    if (text) window.PlanexNotifications?.show({message:text,tone});
  }

  async function request(target, data) {
    const url = new URL(card.dataset.url, location.href);
    if (target) url.searchParams.set('row', String(target));
    const options = {headers:{Accept:'application/json'}};
    if (data) {
      options.method = 'POST';
      options.headers['Content-Type'] = 'application/json';
      options.headers['X-CSRF-Token'] = document.querySelector('meta[name="csrf-token"]').content;
      options.body = JSON.stringify(data);
    }
    const response = await fetch(url, options);
    const result = await response.json().catch(() => null);
    if (!result || typeof result !== 'object') {
      if (data?.action === 'dadata') throw new Error('Не удалось получить реквизиты из DaData. Проверьте ИНН и КПП.');
      if (data?.action === 'diadoc') throw new Error('Не удалось получить ID ЭДО. Проверьте КПП и оператора.');
      throw new Error('Карточка недоступна. Повторите попытку.');
    }
    if (!response.ok) throw new Error(result.message || result.error?.message || 'Карточка недоступна. Повторите попытку.');
    return result;
  }

  function values() {
    const entries = Object.entries(fields).map(([name, field]) =>
      [name, field.type === 'checkbox' ? (field.checked ? 'Да' : 'Нет') : field.value.trim()]);
    return {...Object.fromEntries(entries), E:operator?.resolveValue() ?? ''};
  }

  function idNeedsUpdate(input) {
    if (carrier && input.E && input.F.toLowerCase().slice(0,3) !== input.E) return true;
    return !!boundId && input.F.toUpperCase() === boundId.F.toUpperCase() &&
      (input.B !== boundId.B || input.C !== boundId.C || input.E !== boundId.E);
  }

  function updateButtons() {
    const validInn = /^(?:[0-9]{10}|[0-9]{12})$/.test(fields.B.value.trim());
    const current = values();
    const staleId = canEdit && idNeedsUpdate(current);
    if (links) links.inert = busy;
    if (staleId) clearHighlight(fields.F);
    lookup.disabled = !canEdit || busy || !validInn;
    if (carrier) idNote.textContent = current.F
      ? 'Реквизиты изменились. Обновите ID ЭДО или очистите поле и выбор оператора.'
      : 'Чтобы сохранить оператора, заполните ID ЭДО или снимите выбор оператора.';
    idNote.hidden = !staleId;
    fields.F.setAttribute('aria-invalid', String(staleId));
    save.disabled = !canEdit || busy || staleId;
    close.disabled = closeIcon.disabled = busy;
  }

  function askToClose() {
    if (busy) return;
    if (canEdit && JSON.stringify(values()) !== original && leave.hidden) {
      leave.hidden = false;
      actions.hidden = true;
      status.textContent = 'Выйти из карточки без сохранения изменений?';
      status.hidden = false;
      stay.focus();
      return;
    }
    if (!leave.hidden) {
      cancelLeave();
      return;
    }
    card.close();
  }

  function cancelLeave() {
    leave.hidden = true;
    actions.hidden = false;
    message('');
    (lastFieldFocus ?? close).focus();
  }

  async function open(id, trigger) {
    if (card.open || busy) return;
    row = id;
    returnFocus = trigger;
    busy = true;
    if (!phoneBound && window.VitrineCompactInput) {
      window.VitrineCompactInput.phone.bind(fields.K);
      phoneBound = true;
    }
    try {
      const result = await request(row);
      revision = result.revision;
      if (carrier) {
        fleetRevision = result.fleetRevision;
        openedKpp = result.values.C;
        autoName = result.autoName;
        links.hidden = !row;
        links.querySelector('[data-carrier-logists]').textContent = 'Логисты · ' + result.logistCount;
        links.querySelector('[data-carrier-vehicles]').textContent = 'Транспорт · ' + result.transport;
      }
      canEdit = result.canEdit;
      for (const [name, field] of Object.entries(fields)) {
        clearHighlight(field);
        const value = result.values[name];
        if (field.type === 'checkbox') {
          field.checked = value === 'Да';
          field.disabled = !canEdit;
        } else {
          field.value = value || '';
          field.readOnly = !canEdit;
        }
      }
      const operators = Object.entries(result.operators).map(([value,label]) => ({value,label}));
      const currentOperator = result.values.E;
      if (currentOperator && !operators.some(option => option.value === currentOperator)) {
        operators.push({value:currentOperator,label:currentOperator.toUpperCase()});
      }
      if (canEdit) {
        const choices = [{value:'',label:'Выберите оператора'},...operators];
        if (carrier) carrierOperators = choices;
        operator = window.VitrineSelect.create(choices,
          currentOperator,{showLabels:true,onSelect:() => {
            clearHighlight(fields.F);
            updateButtons();
          }});
        operator.field.setAttribute('aria-labelledby','edo-party-operator-label');
        picker.replaceChildren(operator.element);
      } else {
        operator = null;
        picker.textContent = operators.find(option => option.value === currentOperator)?.label || '—';
      }
      const current = values();
      boundId = current.F ? current : null;
      original = JSON.stringify(current);
      lastFieldFocus = null;
      labels.textContent = carrier
        ? (row ? 'Перевозчик' : 'Добавить перевозчика')
        : (row ? 'Контрагент ЭДО' : 'Добавить контрагента ЭДО');
      leave.hidden = true;
      actions.hidden = false;
      lookup.hidden = save.hidden = !canEdit;
      close.textContent = canEdit ? 'Отмена' : 'Закрыть';
      message('');
      card.showModal();
      (canEdit ? (row ? fields.A : fields.B) : close).focus();
    } catch (error) {
      window.PlanexNotifications?.show({message:error.message,tone:'danger'});
    } finally {
      busy = false;
      updateButtons();
    }
  }

  function targetCell(event) {
    const cell = event.target.closest('.vitrine-table td[data-column]');
    const id = Number(cell?.closest('tr[data-row-number]')?.dataset.rowNumber);
    return Number.isSafeInteger(id) && id > 0 ? {id,cell} : null;
  }

  const add = document.querySelector('[data-edo-party-add]');
  if (add) {
    add.addEventListener('click', event => open(0,event.currentTarget));
    window.addEventListener('vitrine-tab-ready', () => { add.disabled = false; }, {once:true});
  }
  formBody.addEventListener('focusin', event => { lastFieldFocus = event.target; });
  document.addEventListener('dblclick', event => {
    const target = targetCell(event);
    if (!target || card.open) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    open(target.id,target.cell);
  }, true);
  document.addEventListener('keydown', event => {
    const target = targetCell(event);
    if ((event.key !== 'Enter' && !(carrier && event.key === 'F2')) || !target || event.target !== target.cell || card.open) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    open(target.id,target.cell);
  }, true);
  document.addEventListener('paste', event => {
    if (card.open || !event.target.closest('td[data-column], [role="grid"]')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    window.PlanexNotifications?.show({message:carrier ? 'Вставляйте данные в поля карточки перевозчика.' : 'Вставляйте данные в поля карточки контрагента.',tone:'info'});
  }, true);

  function clearHighlight(field) {
    field.removeAttribute('data-edo-external');
    field.removeAttribute('data-display-color');
    field.style.removeProperty('--vitrine-swatch-fill');
    field.style.removeProperty('--vitrine-swatch-ink');
  }

  function applyExternal(name,value) {
    const field = fields[name];
    clearHighlight(field);
    field.value = value;
    if (value) {
      field.setAttribute('data-edo-external','');
      window.VitrineDisplay?.paintGroup(field,'Зелёный');
    }
  }

  function applyCandidate(candidate) {
    if (carrier) {
      openedKpp = candidate.values.C;
      autoName = candidate.values.G;
    }
    for (const [name,value] of Object.entries(candidate.values)) {
      if (fields[name]) applyExternal(name,value);
    }
    updateButtons();
  }

  async function fillId(input) {
    if (input.B.length === 10 && !input.C) throw new Error('Для поиска ID ЭДО укажите КПП организации.');
    const result = await request(row,{action:'diadoc',inn:input.B,kpp:input.C,operator:input.E});
    const current = values();
    if (current.B !== input.B || current.C !== input.C || current.E !== input.E || current.F !== input.F) {
      return 'Данные изменились во время поиска. ID ЭДО в карточке сохранён.';
    }
    applyExternal('F',result.id);
    boundId = {...values(),verified:true};
    return 'ID ЭДО подставлен.';
  }

  async function finishLookup(input, candidate, dadataError = '') {
    if (candidate) applyCandidate(candidate);
    const notes = [];
    if (candidate) notes.push('Реквизиты подставлены.');
    if (dadataError) notes.push(dadataError);
    let tone = dadataError ? 'danger' : 'info';
    const current = values();
    if (input.E) {
      if (current.B !== input.B || current.E !== input.E || current.F !== input.F) {
        notes.push('ИНН, оператор или ID изменились. Поиск по Контуру можно повторить кнопкой «Заполнить».');
      } else {
        try {
          notes.push(await fillId(current));
        } catch (error) {
          notes.push(error.message);
          tone = 'danger';
        }
      }
    }
    message(notes.join(' '),tone);
  }

  lookup.addEventListener('click', async () => {
    const input = values();
    busy = true;
    updateButtons();
    message('');
    try {
      let result;
      try {
        result = await request(row,{action:'dadata',inn:input.B,kpp:input.C,suggestOtherKpp:true});
      } catch (error) {
        const current = values();
        if (current.B !== input.B || current.C !== input.C) {
          message('Реквизиты изменились во время поиска. Запустите поиск повторно.');
          return;
        }
        await finishLookup(input,null,error.message);
        return;
      }
      const current = values();
      if (current.B !== input.B || current.C !== input.C) {
        message('Реквизиты изменились во время поиска. Запустите поиск повторно.');
        return;
      }
      if (current.A !== input.A || current.D !== input.D || current.G !== input.G) {
        message('Реквизиты изменились во время поиска. Запустите поиск повторно.');
        return;
      }
      if (result.choices.length !== 1) {
        kppNote.hidden = false;
        fields.C.focus();
        return;
      }
      const [candidate] = result.choices;
      const normalize = value => value.toLocaleLowerCase('ru').replace(/[^\p{L}\p{N}]/gu,'');
      if (!carrier && normalize(candidate.values.A) === normalize(current.A)) candidate.values.A = current.A;
      await finishLookup(input,candidate);
    } finally {
      busy = false;
      updateButtons();
      if (document.activeElement === document.body) lookup.focus();
    }
  });
  for (const field of [fields.A,fields.C,fields.D,fields.F,fields.G].filter(Boolean)) {
    field.addEventListener('input', () => clearHighlight(field));
  }
  for (const field of [fields.B,fields.C]) field.addEventListener('input', () => {
    kppNote.hidden = true;
    clearHighlight(fields.F);
    updateButtons();
  });
  fields.B.addEventListener('input', () => {
    for (const field of [fields.A,fields.C,fields.D,fields.G].filter(Boolean)) clearHighlight(field);
    if (carrier && fields.C.value === openedKpp) fields.C.value = '';
    if (carrier && autoName && fields.G.value === autoName) fields.G.value = '';
  });
  fields.F.addEventListener('input', () => {
    if (carrier && operator) {
      const prefix = fields.F.value.trim().slice(0,3).toLowerCase();
      const selected = carrierOperators.some(item => item.value === prefix) ? prefix : '';
      operator.replaceOptions(carrierOperators,selected);
    }
    updateButtons();
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !canEdit || !leave.hidden || idNeedsUpdate(values())) return;
    busy = true;
    formBody.inert = true;
    updateButtons();
    message('');
    try {
      const current = values();
      const verifyId = boundId?.verified === true && current.F === boundId.F && !idNeedsUpdate(current);
      const result = await request(row,{action:'save',revision,values:current,verifyId,fleetRevision});
      card.close();
      await window.VitrineRows?.refreshManifest({keepViewport:true,rowIds:[result.id]});
      window.PlanexNotifications?.show({message:'Карточка сохранена.',tone:'success'});
    } catch (error) {
      if (card.open) {
        formBody.inert = false;
        message(error.message,'danger');
        const field = error.message.includes('телефон') ? fields.K :
          error.message.includes('КПП') ? fields.C : error.message.includes('ЭДО') ? fields.F : fields.A;
        field.focus();
      } else {
        window.PlanexNotifications?.show({message:'Карточка сохранена. Обновите таблицу.',tone:'info'});
      }
    } finally {
      busy = false;
      formBody.inert = false;
      updateButtons();
    }
  });
  card.addEventListener('keydown', event => {
    if (event.key === 'Tab') card.setAttribute('data-tab-focus','');
  }, true);
  card.addEventListener('pointerdown', () => card.removeAttribute('data-tab-focus'), true);
  close.addEventListener('click', askToClose);
  closeIcon.addEventListener('click', askToClose);
  stay.addEventListener('click', cancelLeave);
  discard.addEventListener('click', () => card.close());
  card.addEventListener('cancel', event => {event.preventDefault();askToClose();});
  card.addEventListener('close', () => {
    card.removeAttribute('data-tab-focus');
    returnFocus?.focus();
  });
})();
