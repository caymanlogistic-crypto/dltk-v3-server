'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const dialog = document.getElementById('trip-etrn-dialog');
  if (!dialog) return;
  const request = scope?.request ?? window.fetch.bind(window);
  const form = dialog.querySelector('form');
  const status = dialog.querySelector('[data-etrn-stage]');
  const fields = dialog.querySelector('[data-etrn-fields]');
  const history = dialog.querySelector('[data-etrn-history]');
  const detail = dialog.querySelector('[data-etrn-title-detail]');
  const detailTitle = detail.querySelector('h3');
  const detailFacts = detail.querySelector('dl');
  const detailLink = detail.querySelector('a');
  const back = dialog.querySelector('[data-etrn-back]');
  const error = dialog.querySelector('[data-etrn-error]');
  const save = dialog.querySelector('[data-etrn-save]');
  const close = dialog.querySelector('[data-cell-history-close]');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  let active;

  const groups = {
    number: 'Реквизиты',
    consignor: 'Стороны',
    loadingParty: 'Погрузка и маршрут',
    driver: 'Транспорт и время',
    cargoName: 'Груз',
    observers: 'Дополнительные получатели',
  };

  function node(tag, content, className) {
    const element = document.createElement(tag);
    if (content) element.textContent = content;
    if (className) element.className = className;
    return element;
  }

  async function getResult(state, body) {
    const url = new URL(dialog.dataset.etrnUrl, location.href);
    url.searchParams.set('row', state.row);
    const options = {signal: state.controller.signal};
    if (body) Object.assign(options, {
      method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(body),
    });
    const response = await request(url, options);
    const result = await response.json();
    if (!response.ok || result.error) {
      throw Object.assign(new Error(result.error?.message ?? 'Не удалось прочитать данные ЭТрН.'),
        {field:result.error?.details?.field,reopened:result.error?.details?.reopened});
    }
    return result;
  }

  function showError(message, target=error) {
    error.textContent = message;
    error.hidden = false;
    target.focus();
    window.PlanexNotifications?.show({tone:'danger',message});
  }

  function eventDate(value) {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.valueOf())) return '';
    return new Intl.DateTimeFormat('ru-RU',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Moscow'}).format(date);
  }

  function renderTitle(state) {
    const event = state.result.stage.history.find(event=>eventKey(event)===state.titleKey);
    detail.hidden = !event;
    back.hidden = !event;
    history.hidden = Boolean(event) || !state.result.stage.history.length;
    if (!event) return;
    detailTitle.textContent = 'Титул '+event.title;
    detailFacts.replaceChildren();
    const facts = [['Участник',event.actor],['Статус',event.label],['Дата и время',eventDate(event.at)],['Причина',event.reason]];
    for (const [label,value] of facts) if (value) detailFacts.append(node('dt',label),node('dd',value));
    const href = event.href ? new URL(event.href,location.href) : null;
    const allowed = href && (href.origin===location.origin && href.pathname.endsWith('/kontur-data')
      || href.protocol==='https:' && ['logistika.kontur.ru','diadoc.kontur.ru'].includes(href.hostname));
    detailLink.hidden = !allowed;
    if (allowed) {
      detailLink.href = href.href;
      detailLink.textContent = href.origin===location.origin ? 'Открыть в данных подключений' : 'Открыть в Контуре';
    } else detailLink.removeAttribute('href');
  }

  function eventKey(event) {
    return event.id ?? [event.title,event.actor,event.at].join('|');
  }

  function render(state, result) {
    state.result = result;
    state.inputs = new Map();
    status.textContent = result.stage?.label || (result.owner==='client' ? 'Оформляет клиент' : 'Подготовка Титула 1');
    status.textContent += result.trial ? ' · учебный контур' : '';
    if (!result.trial && result.editable) status.append(node('small',' · сохранение в ЛК','cell-muted'));
    if (result.stage.updatedAt) {
      const observed = new Date(result.stage.updatedAt);
      if (!Number.isNaN(observed.valueOf())) {
        status.append(node('small',' · '+new Intl.DateTimeFormat('ru-RU',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Moscow'}).format(observed),'cell-muted'));
      }
    }
    if (result.stage.unconfirmed) status.append(node('small',' · новое состояние уточняется','cell-muted'));
    save.hidden = !result.editable && !result.canRetry;
    save.textContent = result.phase==='pending' ? 'Проверить создание' : 'Сохранить черновик';
    fields.replaceChildren();
    history.replaceChildren();
    for (const event of result.stage.history) {
      const line = [event.title,event.actor,event.label,event.reason].filter(Boolean).join(' · ');
      const item = node('li',line);
      const date = eventDate(event.at);
      if (date) {
        const time = node('time',' · '+date);
        time.dateTime = event.at;
        item.append(time);
      }
      if (event.title) {
        const button = node('button','Просмотреть '+event.title,'btn btn-secondary');
        button.type = 'button';
        button.dataset.etrnTitleKey = eventKey(event);
        item.append(' ',button);
      }
      history.append(item);
    }
    renderTitle(state);
    if (!result.editable) {
      if (result.phase==='local' && !result.trial) status.textContent += ' · внешний черновик недоступен';
      return;
    }
    let section=fields;
    for (const [name, field] of Object.entries(result.fields)) {
      if (groups[name]) {
        section = node('fieldset');
        section.append(node('legend',groups[name]));
        fields.append(section);
      }
      const wrap = node('div',null,'vitrine-editor-field-group');
      const label = node('label',field.label,'field-label');
      const note = node('small',field.manual ? 'Введено в черновике'
        : field.source ? 'Источник · '+field.source : 'По правилам Титула 1','cell-muted');
      let input, control, value;
      if (name==='forwarder') {
        const picker = window.VitrineSelect.create([{value:'',label:'Уточнить'},{value:'Да',label:'Да'},{value:'Нет',label:'Нет'}],
          field.value,{searchable:false,showLabels:true,floating:true});
        input = picker.field;
        control = picker.element;
        value = () => picker.resolveValue() ?? '';
      } else {
        input = node('input',null,'field-input');
        input.type = name==='loadingPlan' ? 'datetime-local' : ['deliveryDate','orderDate'].includes(name) ? 'date' : 'text';
        input.value = field.value;
        input.maxLength = 1000;
        input.readOnly = field.readOnly;
        control = input;
        value = () => input.value;
      }
      input.id = 'trip-etrn-'+name;
      if (Object.hasOwn(field,'previousManual')) {
        note.append(node('span',' · Ранее введено вручную: '+(field.previousManual || 'пусто')+'. Сверьте с текущими данными.'));
      }
      if (field.confirmPartyIdentity) note.append(node('span',' · '+field.confirmPartyIdentity));
      note.id = input.id+'-source';
      input.setAttribute('aria-describedby',note.id);
      label.htmlFor = input.id;
      wrap.append(label,control,note);
      section.append(wrap);
      state.inputs.set(name,{input,initial:field.value,label:field.label,value});
    }
  }

  async function open(button) {
    const state = {row:button.dataset.tripEtrnRow,button,controller:new AbortController(),busy:false};
    active = state;
    status.textContent = 'Загрузка…';
    error.hidden = true;
    save.hidden = history.hidden = detail.hidden = back.hidden = true;
    fields.replaceChildren();
    dialog.querySelector('h2').textContent = 'ЭТрН · рейс '+state.row;
    dialog.showModal();
    status.focus();
    try {
      const result = await getResult(state);
      if (active!==state) return;
      render(state,result);
      (state.inputs.values().next().value?.input ?? status).focus();
    } catch (problem) {
      if (active===state) showError(problem.message,state.inputs?.get(problem.field)?.input);
    }
  }

  const events = scope?.signal ? {signal:scope.signal} : undefined;
  document.addEventListener('click',event => {
    const button = event.target.closest('[data-trip-etrn-row]');
    if (button && !dialog.open) open(button);
  },events);
  document.addEventListener('keydown',event => {
    const target = event.target.closest('[data-trip-etrn-row]');
    const cell = event.target.closest('[data-edit-cell][data-column="DY"]');
    const button = target ?? cell?.querySelector('[data-trip-etrn-row]');
    const activate = target ? ['Enter',' '].includes(event.key) : event.altKey && event.key==='Enter';
    if (button && activate && !dialog.open) {
      event.preventDefault();
      event.stopImmediatePropagation();
      open(button);
    }
  },{...events,capture:true});

  history.addEventListener('click',event=>{
    const button = event.target.closest('[data-etrn-title-key]');
    if (!button || !active) return;
    active.titleKey = button.dataset.etrnTitleKey;
    renderTitle(active);
    detailTitle.focus();
  });
  back.addEventListener('click',()=>{
    const key = active.titleKey;
    active.titleKey = null;
    renderTitle(active);
    const button = Array.from(history.querySelectorAll('button')).find(button=>button.dataset.etrnTitleKey===key);
    (button ?? status).focus();
  });
  dialog.addEventListener('keydown',event=>{
    if (event.key!=='Tab' || event.defaultPrevented) return;
    const controls = Array.from(dialog.querySelectorAll('button,input,select,textarea,a[href],[tabindex]'))
      .filter(control=>control.tabIndex>=0 && !control.matches(':disabled') && control.getClientRects().length);
    const first = controls[0], last = controls.at(-1);
    if (!first || event.shiftKey && (document.activeElement===first || !controls.includes(document.activeElement))
        || !event.shiftKey && document.activeElement===last) {
      event.preventDefault();
      ((event.shiftKey ? last : first) ?? status).focus();
    }
  });

  scope?.repeat(async () => {
    const state = active;
    if (!state?.result || state.busy || state.result.editable || state.result.canRetry) return;
    try {
      const current = await getResult(state);
      if (active!==state || JSON.stringify(current.stage)===JSON.stringify(state.result.stage)) return;
      const focusedTitle = document.activeElement?.dataset.etrnTitleKey;
      const focusedDetail = detail.contains(document.activeElement) || document.activeElement===back;
      render(state,current);
      if (focusedTitle) {
        const next = Array.from(history.querySelectorAll('button')).find(button=>button.dataset.etrnTitleKey===focusedTitle);
        (next ?? status).focus();
      } else if (focusedDetail && detail.hidden) status.focus();
      else if (focusedDetail && document.activeElement===document.body) detailTitle.focus();
    } catch { /* Leave the last confirmed state visible until the next successful read. */ }
  },15000);

  form.addEventListener('submit',async event => {
    event.preventDefault();
    const state = active;
    if (!state?.result || state.busy) return;
    const updates = {};
    for (const [name,input] of state.inputs) {
      const value = input.value();
      if (input.initial!==value) updates[name]=value;
    }
    error.hidden = true;
    state.busy = save.disabled = close.disabled = true;
    try {
      const {record,revision,sourceRevision} = state.result;
      const intent = state.result.canRetry ? 'recover' : 'save';
      const result = await getResult(state,{record,revision,sourceRevision,intent,fields:updates});
      if (active!==state) return;
      render(state,result);
      const button = document.querySelector('[data-trip-etrn-row="'+state.row+'"]');
      if (button && result.stage.label) button.textContent = result.stage.label;
      if (result.missing?.length) {
        const missing = new Set(result.missing);
        const controls = Array.from(state.inputs);
        const target = (controls.find(([name,input])=>result.fields[name].confirmPartyIdentity && missing.has(input.label))
          ?? controls.find(([,input])=>missing.has(input.label)))?.[1].input;
        showError('Черновик сохранён. Заполните: '+result.missing.join(', ')+'.',target);
      } else if (result.phase==='pending') {
        showError('Ответ учебного контура ещё не подтверждён. Нажмите «Проверить создание».',save);
      } else {
        const message = result.phase==='linked' ? 'Учебный черновик Т1 привязан к рейсу.'
          : 'Черновик Т1 сохранён в ЛК.';
        window.PlanexNotifications?.show({tone:'success',message});
        status.focus();
      }
    } catch (problem) {
      if (active!==state) return;
      if (problem.reopened) {
        try {
          const current = await getResult(state);
          if (active!==state) return;
          render(state,current);
        } catch { /* The same message also explains how to continue after reopening. */ }
      }
      showError(problem.message,state.inputs?.get(problem.field)?.input);
    } finally {
      state.busy = save.disabled = close.disabled = false;
      if (!error.hidden && active===state && state.result.phase==='pending') save.focus();
    }
  });
  close.addEventListener('click',()=>dialog.close());
  dialog.addEventListener('cancel',event=>{ if (active?.busy) event.preventDefault(); });
  dialog.addEventListener('close',()=>{
    const state = active;
    active = null;
    if (!state) return;
    state.controller.abort();
    (document.querySelector('[data-trip-etrn-row="'+state.row+'"]') ?? state.button).focus();
  });
},[]);
