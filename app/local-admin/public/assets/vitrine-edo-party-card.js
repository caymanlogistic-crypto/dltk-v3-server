(() => {
  const card = document.getElementById('edo-party-card');
  if (!card) return;
  const form = card.querySelector('[data-edo-party-form]');
  const formBody = card.querySelector('.modal-body');
  const fields = Object.fromEntries([...form.querySelectorAll('input[name]')].map(field => [field.name, field]));
  const status = card.querySelector('[data-edo-status]');
  const lookup = card.querySelector('[data-edo-dadata]');
  const diadoc = card.querySelector('[data-edo-diadoc]');
  const picker = card.querySelector('[data-edo-operator]');
  const lookupNote = document.getElementById('edo-party-lookup-note');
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
    const result = await response.json();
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
    lookup.disabled = !canEdit || busy || !validInn;
    diadoc.disabled = !canEdit || busy || !validInn || !operator?.resolveValue();
    lookupNote.hidden = !canEdit || !validInn || fields.B.value.trim().length !== 10 || !!fields.C.value.trim();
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
          currentOperator,{showLabels:true,onSelect:updateButtons});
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
      lookup.hidden = diadoc.hidden = save.hidden = !canEdit;
      close.textContent = canEdit ? 'Отмена' : 'Закрыть';
      message('');
      card.showModal();
      (canEdit ? fields.A : close).focus();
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

  function applyCandidate(candidate) {
    for (const [name,value] of Object.entries(candidate.values)) fields[name].value = value;
    candidateBox.hidden = true;
    updateButtons();
    message('Реквизиты подставлены. Сохраните карточку.');
    fields.A.focus();
  }

  lookup.addEventListener('click', async () => {
    const input = values();
    busy = true;
    updateButtons();
    candidateBox.hidden = true;
    message('');
    try {
      const result = await request(row,{action:'dadata',inn:input.B,kpp:input.C});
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
      if (candidates.length === 1 && unchanged && (!current.A || sameName) && (!current.D || current.D === first.values.D)) {
        if (sameName) first.values.A = current.A;
        applyCandidate(first);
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
      message(candidates.length > 1 ? 'Выберите подходящую организацию по КПП.' : !unchanged ?
        'Ввод изменился во время поиска. Сверьте результат перед подстановкой.' :
        'Название или ОГРН в карточке отличается от данных DaData. Сверьте результат перед подстановкой.');
      choices.field.focus();
    } catch (error) {
      message(error.message,'danger');
      fields.B.focus();
    } finally {
      busy = false;
      updateButtons();
    }
  });
  candidateBox.querySelector('[data-edo-use-choice]').addEventListener('click', () => {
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
    applyCandidate(candidates[selected]);
  });
  for (const field of [fields.B,fields.C]) field.addEventListener('input', () => {
    candidateBox.hidden = true;
    updateButtons();
  });
  fields.F.addEventListener('input', updateButtons);

  diadoc.addEventListener('click', async () => {
    const input = values();
    busy = true;
    updateButtons();
    message('');
    try {
      const result = await request(row,{action:'diadoc',inn:input.B,kpp:input.C,operator:input.E});
      const current = values();
      if (current.B !== input.B || current.C !== input.C || current.E !== input.E || current.F !== input.F) {
        message('Данные изменились во время поиска. ID ЭДО в карточке сохранён.');
        return;
      }
      fields.F.value = result.id;
      boundId = values();
      message('ID ЭДО подставлен. Сохраните карточку.');
      fields.F.focus();
    } catch (error) {
      message(error.message,'danger');
      (input.C || input.B.length === 12 ? operator.field : fields.C).focus();
    } finally {
      busy = false;
      updateButtons();
    }
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !canEdit || !leave.hidden || idNeedsUpdate(values())) return;
    busy = true;
    formBody.inert = true;
    updateButtons();
    message('');
    try {
      const result = await request(row,{action:'save',revision,values:values()});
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
  close.addEventListener('click', askToClose);
  closeIcon.addEventListener('click', askToClose);
  stay.addEventListener('click', cancelLeave);
  discard.addEventListener('click', () => card.close());
  card.addEventListener('cancel', event => {event.preventDefault();askToClose();});
  card.addEventListener('close', () => returnFocus?.focus());
})();
