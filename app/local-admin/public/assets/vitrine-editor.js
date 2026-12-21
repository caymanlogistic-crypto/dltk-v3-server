'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  let active = null;
  let clearTarget = null;
  let clearRange = null;
  const clearDialog = document.querySelector('[data-clear-cell-dialog]');
  const clearTitle = clearDialog?.querySelector('#vitrine-clear-cell-title');
  const clearMessage = clearDialog?.querySelector('[data-clear-cell-message]');
  const rangePlural = new Intl.PluralRules('ru');
  const catalog = document.body.dataset.vitrineCatalog;
  const isTripGrid = !catalog && document.body.dataset.workspaceTable==='vyvoz';
  const isActiveTripGrid = isTripGrid && !['1','all'].includes(new URLSearchParams(location.search).get('archive'));
  const selectableOrderRows = isActiveTripGrid || document.body.hasAttribute('data-vitrine-row-selection');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
  const orderStatusMeta = document.getElementById('vitrine-order-statuses');
  const orderStatuses = JSON.parse(orderStatusMeta?.content || '{}');
  const fieldColorLists = JSON.parse(document.getElementById('vitrine-field-color-statuses')?.content || '{}');
  function fieldColorStatus(cell) {
    return Object.hasOwn(fieldColorLists,cell.dataset.column)
      ? JSON.parse(cell.parentElement.dataset.fieldColorStatuses || '{}')[cell.dataset.column] || ''
      : undefined;
  }
  function fieldColorStatusLabel(cell) {
    return fieldColorLists[cell.dataset.column]?.statuses[fieldColorStatus(cell)]?.label ?? '';
  }
  function repaintFieldColor(cell,fill) {
    if (cell.style.getPropertyValue('--order-status-fill').trim()===fill) return;
    if (fill) cell.style.setProperty('--order-status-fill',fill);
    else cell.style.removeProperty('--order-status-fill');
    window.VitrineDisplay?.paintCell(cell);
  }
  function applyFieldColor(cell,result) {
    const column=cell.dataset.column;
    if (!Object.hasOwn(result,'fieldColorStatus') || !Object.hasOwn(fieldColorLists,column)) return;
    const row=cell.parentElement;
    const statuses=JSON.parse(row.dataset.fieldColorStatuses || '{}');
    if (result.fieldColorStatus) statuses[column]=result.fieldColorStatus;
    else delete statuses[column];
    if (Object.keys(statuses).length) row.dataset.fieldColorStatuses=JSON.stringify(statuses);
    else delete row.dataset.fieldColorStatuses;
    repaintFieldColor(cell,result.fieldColorFill || '');
  }
  function repaintFieldColors(column,statusOptions) {
    if (column==='B') {
      for (const cell of document.querySelectorAll('td[data-column="B"][data-order-status]:not([data-order-status=""])')) {
        repaintFieldColor(cell,statusOptions[cell.dataset.orderStatus]?.color || '');
      }
      return;
    }
    for (const row of document.querySelectorAll('tr[data-field-color-statuses]')) {
      const code=JSON.parse(row.dataset.fieldColorStatuses)[column];
      if (!code) continue;
      const cell=row.querySelector('td[data-column="'+column+'"]');
      if (cell) repaintFieldColor(cell,statusOptions[code]?.color || '');
    }
  }
  function colorStatusControl(cell,{selected,inTransport=false}={}) {
    const column=cell.dataset.column;
    const fieldColor=fieldColorLists[column];
    if (!fieldColor && !cell.hasAttribute('data-order-status')) return null;
    const statuses=fieldColor ? fieldColor.statuses : orderStatuses;
    const initial=selected ?? (fieldColor ? fieldColorStatus(cell) : cell.dataset.orderStatus);
    const label=fieldColor?.label || 'Статус заказа';
    const options=()=>[{value:'',label:'Без статуса'},...Object.entries(statuses).map(([code,status])=>({
      value:code,label:status.label,color:status.color
    }))];
    const initialStatus=statuses[initial] ? initial : '';
    const picker=window.VitrineSelect.create(options(),initialStatus,{showColorSwatches:true,showLabels:true,floating:inTransport});
    picker.field.setAttribute('aria-label',label);
    const group=element('div','vitrine-editor-field-group');
    group.append(element('div','field-label',label),picker.element);
    if (inTransport) return {group,picker,options,initialStatus,colorFor:code=>statuses[code]?.color ?? ''};
    picker.field.classList.add('vitrine-editor-field');
    group.classList.add('vitrine-editor-status-group');
    window.VitrineQuickCatalog?.attach(picker,fieldColor ? 'fieldColor'+column : 'orderStatus',cell,data=>{
      const current=picker.resolveValue();
      for (const code of Object.keys(statuses)) delete statuses[code];
      Object.assign(statuses,data.orderStatuses);
      if (picker.field.isConnected) picker.replaceOptions(options(),current);
      repaintFieldColors(column,statuses);
    });
    if (fieldColor) group.querySelector('[data-quick-open]')?.setAttribute('aria-label','Открыть справочник — '+label);
    return {group,picker,options,initialStatus};
  }
  let invalidateOrderStatusOptions;
  if (isTripGrid) {
    const statusColumns = Object.fromEntries([
      ['client-order-statuses','B'],
      ...Object.entries(fieldColorLists).map(([column,{directory}])=>[directory,column]),
    ]);
    const pending = new Set(), refreshed = new Map();
    const delay = scope?.delay ?? window.setTimeout.bind(window);
    let timer = null, loading = false, retried = false;
    const lists = column => column==='B' ? (orderStatusMeta ? orderStatuses : null) : fieldColorLists[column]?.statuses;
    function repaintStatuses() {
      for (const [column,statuses] of refreshed) repaintFieldColors(column,statuses);
    }
    function scheduleStatusRead(wait=75) {
      if (timer!==null || loading || !pending.size || scope?.inactive) return;
      timer=delay(readStatusOptions,wait);
    }
    async function readStatusOptions() {
      timer=null;
      loading=true;
      const columns=[...pending];
      pending.clear();
      let success=false;
      try {
        const query = new URLSearchParams({table:'vyvoz',statusOptions:columns.join(',')});
        const response = await fetch(window.DltkPaths.path('/api/vitrine/rows?'+query),{credentials:'same-origin',cache:'no-store'});
        if (!response.ok) return;
        const {statusOptions} = await response.json();
        if (scope?.inactive) return;
        for (const column of columns) {
          if (pending.has(column)) continue;
          const options=lists(column);
          for (const code of Object.keys(options)) delete options[code];
          Object.assign(options,statusOptions?.[column]);
          refreshed.set(column,options);
          repaintFieldColors(column,options);
        }
        success=true;
      } catch (_) {
        // A later connection check retries without interrupting an open editor.
      } finally {
        loading=false;
        if (success) {
          retried=false;
          scheduleStatusRead();
        } else {
          for (const column of columns) pending.add(column);
          if (!retried) {
            retried=true;
            scheduleStatusRead(1000);
          }
        }
      }
    }
    invalidateOrderStatusOptions = directories=>{
      for (const directory of directories) {
        const column=statusColumns[directory];
        if (column && lists(column)) pending.add(column);
      }
      scheduleStatusRead();
    };
    on(window,'workspace:event',event=>{
      if (event.detail?.event==='directory.changed') invalidateOrderStatusOptions([event.detail.data?.key]);
    });
    on(window,'workspace:scoped-read',()=>invalidateOrderStatusOptions(Object.keys(statusColumns)));
    on(window,'workspace:connection',event=>{
      if (event.detail?.state!=='connecting') scheduleStatusRead();
    });
    on(window,'focus',()=>scheduleStatusRead());
    on(window,'vitrine-rows-updated',repaintStatuses);
  }
  const fleetGroups = Object.entries(JSON.parse(document.getElementById('vitrine-fleet-edit-groups')?.content || '{}'));
  const sharedOptionsMeta = document.getElementById('vitrine-shared-options');
  const sharedOptions = JSON.parse(sharedOptionsMeta?.content || '{}');
  const sharedOptionCatalogs = JSON.parse(sharedOptionsMeta?.dataset.catalogs || '{}');
  function patchSharedOptions(patch) {
    for (const [column,catalogId] of Object.entries(sharedOptionCatalogs)) {
      if (Number(catalogId)!==Number(patch.catalogId)) continue;
      if (patch.bindings?.length && !patch.bindings.some(binding=>binding.tableSlug==='vyvoz' && binding.fieldKey===column)) continue;
      const aliases = new Set(patch.aliases || [patch.beforeName,patch.name]);
      const options = (sharedOptions[column] || []).filter(option=>!aliases.has(option.value ?? option));
      if (patch.active!==false && patch.active!==0) {
        options.push(['E','T','U','U2'].includes(column)
          ? {value:patch.name,label:patch.name,color:patch.color} : patch.name);
      }
      sharedOptions[column] = options;
    }
  }
  const normalizeContainer = value => value.replace(/[ \t\u00a0\u202f-]+/g,'').toUpperCase();
  function containersInText(text) {
    const pattern=/(?<![\p{L}\p{N}])(?:[A-Za-z][ \t\u00a0\u202f-]*){3}[Uu](?:[ \t\u00a0\u202f-]*[0-9]){7}(?![\p{L}\p{N}])/gu;
    return Array.from(text.matchAll(pattern),match=>normalizeContainer(match[0])).filter(number=>{
      let sum=0;
      for (let position=0;position<10;position++) {
        const code=number.charCodeAt(position);
        // ISO 6346 assigns letter values starting at 10 and skips multiples of 11.
        const value=position<4 ? code-55+Math.floor((code-56)/10) : code-48;
        sum+=value*(1<<position);
      }
      return sum%11%10===Number(number[10]);
    });
  }
  function clipboardCellOptions(cell,html='',explicitRange=false) {
    const containerCell=isActiveTripGrid && cell?.dataset.column==='H';
    const literalCell=isActiveTripGrid && cell?.dataset.column==='AJ';
    const tables=(containerCell || literalCell) && !explicitRange && html && !window.VitrineRange?.hasAlignedClipboard?.(html)
      ? new DOMParser().parseFromString(html,'text/html').querySelectorAll('table') : [];
    const copiedRange=(containerCell || literalCell) && (explicitRange || Array.from(tables).some(table=>
      table.classList.contains('dltk-clipboard-range') ||
      Array.from(table.rows).reduce((count,row)=>count+row.cells.length,0)>1));
    return {containerCell,copiedRange,literalCell};
  }
  function isUnloadingCell(cell) {
    return cell.dataset.column==='K' && Number(cell.dataset.catalogId)>0 && document.body.dataset.workspaceTable==='vyvoz';
  }
  function isContainerTypeCell(cell) {
    return cell.dataset.column === 'I' && Number(cell.dataset.catalogId) > 0 &&
      document.body.dataset.workspaceTable === 'vyvoz';
  }
  const isEdoPartyCell = cell => /^(AA|AC|AE|AG)$/.test(cell.dataset.sharedChoices || '');
  const isDropoffCell = cell => Boolean(window.VitrineDropoff?.supports(cell));
  function isTripExpenseCopy(cell,source) {
    return isActiveTripGrid && source?.table==='vyvoz' && source.column==='Y' && cell.dataset.column==='Y';
  }
  function isTripFormulaCopy(cell,source) {
    return isActiveTripGrid && source?.hasFormula===true && source.table==='vyvoz' &&
      source.column===cell.dataset.column && ['W','Y'].includes(source.column);
  }
  function hasDraft(editor) {
    return (editor.cargoWeights ? editor.cargoWeights.dirty() : editor.field.value!==editor.initialValue)
      || isTripFormulaCopy(editor.cell,editor.paste?.source)
      || editor.expenseVat?.dirty()
      || (editor.globalRule && editor.globalRule.checked!==editor.initialGlobal)
      || editor.tripChargeOption!==editor.initialTripChargeOption
      || (editor.tariff?.checkbox.checked && editor.tariff.multiplier.value!=='1')
      || editor.dropoff?.dirty()
      || editor.unload?.dirty()
      || editor.orderedParties?.dirty()
      || editor.fleetDriver?.dirty()
      || editor.international?.dirty()
      || (editor.orderControl && editor.orderControl.resolveValue() !== editor.initialOrder)
      || (editor.requestField && editor.requestField.checked !== editor.initialRequest);
  }
  function report(text, tone = 'warning') {
    window.PlanexNotifications.show({ tone, message:text });
  }
  function reportReadOnly(cell) {
    const tripAssignment = isTripGrid && (cell.dataset.column==='P' || cell.hasAttribute('data-expense-carrier-message'));
    if (tripAssignment && window.VitrineTripDelivered?.tripOrderHint(cell.dataset.readonlyCell)) return;
    report(cell.dataset.readonlyCell, tripAssignment ? 'danger' : 'info');
  }
  function reportTripChangeError(cell,error,fallback) {
    if (error.tripOrderExplained || window.VitrineTripDelivered?.cancelled(error)) return;
    const message=error.message || fallback;
    if (isTripGrid && ['O','P','S','Y'].includes(cell?.dataset.column) && window.VitrineTripDelivered?.tripError(message)) return;
    report(message,error.code==='trip_delivered_locked' ? 'info' : 'danger');
  }
  function notifyDerivedCell(cell) {
    if (cell.hasAttribute('data-trip-logist-editor')) {
      report('Откройте ячейку, чтобы выбрать логиста или вернуться к назначению по перевозчику.','info');
      return;
    }
    if (!catalog && ['Тарифы терминалов','Расчёт рейса','Услуги терминала'].includes(cell.dataset.derivedSource)) {
      report(cell.dataset.emptyLabel,'info');
      return;
    }
    const margin=!catalog && cell.dataset.column==='Z' && cell.dataset.derivedSource;
    report(margin ? 'Маржа рассчитывается автоматически. Эту ячейку нельзя редактировать.'
      : 'Данные берутся из справочника. Эту ячейку нельзя редактировать.', 'info');
  }
  function terminalFieldBlocked(cell) {
    if (!cell.matches('[data-trip-terminal-field]') || !cell.closest('[data-trip-terminal-fields-blocked]')) return false;
    report(cell.dataset.emptyLabel,'info');
    return true;
  }
  function isTerminalAddress(cell) {
    return document.body.dataset.vitrineCatalogKind==='terminals-main' && cell.dataset.column==='E';
  }
  const loadError = document.querySelector('meta[name="vitrine-load-error"]')?.content;
  if (loadError) report(loadError,'danger');
  function element(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function close(restoreFocus=true) {
    if (!active || active.saving) return;
    const {cell,panel,dropoff} = active;
    panel.remove();
    cell.classList.remove('is-editing');
    active = null;
    table?.classList.remove('has-editor');
    table?.classList.add('keyboard-navigation');
    if (restoreFocus && (dropoff || panel.classList.contains('vitrine-consignee-editor') ||
        !isTripGrid || ['decimal-weight','cargo-weights'].includes(cell.dataset.compactInput))) {
      const target=window.VitrineRows?.resolveCell(cell) ?? cell;
      target.focus({preventScroll:true});
    }
    window.dispatchEvent(new CustomEvent('vitrine-editor-closed'));
  }
  function position() {
    if (!active || active.inlinePassword) return;
    const panel = active.panel;
    if (active.inline) {
      const rect = active.cell.getBoundingClientRect();
      panel.style.setProperty('--vitrine-editor-left',rect.left+'px');
      panel.style.setProperty('--vitrine-editor-top',rect.top+'px');
      panel.style.setProperty('--vitrine-editor-width',rect.width+'px');
      panel.style.setProperty('--vitrine-editor-height',rect.height+'px');
      return;
    }
    positionPanel(panel,active.cell);
  }
  function positionPanel(panel,cell) {
    const rect = cell.getBoundingClientRect();
    const width = panel.offsetWidth;
    const height = panel.offsetHeight;
    panel.style.setProperty('--vitrine-editor-left',Math.max(10,Math.min(rect.left,window.innerWidth-width-10))+'px');
    let top = rect.bottom + 4;
    if (top + height > window.innerHeight - 10) top = Math.max(10, rect.top - height - 4);
    panel.style.setProperty('--vitrine-editor-top',Math.max(10,Math.min(top,window.innerHeight-height-10))+'px');
  }
  function bindWeightEditorPaste(field) {
    field.addEventListener('paste',event=>{
      if (event.defaultPrevented || !event.clipboardData) return;
      event.preventDefault();
      const editor=active;
      if (editor?.field!==field || editor.saving || field.disabled || window.VitrineRangePaste?.busy()) return;
      const text=event.clipboardData.getData('text/plain');
      if (text.includes('/')) {
        report('Вставьте один вес. Для нетто и брутто груза используйте AI.','danger');
        return;
      }
      const digits=text.replace(/[^0-9]/g,'');
      if (!digits || digits.length>15000) {
        report('Вставьте вес, содержащий от 1 до 15 000 цифр.','danger');
        return;
      }
      field.value=digits;
      field.setSelectionRange(digits.length,digits.length);
      editor.paste={source:null};
      window.VitrineRange?.pasted();
      fitEditor();
    });
    field.addEventListener('input',()=>{
      if (active?.field===field) active.paste=null;
    });
  }

  function expenseFormulaField(field) {
    const wrapper=element('div','vitrine-expense-formula-field');
    const preview=element('div','vitrine-expense-formula-preview');
    const text=element('span','vitrine-expense-formula-text');
    preview.setAttribute('aria-hidden','true');
    preview.append(text);
    wrapper.append(field,preview);

    const startsFormula=value=>value.trimStart().startsWith('=');
    const allowed=value=>startsFormula(value)
      ? /^[ \t\u00a0\u202f]*=[0-9.,+*/() \t\u00a0\u202f−WwKkMmКкМм-]*$/u.test(value)
      : /^[0-9., \t\u00a0\u202f]*$/u.test(value);
    const insert=value=>field.value.slice(0,field.selectionStart)+value+field.value.slice(field.selectionEnd);
    let lastValue=field.value;
    const syncScroll=()=>{ preview.scrollLeft=field.scrollLeft; };

    function render() {
      const value=field.value;
      const references=startsFormula(value)
        ? [...value.matchAll(/(?<![\p{L}\d.,])(?:[Ww]|[Kk][Mm]|[Кк][Мм])(?![\p{L}\d.,])/gu)] : [];
      preview.hidden=references.length===0;
      wrapper.classList.toggle('has-mileage-reference',!preview.hidden);
      text.replaceChildren();
      if (preview.hidden) return;
      let end=0;
      for (const match of references) {
        const [reference]=match;
        const index=match.index;
        const token=element('span','vitrine-expense-formula-reference',reference);
        token.dataset.reference=reference;
        text.append(value.slice(end,index),token);
        end=index+reference.length;
      }
      text.append(value.slice(end));
      requestAnimationFrame(syncScroll);
    }

    function accept() {
      if (!allowed(field.value)) {
        const caret=Math.min(field.selectionStart,lastValue.length);
        field.value=lastValue;
        field.setSelectionRange(caret,caret);
      }
      lastValue=field.value;
      render();
    }

    field.addEventListener('beforeinput',event=>{
      if (event.isComposing || event.data===null || (event.data==='=' && !startsFormula(field.value))) return;
      if (!allowed(insert(event.data))) event.preventDefault();
    },true);
    field.addEventListener('paste',event=>{
      if (!event.clipboardData) return;
      const pasted=event.clipboardData.getData('text/plain');
      if (!allowed(startsFormula(pasted) ? pasted.trim() : insert(pasted))) {
        event.preventDefault();
        event.stopImmediatePropagation();
        report('В формуле расхода можно использовать числа, знаки +, −, *, /, скобки и ссылку W «КМ».','info');
      }
    },true);
    field.addEventListener('input',event=>{ if (!event.isComposing) accept(); });
    field.addEventListener('compositionend',accept);
    field.addEventListener('scroll',syncScroll);
    render();
    return wrapper;
  }

  function bindTripFormulaPaste(cell,field) {
    field.addEventListener('paste',event=>{
      if (active?.cell!==cell || !event.clipboardData) return;
      const value=event.clipboardData.getData('text/plain');
      const copiedCell=event.clipboardData.getData('application/x-dltk-cell');
      const html=event.clipboardData.getData('text/html');
      if (!copiedCell && !html) return;
      let source;
      try {
        if (copiedCell) source=JSON.parse(copiedCell);
        else {
          const cells=window.VitrineRange?.parse(value,false,{html});
          if (cells?.length===1 && cells[0].length===1) source=cells[0][0].source;
        }
      } catch { return; }
      if (!isTripFormulaCopy(cell,source) && !isTripExpenseCopy(cell,source)) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      const editor=active;
      const pending=pasteText(cell,value,{inEditor:true,copiedCell:JSON.stringify(source)}).catch(error=>{
        report(error.message || 'Не удалось вставить данные.','danger');
        return false;
      });
      editor.formulaPaste=pending;
      pending.then(()=>{
        if (editor.formulaPaste===pending) delete editor.formulaPaste;
      });
    },true);
    field.addEventListener('input',()=>{
      if (active?.cell===cell && (isTripFormulaCopy(cell,active.paste?.source) || isTripExpenseCopy(cell,active.paste?.source))) {
        active.paste=null;
      }
    });
  }

  function attachCargoWeights(panel,net,initial,firstCharacter) {
    const gross=element('input','field-input vitrine-editor-field vitrine-money-input');
    net.classList.add('vitrine-money-input');
    gross.autocomplete='off';
    window.VitrineCompactInput['cargo-weights'].bind(gross);
    const split=value=>value.split('/').map(part=>part.trim().replace(/^—$/u,''));
    const initialParts=split(initial);
    const [initialNet,initialGross='']=initialParts.length<=2 ? initialParts : [initial];
    net.value=firstCharacter ?? initialNet;
    gross.value=initialGross;
    const fields=[net,gross];
    for (const [index,input] of fields.entries()) {
      const name=['Вес нетто, кг','Вес брутто груза, кг'][index];
      input.setAttribute('aria-label',name);
      const group=element('label','vitrine-editor-field-group');
      group.append(element('span','field-label',name),input);
      panel.append(group);
      input.addEventListener('paste',event=>{
        const pasted=event.clipboardData?.getData('text/plain')?.trim()??'';
        if (!pasted.includes('/')) return;
        event.preventDefault();
        const weight=/^(?:[0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,][0-9]{1,3})?$/u;
        const parts=split(pasted);
        if (parts.length!==2 || !parts.some(Boolean) || parts.some(part=>part && !weight.test(part))) {
          report('Вставьте нетто и брутто через «/», до трёх знаков после запятой.','danger');
          return;
        }
        fields.forEach((field,index)=>{
          field.value=parts[index];
          field.dispatchEvent(new Event('input',{bubbles:true}));
        });
      });
    }
    const number=weight=>Number(weight.replace(/\s/g,'').replace(',','.'));
    if (initialGross && number(initialNet)>number(initialGross)) {
      panel.append(element('p','vitrine-editor-help','В сохранённой записи первый вес больше второго. Проверьте, где нетто и где брутто.'));
    }
    return {
      gross,
      dirty:()=>net.value!==initialNet || gross.value!==initialGross,
      value:()=>gross.value.trim() ? (net.value.trim()||'—')+' / '+gross.value.trim() : net.value.trim(),
    };
  }
  function fitEditor() {
    if (!active) return;
    const {panel,field} = active;
    if (field.tagName === 'TEXTAREA') {
      const measure = element('span','vitrine-text-measure');
      measure.style.setProperty('--vitrine-measure-font',getComputedStyle(field).font);
      measure.textContent = field.value;
      document.body.append(measure);
      const desiredWidth = Math.max(380,measure.getBoundingClientRect().width + 50);
      measure.remove();
      panel.style.setProperty('--vitrine-editor-width',Math.min(desiredWidth,900,window.innerWidth-20)+'px');
      field.style.removeProperty('--vitrine-editor-field-height');
      field.setAttribute('data-fit-editor','');
      const chromeHeight = panel.offsetHeight - field.offsetHeight;
      const availableHeight = Math.max(60,window.innerHeight - chromeHeight - 20);
      field.style.setProperty('--vitrine-editor-field-min-height',Math.min(94,availableHeight)+'px');
      field.style.setProperty('--vitrine-editor-field-height',Math.min(field.scrollHeight+2,availableHeight)+'px');
    }
    position();
  }
  const pendingCells = new Set();
  const pasteUndo = [];
  let undoing = false;
  function snapshot(cell) {
    return {cell, value:cell.dataset.formula??cell.textContent, edited:cell.classList.contains('local-edited'), beforeRevision:Number(cell.dataset.revision), beforeHash:window.VitrineGridScope.baseHash(cell)};
  }
  function rememberPaste(before, result, source) {
    pasteUndo.push({...before, revision:result.revision, baseHash:result.baseHash,
      tripChargeOption:result.previousTripChargeOption,blocked:result.transportCopied || isTripExpenseCopy(before.cell,source) ||
        Array.isArray(result.tripConsignees) || Array.isArray(result.tripObservers)});
  }
  function updatePreviousUndo(state) {
    for (let index=pasteUndo.length-1;index>=0;index--) {
      const entry=pasteUndo[index];
      const items=entry.range?.cells??[entry];
      const item=items.find(candidate=>Number(candidate.row??candidate.cell?.dataset.row)===state.row &&
        (candidate.column??candidate.cell?.dataset.column)===state.column);
      if (!item) continue;
      if (item.revision===state.beforeRevision && item.baseHash===state.beforeHash) {
        item.revision=state.revision;
        item.baseHash=state.baseHash;
      }
      return;
    }
  }
  async function undoPaste() {
    if (undoing || pendingCells.size) { report('Дождитесь сохранения ячейки.'); return; }
    const entry = pasteUndo.at(-1);
    if (!entry) return;
    if (entry.blocked) { report('Используйте общую историю для отмены вставки со связанными полями.'); return; }
    if (entry.range) {
      try {
        const restored=await window.VitrineRangePaste.undo(entry.range);
        pasteUndo.pop();
        for (const state of restored) updatePreviousUndo(state);
      }
      catch(error) { report(error.message || 'Не удалось отменить вставку диапазона.','danger'); }
      return;
    }
    const cell = window.VitrineRows?.resolveCell(entry.cell) || entry.cell;
    if (Number(cell.dataset.revision) !== entry.revision || (catalog === 'employees' && window.VitrineGridScope.baseHash(cell) !== entry.baseHash)) {
      report('Ячейка изменилась после вставки. Отмена не выполнена.', 'danger'); return;
    }
    undoing = true; pendingCells.add(cell); cell.setAttribute('aria-busy','true');
    try {
      const result = await writeCell(cell,entry.value,!entry.edited,null,'undo',undefined,undefined,undefined,undefined,
        {tripChargeOption:entry.edited && entry.value!=='' ? entry.tripChargeOption : undefined});
      applyResult(cell,result); pasteUndo.pop();
      updatePreviousUndo({row:Number(cell.dataset.row),column:cell.dataset.column,
        beforeRevision:entry.beforeRevision,beforeHash:entry.beforeHash,revision:result.revision,baseHash:result.baseHash});
      if (isTripGrid) {
        if (cell.isConnected) flash(cell);
      } else {
        const shown=window.VitrineRows&&!cell.isConnected?await window.VitrineRows.activate(cell):cell;
        if(shown){flash(shown);table?.classList.add('keyboard-navigation');select(shown);shown.focus({preventScroll:true});reveal(shown);}
      }
    } catch(error) {
      report(error instanceof TypeError ? 'Нет связи с сервером. Отмена не выполнена.' : error.message,'danger');
    } finally { undoing = false; pendingCells.delete(cell); cell.removeAttribute('aria-busy'); }
  }
  function updateDerivedLabel(cell,value) {
    if (value) cell.removeAttribute('aria-label');
    else cell.setAttribute('aria-label',cell.dataset.emptyLabel);
  }
  function paintOutput(output,value) {
    if (output.hasAttribute('data-trip-margin-value')) {
      const exact=String(value??'');
      output.dataset.tripMarginValue=exact;
      output.textContent=window.VitrineCompactInput.tripMarginDisplay(exact);
    } else output.textContent=value;
    window.VitrineRows?.updateSettlementAmount?.(output,value);
  }
  function applyResult(cell, result) {
    if (result.templateStructureChanged) {
      window.location.reload();
      return;
    }
    if (Number(cell.dataset.revision || 0) > result.revision) return;
    if (result.fieldColorOnly) {
      cell.dataset.revision=String(result.revision);
      cell.dataset.base=result.baseHash;
      applyFieldColor(cell,result);
      return;
    }
    if (cell.dataset.column==='Y' && (Object.hasOwn(result,'expenseMarginOverride') || !result.value)) {
      cell.toggleAttribute('data-expense-margin-override',!!result.expenseMarginOverride && !!result.value);
    }
    if (Object.hasOwn(result,'expenseVatRate')) cell.dataset.expenseVatRate=result.expenseVatRate??'';
    if (Object.hasOwn(result,'expenseVatNeedsReview')) {
      cell.toggleAttribute('data-expense-vat-needs-review',Boolean(result.expenseVatNeedsReview));
    }
    const netAmount=cell.querySelector('[data-trip-vat-net]');
    if (netAmount && (Object.hasOwn(result,'tripVatNet') || result.value==='')) {
      netAmount.dataset.tripVatNet=result.tripVatNet??'';
    }
    if (typeof result.selectedChoice==='string') cell.dataset.selectedChoice=result.selectedChoice;
    if (result.rowToken) window.VitrineRows?.applyRowToken(cell.parentElement,result);
    window.VitrineTripDelivered?.paint(cell.parentElement,result.tripDelivered);
    if (typeof result.tripCancelled==='boolean') {
      window.VitrineRows?.setTripRowGreyFlag(cell.parentElement,'data-trip-row-cancelled',result.tripCancelled);
      cell.parentElement.dataset.tripStatusRevision=String(result.revision);
    }
    if ('formula' in result) {
      if (result.formula===null) delete cell.dataset.formula;
      else cell.dataset.formula=result.formula;
    }
    window.VitrineDropoff?.update(cell,result);
    window.VitrineTripUnload?.update(cell,result);
    if (cell.hasAttribute('data-trip-observers') && Array.isArray(result.tripObservers)) {
      cell.dataset.tripObservers=JSON.stringify(result.tripObservers);
    }
    if (cell.hasAttribute('data-trip-consignees') && Array.isArray(result.tripConsignees)) {
      cell.dataset.tripConsignees=JSON.stringify(result.tripConsignees);
    }
    if (isTripGrid && (cell.hasAttribute('data-trip-observers') || cell.dataset.column==='DP')) cell.title=result.value;
    const unloadLabel = result.tripUnload?.label;
    const slotRequested = cell.dataset.kind === 'slot' && window.VitrineSlot.isRequest(result.value);
    const integerMask = ['weight','distance','money','cargo-value','cargo-places'].includes(cell.dataset.kind)
      ? window.VitrineCompactInput[cell.dataset.kind] : null;
    const integerDigits = integerMask?.read(result.value);
    const displayValue = slotRequested ? window.VitrineSlot.requestLabel
      : integerDigits ? integerMask.format(integerDigits) : (unloadLabel ?? result.value);
    const tripValue = cell.querySelector('[data-trip-vehicle-value]');
    if (cell.hasAttribute('data-trip-unload-contacts')) {
      cell.dataset.unloadValue=String(displayValue ?? '');
      const label=cell.querySelector('[data-unload-contact-label]');
      const count=cell.querySelector('[data-unload-contact-count]');
      if (label && count) {
        label.textContent=result.unloadContactParts?.label ?? result.unloadContactPreview ?? displayValue;
        count.textContent=result.unloadContactParts?.count ?? '';
        count.hidden=!count.textContent;
      } else cell.textContent=result.unloadContactPreview ?? displayValue;
      if (cell.dataset.unloadValue) cell.setAttribute('aria-haspopup','dialog');
      else cell.removeAttribute('aria-haspopup');
    } else if (cell.hasAttribute('data-trip-person-name')) {
      const fullName = String(displayValue ?? '');
      cell.dataset.tripPersonName = fullName;
      cell.textContent = window.VitrinePersonNames.shortNames(fullName);
    } else {
      const output=tripValue ?? cell.querySelector('[data-trip-dropoff-value],[data-password-cell-value],[data-employee-name-value],[data-trip-invoice-value],[data-settlement-amount],[data-trip-delivered-value],[data-trip-margin-value]') ?? cell;
      paintOutput(output,displayValue);
    }
    const copyDropoff=cell.querySelector('[data-trip-dropoff-copy]');
    if (copyDropoff) copyDropoff.hidden=!String(displayValue ?? '').trim();
    const driverCard=cell.querySelector('[data-trip-driver-button]');
    if (driverCard) driverCard.hidden=!String(displayValue ?? '').trim();
    if (['O','P'].includes(cell.dataset.column)) window.VitrineRows?.updateVehicleDriver(cell.parentElement);
    if (cell.dataset.column==='S' && typeof result.expenseCarrierSelected==='boolean') {
      const expense=cell.parentElement.querySelector('[data-expense-carrier-message]');
      if (expense) {
        if (result.expenseCarrierSelected) {
          expense.removeAttribute('aria-readonly');
          delete expense.dataset.readonlyCell;
        } else {
          expense.setAttribute('aria-readonly','true');
          expense.dataset.readonlyCell=expense.dataset.expenseCarrierMessage;
        }
      }
    }
    cell.dataset.original = result.original ?? '';
    cell.dataset.revision = String(result.revision);
    if (result.unloadChoices) {
      const unload=cell.parentElement.querySelector('td[data-column="K"]');
      if (unload) unload.dataset.choices=JSON.stringify(result.unloadChoices);
    }
    if (result.values) for (const sibling of cell.parentElement.querySelectorAll('td[data-edit-cell]')) {
      if (!Object.hasOwn(result.values,sibling.dataset.column)) continue;
      const value=result.values[sibling.dataset.column];
      const output=sibling.querySelector('[data-trip-dropoff-value],[data-trip-services-value],[data-trip-invoice-value],[data-settlement-amount],[data-trip-delivered-value],[data-trip-margin-value]')||sibling;
      const changed=(output.dataset.tripMarginValue??output.textContent)!==value;
      paintOutput(output,value);
      if (sibling.dataset.derivedSource) {
        updateDerivedLabel(sibling,value);
        if (changed) flash(sibling);
      }
    }
    if (result.fleetDocuments) {
      const docs = result.fleetDocuments;
      for (const sibling of cell.parentElement.querySelectorAll('td[data-kind="fleet-document"],td[data-column="P"]')) {
        const birth = sibling.dataset.column === 'P';
        sibling.textContent = docs.values[sibling.dataset.column];
        sibling.dataset.original = sibling.textContent;
        if (birth && !Object.hasOwn(result,'fleetBirthEditable')) continue;
        if (!birth) {
          sibling.dataset.base = docs.baseHash;
          sibling.dataset.revision = String(docs.revision);
        }
        const reason = birth && result.fleetBirthEditable ? '' : docs.readOnly;
        sibling.toggleAttribute('data-readonly-cell',Boolean(reason));
        if (reason) {
          sibling.dataset.readonlyCell = reason;
          sibling.setAttribute('aria-readonly','true');
        } else sibling.removeAttribute('aria-readonly');
      }
    }
    if (catalog && !result.fleetDocumentEdit) for (const sibling of cell.parentElement.querySelectorAll('td[data-edit-cell]:not([data-kind="fleet-document"])')) {
      sibling.dataset.revision = String(result.revision);
      if (catalog === 'employees') sibling.dataset.base = result.baseHash;
    }
    if(Object.hasOwn(result,'referenceId'))cell.dataset.referenceId=String(result.referenceId||'');
    if(Object.hasOwn(result,'catalogId'))cell.dataset.catalogId=String(result.catalogId||'');
    cell.dataset.base = result.baseHash;
    if (Object.hasOwn(result,'orderStatus')) {
      cell.dataset.orderStatus = result.orderStatus;
      cell.style.setProperty('--order-status-fill',orderStatuses[result.orderStatus]?.color || '');
    }
    applyFieldColor(cell,result);
    if (Object.hasOwn(result,'multipleConsigneesFill')) {
      if (result.multipleConsigneesFill) cell.style.setProperty('--multiple-consignees-fill',result.multipleConsigneesFill);
      else cell.style.removeProperty('--multiple-consignees-fill');
    }
    if (Object.hasOwn(result,'catalogFill')) {
      if (result.catalogFill) cell.style.setProperty('--catalog-fill',result.catalogFill);
      else cell.style.removeProperty('--catalog-fill');
    }
    if (result.orderFill) cell.style.setProperty('--order-status-fill',result.orderFill);
    if (cell.dataset.kind === 'status') {
      cell.dataset.statusId = result.statusId ?? '';
      cell.dataset.statusColor = result.statusColor ?? '';
      cell.classList.toggle('has-status-color', Boolean(result.statusColor));
      if (result.statusColor) cell.style.setProperty('--status-fill',result.statusColor);
      else cell.style.removeProperty('--status-fill');
    }
    cell.classList.toggle('local-edited', Boolean(result.edited));
    cell.classList.toggle('conflict', Boolean(result.conflict));
    window.VitrineDisplay?.paintCell(cell);
    if (['I','J'].includes(cell.dataset.column)) window.VitrineContainerRules?.paintRow(cell.parentElement);
    if (cell.dataset.derivedSource) {
      updateDerivedLabel(cell,result.value);
      return;
    }
  }
  function fleetBirthRevision(cell) {
    return Number(cell.parentElement.querySelector('td[data-column="J"]')?.dataset.revision || 0);
  }
  const retryableCellRequests=new WeakMap();
  async function writeCell(cell, value, reset = false, paste = null, editAction = null, orderStatus = undefined, dropoffDetails = undefined, fleetGroup = undefined, birthRevision = undefined, editFields = undefined) {
    const pendingCopy=window.VitrineClipboardHistory?.settled();
    if (pendingCopy) await pendingCopy;
    const draft=cell.closest('[data-trip-draft]');
    if (!draft && cell.closest('[data-draft-slot]')) return window.VitrineDirectoryDrafts.write(cell,value,fleetGroup);
    if (!fleetGroup && fleetGroups.length && cell.dataset.column==='P') {
      fleetGroup={P:value};
      birthRevision=fleetBirthRevision(cell);
    }
    const payload=editFields?.tripLogistRevision!==undefined
      ? {action:'saveTripLogist',row:Number(cell.dataset.row),accountId:Number(value),revision:editFields.tripLogistRevision}
      : {row:Number(cell.dataset.row),column:cell.dataset.column,value,
      revision:Number(cell.dataset.revision || 0),baseHash:window.VitrineGridScope.baseHash(cell),reset,editAction:editAction||(reset?'reset':paste?'paste':'edit'),
      ...(draft?.dataset.tripDraftAnchor ? {draftAnchor:Number(draft.dataset.tripDraftAnchor)} : {}),
      ...(draft?.hasAttribute('data-trip-day-slot') ? {draftDaySlot:true} : {}),
      ...(draft?.hasAttribute('data-trip-transit-draft') ? {draftTransit:true} : {}),
      ...(paste ? {paste} : {}),orderStatus,dropoffDetails,fleetGroup,birthRevision,...editFields};
    if (isTripGrid && ['O','S'].includes(cell.dataset.column) && paste?.source?.column===cell.dataset.column) {
      payload.transportRevisions=window.VitrineRange?.transportRevisions(cell.parentElement);
    }
    const retryable=draft || payload.action==='saveTripLogist';
    const signature=retryable ? JSON.stringify(payload) : null;
    const previous=retryableCellRequests.get(cell);
    const requestId=previous?.signature===signature ? previous.requestId : crypto.randomUUID();
    if(retryable)retryableCellRequests.set(cell,{signature,requestId});
    const url=window.VitrineGridScope.url('/api/vitrine/cell');
    const options={
      method:'POST', credentials:'same-origin',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify({...payload,requestId})
    };
    const save = (window.VitrineTripDelivered?.write(fetch,url,options) ?? fetch(url,options)).then(async response => {
      const result = await response.json();
      if (!response.ok || result.error) {
        throw Object.assign(new Error(result.error?.message || 'Не удалось сохранить ячейку.'),{code:result.error?.code});
      }
      if (typeof result.value !== 'string' || !Number.isInteger(result.revision) || typeof result.baseHash !== 'string') throw new Error('Неполный ответ сервера. Обновите страницу.');
      return result;
    });
    window.VitrineRows?.trackCellWrite(requestId,save.then(()=>true,()=>false));
    if (isTripGrid) {
      window.VitrineRows?.trackRowWrite(requestId,save.then(
        result=>Boolean(result.createdRow || result.removedRow || result.tripTransitChanged
          || (cell.dataset.column==='F' && !result.fieldColorOnly)),()=>false
      ));
    }
    const result = await save;
    if(retryable)retryableCellRequests.delete(cell);
    applySavedEffects(cell,result,editAction);
    return result;
  }
  function applySavedEffects(cell,result,editAction) {
    if (result.fieldColorOnly) return;
    if (result.removedRow) {
      window.VitrineRows?.refreshManifest({keepViewport:true,removedRow:result.removedRow})
        .catch(error=>report(error.message || 'Не удалось обновить список строк.','danger'));
      return;
    }
    const dateColumn=document.getElementById('vitrine-trip-date-groups')?.dataset.dateColumn ?? 'F';
    if (!result.createdRow) window.VitrineRows?.refreshTripStorage(cell.dataset.row,cell.dataset.column);
    if (!result.createdRow && (cell.dataset.column===dateColumn || result.tripTransitChanged)) {
      window.VitrineRows?.refreshTripDates(cell);
    }
    if (result.dependentCell) window.VitrineRows?.patch(result.dependentCell);
    for (const patch of result.dependentCells ?? []) window.VitrineRows?.patch(patch);
    for (const patch of result.unloadCells ?? []) window.VitrineRows?.patch(patch);
    if (typeof result.fleetDocumentValue==='string') {
      window.VitrineRows?.applyFleetDocuments(result.createdRow ?? cell.dataset.row,result.fleetDocumentValue,editAction==='clear');
    }
    if (!result.createdRow && cell.dataset.column!==dateColumn) {
      window.VitrineRows?.refreshActiveColumnFilters({pickupChanged:cell.dataset.column==='E'});
    }
    if (result.reauthenticate) location.assign(window.DltkPaths?.path('/login') ?? '/login');
  }
  async function showCreatedTrip(cell,row,pasted=false) {
    rememberCreatedTripRows({[cell.dataset.row]:row});
    try {
      await window.VitrineRows.refreshManifest({
        keepViewport:true,filledDrafts:[cell.dataset.row]
      });
      if (pasted) window.VitrineRows.reportHiddenPastedRows([row]);
    } catch(error) {
      const saved=document.body.dataset.workspaceTable==='vyvoz' ? 'Рейс сохранён.' : 'Запись сохранена.';
      report(error.message || saved+' Обновите таблицу.','danger');
    }
  }
  function flash(cell, remote = false, cleared = false) {
    cell.classList.remove('just-saved','just-remote','just-cleared','just-restored'); void cell.offsetWidth;
    cell.classList.add(cleared ? 'just-cleared' : remote ? 'just-remote' : 'just-saved');
  }
  function applyRemote(cell, result) {
    const changed = Number(result.revision) > Number(cell.dataset.revision || 0);
    const valueChanged = (cell.dataset.unloadValue ?? cell.querySelector('[data-trip-margin-value]')?.dataset.tripMarginValue
      ?? cell.textContent) !== result.value;
    applyResult(cell,result);
    if (!changed || !cell.isConnected) return;
    if (result.action==='clear' && !result.value) {
      if (valueChanged) flash(cell,false,true);
      return;
    }
    if (cell.dataset.derivedSource) {
      if (valueChanged) flash(cell);
      return;
    }
    const actorId = Number(result.actorId);
    if (Number.isSafeInteger(actorId) && actorId > 0 && actorId !== Number(document.body.dataset.workspaceUser)) {
      flash(cell,true);
      window.dispatchEvent(new CustomEvent('vitrine-remote-change',{detail:{...result,cell}}));
    }
  }
  function beginEditorOpening(cell, commandTime) {
    const now=performance.now();
    const opening={startedAt:Number.isFinite(commandTime) && commandTime>=0 && commandTime<=now ? commandTime : now};
    window.dispatchEvent(new CustomEvent('vitrine-editor-starting',{detail:{cell,opening}}));
    return opening;
  }
  function editTime(cell, firstDigit = null, commandTime) {
    if (active || pendingCells.has(cell)) return;
    const opening=beginEditorOpening(cell,commandTime);
    select(cell);
    const panel = element('div','vitrine-time-inline');
    const field = element('input','field-input vitrine-time-inline-field');
    field.type = 'text'; field.inputMode = 'numeric'; field.autocomplete = 'off'; field.maxLength = 8;
    field.setAttribute('aria-label','Время');
    field.placeholder = '08:00';
    field.value = firstDigit === null ? cell.textContent : firstDigit;
    const error = element('p'); error.hidden = true;
    const saveButton = element('button');
    panel.append(field); document.body.append(panel);
    cell.classList.add('is-editing'); table?.classList.add('has-editor');
    active = {panel,cell,field,initialValue:cell.textContent,buttons:[],saveButton,error,saving:false,inline:true};
    window.dispatchEvent(new CustomEvent('vitrine-editor-opened',{detail:{row:Number(cell.dataset.row),column:cell.dataset.column,opening}}));
    panel.addEventListener('keydown',event => {
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); }
      if (event.key === 'Enter' && !event.isComposing) { event.preventDefault(); save(); }
      if (event.key === 'Tab') event.preventDefault();
    });
    position(); field.focus(); field.setSelectionRange(field.value.length,field.value.length);
  }
  async function save(reset = false, clear = false) {
    if (!active || active.saving) return;
    const editor = active;
    if (!reset && !clear && editor.formulaPaste) {
      if (!await editor.formulaPaste || active!==editor || editor.saving) return;
    }
    const multiplier=editor.tariff?.multiplier;
    if (!reset && !clear && editor.tariff?.checkbox.checked && !multiplier.validity.valid) {
      editor.error.textContent=multiplier.validationMessage;
      editor.error.hidden=false;
      multiplier.setAttribute('aria-invalid','true');
      if (!isTripGrid) multiplier.focus();
      fitEditor();
      return;
    }
    if (editor.cell.dataset.kind === 'password' && editor.field.value === '') { close(); return; }
    if (!reset && !clear && !editor.expenseVat && (editor.cell.dataset.compactInput || editor.cell.dataset.kind==='slot') &&
        !editor.cell.hasAttribute('data-draft-allow-empty') && !hasDraft(editor)) {
      close();
      return;
    }
    const colorList = fieldColorLists[editor.cell.dataset.column];
    const selectedStatus = !reset && editor.orderControl ? editor.orderControl.resolveValue() : undefined;
    const colorChanged = colorList && selectedStatus!==undefined && selectedStatus!==editor.initialOrder;
    const colorOnly = colorChanged && Number(editor.cell.dataset.row)>0 &&
      editor.field.value===editor.initialValue && !editor.expenseVat?.dirty() &&
      !editor.dropoff?.dirty() && !editor.unload?.dirty() && !editor.orderedParties?.dirty() && !editor.paste &&
      (!editor.requestField || editor.requestField.checked===editor.initialRequest);
    const fieldColorEdit = colorChanged ? {fieldColorStatus:selectedStatus,...(colorOnly ? {fieldColorOnly:true} : {})} : undefined;
    if (!reset && !clear && !colorChanged && !editor.paste &&
        ((editor.unload && !editor.unload.dirty()) || (editor.orderedParties && !editor.orderedParties.dirty()))) {
      close();
      return;
    }
    const unloadPoints = !reset && !clear && !colorOnly && !editor.paste && editor.unload ? editor.unload.values() : undefined;
    if (unloadPoints===null) {
      report('Выберите адрес для каждой точки выгрузки.','danger');
      return;
    }
    const partyLabels=!reset && !clear && !colorOnly && !editor.paste ? editor.orderedParties?.values() : undefined;
    if (partyLabels===null) {
      const label=editor.cell.dataset.column==='AE' ? 'грузополучателей' : 'наблюдателей';
      report('Выберите '+label+' из списка. Каждого можно выбрать один раз.','danger');
      return;
    }
    const expenseVat=!reset && !clear && !colorOnly ? editor.expenseVat?.input() : null;
    const copiedExpense=expenseVat && isTripExpenseCopy(editor.cell,editor.paste?.source);
    if (expenseVat && !editor.expenseVat.canConfirm()) {
      report('Подтвердить старый расход может логист.','danger');
      return;
    }
    if (copiedExpense && editor.cell.hasAttribute('data-expense-vat-needs-review')) {
      report('Введите сумму с НДС или без НДС вручную.','danger');
      return;
    }
    if (expenseVat && !expenseVat.rate) {
      report(editor.expenseVat.canChoose ? 'Выберите ставку НДС перевозчика.'
        : 'Сначала логисту нужно выбрать ставку НДС перевозчика в поле «Расход».','danger');
      (editor.expenseVat.canChoose ? editor.expenseVat.picker.field : editor.field).focus({preventScroll:true});
      return;
    }
    if (expenseVat && !expenseVat.value.trim()) {
      report('Укажите сумму расхода.','danger');
      editor.expenseVat.amountField().focus({preventScroll:true});
      return;
    }
    let internationalValue;
    if (!reset && !clear && editor.international) {
      try { internationalValue=editor.international.value(); }
      catch (error) { report(error.message,'danger'); return; }
    }
    const value = clear ? '' : internationalValue ?? (colorOnly ? editor.cell.textContent : unloadPoints ? (unloadPoints[0]?.address ?? '')
      : partyLabels ? (partyLabels[0] ?? '')
      : editor.requestField?.checked ? window.VitrineSlot.requestLabel
      : editor.cargoWeights ? editor.cargoWeights.value()
      : copiedExpense || (!reset && isTripFormulaCopy(editor.cell,editor.paste?.source)) ? editor.paste.source.value
      : expenseVat ? expenseVat.value
      : editor.resolveValue ? editor.resolveValue() : editor.field.value);
    if (!reset && !clear && isTerminalAddress(editor.cell) && [...value].length>1024) {
      report('Укажите адрес терминала длиной до 1024 символов.','danger');
      editor.field.focus({preventScroll:true});
      return;
    }
    if (editor.tripLogistRevision!==undefined && (value===null || !/^\d+$/.test(value))) {
      report('Выберите логиста из списка.','danger');
      editor.field.focus({preventScroll:true});
      return;
    }
    if (editor.dropoff && !colorOnly && !value) {
      report('Выберите точку сдачи из списка.','info');
      if (!isTripGrid) editor.field.focus();
      return;
    }
    if (editor.globalRule && !value) {
      report('Выберите юрлицо или отметьте «Глобальное правило».','danger');
      editor.field.focus({preventScroll:true});
      return;
    }
    if (!reset && value === null) {
      report(editor.requestIncoterms ? 'Выберите условия перевозки из списка.' : isContainerTypeCell(editor.cell)
        ? 'Выберите тип контейнера из подсказок.'
        : isUnloadingCell(editor.cell) ? 'Выберите точку выгрузки из подсказок.'
          : editor.cell.dataset.column === 'O' ? 'Выберите машину из подсказок.' : 'Выберите клиента из подсказок.','danger');
      if (!isTripGrid) editor.field.focus();
      return;
    }
    if (!reset && editor.clientFreeDays && value.trim()!=='' && !/^[0-9]+$/.test(value.trim())) {
      report('Введите целое неотрицательное число бесплатных дней.','danger');
      if (!isTripGrid) editor.field.focus();
      return;
    }
    editor.saving = true;
    editor.error.hidden = true;
    editor.buttons.forEach(button => { button.disabled = true; });
    editor.field.disabled = true;
    if (editor.globalRule) editor.globalRule.disabled=true;
    editor.expenseVat?.disable(true);
    if (editor.cargoWeights) editor.cargoWeights.gross.disabled=true;
    if (editor.tripChargeControl) editor.tripChargeControl.disabled=true;
    const tariffControls=[editor.tariff?.checkbox,multiplier].filter(control=>control && !control.disabled);
    tariffControls.forEach(control=>control.disabled=true);
    if (editor.orderField) editor.orderField.disabled = true;
    if (editor.requestField) editor.requestField.disabled = true;
    if (editor.slotDayField) editor.slotDayField.disabled = true;
    editor.dropoff?.fields.forEach(field=>field.disabled=true);
    editor.unload?.disable(true);
    const partySelection=partyLabels===undefined ? {} : {
      [editor.cell.dataset.column==='AE' ? 'consigneeLabels' : 'observerLabels']:partyLabels,
    };
    editor.orderedParties?.disable(true);
    editor.fleetDriver?.fields.forEach(field=>field.disabled=true);
    if (!editor.inlinePassword) editor.saveButton.textContent = 'Сохраняю…';
    editor.panel.setAttribute('aria-busy', 'true');
    const cell = editor.cell;
    const before = snapshot(cell);
    try {
      const result = await writeCell(cell, value, reset, reset || clear ? null : editor.paste,clear ? 'clear' : null,
        colorList ? undefined : selectedStatus,
        colorOnly ? undefined : editor.dropoff?.values(),editor.fleetDriver?.values(),editor.fleetDriver?.birthRevision,
        {...fieldColorEdit,unloadPoints,...partySelection,...(expenseVat && (!copiedExpense || !editor.paste.expenseRate) ? {expenseVat:{rate:expenseVat.rate,side:expenseVat.side}} : {}),tripChargeOption:clear || reset ? undefined : editor.tripChargeOption,
          tripLogistRevision:editor.tripLogistRevision});
      if(result.createdRow){
        editor.saving=false;
        close(false);
        await showCreatedTrip(cell,result.createdRow);
        if (editor.panel.classList.contains('vitrine-consignee-editor') && selected?.isConnected &&
            selected.dataset.row===String(result.createdRow) && selected.dataset.column==='AE') {
          selected.focus({preventScroll:true});
        }
        return;
      }
      applyResult(cell,result);
      if (!reset && !clear && editor.paste && !result.draft) rememberPaste(before,result,editor.paste.source);
      editor.saving = false;
      close();
      if (result.draftSaved) {
        await window.VitrineDirectoryDrafts.finish(cell);
        return;
      }
      if (!result.draft) flash(cell,false,clear);
    } catch (error) {
      editor.saving = false;
      editor.buttons.forEach(button => { button.disabled = false; });
      editor.field.disabled = Boolean(editor.globalRule?.checked);
      if (editor.globalRule) editor.globalRule.disabled=false;
      editor.expenseVat?.disable(false);
      if (editor.cargoWeights) editor.cargoWeights.gross.disabled=false;
      if (editor.tripChargeControl) editor.tripChargeControl.disabled=false;
      tariffControls.forEach(control=>control.disabled=false);
      if (editor.orderField) editor.orderField.disabled = false;
      if (editor.requestField) editor.requestField.disabled = false;
      if (editor.slotDayField) editor.slotDayField.disabled = false;
      editor.dropoff?.fields.forEach(field=>field.disabled=false);
      editor.unload?.disable(false);
      editor.orderedParties?.disable(false);
      editor.fleetDriver?.fields.forEach(field=>field.disabled=false);
      if (!editor.inlinePassword) editor.saveButton.textContent = 'Сохранить';
      editor.panel.removeAttribute('aria-busy');
      editor.error.textContent = error instanceof TypeError ? 'Нет связи с сервером. Текст сохранён в поле — повторите попытку.' : error.message;
      if (!error.tripOrderExplained && !window.VitrineTripDelivered?.cancelled(error)) {
        if (error.code?.startsWith('margin_rule_') || (isTripGrid && cell.dataset.column==='Y')) editor.error.hidden=false;
        else report(editor.error.textContent,error.code==='trip_delivered_locked' ? 'info' : 'danger');
      }
      position();
      if (editor.dropoff) {
        const focusField=error.code==='invalid_dropoff_date' ? editor.dropoff.dateField : editor.field;
        focusField.focus({preventScroll:true});
      } else if (!isTripGrid || cell.dataset.column==='Y' || error.code==='expense_income_required' || error.code==='revision_conflict'
          || editor.slotDayField?.checked || editor.tripLogistRevision!==undefined
          || ['decimal-weight','cargo-weights','cargo-value'].includes(cell.dataset.compactInput) || window.VitrineTripDelivered?.cancelled(error)) {
        (editor.expenseVat?.amountField() ?? (editor.globalRule?.checked ? editor.globalRule : editor.field)).focus({preventScroll:true});
      }
    }
  }
  function fleetGroupFields(panel, cell, field, group) {
    const [title,columns] = group;
    panel.setAttribute('aria-label',title);
    const peers = columns.map(column => cell.parentElement.querySelector('td[data-column="' + column + '"]'))
      .filter(peer => peer && !peer.hasAttribute('data-readonly-cell'));
    const initial = peers.map(peer => peer.textContent);
    const fields = peers.map((peer, index) => {
      const column = peer.dataset.column;
      const input = column === cell.dataset.column ? field : element('input','field-input vitrine-editor-field');
      input.type = 'text';
      input.autocomplete = 'off';
      const calendarKind = {P:'birth-date',O:'passport-issued',L:'license-issued',M:'license-date'}[column];
      input.maxLength = ({A:28,B:160,H:28,I:160,D:65,E:45,F:45,G:100,Q:100,J:50,N:400,K:80})[column] ?? 10;
      const phone = peer.dataset.compactInput === 'phone';
      if (calendarKind) {
        input.dataset.calendarKind=calendarKind;
        input.id ||= 'vitrine-fleet-date-'+column;
        window.VitrineCompactInput.documentDate.bind(input);
      }
      if (input !== field) {
        input.value=initial[index];
        if (phone) window.VitrineCompactInput.phone.bind(input);
      }
      if (column==='B' || column==='I') input.addEventListener('input',()=>{
        const start=input.value.slice(0,input.selectionStart).toUpperCase().length;
        const end=input.value.slice(0,input.selectionEnd).toUpperCase().length;
        input.value=input.value.toUpperCase();
        input.setSelectionRange(start,end);
      });
      const title = peer.dataset.label;
      const label = element('label','vitrine-editor-field-group');
      input.setAttribute('aria-label',title);
      label.append(element('span','field-label',title),input);
      panel.append(label);
      return input;
    });
    return {fields, birthRevision:fleetBirthRevision(cell),
      dirty:() => fields.some((input,index) => input.value !== initial[index]),
      values:() => Object.fromEntries(peers.map((peer,index) => [peer.dataset.column,fields[index].value]))};
  }
  function expenseVatFields(panel,cell,gross) {
    const labels=JSON.parse(document.body.dataset.expenseVatOptions);
    const options=[{value:'',label:'Выберите ставку НДС'},
      ...Object.entries(labels).map(([value,label])=>({value,label}))];
    let initialRate=cell.dataset.expenseVatRate??'';
    const picker=window.VitrineSelect.create(options,initialRate,{showLabels:true});
    picker.field.setAttribute('aria-label','Выбор НДС');
    picker.field.setAttribute('aria-required','true');
    const legacyExpense=cell.hasAttribute('data-expense-vat-needs-review');
    const canChooseRate=document.body.hasAttribute('data-expense-vat-can-choose');
    const canCompleteLegacy=legacyExpense && document.body.hasAttribute('data-expense-vat-can-complete-legacy');
    const canChoose=()=>canChooseRate || (canCompleteLegacy && !initialRate);
    const canConfirm=()=>!legacyExpense || canChoose();
    picker.field.classList.add('vitrine-editor-field','vitrine-expense-vat-rate');
    const net=element('input','field-input vitrine-editor-field vitrine-money-input');
    net.type='text';
    net.autocomplete='off';
    window.VitrineCompactInput.decimalMoney.bind(net);
    gross.setAttribute('data-expense-vat-amount','');
    net.setAttribute('data-expense-vat-amount','');
    bindTripFormulaPaste(cell,net);
    const label=(title,body,tag='label')=>{
      const wrapper=element(tag,'vitrine-editor-field-group');
      wrapper.append(element('span','field-label',title),body);
      return wrapper;
    };
    const savedGross=cell.textContent.trim();
    const rateLine=element('div','vitrine-expense-vat-rate-line');
    const vatAmount=element('output','vitrine-expense-vat-amount');
    rateLine.append(picker.element,vatAmount);
    gross.removeAttribute('aria-label');
    panel.append(label('Расход с НДС',expenseFormulaField(gross)),label('Выбор НДС',rateLine,'div'),label('Расход без НДС',net));
    function syncFields(disabled=false) {
      const allowConfirmation=canConfirm();
      gross.disabled=net.disabled=disabled || !allowConfirmation;
      picker.field.disabled=disabled || !canChoose();
    }
    function focusField() {
      if (canChoose() && !picker.resolveValue()) return picker.field;
      if (canConfirm()) return gross;
      const status=active?.orderField;
      return status && !status.disabled ? status : (active?.buttons[1]??gross);
    }
    syncFields();

    const parse=value=>{
      const match=value.trim().replace(/[   ]/g,'').match(/^([0-9]{1,7})(?:[.,]([0-9]{1,2}))?$/);
      return match ? Number(match[1])*100+Number((match[2]??'').padEnd(2,'0')) : null;
    };
    const format=minor=>window.VitrineCompactInput.money.format(String(Math.floor(minor/100)))+
      (minor%100 ? ','+String(minor%100).padStart(2,'0') : '');
    const initialGross=gross.value;
    let side='gross';
    let updatingGross=false;
    let formulaPreview;
    let formulaTimer;
    let previewVersion=0;
    function recalculate() {
      const rate=picker.resolveValue();
      const factor=100+(Number(rate)||0);
      let grossMinor;
      let netMinor;
      if (side==='gross') {
        const input=gross.value===formulaPreview?.expression ? formulaPreview.amount
          : gross.value===initialGross && gross.value.trimStart().startsWith('=') ? savedGross : gross.value;
        grossMinor=parse(input);
        netMinor=rate && grossMinor!==null ? Math.floor((grossMinor*100+Math.floor(factor/2))/factor) : null;
        net.value=netMinor===null ? '' : format(netMinor);
      } else {
        netMinor=parse(net.value);
        grossMinor=rate && netMinor!==null ? Math.floor((netMinor*factor+50)/100) : null;
        gross.value=grossMinor===null ? '' : format(grossMinor);
        updatingGross=true;
        gross.dispatchEvent(new Event('input',{bubbles:true}));
        updatingGross=false;
      }
      vatAmount.textContent=rate && grossMinor!==null && netMinor!==null
        ? (rate==='none' ? 'НДС' : 'НДС '+rate+'%')+' = '+format(grossMinor-netMinor)+' ₽' : '';
    }
    function previewFormula() {
      clearTimeout(formulaTimer);
      const version=++previewVersion;
      const expression=gross.value;
      if (!expression.trimStart().startsWith('=') || expression===initialGross || expression===formulaPreview?.expression) return;
      formulaTimer=setTimeout(async()=>{
        if (active?.expenseVat?.net!==net) return;
        try {
          const url=window.VitrineGridScope.url('/api/vitrine/paste-check');
          const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{
            'Content-Type':'application/json','X-CSRF-Token':csrf
          },body:JSON.stringify({action:'previewExpenseFormula',row:Number(cell.dataset.row),column:'Y',value:expression})});
          if (!response.ok) return;
          const {gross:amount}=await response.json();
          if (version!==previewVersion || active?.expenseVat?.net!==net || gross.value!==expression) return;
          formulaPreview={expression,amount};
          recalculate();
        } catch (_) {
          // Saving also evaluates the formula and reports any server error.
        }
      },220);
    }
    gross.addEventListener('input',()=>{
      if (updatingGross) return;
      side='gross';
      recalculate();
      previewFormula();
    });
    net.addEventListener('input',()=>{
      side='net';
      recalculate();
      if (active?.expenseVat?.net===net) active.paste=null;
    });
    picker.field.addEventListener('change',()=>{
      if (active?.expenseVat?.net===net && isTripExpenseCopy(cell,active.paste?.source)) active.paste=null;
      recalculate();
    });
    recalculate();

    return {
      get canChoose() { return canChoose(); },
      canConfirm,picker,net,
      useCopiedRate(rate) {
        if (rate!==null) picker.replaceOptions(options,rate);
        recalculate();
      },
      dirty:()=>picker.resolveValue()!==initialRate || side==='net',
      input:()=>({side,rate:picker.resolveValue(),value:side==='gross' ? gross.value : net.value}),
      amountField:()=>side==='gross' ? gross : net,
      focusField,
      disable:syncFields,
      async refreshRate() {
        if (initialRate || Number(cell.dataset.row)<=0) return;
        try {
          const url=window.VitrineGridScope.url('/api/vitrine/rows',{ids:[Number(cell.dataset.row)],expenseVat:'1'});
          const response=await fetch(url,{credentials:'same-origin',cache:'no-store'});
          if (!response.ok) return;
          const {rate}=await response.json();
          if (!rate || active?.expenseVat?.net!==net || active.saving || picker.resolveValue()) return;
          cell.dataset.expenseVatRate=initialRate=rate;
          picker.replaceOptions(options,rate);
          const focused=document.activeElement;
          syncFields();
          if (focused && panel.contains(focused) && focused.disabled) focusField().focus({preventScroll:true});
          recalculate();
        } catch (_) {
          // The write validates the current carrier and its rate again.
        }
      },
    };
  }
  const tripChargeWholeRubles=new Intl.NumberFormat('ru-RU');
  function multiplyTripCharge(rate, coefficient) {
    const match=coefficient.trim().match(/^([0-9]+)(?:[.,]([0-9]+))?$/);
    if (!match) return null;
    const [,whole,fraction='']=match;
    const factor=BigInt(whole+fraction);
    if (factor===0n) return null;
    const scale=10n**BigInt(fraction.length);
    const minor=(BigInt(rate.minor)*factor+scale/2n)/scale;
    if (minor===0n || minor>=100000000000000n) return null;
    const cents=minor%100n;
    return tripChargeWholeRubles.format(minor/100n).replace(/\u00a0/g,' ')
      +(cents ? ','+String(cents).padStart(2,'0') : '');
  }
  async function fillTripCharge(editor, tariff, allowSuggestion) {
    const {cell,field} = editor;
    const {multiplierGroup,checkbox,caption,multiplier} = tariff;
    const endpoint = window.VitrineGridScope.url('/api/vitrine/rows',{ids:[Number(cell.dataset.row)],rowFilters:true});
    const params = new URL(endpoint,location.href);
    params.searchParams.set('tripCharge',cell.dataset.column);
    try {
      const response = await fetch(params,{credentials:'same-origin'});
      if (!response.ok) throw new Error();
      const {prices,message,selected,variants} = await response.json();
      if (active!==editor || editor.saving) return;

      let rate=null, manualValue=field.value;
      const canPrefill=allowSuggestion && !editor.initialValue && !hasDraft(editor);
      const pickRate = option => {
        const available=prices.filter(price=>price.option===option);
        return available.length===1 ? available[0] : null;
      };
      function clearMultiplierError() {
        if (multiplier.hasAttribute('aria-invalid')) editor.error.hidden=true;
        multiplier.removeAttribute('aria-invalid');
        multiplier.setCustomValidity('');
      }
      function applyMultiplier() {
        clearMultiplierError();
        const amount=multiplyTripCharge(rate,multiplier.value);
        if (amount===null) {
          multiplier.setCustomValidity('Введите положительный коэффициент, при котором сумма от 0,01 ₽ до 999 999 999 999,99 ₽.');
          return;
        }
        field.value=amount;
      }
      function setTariff(next, useTariff, hint) {
        if (checkbox.checked) field.value=manualValue;
        rate=next;
        checkbox.disabled=multiplier.disabled=!rate;
        checkbox.checked=Boolean(rate && useTariff);
        clearMultiplierError();
        if (rate) {
          const [year,month,day]=rate.from.split('-');
          caption.replaceChildren('Тариф: ',element('strong','',
            `${rate.amount} ₽ (действует с ${day}.${month}.${year.slice(-2)})`));
          manualValue=field.value;
          if (checkbox.checked) applyMultiplier();
        } else caption.textContent=hint || message || 'Ставка в тарифах не найдена.';
        fitEditor();
      }
      checkbox.addEventListener('change',()=>{
        if (!rate) return;
        if (checkbox.checked) {
          manualValue=field.value;
          applyMultiplier();
        } else {
          field.value=manualValue;
          clearMultiplierError();
        }
        fitEditor();
      });
      multiplier.addEventListener('input',()=>{
        if (!rate) return;
        if (!checkbox.checked) manualValue=field.value;
        checkbox.checked=true;
        applyMultiplier();
        fitEditor();
      });
      field.addEventListener('input',()=>{
        checkbox.checked=false;
        clearMultiplierError();
      });

      const variantNames=Object.entries(variants);
      if (!variantNames.length) {
        setTariff(pickRate(''),canPrefill);
        return;
      }

      const variantLabel=cell.dataset.column==='BJ' ? 'Вид досмотра' : 'Вид отправки';
      const chooseHint='Выберите '+variantLabel.toLocaleLowerCase('ru')+'.';
      const options=[{value:'',label:'Не выбран'},...variantNames.map(([code,name])=>{
        const found=pickRate(code);
        return {value:code,label:found ? name+' · '+found.amount+' ₽' : name};
      })];
      const initial=options.some(option=>option.value===selected) ? selected : '';
      const control=window.VitrineSelect.create(options,initial,{showLabels:true});
      control.field.setAttribute('aria-label',variantLabel);
      const group=element('div','vitrine-editor-field-group');
      group.append(element('div','field-label',variantLabel),control.element);
      multiplierGroup.after(group);
      editor.tripChargeControl=control.field;
      editor.initialTripChargeOption=editor.tripChargeOption=initial;
      setTariff(initial ? pickRate(initial) : null,canPrefill,initial ? '' : chooseHint);
      control.field.addEventListener('change',()=>{
        const choice=control.resolveValue() || '';
        editor.tripChargeOption=choice;
        setTariff(choice ? pickRate(choice) : null,true,choice ? '' : chooseHint);
      });
    } catch {
      if (active===editor) {
        caption.textContent = 'Не удалось загрузить тариф.';
        fitEditor();
      }
    }
  }
  function open(cell, firstCharacter = null, commandTime) {
    if (cell.hasAttribute('data-ezz-record')) {
      cell.querySelector(':scope > [data-ezz-open]')?.click();
      return;
    }
    const tripLogistEditor=cell.hasAttribute('data-trip-logist-editor');
    if (terminalFieldBlocked(cell)) return;
    if (window.VitrineTripDelivered?.blocked(cell)) return;
    if (window.VitrineDirectoryAddress?.openCell(cell,firstCharacter)) return;
    if (cell.dataset.tripInvoiceGroup && window.VitrineTripInvoices) {
      window.VitrineTripInvoices.open(cell);
      return;
    }
    if (cell.hasAttribute('data-trip-transport-editor') && window.VitrineTripTransport) {
      window.VitrineTripTransport.open(cell,firstCharacter);
      return;
    }
    const terminalPriceLink=cell.querySelector('[data-terminal-price-link]');
    if (terminalPriceLink) {
      terminalPriceLink.click();
      return;
    }
    const card = {'unload-contacts':window.VitrineUnloadContacts,'client-unload-points':window.VitrineClientUnloadPoints,
      'client-managers':window.VitrineClientManagers,'carrier-logists':window.VitrineClientManagers,'carrier-fleet':window.VitrineCarrierFleet}[cell.dataset.kind];
    const tripAction=cell.querySelector('[data-trip-services-button]');
    if (tripAction) {
      tripAction.click();
      return;
    }
    if (cell.hasAttribute('data-readonly-cell') && !card) {
      reportReadOnly(cell);
      return;
    }
    if (!tripLogistEditor && cell.dataset.derivedSource && !cell.matches('[data-trip-unload-contacts][aria-haspopup]')) {
      notifyDerivedCell(cell);
      return;
    }
    if (pendingCells.has(cell)) { report('Дождитесь сохранения ячейки.'); return; }
    if (active) {
      if (active.cell === cell) { active.field.focus(); return; }
      report('Сначала сохраните правку или нажмите «Отмена»');
      active.field.focus();
      return;
    }
    if (cell.matches('[data-trip-unload-contacts][aria-haspopup]')) {
      select(cell);
      cell.focus({preventScroll:true});
      window.VitrineTripUnload?.openContacts(cell);
      return;
    }
    if (card) {
      select(cell);
      cell.focus({preventScroll:true});
      card.open(cell);
      return;
    }
    const opening=beginEditorOpening(cell,commandTime);
    document.querySelectorAll('.vitrine-folder[open]').forEach(folder => { folder.open = false; });
    const draftType = cell.dataset.draftType;
    const accountPassword = cell.dataset.kind === 'password';
    const password = accountPassword || draftType === 'password';
    const panel = element('section', password ? 'vitrine-password-inline auth-password' : 'vitrine-editor');
    panel.setAttribute('role', password ? 'group' : 'dialog');
    const isStatus = cell.dataset.kind === 'status';
    const isSlot = cell.dataset.kind === 'slot';
    const decimalMoney = cell.dataset.compactInput === 'decimalMoney';
    const mask = isSlot ? window.VitrineSlot : decimalMoney ? null : window.VitrineCompactInput[cell.dataset.compactInput];
    const isContainer = cell.dataset.kind === 'container';
    const isSingleLine = isContainer || decimalMoney || cell.hasAttribute('data-single-line');
    const pickupEditor = cell.dataset.column === 'E' && Number(cell.dataset.catalogId) > 0 &&
      document.body.dataset.workspaceTable === 'vyvoz';
    const dropoffEditor = isDropoffCell(cell);
    if (dropoffEditor) panel.classList.add('vitrine-dropoff-editor');
    const unloadEditor = isUnloadingCell(cell);
    const orderedPartyEditor=isTripGrid && cell.matches(window.VitrineTripUnload.orderedPartySelector);
    if (unloadEditor || orderedPartyEditor) panel.classList.add('vitrine-unload-editor');
    if (orderedPartyEditor && cell.dataset.column==='AE') panel.classList.add('vitrine-consignee-editor');
    const fleetEditor = !catalog && cell.dataset.column==='O' && Number(cell.dataset.catalogId)>0;
    const documentStatusEditor = !catalog && ['T','U','U2'].includes(cell.dataset.column) &&
      Number(cell.dataset.catalogId)>0 && document.body.dataset.workspaceTable==='vyvoz';
    const catalogEditor = tripLogistEditor || documentStatusEditor || fleetEditor || dropoffEditor || pickupEditor || (['B', 'I', 'K', 'S'].includes(cell.dataset.column) && document.body.dataset.workspaceTable === 'vyvoz');
    const incomeEditor = !catalog && cell.dataset.column==='X' && document.body.dataset.workspaceTable==='vyvoz';
    const expenseVatEditor = isTripGrid && cell.dataset.column==='Y' && document.body.hasAttribute('data-expense-vat-options');
    const tripCharge = isTripGrid && ['BG','BH','BI','BJ','BK'].includes(cell.dataset.column) && Number(cell.dataset.row)>0;
    const tripModeEditor = !catalog && cell.dataset.column==='AZ' && document.body.dataset.workspaceTable==='vyvoz';
    const slotApplicationEditor = !catalog && cell.dataset.column==='N' && document.body.dataset.workspaceTable==='vyvoz';
    const commentEditor = !catalog && ['V','AJ','AK'].includes(cell.dataset.column) && document.body.dataset.workspaceTable==='vyvoz';
    const label = incomeEditor ? 'Доход с НДС' : cell.dataset.label;
    const column=cell.dataset.column;
    const visibleLetter=['international','international-requests'].includes(document.body.dataset.workspaceTable)
      ? cell.closest('table')?.querySelector('th[data-column="'+column+'"] .vitrine-column-letter')?.textContent.trim()
      : null;
    const dialogName = (visibleLetter || column) + cell.dataset.row + (label ? ' · ' + label : '');
    const compactEditor = mask || isSingleLine || isStatus || catalogEditor || incomeEditor || tripModeEditor || commentEditor || slotApplicationEditor || catalog;
    if (compactEditor && !unloadEditor && !orderedPartyEditor) {
      panel.setAttribute('aria-label', dialogName);
    } else {
      const clientName = unloadEditor ? cell.parentElement.querySelector('td[data-column="B"]')?.textContent.trim() : '';
      const title = element('h2', 'vitrine-editor-title', unloadEditor ? 'Выгрузки' : orderedPartyEditor ? (cell.dataset.column==='AE' ? 'Грузополучатели' : 'Наблюдатели') : dialogName);
      if (unloadEditor || orderedPartyEditor) {
        title.classList.add('vitrine-unload-title');
        if (clientName) title.append(' ',element('strong','',clientName));
      }
      title.id = 'vitrine-editor-title';
      panel.setAttribute('aria-labelledby', title.id);
      panel.append(title);
      if (!compactEditor && !orderedPartyEditor) panel.append(element('p', 'vitrine-editor-note', 'Изменения сохраняются в БД'));
    }

    let choices = [];
    try {
      const shared=cell.dataset.sharedChoices;
      choices=shared ? sharedOptions[shared]
        : JSON.parse(cell.dataset.choices || '[]');
    } catch {}
    if (!Array.isArray(choices)) choices = [];
    const globalRuleLabel=cell.dataset.column==='D' ? document.body.dataset.marginGlobalLabel : '';
    const marginClient=Boolean(globalRuleLabel);
    const buildInternational=cell.dataset.internationalEditor && window.VitrineInternationalEditor;
    const internationalRequests=!catalog && document.body.dataset.workspaceTable==='international-requests';
    const requestStaff=internationalRequests && ['C','D'].includes(cell.dataset.column);
    const requestIncoterms=internationalRequests && cell.dataset.column==='H';
    const useCustom = !buildInternational && (requestStaff || marginClient || tripLogistEditor || (!mask && (catalog || !isSingleLine) && (isStatus || choices.length > 0 || Number(cell.dataset.catalogId) > 0)));
    const typeEditor = isContainerTypeCell(cell);
    const unloadClient = catalog==='entries' && cell.dataset.column==='A' && document.getElementById('unload-contacts-dialog');
    const fleetSearchKey = window.VitrineSelect.vehicleSearchKey;
    const searchableCatalog = requestIncoterms || marginClient || tripLogistEditor || isEdoPartyCell(cell) || fleetEditor || dropoffEditor || pickupEditor || typeEditor || unloadEditor || unloadClient || cell.hasAttribute('data-order-status');
    const savedParties=orderedPartyEditor ? window.VitrineTripUnload.savedParties(cell) : [];
    const catalogOptions = () => {
      if (tripLogistEditor) {
        const selected=cell.dataset.selectedChoice;
        const currentName=cell.dataset.tripPersonName;
        const automatic={value:'0',label:'По перевозчику',
          display:selected==='0' && currentName ? currentName+' · По перевозчику' : undefined};
        const previous=selected!=='0' && !choices.some(option=>option.value===selected)
          ? [{value:selected,label:currentName || 'Учётная запись №'+selected}] : [];
        return [automatic,...choices,...previous];
      }
      const required = cell.hasAttribute('data-required-choice');
      const options = required || marginClient ? [] : [{value:'',label:cell.hasAttribute('data-selected-choice') ? 'По ID ЭДО' : 'Не выбран'}];
      const items = isStatus ? (window.vitrineStatusCatalog?.statuses || []).map(status => ({value:status.name,label:status.name,color:status.color})) : choices.map(option => {
        if (!option || typeof option !== 'object') return {value:String(option),label:unloadEditor ? window.VitrineTripUnload.addressLabel(String(option)) : String(option)};
        return option;
      });
      const current=cell.dataset.selectedChoice??cell.textContent;
      if (!requestStaff && !required && !typeEditor && !tripModeEditor && !unloadEditor && !orderedPartyEditor && !documentStatusEditor && (!dropoffEditor || Number(cell.dataset.referenceId)) && current && current!==globalRuleLabel && !items.some(item => item.value === current)) options.push({value:current,label:current + (fleetEditor ? '' : ' · вне справочника')});
      options.push(...items.filter(item => item.value!=='' && item.value!==globalRuleLabel));
      if (orderedPartyEditor) for (const value of savedParties) {
        if (!items.some(item=>item.value===value)) options.push({value,label:value+' · вне справочника',display:value});
      }
      return options;
    };
    const initialGlobal = marginClient && cell.textContent === globalRuleLabel;
    const initialChoice = initialGlobal ? '' : unloadEditor ? window.VitrineTripUnload.initialAddress(cell,choices)
      : orderedPartyEditor ? savedParties[0]??''
      : tripModeEditor && !choices.includes(cell.textContent) ? '' : (cell.dataset.selectedChoice??cell.textContent);
    const control = useCustom
      ? window.VitrineSelect.create(catalogOptions(),initialChoice,{searchable:searchableCatalog,
        floating:unloadEditor || orderedPartyEditor,showLabels:unloadEditor || orderedPartyEditor || fleetEditor || tripLogistEditor,
        showColorSwatches:isStatus || typeEditor ||
          (document.body.dataset.workspaceTable==='international' && cell.dataset.column==='AU') || ['E','T','U','U2'].includes(cell.dataset.sharedChoices),
        ...(fleetEditor ? {searchKey:fleetSearchKey} : {})})
      : null;
    const field = control?.field || element(mask || isSingleLine ? 'input' : 'textarea', 'field-input');
    const clientTerms=Boolean(cell.closest('[data-client-requisites]'));
    const clientFreeDays=clientTerms && ['F','G'].includes(cell.dataset.column);
    if (clientFreeDays) field.inputMode='numeric';
    field.classList.add('vitrine-editor-field');
    if (decimalMoney || (clientTerms && cell.dataset.column==='H')) {
      field.classList.add('vitrine-money-input');
      window.VitrineCompactInput.decimalMoney.bind(field,{allowSign:decimalMoney});
    }
    if (['money','cargo-value'].includes(cell.dataset.compactInput)) field.classList.add('vitrine-money-input');
    field.id = 'vitrine-editor-field';
    field.setAttribute('aria-label', incomeEditor ? label : (marginClient ? 'Юрлицо' : 'Значение ячейки'));
    const formula = cell.hasAttribute('data-formula-input');
    let initialValue = accountPassword ? '' : password ? window.VitrineDirectoryDrafts.secret(cell) : (cell.dataset.formula ?? cell.textContent);
    if (expenseVatEditor) initialValue=initialValue.trim();
    if (marginClient || tripModeEditor || cell.hasAttribute('data-selected-choice')) initialValue=initialChoice;
    if (unloadEditor) initialValue=window.VitrineTripUnload.addressLabel(initialChoice);
    if ((fleetEditor && control) || orderedPartyEditor) initialValue=control.field.value;
    if (tripLogistEditor) initialValue=control.field.value;
    if (dropoffEditor && !Number(cell.dataset.referenceId)) initialValue='';
    const initialDaySlot = isSlot && Boolean(window.VitrineSlot.readDayRange(initialValue));
    if (mask) {
      const digits = mask.read(initialValue);
      const keepText = isSlot ? initialDaySlot : initialValue !== '' && digits === '';
      if (!keepText && cell.dataset.compactInput !== 'phone' && !cell.hasAttribute('data-formula')) initialValue = mask.format(digits);
      const digitsOnlyPaste = cell.dataset.compactInput === 'date';
      if (expenseVatEditor) window.VitrineCompactInput.decimalMoney.bind(field);
      else mask.bind(field,{digitsOnlyPaste,formula});
      if (cell.dataset.compactInput==='decimal-weight') bindWeightEditorPaste(field);
      if (formula && ['W','Y'].includes(cell.dataset.column)) bindTripFormulaPaste(cell,field);
    }
    field.autocomplete = password ? 'new-password' : 'off';
    if (password) {
      field.type = 'password';
      field.setAttribute('aria-label', accountPassword ? 'Новый пароль' : 'Пароль');
    }
    if (accountPassword) field.placeholder = 'Новый пароль';
    if (draftType === 'email') field.inputMode = 'email';
    if (draftType === 'date') field.inputMode = 'numeric';
    if (draftType === 'phone') field.inputMode = 'numeric';
    if (cell.hasAttribute('data-draft-allow-empty')) field.placeholder = 'Можно оставить пустым';
    field.maxLength = draftType === 'email' ? 254 : password ? 72 : isSingleLine && catalog ? 160 : 20000;
    if (cell.dataset.kind==='fleet-document' && document.body.dataset.vitrineCatalogKind==='fleet-drivers') {
      field.setAttribute('aria-label',cell.dataset.label);
      field.maxLength={G:50,H:400,K:80,N:12}[cell.dataset.column] ?? field.maxLength;
    }
    field.value = mask && !initialDaySlot && firstCharacter !== null && !(formula && firstCharacter==='=')
      ? mask.format(firstCharacter) : firstCharacter ?? initialValue;
    if (isContainer) {
      const prefix = /^(?:[A-Z]{0,3}|[A-Z]{3}U[0-9]{0,7})$/;
      const stored = normalizeContainer(initialValue);
      if (prefix.test(stored)) initialValue = stored;
      field.value = firstCharacter?.toUpperCase() ?? initialValue;
      field.placeholder = 'BICU6658782';
      field.spellcheck = false;
      field.addEventListener('beforeinput',event=>{
        if (event.inputType !== 'insertText') return;
        const typed = event.data ?? '';
        const start = field.selectionStart;
        const end = field.selectionEnd;
        const before = field.value.slice(0,start);
        const after = field.value.slice(end);
        const addCategory = /^[A-Z]{3}$/.test(before) && /^[0-9]+$/.test(typed);
        const inserted = addCategory ? 'U'+typed : typed;
        if (!/^[A-Za-z0-9]+$/.test(typed) || !prefix.test((before+inserted+after).toUpperCase())) {
          event.preventDefault();
          return;
        }
        if (addCategory) {
          event.preventDefault();
          field.setRangeText(inserted,start,end,'end');
          field.dispatchEvent(new InputEvent('input',{inputType:'insertText',bubbles:true}));
        }
      });
      field.addEventListener('input',()=>{
        const position = field.selectionStart;
        field.value = field.value.toUpperCase();
        field.setSelectionRange(position,position);
      });
    }
    if (useCustom) field.dataset.customSelect = 'true';
    let orderField = null;
    let orderControl = null;
    let requestField = null;
    let slotDayField = null;
    const initialRequest = isSlot && window.VitrineSlot.isRequest(cell.textContent);
    let dropoff=null;
    let unload=null;
    let orderedParties=null;
    let fleetDriver=null;
    let cargoWeights=null;
    let international=null;
    const fleetGroup = fleetGroups.find(([,columns]) => columns.includes(cell.dataset.column));
    if (buildInternational) {
      international=buildInternational.mount(panel,cell,catalogOptions(),initialValue,firstCharacter);
    } else if (fleetGroup) {
      fleetDriver=fleetGroupFields(panel,cell,field,fleetGroup);
    } else if (dropoffEditor) {
      dropoff=window.VitrineDropoff.attach(panel,control,cell);
    } else if (unloadEditor) {
      unload=window.VitrineTripUnload.attach(panel,control,cell,catalogOptions,initialChoice,fitEditor);
    } else if (orderedPartyEditor) {
      orderedParties=window.VitrineTripUnload.attachParties(panel,control,cell,catalogOptions,fitEditor);
    } else if (cell.hasAttribute('data-order-status')) {
      field.setAttribute('aria-label','Клиент');
      const clientGroup = element('div','vitrine-editor-field-group');
      clientGroup.append(element('div','field-label','Клиент'),control?.element || field);
      panel.append(clientGroup);
    } else if (isSlot) {
      const group = element('div','vitrine-editor-field-group');
      const checkbox = text => {
        const label = element('label','checkbox-item');
        const input = element('input');
        input.type = 'checkbox';
        const mark = element('span','checkbox-mark');
        mark.setAttribute('aria-hidden','true');
        label.append(input,mark,element('span','checkbox-label',text));
        return {label,input};
      };
      const request = checkbox('Запросить слот');
      const days = checkbox('Два дня');
      requestField = request.input;
      slotDayField = days.input;
      requestField.checked = initialRequest && firstCharacter === null;
      window.VitrineSlot.bindDayMode(field,slotDayField,requestField,initialDaySlot);
      group.append(field,days.label,request.label);
      panel.append(group);
      field.addEventListener('input',event=>{
        if (field.value && event.inputType?.startsWith('insert')) requestField.checked = false;
      });
    } else if (cell.dataset.compactInput==='cargo-weights') {
      cargoWeights=attachCargoWeights(panel,field,initialValue,firstCharacter);
    } else if (formula && cell.dataset.column==='Y' && !expenseVatEditor) panel.append(expenseFormulaField(field));
    else if (!expenseVatEditor) panel.append(control?.element || field);
    const expenseVat=expenseVatEditor ? expenseVatFields(panel,cell,field) : null;
    let globalRule=null;
    if (marginClient) {
      const label=element('label','checkbox-item');
      globalRule=element('input');
      globalRule.type='checkbox';
      globalRule.checked=initialGlobal && firstCharacter===null;
      const mark=element('span','checkbox-mark');
      mark.setAttribute('aria-hidden','true');
      label.append(globalRule,mark,element('span','checkbox-label','Глобальное правило'));
      control.element.before(label);
      const syncScope=()=>{
        control.element.hidden=globalRule.checked;
        field.disabled=globalRule.checked;
      };
      globalRule.addEventListener('change',()=>{
        syncScope();
        fitEditor();
      });
      syncScope();
    }
    let tariff=null;
    if (tripCharge) {
      const label=element('label','checkbox-item vitrine-editor-help');
      const checkbox=element('input');
      checkbox.type='checkbox';
      checkbox.disabled=true;
      const mark=element('span','checkbox-mark');
      mark.setAttribute('aria-hidden','true');
      const caption=element('span','','Загружаю тариф…');
      caption.setAttribute('aria-live','polite');
      label.append(checkbox,mark,caption);
      const multiplierGroup=element('label','vitrine-tariff-multiplier');
      const times=element('span','','×');
      times.setAttribute('aria-hidden','true');
      const multiplier=element('input','field-input vitrine-editor-field');
      multiplier.type='text';
      multiplier.inputMode='decimal';
      multiplier.autocomplete='off';
      multiplier.maxLength=24;
      multiplier.value='1';
      multiplier.disabled=true;
      multiplier.setAttribute('aria-label','Коэффициент тарифа');
      multiplierGroup.append(times,multiplier);
      panel.append(label,multiplierGroup);
      tariff={multiplierGroup,checkbox,caption,multiplier};
    }
    const cellStatus=colorStatusControl(cell);
    if (cellStatus) {
      orderControl=cellStatus.picker;
      orderField=orderControl.field;
      panel.append(cellStatus.group);
    }
    if (dropoff) panel.append(dropoff.profile);
    if (control) window.VitrineQuickCatalog?.attach(control,cell.dataset.column,cell,data=>{
      if (isStatus) window.vitrineStatusCatalog={...window.vitrineStatusCatalog,statuses:data.statuses};
      else {
        choices=data.choices;
        const shared=cell.dataset.sharedChoices;
        if (shared) sharedOptions[shared]=choices;
        else cell.dataset.choices=JSON.stringify(choices);
        Object.assign(sharedOptions,data.relatedChoices);
      }
      if (data.dropoffOptions) window.VitrineDropoff?.replaceOptions(data.dropoffOptions);
      if (data.unloadOptions) window.VitrineRows?.replaceUnloadChoices(data.unloadOptions,data.unloadClients);
      if (data.containerTypeRules) window.VitrineContainerRules?.replace(data.containerTypeRules);
      if (field.isConnected) {
        if (unload || orderedParties) (unload || orderedParties).refresh();
        else control.replaceOptions(catalogOptions());
        if (dropoff) field.dispatchEvent(new Event('change'));
      }
    });
    if (!useCustom && !international && !dropoff && !mask && !isSingleLine && !isStatus && !documentStatusEditor && !incomeEditor && !catalog && !orderField) {
      panel.append(element('p', 'vitrine-editor-help', 'Enter — сохранить · Esc — отменить'));
    }
    const error = element('p', 'vitrine-editor-error');
    error.setAttribute('role', 'alert'); error.hidden = true;
    if (!catalog && cell.dataset.column==='Y') panel.prepend(error);
    else panel.append(error);
    const actions = element('div', 'vitrine-editor-actions');
    const passwordActions = password ? document.getElementById('vitrine-password-actions').content.cloneNode(true) : null;
    const saveButton = passwordActions?.querySelector('[data-password-save]') ?? element('button', 'btn btn-primary', 'Сохранить');
    const cancelButton = passwordActions?.querySelector('[data-password-cancel]') ?? element('button', 'btn btn-secondary', 'Отмена');
    const buttons = [saveButton, cancelButton, ...panel.querySelectorAll('[data-quick-open]')];
    saveButton.type = cancelButton.type = 'button';
    saveButton.addEventListener('click', () => save());
    cancelButton.addEventListener('click', close);
    actions.append(saveButton, cancelButton);
    if (tripCharge) {
      const clearButton = element('button','btn btn-secondary','Очистить');
      clearButton.type = 'button';
      clearButton.addEventListener('click',() => save(false,true));
      buttons.push(clearButton);
      actions.append(clearButton);
    } else if (!tripLogistEditor && !password && !dropoff && !isStatus && !documentStatusEditor && !cell.hasAttribute('data-order-status') && !['time','time-range'].includes(cell.dataset.compactInput) && cell.classList.contains('local-edited')) {
      const resetButton = element('button', 'btn btn-secondary vitrine-editor-reset', 'Исходное');
      resetButton.type = 'button'; resetButton.addEventListener('click', () => save(true));
      buttons.push(resetButton); actions.append(resetButton);
    }
    if (password) {
      panel.append(...actions.children);
      const toggle = document.getElementById('vitrine-password-inline-eye')?.content.firstElementChild.cloneNode(true);
      if (toggle && window.DltkPasswordVisibility) {
        panel.append(toggle);
        const setVisible = window.DltkPasswordVisibility(field,toggle);
        const updateToggle = () => {
          toggle.hidden = field.value === '';
          if (toggle.hidden) setVisible(false);
        };
        updateToggle();
        field.addEventListener('input',updateToggle);
        buttons.push(toggle);
      }
      cell.append(panel);
    } else {
      panel.append(actions);
      document.body.append(panel);
    }
    cell.classList.add('is-editing');
    select(cell);
    active = { panel, cell, field, initialValue, tariff, inlinePassword:password, orderField, orderControl, orderOptions:cellStatus?.options, initialOrder:orderControl?.resolveValue(), requestField, initialRequest, slotDayField, dropoff, unload, orderedParties, fleetDriver, cargoWeights, international, clientFreeDays, globalRule, initialGlobal, expenseVat,
      resolveValue:globalRule ? ()=>globalRule.checked ? globalRuleLabel : control.resolveValue() : control?.resolveValue, requestIncoterms, buttons, saveButton, error, saving:false };
    if (tripLogistEditor) active.tripLogistRevision=Number(cell.dataset.revision || 0);
    window.dispatchEvent(new CustomEvent('vitrine-editor-opened',{detail:{row:Number(cell.dataset.row),column:cell.dataset.column,panel,cell,field,dropoffDate:dropoff?.dateField,opening}}));
    table?.classList.add('has-editor');
    panel.addEventListener('keydown', event => {
      const directions = {ArrowLeft:[0,-1],ArrowRight:[0,1],ArrowUp:[-1,0],ArrowDown:[1,0]};
      if (!directions[event.key] || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || event.isComposing || active?.saving) return;
      if (field.dataset.customSelect && (field.getAttribute('aria-expanded') === 'true' || event.key === 'ArrowDown' || event.key === 'ArrowUp')) return;
      if (event.target!==field || dropoff || unload || orderedParties || fleetDriver || mask || orderField || isSingleLine || hasDraft(active)) return;
      event.preventDefault(); event.stopImmediatePropagation();
      close(); move(cell,...directions[event.key],false);
    }, true);
    panel.addEventListener('keydown', event => {
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); }
      if (event.key === 'Enter' && (event.target === field || (international?.contains(event.target) && event.target.tagName==='INPUT' && event.target.type!=='checkbox' && event.target.getAttribute('role')!=='combobox') || unload?.isAddress(event.target) || orderedParties?.hasField(event.target) || event.target === orderField || event.target === requestField
          || event.target === globalRule || event.target === expenseVat?.net || event.target === expenseVat?.picker.field
          || event.target === tariff?.multiplier || fleetDriver?.fields.includes(event.target) || event.target === cargoWeights?.gross
          || (dropoff?.fields.includes(event.target) && event.target.tagName === 'INPUT'))
          && !event.shiftKey && !event.isComposing) { event.preventDefault(); save(); }
      if (event.key === 'Tab') {
        const focusable = [...panel.querySelectorAll('input,textarea,button,select')].filter(node=>
          node.tabIndex>=0 && !node.disabled && !node.closest('[hidden]') && node.getClientRects().length);
        const first = focusable[0], last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
      }
    });
    field.addEventListener('input',fitEditor);
    fitEditor();
    (globalRule?.checked ? globalRule : (international?.first ?? expenseVat?.focusField() ?? field)).focus();
    if (expenseVat) expenseVat.refreshRate();
    if (tariff) fillTripCharge(active,tariff,firstCharacter===null);
    const caret=firstCharacter===null && searchableCatalog ? 0 : field.value.length;
    if (!international) field.setSelectionRange(caret,caret);
    if ((requestIncoterms || fleetEditor || dropoffEditor || typeEditor || unloadEditor || orderedPartyEditor) && firstCharacter !== null) {
      field.dispatchEvent(new InputEvent('input',{inputType:'insertText',bubbles:true}));
    }
  }
  on(window,'vitrine-statuses-updated', event => {
    const statuses = event.detail.statuses;
    const key = text => text.trim().replace(/\s+/g,' ').toLocaleLowerCase('ru');
    document.querySelectorAll('td[data-column="A"]').forEach(cell => {
      const selected = cell.classList.contains('local-edited') ? statuses.find(item => String(item.id) === cell.dataset.statusId) : null;
      if (selected) (cell.querySelector('[data-trip-delivered-value]') ?? cell).textContent=selected.name;
      const status = selected ?? statuses.find(item => key(item.name) === key(cell.textContent) &&
        (!isTripGrid || key(item.name)!=='отмена'));
      cell.dataset.statusId = status?.id ?? '';
      cell.dataset.statusColor = status?.color ?? '';
      cell.classList.toggle('has-status-color', Boolean(status));
      if (status) cell.style.setProperty('--status-fill',status.color); else cell.style.removeProperty('--status-fill');
      cell.dataset.choices = JSON.stringify(statuses.map(item => item.name));
      window.VitrineDisplay?.paintCell(cell);
      if (isTripGrid) {
        window.VitrineRows?.setTripRowGreyFlag(cell.parentElement,'data-trip-row-cancelled',
          key(selected?.name ?? '')==='отмена');
      }
    });
  });
  const table = document.querySelector('.vitrine-table[data-original-columns]');
  table?.addEventListener('pointermove', event => {
    if (isTripGrid || event.pointerType === 'touch' || (!event.movementX && !event.movementY) || active ||
        window.VitrineClipboardMenu?.opened() || window.VitrineRange?.blocksHover() || window.VitrineRangePaste?.busy()) return;
    const cell = event.target.closest('td[data-edit-cell]');
    if (table.classList.contains('keyboard-navigation')) table.classList.remove('keyboard-navigation');
    if (cell !== selected) select(cell);
  });
  table?.addEventListener('mousedown', event => {
    table.classList.remove('keyboard-navigation');
    const cell = event.target.closest('td[data-edit-cell]');
    if (!cell) return;
    if (event.button === 2) { event.preventDefault(); return; }
    if (event.button !== 0 || event.target.closest('.vitrine-password-inline, [data-vitrine-embedded-field]')) return;
    event.preventDefault();
    if (!active) cell.focus({ preventScroll:true });
  });
  table?.addEventListener('selectstart', event => {
    if (!event.target.closest('.vitrine-password-inline, [data-vitrine-embedded-field]')) event.preventDefault();
  });
  table?.addEventListener('dragstart', event => {
    if (!event.target.closest('[data-quick-row-drag]')) event.preventDefault();
  });
  table?.addEventListener('animationend', event => {
    if (event.animationName === 'vitrine-cell-saved') event.target.classList.remove('just-saved','just-remote');
  });
  on(document,'click', event => {
    if (!active || active.panel.contains(event.target) || active.cell.contains(event.target)
        || event.target.closest('[data-vitrine-quick-catalog],dialog[data-trip-delivered-dialog][open]')) return;
    if (!active.saving && !hasDraft(active)) {
      close();
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    const derived=event.target.closest('td[data-derived-source]');
    if (derived) notifyDerivedCell(derived);
    else report(active.saving ? 'Дождитесь сохранения ячейки.' : 'Сначала сохраните правку или нажмите «Отмена»');
    if (!isTripGrid) (active.field.disabled && active.requestField ? active.requestField : active.field).focus();
  }, true);
  const clickedCell = event => event.target.closest('button:not([data-ezz-open]), a[href], input, select, textarea')
    ? null : event.target.closest('td[data-edit-cell]');
  table?.addEventListener('click', event => {
    const passwordAction = event.target.closest('[data-password-cell-action]');
    if (passwordAction && !window.VitrineRangePaste?.busy()) {
      open(passwordAction.closest('td[data-edit-cell]'),null,event.timeStamp);
      return;
    }
    const cell = clickedCell(event);
    if (!cell || active || window.VitrineRangePaste?.busy()) return;
    select(cell);
    cell.focus({preventScroll:true});
  });
  table?.addEventListener('dblclick', event => {
    if (isTripGrid && (event.ctrlKey || event.metaKey)) return;
    const cell = clickedCell(event);
    if (!cell || window.VitrineRangePaste?.busy()) return;
    if (cell.hasAttribute('data-ezz-record') && (active || event.shiftKey || event.altKey)) return;
    open(cell,null,event.timeStamp);
  });
  const editableCells = () => Array.from(document.querySelectorAll('td[data-edit-cell]'));
  let cells = isTripGrid ? null : editableCells();
  const visibleRows = () => Array.from(document.querySelectorAll('[data-vitrine-row]')).map(row => Array.from(row.querySelectorAll('td[data-edit-cell]:not([hidden])')));
  let rowCells = isTripGrid ? null : visibleRows();
  const account=document.body.dataset.workspaceUser;
  const archive=new URLSearchParams(scope?.url?.search ?? location.search).get('archive')==='1';
  const selectionKey=isTripGrid && account ? JSON.stringify([
    archive ? 'vitrine.selection' : 'vitrine.selection.v2',document.querySelector('meta[name="app-base-path"]')?.content??'',account,
    window.VitrineGridScope.currentTripView,archive
  ]) : null;
  let remembered=readTripSelection(), tripGridUsed=false, selectionFrame=0;
  let selected=isTripGrid ? null : cells.find(cell=>!cell.hidden)??null;
  let tabStop=selected;
  table?.setAttribute('role','grid');
  cells?.forEach(cell=>{cell.tabIndex=cell===tabStop ? 0 : -1;});

  function readTripSelection() {
    if (!selectionKey) return null;
    try {
      const address=JSON.parse(localStorage.getItem(selectionKey));
      return typeof address?.row==='string' && /^-?[1-9][0-9]*$/.test(address.row) &&
        Number.isSafeInteger(Number(address.row)) && /^(?:[A-Z]{1,3}|U2)$/.test(address.column) ? address : null;
    } catch { return null; }
  }

  function rememberTripCell(row,column) {
    if (remembered?.row===row && remembered.column===column) return;
    remembered={row,column};
    if (selectionKey) {
      try { localStorage.setItem(selectionKey,JSON.stringify(remembered)); } catch {}
    }
  }

  function rememberCreatedTripRows(created) {
    if (!isTripGrid || !remembered || !Object.hasOwn(created,remembered.row)) return;
    rememberTripCell(String(created[remembered.row]),remembered.column);
    restoreTripSelection();
  }

  function setTabStop(cell) {
    if (tabStop && tabStop!==cell) tabStop.tabIndex=-1;
    tabStop=cell;
    if (tabStop) tabStop.tabIndex=0;
  }

  function paintSelection(cell) {
    if (selected===cell && (!cell || cell.classList.contains('is-current-cell'))) return;
    const previousRow=selected?.parentElement;
    const nextRow=cell?.parentElement;
    if (selected && selected!==cell) {
      selected.setAttribute('aria-selected','false');
      selected.classList.remove('is-current-cell');
      if (previousRow!==nextRow) previousRow?.classList.remove('is-current-row');
    }
    selected=cell;
    if (cell) {
      cell.setAttribute('aria-selected','true');
      cell.classList.add('is-current-cell');
      nextRow.classList.add('is-current-row');
    }
  }

  function select(cell) {
    if (!cell) return;
    if (isTripGrid) {
      tripGridUsed=true;
      rememberTripCell(cell.dataset.row,cell.dataset.column);
    }
    const changed=selected!==cell || !cell.classList.contains('is-current-cell');
    paintSelection(cell);
    setTabStop(cell);
    if (changed) window.dispatchEvent(new CustomEvent('vitrine-cell-selected'));
  }

  function visibleTripTabStop() {
    const rows=window.VitrineRows;
    if (!rows) return null;
    const viewport=rows.rowViewport();
    if (selected && rows.visibleRowRect(selected.parentElement,viewport)) return selected;
    for (const row of table.querySelectorAll('tr[data-vitrine-row]')) {
      if (!rows.visibleRowRect(row,viewport)) continue;
      const cell=row.querySelector('td[data-edit-cell]:not([hidden])');
      if (cell) return cell;
    }
    return null;
  }

  function restoreTripSelection() {
    const cell=remembered && table?.querySelector(
      `td[data-edit-cell][data-row="${CSS.escape(remembered.row)}"][data-column="${CSS.escape(remembered.column)}"]:not([hidden])`);
    paintSelection(cell || null);
    setTabStop(visibleTripTabStop());
  }

  function focusInitialTripCell(cell) {
    if (!cell || remembered || document.activeElement!==document.body) return;
    select(cell);
    cell.focus({preventScroll:true});
  }

  function clearUnavailableSelection(rowIds) {
    if (!selected || Number(selected.dataset.row)<=0 || rowIds.has(Number(selected.dataset.row))) return;
    paintSelection(null);
    setTabStop(null);
  }

  function eventCell(event) {
    if (event.target.closest('.vitrine-derived-icon, .display-column-controls, [data-quick-row-drag], [data-employee-access-indicator], [data-terminal-price-link], .vitrine-clipboard-menu, input, textarea, select')) return null;
    if (!selected?.classList.contains('is-current-cell')) return null;
    const gridTarget=event.target.closest('.vitrine-table-scroll');
    const canUseBody=event.target===document.body && (!isTripGrid || tripGridUsed);
    return gridTarget || canUseBody ? selected : null;
  }

  if (!isTripGrid) select(selected);
  on(window,'vitrine-columns-updated',()=>{
    if (isTripGrid) return restoreTripSelection();
    rowCells=visibleRows();
    if (selected?.hidden) select(selected.parentElement.querySelector('td[data-edit-cell]:not([hidden])'));
  });
  on(window,'vitrine-rows-updated',()=>{
    if (isTripGrid) return restoreTripSelection();
    cells=editableCells();rowCells=visibleRows();
    const replacement=selected && cells.find(cell=>cell.dataset.row===selected.dataset.row&&cell.dataset.column===selected.dataset.column);
    if (replacement) select(replacement);
    else if (!selected) {
      selected=cells.find(cell=>!cell.hidden)??null;
      setTabStop(selected);
    }
  });
  table?.addEventListener('focusin', event => { const cell = event.target.closest('td[data-edit-cell]'); if (cell) select(cell); });
  function reveal(cell) {
    const scroll = cell.closest('.vitrine-table-scroll');
    if (!scroll) return;
    const frozenCount = Number(table.dataset.frozenCount || 0);
    const frozen = cell.hasAttribute('data-frozen-column') && Number(cell.dataset.frozenColumn)<=frozenCount;
    const previousLeft = scroll.scrollLeft;
    cell.scrollIntoView({block:'nearest',inline:'nearest'});
    if (frozen) scroll.scrollLeft = previousLeft;
    else if (cell === cell.parentElement.querySelector('td[data-edit-cell]:not([hidden])')) scroll.scrollLeft = 0;
    const rect = cell.getBoundingClientRect();
    const rowHeader = cell.parentElement.querySelector('.vitrine-row-number');
    const lastFrozen = cell.parentElement.querySelector(`[data-frozen-column="${frozenCount}"]`);
    const header = table.querySelector('thead');
    const left = (lastFrozen ?? rowHeader)?.getBoundingClientRect().right;
    const top = header?.getBoundingClientRect().bottom;
    if (!frozen && left !== undefined && rect.left < left) scroll.scrollLeft -= left - rect.left;
    if (top !== undefined && rect.top < top) scroll.scrollTop -= top - rect.top;
  }
  function move(cell, rowOffset, columnOffset, wrap = true) {
    table?.classList.add('keyboard-navigation');
    if (window.VitrineRows) {
      const moved=window.VitrineRows.move(cell,rowOffset,columnOffset,wrap);
      if (moved && isTripGrid) window.VitrineRange?.clearRows();
      return moved;
    }
    const rows = rowCells ?? visibleRows();
    const rowIndex = rows.findIndex(row => row.includes(cell));
    if (rowIndex < 0) return false;
    let r = rowIndex + rowOffset, c = rows[rowIndex].indexOf(cell) + columnOffset;
    if (!wrap && (c < 0 || c >= rows[rowIndex].length)) { reveal(cell); return false; }
    if (columnOffset && c < 0) { r--; c = rows[0].length - 1; }
    if (columnOffset && c >= rows[0].length) { r++; c = 0; }
    const next = rows[r]?.[c];
    if (!next) return false;
    select(next); next.focus({preventScroll:true}); reveal(next); return true;
  }
  function reportClearError(cell,error,fallback) {
    if (error.tripOrderExplained) return;
    if (isTripGrid && (['O','Y'].includes(cell.dataset.column) || clearRange?.some(item=>item.cell.dataset.column==='Y'))) {
      if (clearDialog.open) {
        const field=clearDialog.querySelector('[data-clear-cell-error]');
        field.textContent=error.message || fallback;
        field.hidden=false;
        return;
      }
      if (window.VitrineTripDelivered?.tripError(error.message || fallback)) return;
    }
    report(error.message || fallback,['trip_delivered_locked','readonly'].includes(error.code) ? 'info' : 'danger');
  }
  async function askClear(cell) {
    if (!clearDialog || clearTarget || clearDialog.open || pendingCells.has(cell)) return;
    const consequence=clearDialog.querySelector('[data-clear-cell-consequence]');
    consequence.hidden=true;
    clearDialog.querySelector('[data-clear-cell-error]').hidden=true;
    const area=(isTripGrid || selectableOrderRows) ? window.VitrineRange?.addresses(cell) : null;
    if (area && area.rowKeys.length*area.columns.length>1) {
      clearTarget=cell;
      try {
        clearRange=await window.VitrineRangePaste.prepareClear(area);
      } catch (error) {
        clearTarget=null;
        reportClearError(cell,error,'Не удалось подготовить диапазон к очистке.');
        window.dispatchEvent(new CustomEvent('vitrine-editor-closed'));
        return;
      }
      if (scope?.inactive) return;
      const {rowKeys:{length:rows},columns:{length:columns}}=area;
      const rowWord={one:'строка',few:'строки',many:'строк'}[rangePlural.select(rows)];
      const columnWord={one:'столбец',few:'столбца',many:'столбцов'}[rangePlural.select(columns)];
      clearTitle.textContent='Очистить выделенные ячейки?';
      clearMessage.textContent=`В выделении ${rows} ${rowWord} и ${columns} ${columnWord}. Данные в выделенных ячейках будут удалены.`;
      if (isTripGrid && clearRange.some(item=>item.cell.dataset.column==='Y')) {
        consequence.hidden=false;
        consequence.textContent='Где расход будет удалён, ввод водителя, тягача и прицепа снова закроется.';
      }
      clearDialog.showModal();
      if (!consequence.hidden) clearDialog.querySelector('[data-clear-cell-cancel]').focus();
      return;
    }
    if (terminalFieldBlocked(cell)) return;
    if (window.VitrineTripDelivered?.blocked(cell)) return;
    if (cell.dataset.kind === 'password') {
      report('Откройте редактор ячейки для смены пароля.', 'info');
      return;
    }
    if (cell.dataset.derivedSource || cell.dataset.kind==='client-unload-points') {
      notifyDerivedCell(cell);
      return;
    }
    if (cell.hasAttribute('data-readonly-cell')) {
      reportReadOnly(cell);
      return;
    }
    if (cell.closest('[data-draft-slot]') && !cell.textContent) return;
    clearTarget=cell;
    const label=element('strong','',cell.dataset.label);
    const transport=isTripGrid && cell.dataset.column==='O' && Number(cell.dataset.catalogId)>0;
    const expense=isTripGrid && cell.dataset.column==='Y';
    clearTitle.textContent=expense ? 'Очистить расход?' : 'Очистить ячейку?';
    if (expense) {
      clearMessage.textContent='Сохранённая сумма будет удалена.';
      consequence.textContent='Ввод водителя, тягача и прицепа снова закроется. Уже внесённые данные останутся в рейсе.';
      consequence.hidden=false;
    } else {
      clearMessage.replaceChildren('Поле ',label,transport ? ' будет очищено.' : ' и его зависимые значения будут очищены.');
    }
    clearDialog.showModal();
    if (expense) clearDialog.querySelector('[data-clear-cell-cancel]').focus();
  }

  clearDialog?.querySelector('[data-clear-cell-cancel]').addEventListener('click',()=>clearDialog.close());
  clearDialog?.addEventListener('cancel',event=>{
    if (pendingCells.has(clearTarget)) event.preventDefault();
  });
  clearDialog?.addEventListener('close',()=>{
    const cell=clearTarget;
    clearTarget=null;
    clearRange=null;
    if (!isTripGrid && cell?.isConnected) cell.focus({preventScroll:true});
    window.dispatchEvent(new CustomEvent('vitrine-editor-closed'));
  });
  clearDialog?.querySelector('form').addEventListener('submit',async event=>{
    event.preventDefault();
    const cell=clearTarget;
    if (!cell || pendingCells.has(cell)) return;
    const previous=new Map(Array.from(cell.parentElement.querySelectorAll('td[data-edit-cell]'),
      peer=>[peer,peer.textContent]));
    const buttons=Array.from(clearDialog.querySelectorAll('button'));
    clearDialog.querySelector('[data-clear-cell-error]').hidden=true;
    buttons.forEach(button=>button.disabled=true);
    pendingCells.add(cell);
    cell.setAttribute('aria-busy','true');
    let succeeded=false;
    let cancelled=false;
    try {
      if (clearRange) await window.VitrineRangePaste.clear(clearRange);
      else if (cell.closest('[data-draft-slot]')) window.VitrineDirectoryDrafts.clear(cell);
      else applyResult(cell,await writeCell(cell,'',false,null,'clear'));
      for (const [peer,before] of previous) {
        if (before && peer.textContent==='' && !peer.classList.contains('just-cleared')) flash(peer,false,true);
      }
      succeeded=true;
    } catch (error) {
      cancelled=Boolean(window.VitrineTripDelivered?.cancelled(error));
      if (!cancelled) reportClearError(cell,error,clearRange ? 'Не удалось очистить диапазон.' : 'Не удалось очистить ячейку.');
    } finally {
      pendingCells.delete(cell);
      cell.removeAttribute('aria-busy');
      buttons.forEach(button=>button.disabled=false);
      if (succeeded) clearDialog.close();
      else if (!isTripGrid || cancelled) buttons.at(-1)?.focus();
    }
  });

  on(document,'keydown', event => {
    if (event.defaultPrevented || window.VitrineRangePaste?.busy()) return;
    if (event.key === 'F6' && !document.querySelector('dialog[open]')) {
      event.preventDefault();
      table?.classList.add('keyboard-navigation');
      if (active) { (active.field.disabled && active.requestField ? active.requestField : active.field).focus(); return; }
      const target=selected??tabStop;
      if (target && isTripGrid) window.VitrineRange?.clearRows();
      if(window.VitrineRows&&target){window.VitrineRows.activate(target);return;}
      target?.focus({preventScroll:true}); if (target) reveal(target); return;
    }
    if (active) return;
    if ((event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey && event.code === 'KeyZ' && !event.target.closest('input, textarea, [contenteditable="true"], dialog')) {
      event.preventDefault();
      undoPaste();
      return;
    }
    const cell = eventCell(event);
    if (!cell) return;
    if (event.key==='Enter' && !event.altKey && !event.shiftKey && !event.ctrlKey && !event.metaKey) {
      const link=cell.querySelector('a[data-vitrine-cell-link]');
      if (link) {
        if (event.target!==link) {
          event.preventDefault();
          link.click();
        }
        return;
      }
    }
    if (event.key.length===1 && !event.ctrlKey && !event.metaKey && !event.altKey && !event.isComposing
        && window.VitrineTripDelivered?.blocked(cell)) {
      event.preventDefault();
      return;
    }
    if (event.key==='Enter' && event.altKey && cell.closest('[data-trip-delivered]') && cell.hasAttribute('data-trip-delivered-field')) {
      event.preventDefault();
      const start=target=>open(target,null,event.timeStamp);
      if (window.VitrineRows && !cell.isConnected) window.VitrineRows.activate(cell,start);
      else start(cell);
      return;
    }
    if (event.key==='Enter' && event.altKey) {
      const access=cell.querySelector('button[data-employee-access-indicator]');
      if (access) {
        event.preventDefault();
        access.click();
        return;
      }
    }
    if (event.key === 'Enter' && event.altKey && (cell.dataset.tripInvoiceGroup || cell.querySelector('[data-password-cell-action]'))) {
      event.preventDefault();
      open(cell,null,event.timeStamp);
      return;
    }
    if (event.key === 'Enter' && event.altKey && cell.matches('[data-trip-driver-cell],[data-trip-services-cell],[data-trip-transport-cell],[data-trip-dropoff-cell]')) {
      event.preventDefault();
      if (!terminalFieldBlocked(cell)) {
        cell.querySelector('[data-trip-driver-button]:not([hidden]),[data-trip-services-button]:not([hidden]),[data-trip-dropoff-copy]:not([hidden])')?.click();
      }
      return;
    }
    if (event.key==='Delete' && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey
      && !event.isComposing && !event.defaultPrevented && !event.target.closest('input,textarea,[contenteditable="true"]')
      && !document.querySelector('dialog[open]')) {
      event.preventDefault();
      if (event.repeat) return;
      if (window.VitrineRows && !cell.isConnected) window.VitrineRows.activate(cell,askClear);
      else askClear(cell);
      return;
    }
    const typedText = cell.dataset.kind === 'text' && cell.hasAttribute('data-single-line') && /^\S$/u.test(event.key);
    const typedContainer = cell.dataset.kind === 'container' && /^[a-z]$/i.test(event.key);
    const typedType = isContainerTypeCell(cell) && /^[\p{L}0-9]$/u.test(event.key);
    const typedCatalog = (isUnloadingCell(cell) || isDropoffCell(cell) || isEdoPartyCell(cell)) && /^[\p{L}0-9]$/u.test(event.key);
    const internationalMode=cell.dataset.internationalEditor;
    const typedInternational=['amount','amounts'].includes(internationalMode) ? /^\d$/.test(event.key)
      : internationalMode==='request-ref' ? /^[a-z0-9]$/i.test(event.key)
      : internationalMode==='checks' && /^\p{L}$/u.test(event.key);
    if ((typedInternational || typedType || typedCatalog || ((typedText || typedContainer) && (cell.dataset.choices ?? '[]') === '[]'))
      && !cell.hasAttribute('data-required-choice')
      && !cell.hasAttribute('data-readonly-cell') && !event.defaultPrevented && !event.isComposing
      && (!event.ctrlKey && !event.metaKey && !event.altKey || event.getModifierState('AltGraph'))) {
      event.preventDefault();
      const startTyping = target => open(target,event.key,event.timeStamp);
      if (window.VitrineRows && !cell.isConnected) window.VitrineRows.activate(cell,startTyping);
      else startTyping(cell);
      return;
    }
    if ((cell.dataset.kind === 'slot' || window.VitrineCompactInput[cell.dataset.compactInput])
      && (/^[0-9]$/.test(event.key) || (cell.dataset.compactInput==='passportNumber' && /^\p{L}$/u.test(event.key)) ||
        (event.key==='-' && cell.dataset.compactInput==='decimalMoney') ||
        (event.key==='=' && cell.hasAttribute('data-formula-input'))) && !cell.hasAttribute('data-readonly-cell')
      && !event.ctrlKey && !event.metaKey && !event.altKey && !event.isComposing) {
      event.preventDefault();
      const start = target=>open(target,event.key,event.timeStamp);
      if (window.VitrineRows && !cell.isConnected) window.VitrineRows.activate(cell,start);
      else start(cell);
      return;
    }
    if (cell.dataset.kind === 'time' && /^[0-9]$/.test(event.key) && !event.ctrlKey && !event.metaKey && !event.altKey) {
      event.preventDefault();
      const start=target=>editTime(target,event.key,event.timeStamp);
      if (window.VitrineRows && !cell.isConnected) window.VitrineRows.activate(cell,start);
      else start(cell);
      return;
    }
    const arrows = {ArrowLeft:[0,-1],ArrowRight:[0,1],ArrowUp:[-1,0],ArrowDown:[1,0]};
    if (arrows[event.key] && !event.ctrlKey && !event.metaKey) { event.preventDefault(); move(cell,...arrows[event.key],false); return; }
    if (event.key === 'Tab' && move(cell,0,event.shiftKey ? -1 : 1)) { event.preventDefault(); return; }
    if (event.key === 'Home' || event.key === 'End') {
      table?.classList.add('keyboard-navigation');
      if (window.VitrineRows) {
        event.preventDefault();
        if (window.VitrineRows.edge(cell,event.key==='End',event.ctrlKey) && isTripGrid) window.VitrineRange?.clearRows();
        return;
      }
      event.preventDefault();
      const rows = rowCells ?? visibleRows();
      const r = rows.findIndex(row => row.includes(cell));
      const targetRow = event.ctrlKey ? (event.key === 'Home' ? 0 : rows.length-1) : r;
      const row = rows[targetRow];
      const next = row?.[event.key === 'Home' ? 0 : row.length-1];
      if (!next) return;
      select(next); next.focus({preventScroll:true}); reveal(next); return;
    }
    if (['Enter','F2'].includes(event.key)) {
      event.preventDefault();
      const action=next=>{
        if (event.key==='Enter' && next.dataset.kind==='time' && !next.dataset.compactInput) editTime(next,null,event.timeStamp);
        else open(next,null,event.timeStamp);
      };
      if (window.VitrineRows && !cell.isConnected) window.VitrineRows.activate(cell,action);
      else action(cell);
    }
  });
  function clipboardRowContext(event) {
    if (!selectableOrderRows || event.target.closest('input,textarea,select,[contenteditable="true"]')) return false;
    return event.target===document.body || event.target.matches('.vitrine-table-scroll') ||
      event.target.closest('td[data-edit-cell],[data-trip-row-selector]');
  }
  on(document,'copy', event => {
    const range=window.VitrineRange;
    if (active || !event.clipboardData || !range) return;
    const wholeRows=Boolean(clipboardRowContext(event) && range.rowSelection().length);
    const cell=eventCell(event);
    if (!cell && !wholeRows) {
      const gridBackground=event.target===document.body || event.target.matches('.vitrine-table-scroll');
      if (!isTripGrid || !gridBackground || document.querySelector('dialog[open]') || window.getSelection()?.isCollapsed===false) return;
    }
    range.copy(cell,event,wholeRows).catch(error=>report(error.message || 'Не удалось скопировать диапазон.','danger'));
  });
  on(document,'paste', event => {
    if (event.defaultPrevented || window.VitrineRangePaste?.busy()) return;
    const range=window.VitrineRange;
    const fromSelectedRows=clipboardRowContext(event) && range?.rowSelection().length;
    const cell=fromSelectedRows ? range.rowTarget() : eventCell(event);
    if (fromSelectedRows && !cell && event.clipboardData) {
      event.preventDefault();
      report('Прокрутите таблицу к выбранной строке перед вставкой.','info');
      return;
    }
    const inEditor = active && (event.target===active.field || event.target===active.cargoWeights?.gross);
    if ((!cell && !inEditor) || !event.clipboardData) return;
    // Keep pasted address text in the draft so it can be corrected before saving.
    if (inEditor && isTerminalAddress(active.cell)) return;
    if (inEditor && (active.cell.dataset.kind === 'password' || active.cell.dataset.kind === 'slot' || window.VitrineCompactInput[active.cell.dataset.compactInput] || active.field.getAttribute('aria-autocomplete') === 'list'
      || active.cell.closest('[data-draft-slot]'))) return;
    if (selectableOrderRows && !inEditor && range?.pendingRowCopy?.() && window.VitrineRowClipboard) {
      event.preventDefault();
      window.VitrineRowClipboard.paste(cell).catch(error=>report(error.message || 'Не удалось вставить данные.','danger'));
      return;
    }
    const value = event.clipboardData.getData('text/plain');
    const copiedCell = event.clipboardData.getData('application/x-dltk-cell');
    const html=event.clipboardData.getData('text/html');
    const rowCopy=event.clipboardData.getData('application/x-dltk-rows');
    const options=clipboardCellOptions(cell,html,event.clipboardData.types.includes('application/x-dltk-range'));
    event.preventDefault();
    pasteText(cell,value,{inEditor,copiedCell,html,rowCopy,...options}).catch(error=>report(error.message || 'Не удалось вставить данные.','danger'));
  });
  function canPasteTerminalServices(target) {
    const range=window.VitrineRange;
    return isActiveTripGrid && target?.dataset.column==='BL' && Boolean(range &&
      target.querySelector('[data-trip-services-paste][data-trip-services-copy-version]') &&
      !range.containsMany(target) && !range.rowSelection().length);
  }

  const terminalServicesAttempts=new Map();
  async function pasteTerminalServices(target,source) {
    if (window.VitrineTripDelivered?.blocked(target)) return;
    const focusOrigin=document.activeElement;
    const row=Number(target.dataset.row);
    const previous=terminalServicesAttempts.get(row);
    if (previous?.pending || pendingCells.has(target)) { report('Дождитесь сохранения ячейки.'); return; }
    const version=target.querySelector('[data-trip-services-copy-version]')?.dataset.tripServicesCopyVersion;
    if (!version) { report('Выберите BL действующего рейса с терминальными услугами.','info'); return; }
    if (row===source.row) { report('Выберите BL другого рейса.','info'); return; }
    // A live refresh may already show the write whose response was lost. Replay the original revision and ID.
    const attempt=previous?.payload.source.row===source.row && previous.payload.source.version===source.version ? previous
      : {payload:{action:'copyTripServices',requestId:crypto.randomUUID(),source,row,version}};
    attempt.pending=true;
    terminalServicesAttempts.set(row,attempt);
    pendingCells.add(target);
    target.setAttribute('aria-busy','true');
    try {
      await window.VitrineClipboardHistory?.settled();
      const response=await fetch(window.VitrineGridScope.url('/api/vitrine/cell'),{method:'POST',credentials:'same-origin',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(attempt.payload)});
      const result=await response.json();
      if (!response.ok && response.status>=400 && response.status<500 && response.status!==408 && result.error?.code) {
        terminalServicesAttempts.delete(row);
        throw Object.assign(new Error(result.error.message),{code:result.error.code});
      }
      if (!response.ok || !Array.isArray(result.cells)) throw new Error('Неполный ответ сервера.');
      terminalServicesAttempts.delete(row);
      for (const patch of result.cells) window.VitrineRows?.patch(patch);
      window.VitrineRows?.refreshTripStorage(row,'BL');
      window.VitrineRange?.pasted();
      const mountedTarget=window.VitrineRows?.resolveCell?.(target)??target;
      if (mountedTarget.isConnected && mountedTarget!==focusOrigin && document.activeElement===focusOrigin) {
        select(mountedTarget);
        mountedTarget.focus({preventScroll:true});
      }
      await window.VitrineClipboardHistory?.refreshAfterWrite();
      report('Расчёт ТО перенесён.','success');
    } catch (error) {
      if (terminalServicesAttempts.get(row)===attempt) {
        error=new Error('Не удалось получить подтверждение переноса расчёта ТО. Повторите вставку в ту же ячейку.');
      }
      reportTripChangeError(target,error,'Не удалось перенести расчёт ТО.');
    } finally {
      attempt.pending=false;
      pendingCells.delete(target);
      target.removeAttribute('aria-busy');
    }
  }

  async function pasteText(cell,value,{inEditor=false,copiedCell='',containerCell=false,copiedRange=false,literalCell=false,html='',rowCopy='',fromGrid=false}={}) {
    if (cell && !cell.isConnected && window.VitrineRows) {
      cell=await (isTripGrid ? window.VitrineRows.resolvePasteCell(cell) : window.VitrineRows.activate(cell));
      if (!cell) return;
    }
    const target = cell || active.cell;
    let source = null;
    const range=window.VitrineRange;
    if (!inEditor && !active && range) {
      const selectedRange=range.containsMany(target);
      if (target.dataset.column==='BL' && !copiedRange && canPasteTerminalServices(target)) {
        const terminalSource=range.terminalServicesClipboardSource?.(value,html);
        if (terminalSource) {
          if (fromGrid) {
            report('Не удалось прочитать буфер обмена. Для вставки расчёта нажмите Ctrl+V.','info');
            return;
          }
          await pasteTerminalServices(target,terminalSource);
          return;
        }
      }
      try {
        const rowOptions=selectableOrderRows ? window.VitrineRowClipboard?.pasteOptions(value,{html,rowCopy,fromGrid}) : null;
        if (rowOptions) {
          await window.VitrineRangePaste.paste(target,range.parse(value,true),rowOptions);
          return;
        }
        if (window.VitrineTripDelivered?.blocked(target)) return;
        if (!value && !selectedRange) {
          report('В буфере обмена нет текста.','info'); return;
        }
        const alignedHtml=range.hasAlignedClipboard?.(html);
        const alignedValues=alignedHtml ? range.alignedClipboardValues(value,html) : null;
        const listValues=range.formattedDropoffListValues?.(value,html);
        copiedRange ||= Boolean(listValues);
        if (alignedHtml) {
          html='';
          copiedRange ||= Boolean(alignedValues) || value.includes('\t');
        }
        if (containerCell && !selectedRange && !copiedRange && !value.includes('\t') && !range.isCopiedRange(value,{html,fromGrid})) {
          const containers=containersInText(value);
          if (!containers.length) {
            report('Введите номер ISO 6346: три латинские буквы, U и семь цифр. Проверьте последнюю цифру.','danger');
            return;
          }
          if (containers.length>1) {
            await window.VitrineRangePaste.paste(target,containers.map(value=>[{value}]));
            return;
          }
          value=containers[0];
        } else {
          const data=alignedValues ?? listValues ?? (literalCell && !selectedRange && !copiedRange && !range.isCopiedRange(value,{html,fromGrid})
            ? [[{value}]] : range.parse(value,false,{html,copiedCell,fromGrid}));
          if (data.length>1 || data[0].length>1 || selectedRange) {
            if (value === '' && !data[0][0].source) {
              report('В буфере обмена нет текста.','info'); return;
            }
            await window.VitrineRangePaste.paste(target,data);
            return;
          }
          value=data[0][0].value;
          source=data[0][0].source??null;
        }
      } catch (error) {
        reportTripChangeError(target,error,'Не удалось вставить диапазон.');
        return;
      }
    }
    if (window.VitrineTripDelivered?.blocked(target)) return;
    if (target.dataset.kind==='client-managers' || target.dataset.kind==='carrier-logists') {
      report(target.dataset.kind==='carrier-logists'
        ? 'Откройте список логистов из ячейки.' : 'Откройте список менеджеров из ячейки.','info');
      return;
    }
    if (target.dataset.kind==='client-unload-points') { report('Откройте точки выгрузки из ячейки.','info'); return; }
    if (target.dataset.kind==='unload-contacts') { report('Откройте редактор контактов из ячейки.','info'); return; }
    if (!inEditor && (target.dataset.draftType === 'password' || target.dataset.kind === 'password')) {
      report('Откройте поле пароля для вставки.','info');
      return;
    }
    if (target.dataset.derivedSource) { notifyDerivedCell(target); return; }
    if (!source) {
      try { source = JSON.parse(copiedCell || 'null'); } catch {}
    }
    const carrierCopy=isActiveTripGrid && value!=='' && target.dataset.column==='S' &&
      source?.column==='S' && target.hasAttribute('data-trip-transport-editor');
    if (target.hasAttribute('data-readonly-cell') && !carrierCopy) { reportReadOnly(target); return; }
    if (pendingCells.has(target) || active?.saving) { report('Дождитесь сохранения ячейки.'); return; }
    if (value.length > 20000) { report('Вставляйте одну ячейку размером до 20 000 символов.','danger'); return; }
    const paste = {source};
    if (inEditor) {
      const editor = active;
      const copiedFormula=isTripFormulaCopy(target,source);
      const copiedExpense=isTripExpenseCopy(target,source);
      const fieldValue=editor.field.value;
      const netValue=editor.expenseVat?.net.value;
      try {
        const response = await fetch(window.VitrineGridScope.url('/api/vitrine/paste-check'),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({row:Number(target.dataset.row),column:target.dataset.column,value,paste,
          revision:Number(target.dataset.revision || 0),baseHash:window.VitrineGridScope.baseHash(target),
          ...(fleetGroups.length && target.dataset.column==='P' ? {fleetGroup:{P:value},birthRevision:fleetBirthRevision(target)} : {})})});
        const result = await response.json(); if (!response.ok) throw new Error(result.error?.message || 'Не удалось проверить формат.');
        if (active!==editor || ((copiedFormula || copiedExpense) &&
          (editor.saving || editor.field.value!==fieldValue || editor.expenseVat?.net.value!==netValue))) return false;
        const editorValue = typeof result.editorValue === 'string' ? result.editorValue : value;
        if (copiedFormula || copiedExpense) {
          editor.field.value=editorValue;
          editor.field.dispatchEvent(new Event('input',{bubbles:true}));
        } else if (target.dataset.kind === 'container') active.field.value = normalizeContainer(value);
        else if (active.field.dataset.customSelect) active.field.value = value;
        else active.field.setRangeText(editorValue,active.field.selectionStart,active.field.selectionEnd,'end');
        if (copiedExpense && result.copiedExpense) {
          const {rate,status}=result.copiedExpense;
          editor.expenseVat.useCopiedRate(rate);
          paste.expenseRate=rate;
          if (status!==null && editor.orderControl) editor.orderControl.replaceOptions(editor.orderOptions(),status);
        }
        active.paste = paste;
        if (editor.tariff) editor.field.dispatchEvent(new Event('input',{bubbles:true}));
        window.VitrineRange?.pasted();
        fitEditor();
        return true;
      } catch(error) {
        report(error.message || 'Не удалось проверить вставку.','danger');
        return false;
      }
    }
    if (active) { report('Сначала сохраните правку или нажмите «Отмена»'); return; }
    pendingCells.add(target); target.setAttribute('aria-busy','true');
    const before = snapshot(target);
    let created=false;
    let historyRefresh;
    try {
      const result = await writeCell(target,value,false,paste);
      historyRefresh=window.VitrineClipboardHistory?.refresh();
      window.VitrineRange?.pasted();
      if(result.createdRow){
        created=true;
        await showCreatedTrip(target,result.createdRow,true);
        return;
      }
      applyResult(target,result);
      if (result.draftSaved) await window.VitrineDirectoryDrafts.finish(target);
      if (!result.draft) { flash(target); rememberPaste(before,result,source); }
    } catch(error) {
      if (error instanceof TypeError) error.message='Нет связи с сервером. Вставка не выполнена.';
      reportTripChangeError(target,error,'Не удалось вставить значение.');
    }
    finally {
      await historyRefresh;
      pendingCells.delete(target); target.removeAttribute('aria-busy'); if(!created && !isTripGrid)target.focus({preventScroll:true});
    }
  }
  document.querySelector('.vitrine-table-scroll')?.addEventListener('scroll',()=>{
    position();
    if (!isTripGrid || selectionFrame) return;
    selectionFrame=requestAnimationFrame(()=>{
      selectionFrame=0;
      setTabStop(visibleTripTabStop());
    });
  },{passive:true});
  on(window,'resize', fitEditor);
  window.VitrineGrid=Object.freeze({select,focusInitialTripCell,reveal,positionPanel,pasteText,clipboardCellOptions,canPasteTerminalServices,clearUnavailableSelection,rememberCreatedTripRows,
    tripSelection:()=>tripGridUsed ? remembered : null,
    openDeliveredField:open,
    editing:()=>Boolean(active || clearTarget),
    editingCell:()=>active?.cell||clearTarget,applyRemote,patchSharedOptions,
    updateInternationalRequestChoices:options=>{sharedOptions.B=options;},fieldColorStatus,fieldColorStatusLabel,colorStatusControl,invalidateOrderStatusOptions,
    rangeBusy:()=>Boolean(undoing || pendingCells.size || window.VitrineRangePaste?.busy()),
    rememberRange:range=>pasteUndo.push({range}),
    applyRangeSave(cell,result,editAction){
      applySavedEffects(cell,result,editAction);
      applyResult(cell,result);
      if (cell.isConnected) flash(cell,false,editAction==='clear');
    }
  });
}, ['VitrineGrid']);
