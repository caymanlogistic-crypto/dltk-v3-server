(() => {
  const card = document.getElementById('edo-party-card');
  if (!card) return;
  const form = card.querySelector('[data-edo-party-form]');
  const formBody = card.querySelector('.modal-body');
  const fields = Object.fromEntries([...form.querySelectorAll('input[name]')].map(field => [field.name, field]));
  const status = card.querySelector('[data-edo-status]');
  const lookup = card.querySelector('[data-edo-fill]');
  const picker = card.querySelector('[data-edo-operator]');
  const idNote = document.getElementById('edo-party-id-note');
  const candidateBox = card.querySelector('[data-edo-dadata-choice]');
  const save = form.querySelector('button[type="submit"]');
  const close = card.querySelector('[data-edo-close]');
  const closeIcon = card.querySelector('[data-edo-close-icon]');
  const leave = card.querySelector('[data-edo-leave]');
  const actions = card.querySelector('[data-edo-actions]');
  const discard = card.querySelector('[data-edo-discard]');
  const stay = card.querySelector('[data-edo-stay]');
  const labels = document.getElementById('edo-party-title');
  let row, revision, original, returnFocus, lastFieldFocus, operator, candidates, candidateInput, choices, boundId;
  let canEdit = false;
  let busy = false;
  let phoneBound = false;

  function message(text, tone = 'info') {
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
    return !!boundId && input.F.toUpperCase() === boundId.F.toUpperCase() &&
      (input.B !== boundId.B || input.C !== boundId.C || input.E !== boundId.E);
  }

  function updateButtons() {
    const validInn = /^(?:[0-9]{10}|[0-9]{12})$/.test(fields.B.value.trim());
    const staleId = canEdit && idNeedsUpdate(values());
    if (staleId) clearHighlight(fields.F);
    lookup.disabled = !canEdit || busy || !validInn;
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
        operator = window.VitrineSelect.create([{value:'',label:'Выберите оператора'},...operators],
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
      labels.textContent = row ? 'Контрагент ЭДО' : 'Добавить контрагента ЭДО';
      candidateBox.hidden = true;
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
    const cell = event.target.closest('td[data-column]');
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
    if (event.key !== 'Enter' || !target || event.target !== target.cell || card.open) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    open(target.id,target.cell);
  }, true);
  document.addEventListener('paste', event => {
    if (card.open || !event.target.closest('td[data-column], [role="grid"]')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    window.PlanexNotifications?.show({message:'Вставляйте данные в поля карточки контрагента.',tone:'info'});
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
    for (const [name,value] of Object.entries(candidate.values)) applyExternal(name,value);
    candidateBox.hidden = true;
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
    candidateBox.hidden = true;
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
      candidates = result.choices;
      candidateInput = input;
      const normalize = value => value.toLocaleLowerCase('ru').replace(/[^\p{L}\p{N}]/gu,'');
      const [first] = candidates;
      const sameName = normalize(first.values.A) === normalize(current.A);
      const unchanged = current.A === input.A && current.D === input.D;
      const differentKpp = input.C && candidates.every(candidate => candidate.values.C !== input.C);
      if (!differentKpp && candidates.length === 1 && unchanged && (!current.A || sameName) && (!current.D || current.D === first.values.D)) {
        if (sameName) first.values.A = current.A;
        await finishLookup(input,first);
        return;
      }
      choices = window.VitrineSelect.create(candidates.map((candidate,index) => ({
        value:String(index),
        label:[candidate.values.A,candidate.values.C && 'КПП '+candidate.values.C,candidate.values.D && 'ОГРН '+candidate.values.D,
          candidate.main ? 'головная организация' : ''].filter(Boolean).join(' · ')
      })),candidates.length === 1 ? '0' : '',{showLabels:true});
      choices.field.setAttribute('aria-labelledby','edo-dadata-choice-label');
      candidateBox.querySelector('[data-edo-choices]').replaceChildren(choices.element);
      candidateBox.hidden = false;
      message(differentKpp ? 'По введённому КПП совпадений нет. Сверьте КПП и ОГРН перед подстановкой.' :
        candidates.length > 1 ? 'Выберите подходящую организацию по КПП.' : !unchanged ?
        'Ввод изменился во время поиска. Сверьте результат перед подстановкой.' :
        'Название или ОГРН в карточке отличается от данных DaData. Сверьте результат перед подстановкой.');
      choices.field.focus();
    } finally {
      busy = false;
      updateButtons();
      if (document.activeElement === document.body) lookup.focus();
    }
  });
  const useChoice = candidateBox.querySelector('[data-edo-use-choice]');
  useChoice.addEventListener('click', async () => {
    if (busy) return;
    const current = values();
    if (current.B !== candidateInput.B || current.C !== candidateInput.C) {
      candidateBox.hidden = true;
      message('Реквизиты изменились. Запустите поиск повторно.');
      fields.B.focus();
      return;
    }
    const selected = choices.resolveValue();
    if (selected === '' || !candidates[selected]) {
      message('Выберите реквизиты DaData.','danger');
      choices.field.focus();
      return;
    }
    busy = true;
    updateButtons();
    try {
      await finishLookup(candidateInput,candidates[selected]);
    } finally {
      busy = false;
      updateButtons();
      if (document.activeElement === document.body) fields.A.focus();
    }
  });
  for (const field of [fields.A,fields.C,fields.D,fields.F]) {
    field.addEventListener('input', () => clearHighlight(field));
  }
  for (const field of [fields.B,fields.C]) field.addEventListener('input', () => {
    candidateBox.hidden = true;
    clearHighlight(fields.F);
    updateButtons();
  });
  fields.B.addEventListener('input', () => {
    for (const field of [fields.A,fields.C,fields.D]) clearHighlight(field);
  });
  fields.F.addEventListener('input', updateButtons);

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
      const result = await request(row,{action:'save',revision,values:current,verifyId});
      card.close();
      await window.VitrineRows?.refreshManifest({keepViewport:true,rowIds:[result.id]});
      window.PlanexNotifications?.show({message:'Карточка сохранена.',tone:'success'});
    } catch (error) {
      if (card.open) {
        formBody.inert = false;
        message(error.message,'danger');
        (error.message.includes('телефон') ? fields.K : fields.A).focus();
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
