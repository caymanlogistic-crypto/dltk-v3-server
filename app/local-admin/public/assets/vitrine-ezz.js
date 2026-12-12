(() => {
  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;
  const controls = new WeakMap();
  const request = async (url, body) => {
    const options = {headers: {'Accept': 'application/json'}, cache: 'no-store'};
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
      throw Object.assign(new Error(error?.message || 'Не удалось прочитать данные ЭЗЗ.'), error?.details);
    }
    return result;
  };
  const tripButtons = id => [...document.querySelectorAll('[data-ezz-open]')]
    .filter(button => button.dataset.ezzOpen === String(id));
  const detailUrl = (dialog, id) => dialog.dataset.endpoint + '?recordId=' + encodeURIComponent(id);
  const notify = message => window.PlanexNotifications?.show({tone: 'danger', message});

  function showState(dialog, model) {
    const status = dialog.querySelector('[data-ezz-status]');
    const label = model.reason ? model.label + ' · ' + model.reason : model.label;
    if (status.textContent !== label) status.textContent = label;
    const link = dialog.querySelector('[data-ezz-provider]');
    link.hidden = !model.providerUrl;
    if (model.providerUrl) link.href = model.providerUrl;
    else link.removeAttribute('href');
    if (model.state) for (const button of tripButtons(model.recordId)) button.textContent = model.label;
  }

  function renderErrors(dialog, errors, focus = false) {
    let first;
    for (const [key, {field, hint}] of controls.get(dialog).fields) {
      const error = errors?.[key];
      hint.textContent = error || '';
      hint.hidden = !error;
      if (error) {
        first ??= field;
        field.setAttribute('aria-invalid', 'true');
      } else {
        field.removeAttribute('aria-invalid');
      }
    }
    if (focus) first?.focus();
  }

  function renderFields(dialog, model) {
    const host = dialog.querySelector('[data-ezz-fields]');
    const fields = controls.get(dialog).fields;
    fields.clear();
    host.replaceChildren();
    let lastGroup;
    let block;
    for (const definition of model.fields) {
      const {key, group, label, type, max, required, options} = definition;
      if (group !== lastGroup) {
        lastGroup = group;
        const section = document.createElement('section');
        section.className = 'vitrine-invoice-party';
        const heading = document.createElement('h3');
        heading.textContent = group;
        heading.id = 'ezz-group-' + key;
        section.setAttribute('aria-labelledby', heading.id);
        block = document.createElement('div');
        block.className = 'vitrine-invoice-party-fields';
        section.append(heading, block);
        host.append(section);
      }
      const [name, index, fieldName] = key.split('.');
      const value = index === undefined ? model.data[name] : model.data[name]?.[index]?.[fieldName];
      const container = document.createElement('div');
      container.className = 'vitrine-invoice-field';
      const caption = document.createElement('label');
      caption.className = 'field-label';
      const hint = document.createElement('small');
      hint.className = 'vitrine-invoice-difference';
      const id = 'ezz-' + key;
      caption.htmlFor = id;
      caption.textContent = label + (required && model.editable ? ' *' : '');
      hint.id = id + '-error';
      container.append(caption);
      let field;
      let read;
      const editable = model.editable && !(model.state && key === 'shipperBox');
      if (options && editable) {
        const choices = [{value:'', label:'Выберите'}, ...Object.entries(options).map(([code, title]) => ({
          value:code, label:title
        }))];
        const select = VitrineSelect.create(choices, value || '', {showLabels:true});
        field = select.field;
        read = select.resolveValue;
        container.append(select.element);
      } else {
        field = document.createElement('input');
        field.className = 'field-input';
        field.type = editable && ['date','datetime-local'].includes(type) ? type : 'text';
        field.value = options && !editable ? options[value] || '' : value || '';
        field.maxLength = max;
        field.readOnly = !editable;
        if (type === 'integer' || type === 'decimal') field.inputMode = type === 'integer' ? 'numeric' : 'decimal';
        read = () => field.value;
        container.append(field);
      }
      field.id = id;
      field.setAttribute('aria-describedby', hint.id);
      if (required && editable) field.setAttribute('aria-required', 'true');
      container.append(hint);
      block.append(container);
      fields.set(key, {field, hint, read});
    }
    renderErrors(dialog, model.editable ? model.errors : {});
    dialog.querySelector('[data-ezz-save]').hidden = !model.editable;
  }

  function render(dialog, model) {
    const control = controls.get(dialog);
    control.model = model;
    dialog.querySelector('[data-ezz-summary]').textContent = ['Рейс ' + model.recordId, model.planDate, model.container]
      .filter(Boolean).join(' · ');
    showState(dialog, model);
    renderFields(dialog, model);
  }

  async function open(dialog, button) {
    if (dialog.open) return;
    const control = {id: button.dataset.ezzOpen, button, fields: new Map(), saving:false};
    controls.set(dialog, control);
    dialog.querySelector('[data-ezz-fields]').replaceChildren();
    dialog.querySelector('[data-ezz-summary]').textContent = '';
    dialog.querySelector('[data-ezz-status]').textContent = 'Загрузка…';
    dialog.querySelector('[data-ezz-provider]').hidden = true;
    dialog.querySelector('[data-ezz-save]').hidden = true;
    dialog.showModal();
    try {
      const model = await request(detailUrl(dialog, control.id));
      if (dialog.open && controls.get(dialog) === control) render(dialog, model);
    } catch (error) {
      if (dialog.open && controls.get(dialog) === control) dialog.querySelector('[data-ezz-status]').textContent = error.message;
    }
  }

  async function save(dialog) {
    const control = controls.get(dialog);
    if (!control?.model?.editable || control.saving) return;
    const data = {points: control.model.data.points.map(() => ({}))};
    for (const [key, {read}] of control.fields) {
      const [name, index, fieldName] = key.split('.');
      if (index === undefined) data[name] = read();
      else data.points[index][fieldName] = read();
    }
    const button = dialog.querySelector('[data-ezz-save]');
    control.saving = true;
    button.disabled = true;
    try {
      const model = await request(dialog.dataset.endpoint, {recordId:Number(control.id), revision:control.model.revision, data});
      if (dialog.open) {
        render(dialog, model);
        const link = dialog.querySelector('[data-ezz-provider]');
        (link.hidden ? dialog.querySelector('[data-ezz-close]') : link).focus();
      }
    } catch (error) {
      if (dialog.open) {
        dialog.querySelector('[data-ezz-status]').textContent = error.message;
        if (error.fields) renderErrors(dialog, error.fields, true);
        else notify(error.message);
      }
    } finally {
      control.saving = false;
      button.disabled = false;
    }
  }

  async function refresh() {
    const dialog = document.querySelector('[data-ezz-dialog]');
    const control = controls.get(dialog);
    if (!dialog?.open || !control?.model?.state || control.saving || control.refreshing) return;
    control.refreshing = true;
    try {
      const model = await request(detailUrl(dialog, control.id));
      if (!dialog.open || controls.get(dialog) !== control || control.saving) return;
      showState(dialog, model);
      if (!model.editable && control.model.editable) {
        control.model = {...control.model, editable:false};
        dialog.querySelector('[data-ezz-save]').hidden = true;
        for (const {field} of control.fields.values()) {
          field.readOnly = true;
          field.removeAttribute('aria-required');
          if (field.getAttribute('role') !== 'combobox') continue;
          const select = field.closest('.vitrine-select');
          if (select?.contains(document.activeElement)) dialog.querySelector('[data-ezz-close]').focus({preventScroll:true});
          if (select) select.inert = true;
          field.disabled = true;
        }
      }
    } catch {
      // The current form stays open during a temporary failure.
    } finally {
      control.refreshing = false;
    }
  }
  let gridRefreshing = false;
  async function refreshView() {
    if (document.hidden || gridRefreshing) return;
    const dialog = document.querySelector('[data-ezz-dialog]');
    if (dialog?.open) {
      await refresh();
      return;
    }
    const buttons = [...document.querySelectorAll('[data-ezz-open]')].slice(0,160);
    if (!dialog || buttons.length===0) return;
    gridRefreshing = true;
    try {
      const ids = buttons.map(button => button.dataset.ezzOpen);
      const result = await request(dialog.dataset.endpoint + '?statuses=' + ids.join(','));
      for (const button of buttons) {
        const label = result.statuses[button.dataset.ezzOpen];
        if (button.isConnected && label && label !== button.textContent) button.textContent = label;
      }
    } catch {
      // The next refresh can recover without replacing the table.
    } finally {
      gridRefreshing = false;
    }
  }
  window.setInterval(refreshView, 12000);
  window.addEventListener('focus', refreshView);

  window.addEventListener('keydown', event => {
    const button = event.target.closest?.('[data-ezz-open]');
    if (!button || !['Enter', ' '].includes(event.key)) return;
    const dialog = document.querySelector('[data-ezz-dialog]');
    if (!dialog) return;
    event.preventDefault();
    event.stopPropagation();
    open(dialog, button);
  }, true);
  document.addEventListener('click', event => {
    const button = event.target.closest('[data-ezz-open]');
    if (button) {
      const dialog = document.querySelector('[data-ezz-dialog]');
      if (dialog) open(dialog, button);
      return;
    }
    const dialog = event.target.closest('[data-ezz-dialog]');
    if (event.target.closest('[data-ezz-close]') && !controls.get(dialog)?.saving) dialog.close();
  });
  document.addEventListener('cancel', event => {
    if (event.target.matches('[data-ezz-dialog]') && controls.get(event.target)?.saving) event.preventDefault();
  }, true);
  document.addEventListener('close', event => {
    if (!event.target.matches('[data-ezz-dialog]')) return;
    const control = controls.get(event.target);
    if (!control) return;
    const opener = control.button.isConnected ? control.button : tripButtons(control.id)[0];
    (opener ?? document.querySelector('#workspace'))?.focus({preventScroll:true});
    controls.delete(event.target);
  }, true);
  document.addEventListener('submit', event => {
    const form = event.target;
    if (form.matches('[data-ezz-form]')) {
      event.preventDefault();
      save(form.closest('dialog'));
    }
    if (form.matches('[data-ezz-fixture-form]')) {
      event.preventDefault();
      const button = event.submitter;
      if (!button) return;
      const status = document.querySelector('[data-ezz-fixture-status]');
      button.disabled = true;
      request(location.pathname, {recordId:Number(form.dataset.recordId), action:button.value, reason:form.elements.reason?.value || ''})
        .then(() => location.reload()).catch(error => {
          status.textContent = error.message;
          button.disabled = false;
        });
    }
  });
})();
