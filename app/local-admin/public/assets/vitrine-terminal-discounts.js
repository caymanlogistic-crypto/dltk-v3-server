'use strict';
(() => {
  const dialog = document.querySelector('[data-tariff-discount-dialog]');
  if (!dialog) return;
  const form = dialog.querySelector('form');
  const percent = form.elements.discount;
  const effectiveFrom = form.elements.effectiveFrom;
  const context = form.querySelector('[data-discount-context]');
  const total = form.querySelector('output');
  const save = form.querySelector('button[type="submit"]');
  const cancel = form.querySelector('[data-discount-cancel]');
  const terminalHost = form.querySelector('[data-discount-terminal-picker]');
  const rateHost = form.querySelector('[data-discount-rate-picker]');
  const options = JSON.parse(dialog.dataset.options);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const number = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2});
  const focusKey = 'vitrine-tariff-discount-focus';
  const editSelector = '[data-discount-edit]';
  let trigger = null;
  let selection = null;
  let adding = false;
  let busy = false;
  let refreshAfterClose = false;

  window.VitrineCompactInput.documentDate.bind(effectiveFrom);
  const calendar = window.VitrineCalendar.attach(dialog,effectiveFrom,{kind:'date',fullYear:true,required:true});
  const terminalChoices = [{value:'',label:'Выберите терминал'},
    ...Object.entries(options).map(([value,{label}]) => ({value,label}))];
  const emptyRate = {value:'',label:'Выберите ставку'};
  const terminalPicker = terminalHost && makePicker(terminalHost,terminalChoices,true);
  const ratePicker = rateHost && makePicker(rateHost,[emptyRate],false);

  function makePicker(host,choices,searchable) {
    const picker = window.VitrineSelect.create(choices,'',{showLabels:true,searchable,floating:true});
    picker.field.setAttribute('aria-labelledby',host.firstElementChild.id);
    host.append(picker.element);
    return picker;
  }

  const describeRate = ({service,mode,size}) => [service,mode==='Общий' ? '' : mode,size+'ф'].filter(Boolean).join(' · ');
  const showDate = (date) => date.split('-').reverse().join('.');
  function refreshRates() {
    const terminal = options[terminalPicker.resolveValue()];
    const rates = terminal?.rates ?? [];
    ratePicker.replaceOptions([emptyRate,...rates.map(rate => ({value:rate.value,label:describeRate(rate)}))],'');
    ratePicker.field.disabled = !rates.length;
    selection = null;
    updateTotal();
  }

  terminalPicker?.field.addEventListener('change',refreshRates);
  ratePicker?.field.addEventListener('change',() => {
    const terminal = terminalPicker.resolveValue();
    const entry = options[terminal];
    const rate = entry?.rates.find(item => item.value===ratePicker.resolveValue());
    selection = rate ? {...rate,terminal,viewDate:form.dataset.today} : null;
    updateTotal();
  });

  function discountValue() {
    const input = percent.value.trim();
    if (input==='') return 0;
    if (!/^\d{1,3}(?:[.,]\d{1,2})?$/.test(input)) return NaN;
    return Math.round(Number(input.replace(',','.'))*100);
  }

  function updateTotal() {
    const discount = discountValue();
    if (!selection || !(discount<=10000)) {
      total.hidden = true;
      return;
    }
    const cents = Math.round(Number(selection.base)*100);
    const payment = Math.floor((cents*(10000-discount)+5000)/10000)/100;
    total.textContent = 'К оплате '+number.format(payment)+' ₽';
    total.hidden = false;
  }

  function open(button, isAdd=false) {
    trigger = button;
    adding = isAdd;
    selection = adding ? null : JSON.parse(button.dataset.discountEdit);
    context.hidden = adding;
    if (terminalHost) terminalHost.hidden = rateHost.hidden = !adding;
    if (adding) {
      terminalPicker.replaceOptions(terminalChoices,'');
      refreshRates();
    } else {
      context.textContent = selection.terminalLabel+' · '+describeRate(selection);
    }
    percent.value = selection?.discount ? number.format(selection.discount/100) : '';
    effectiveFrom.value = showDate(selection?.date ?? form.dataset.today);
    percent.removeAttribute('aria-invalid');
    effectiveFrom.removeAttribute('aria-invalid');
    updateTotal();
    dialog.showModal();
    if (adding) terminalPicker.field.focus();
    else {
      percent.focus();
      percent.select();
    }
  }

  document.addEventListener('click',event => {
    const button = event.target.closest(editSelector);
    if (button?.matches('button') && !dialog.open) open(button);
  });
  function editGridCell(event) {
    if (dialog.open) return;
    const cell=event.target.closest('td[data-edit-cell]');
    const editor=cell?.querySelector(editSelector);
    const draft=terminalPicker && cell?.closest('#vitrine-draft-rows [data-draft-slot]');
    if (!editor && !draft) return;
    event.preventDefault();
    event.stopPropagation();
    if (draft) open(cell,true);
    else open(editor);
  }
  document.addEventListener('dblclick',editGridCell,true);
  document.addEventListener('keydown',event => {
    if (!event.ctrlKey && !event.altKey && !event.metaKey && ['Enter','F2'].includes(event.key)) editGridCell(event);
  },true);
  cancel.addEventListener('click',() => dialog.close());
  dialog.addEventListener('cancel',event => { if (busy) event.preventDefault(); });
  dialog.addEventListener('close',() => {
    calendar.close();
    if (refreshAfterClose) location.reload();
    else (trigger?.closest('td[data-edit-cell]') ?? trigger)?.focus({preventScroll:true});
    trigger = null;
  });
  if (dialog.dataset.directory==='1') {
    window.WorkspaceLive?.subscribe(({event,data}) => {
      if (event!=='terminal-tariffs.changed' || String(data.catalogId)!==dialog.dataset.catalogId) return;
      if (dialog.open) refreshAfterClose = true;
      else if (!document.querySelector('[data-directory-delete-dialog][open]')) location.reload();
    });
  }
  try {
    const saved = JSON.parse(sessionStorage.getItem(focusKey));
    sessionStorage.removeItem(focusKey);
    if (saved) {
      const last = [...document.querySelectorAll(editSelector)].find(button => {
        const {terminal,value,date} = JSON.parse(button.dataset.discountEdit);
        return value===saved.value && String(terminal)===String(saved.terminal) && (!date || date===saved.date);
      });
      (last?.closest('td[data-edit-cell]') ?? last ?? document.querySelector('.vitrine-catalog-search input[type="search"]'))?.focus();
    }
  } catch {}

  percent.addEventListener('input',() => {
    percent.removeAttribute('aria-invalid');
    updateTotal();
  });
  effectiveFrom.addEventListener('input',() => effectiveFrom.removeAttribute('aria-invalid'));
  function warn(field,message) {
    field.setAttribute('aria-invalid','true');
    field.focus();
    window.PlanexNotifications.show({tone:'danger',message});
  }

  form.addEventListener('submit',async event => {
    event.preventDefault();
    if (busy) return;
    if (!selection) {
      if (!terminalPicker.resolveValue()) warn(terminalPicker.field,'Выберите терминал.');
      else warn(ratePicker.field,'Выберите ставку терминальной обработки.');
      return;
    }
    const discount = discountValue();
    if (!(discount<=10000)) {
      warn(percent,'Укажите скидку от 0 до 100% с точностью до двух знаков.');
      return;
    }
    if (adding && discount===0) {
      warn(percent,'Укажите скидку больше 0%.');
      return;
    }
    const date = calendar.value();
    if (!date) {
      warn(effectiveFrom,'Введите действительную дату начала действия.');
      return;
    }

    const {terminal,value,viewDate} = selection;
    const controls = [percent,effectiveFrom,save,cancel,calendar.toggle];
    if (adding) controls.push(terminalPicker.field,ratePicker.field);
    busy = true;
    controls.forEach(control => { control.disabled = true; });
    try {
      const response = await fetch(form.dataset.endpoint,{method:'POST',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({catalogId:dialog.dataset.catalogId,terminal,cell:value,date,viewDate,
          discount:percent.value.trim()})});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error?.message);
      const page = new URL(location.href);
      if (dialog.dataset.directory!=='1') page.searchParams.set('tariffDate',result.date);
      try { sessionStorage.setItem(focusKey,JSON.stringify({terminal,value,date})); } catch {}
      location.replace(page);
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось сохранить скидку.'});
    } finally {
      busy = false;
      controls.forEach(control => { control.disabled = false; });
      percent.focus();
    }
  });
})();
