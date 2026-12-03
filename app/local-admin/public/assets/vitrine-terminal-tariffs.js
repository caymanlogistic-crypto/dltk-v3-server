'use strict';
(() => {
  const form = document.querySelector('[data-terminal-tariff-filters]');
  if (!form) return;
  const search = form.elements.tariffQuery;
  const focusKey = 'vitrine-tariff-search-focus';
  let timer;
  try {
    const caret = sessionStorage.getItem(focusKey);
    if (caret !== null) {
      sessionStorage.removeItem(focusKey);
      search.focus({preventScroll:true});
      search.setSelectionRange(Number(caret),Number(caret));
    }
    const published = sessionStorage.getItem('vitrine-tariff-published');
    if (published) {
      sessionStorage.removeItem('vitrine-tariff-published');
      window.PlanexNotifications.show({tone:'success',message:'Редакция сохранена. ' + published});
    }
  } catch {}
  function apply(restoreFocus = false) {
    clearTimeout(timer);
    if (!form.checkValidity()) return;
    if (restoreFocus && document.activeElement === search) {
      try { sessionStorage.setItem(focusKey,String(search.selectionStart)); } catch {}
    }
    form.requestSubmit();
  }
  const edition = form.querySelector('[data-tariff-edition]');
  const date = form.elements.tariffDate;
  const options = JSON.parse(edition.dataset.options);
  const selector = window.VitrineSelect.create(options,edition.dataset.selected,{showLabels:true});
  selector.field.setAttribute('aria-labelledby','tariff-edition-label');
  selector.field.placeholder = options.length ? 'Выберите редакцию' : 'Нет редакций';
  selector.field.disabled = !options.length;
  edition.append(selector.element);
  selector.field.addEventListener('change', () => {
    const selected = selector.resolveValue();
    if (selected === date.value || !options.some(option => option.value === selected)) return;
    date.value = selected;
    apply();
  });
  function schedule(event) {
    if (event.isComposing) return;
    clearTimeout(timer);
    timer = setTimeout(() => apply(true), 350);
  }
  form.addEventListener('submit', () => clearTimeout(timer));
  search.addEventListener('input',schedule);
  search.addEventListener('compositionstart',() => clearTimeout(timer));
  search.addEventListener('compositionend',schedule);
  const importDialog = document.querySelector('[data-directory-import-dialog]');
  const discountForm = document.querySelector('[data-tariff-discount-editor]');
  let refreshAfterImport = false;
  window.WorkspaceLive?.subscribe(({event,data}) => {
    if (event!=='terminal-tariffs.changed' || String(data.catalogId)!==form.elements.id.value
        || (form.dataset.terminal && !data.terminals.some(terminal => String(terminal) === form.dataset.terminal))) return;
    if (importDialog?.open) refreshAfterImport = true;
    else if (!discountForm || discountForm.closest('tr').hidden) location.reload();
  });
  importDialog?.addEventListener('close', () => { if (refreshAfterImport) location.reload(); });
  async function download(event) {
    const exportButton = event.currentTarget;
    exportButton.disabled = true;
    try {
      await window.VitrineTableExport.downloadFile(exportButton.dataset.tariffExport,'Тарифы терминалов');
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось скачать Excel.'});
    } finally {
      exportButton.disabled = false;
    }
  }
  for (const button of document.querySelectorAll('[data-tariff-export]')) button.addEventListener('click',download);

  const table = document.querySelector('.vitrine-tariff-matrix');
  if (!table) return;
  if (discountForm) connectDiscountEditor(discountForm);

  function connectDiscountEditor(editor) {
    const row = editor.closest('tr');
    const percent = editor.elements.discount;
    const effectiveFrom = editor.elements.effectiveFrom;
    const total = editor.querySelector('output');
    const save = editor.querySelector('button[type="submit"]');
    const cancel = editor.querySelector('[data-discount-cancel]');
    const number = new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2});
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const focusStorageKey = 'vitrine-tariff-discount-focus';
    let active = null;
    let busy = false;
    window.VitrineCompactInput.documentDate.bind(effectiveFrom);
    const calendar = window.VitrineCalendar.attach(editor,effectiveFrom,{kind:'date',fullYear:true,required:true});
    try {
      const lastCell = sessionStorage.getItem(focusStorageKey);
      sessionStorage.removeItem(focusStorageKey);
      if (lastCell) [...table.querySelectorAll('[data-tariff-discount-cell]')]
        .find(cell => cell.dataset.tariffDiscountCell===lastCell)?.focus();
    } catch {}

    function discountValue() {
      const input = percent.value.trim();
      if (input==='') return 0;
      if (!/^\d{1,3}(?:[.,]\d{1,2})?$/.test(input)) return NaN;
      return Math.round(Number(input.replace(',','.'))*100);
    }

    function updateTotal() {
      const discount = discountValue();
      const cents = Math.round(Number(active.dataset.base)*100);
      const payment = Math.floor((cents*(10000-discount)+5000)/10000)/100;
      total.textContent = discount<=10000 ? 'К оплате '+number.format(payment)+' ₽' : '';
    }

    function close(refocus=true) {
      calendar.close();
      row.hidden = true;
      active?.setAttribute('aria-expanded','false');
      if (refocus) active?.focus();
      active = null;
    }

    table.addEventListener('click',event => {
      const button = event.target.closest('[data-tariff-discount-cell]');
      if (!button || busy) return;
      if (active===button) { close(); return; }
      if (active) close(false);
      active = button;
      button.closest('tr').after(row);
      row.hidden = false;
      button.setAttribute('aria-expanded','true');
      percent.value = button.dataset.discount ? number.format(Number(button.dataset.discount)/100) : '';
      effectiveFrom.value = editor.dataset.today;
      percent.removeAttribute('aria-invalid');
      effectiveFrom.removeAttribute('aria-invalid');
      updateTotal();
      percent.focus();
      percent.select();
    });

    percent.addEventListener('input',() => {
      percent.removeAttribute('aria-invalid');
      updateTotal();
    });
    effectiveFrom.addEventListener('input',() => effectiveFrom.removeAttribute('aria-invalid'));
    cancel.addEventListener('click',() => close());
    editor.addEventListener('keydown',event => {
      if (event.key!=='Escape' || event.defaultPrevented || busy) return;
      event.preventDefault();
      close();
    });

    function warn(field,message) {
      field.setAttribute('aria-invalid','true');
      field.focus();
      window.PlanexNotifications.show({tone:'danger',message});
    }

    editor.addEventListener('submit',async event => {
      event.preventDefault();
      if (!active || busy) return;
      if (!(discountValue()<=10000)) {
        warn(percent,'Укажите скидку от 0 до 100% с точностью до двух знаков.');
        return;
      }
      const date = calendar.value();
      if (!date) {
        warn(effectiveFrom,'Введите действительную дату начала действия.');
        return;
      }
      const cell = active.dataset.tariffDiscountCell;
      busy = true;
      [percent,effectiveFrom,save,cancel,calendar.toggle].forEach(control => { control.disabled = true; });
      try {
        const response = await fetch(editor.dataset.endpoint,{method:'POST',
          headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
          body:JSON.stringify({catalogId:form.elements.id.value,terminal:form.dataset.terminal,
            cell,date,viewDate:form.elements.tariffDate.value,discount:percent.value.trim()})});
        const result = await response.json();
        if (!response.ok) throw new Error(result.error?.message);
        const page = new URL(location.href);
        page.searchParams.set('tariffDate',result.date);
        try { sessionStorage.setItem(focusStorageKey,cell); } catch {}
        location.replace(page);
      } catch (error) {
        window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось сохранить скидку.'});
      } finally {
        busy = false;
        [percent,effectiveFrom,save,cancel,calendar.toggle].forEach(control => { control.disabled = false; });
        percent.focus();
      }
    });
  }

  const defaultRateWidth = Number(table.dataset.tariffDefaultWidth);
  const preferences = JSON.parse(document.getElementById('workspace-preferences').content);
  const columns = [...table.querySelectorAll('col[data-tariff-column]')];
  const discountColumns = new Set([...table.querySelectorAll('[data-discount-column]')]
    .map(cell => cell.dataset.discountColumn));
  let system = preferences.layoutDefaults;
  let pending = {}, flight = {}, saving = false, saveTimer = null, drag = null;
  const maxWidth = value => Math.min(1200,Math.max(44,Math.round(value)));
  function applyWidths() {
    const overrides = {...system.settings.widths,...flight,...pending};
    if (drag) overrides[drag.key] = drag.width;
    const rem = parseFloat(getComputedStyle(document.documentElement).fontSize);
    const service = overrides.service ?? Math.round(Math.min(24*rem,Math.max(9*rem,innerWidth*.38)));
    const unit = overrides.unit ?? Math.round(4.75*rem);
    table.style.setProperty('--tariff-service-width',service+'px');
    table.style.setProperty('--tariff-unit-width',unit+'px');
    let total = service+unit;
    for (const column of columns.slice(2)) {
      const key = column.dataset.tariffColumn;
      const width = overrides[key] ?? (discountColumns.has(key) ? Math.max(defaultRateWidth,86) : defaultRateWidth);
      column.style.setProperty('--tariff-column-width',width+'px');
      total += width;
    }
    table.style.setProperty('--tariff-matrix-width',total+'px');
    table.toggleAttribute('data-tariff-unpinned',service+unit>table.parentElement.clientWidth-64);
  }
  applyWidths();
  window.addEventListener('resize',applyWidths);
  function receiveDefaults(defaults) {
    if (defaults?.version >= system.version) {
      system = defaults;
      applyWidths();
    }
  }
  window.WorkspaceLive?.subscribe(({event,data}) => {
    if (event==='grid.layout.changed' && data.layoutDefaultsKey===preferences.layoutDefaultsKey) {
      receiveDefaults(data.layoutDefaults);
    }
  });
  if (!preferences.editsLayoutDefaults) return;

  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const preferencesUrl = window.VitrineGridScope.url('/api/workspace/preferences');
  async function saveWidths() {
    clearTimeout(saveTimer);
    if (saving || !Object.keys(pending).length) return;
    saving = true;
    flight = pending;
    pending = {};
    try {
      const response = await fetch(preferencesUrl,{method:'POST',
        headers:{'X-CSRF-Token':csrf,'Content-Type':'application/json'},
        body:JSON.stringify({changes:{widths:flight}})});
      const result = await response.json();
      if (!response.ok) throw new Error(result.error?.message);
      receiveDefaults(result.layoutDefaults);
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message || 'Не удалось сохранить ширину столбца.'});
    } finally {
      flight = {};
      saving = false;
      applyWidths();
      if (Object.keys(pending).length) saveWidths();
    }
  }
  function commit(key,width) {
    pending[key] = width;
    applyWidths();
    clearTimeout(saveTimer);
    saveTimer = setTimeout(saveWidths,150);
  }
  for (const header of table.querySelectorAll('[data-tariff-width-key]')) {
    const key = header.dataset.tariffWidthKey;
    const grip = document.createElement('span');
    grip.className = 'display-column-resize';
    grip.tabIndex = 0;
    grip.setAttribute('role','separator');
    grip.setAttribute('aria-orientation','vertical');
    grip.setAttribute('aria-label','Ширина столбца '+(header.getAttribute('aria-label') ?? header.textContent.trim()));
    grip.setAttribute('aria-valuemin','44');
    grip.setAttribute('aria-valuemax','1200');
    const measured = () => Math.round(header.getBoundingClientRect().width);
    const updateLabel = () => grip.setAttribute('aria-valuenow',String(measured()));
    grip.addEventListener('focus',updateLabel);
    grip.addEventListener('pointerdown',event => {
      if (event.button!==0 || drag) return;
      event.preventDefault();
      grip.focus({preventScroll:true});
      const width = measured();
      drag = {key,pointerId:event.pointerId,startX:event.clientX,startWidth:width,width};
      grip.setPointerCapture(event.pointerId);
      document.body.classList.add('is-column-resizing');
    });
    grip.addEventListener('pointermove',event => {
      if (drag?.pointerId!==event.pointerId) return;
      drag.width = maxWidth(drag.startWidth+event.clientX-drag.startX);
      applyWidths();
      updateLabel();
    });
    for (const type of ['pointerup','pointercancel','lostpointercapture']) grip.addEventListener(type,event => {
      if (drag?.pointerId!==event.pointerId) return;
      const {startWidth,startX} = drag;
      drag = null;
      document.body.classList.remove('is-column-resizing');
      const width = maxWidth(startWidth+event.clientX-startX);
      if (type==='pointerup' && width!==startWidth) commit(key,width);
      else applyWidths();
      updateLabel();
    });
    grip.addEventListener('dblclick',event => { event.preventDefault(); commit(key,null); updateLabel(); });
    grip.addEventListener('keydown',event => {
      if (!['ArrowLeft','ArrowRight','Home'].includes(event.key)) return;
      event.preventDefault();
      const step = (event.key==='ArrowLeft' ? -1 : 1)*(event.shiftKey ? 1 : 10);
      commit(key,event.key==='Home' ? null : maxWidth(measured()+step));
      updateLabel();
    });
    header.append(grip);
  }
})();
