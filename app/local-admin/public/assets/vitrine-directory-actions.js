'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const actions = document.querySelector('[data-directory-row-actions]');
  const staticRows = actions?.hasAttribute('data-static-row-menu');
  const draftBody = document.getElementById('vitrine-draft-rows');
  const isEmployeeDirectory = document.body.dataset.vitrineCatalog === 'employees';
  const isTripGrid = document.body.dataset.workspaceTable==='vyvoz' && !document.body.dataset.vitrineCatalog;
  const selectableOrderRows = isTripGrid || document.body.hasAttribute('data-vitrine-row-selection');
  const deleteDialog = document.querySelector('[data-directory-delete-dialog]');
  if (!actions && !deleteDialog && !draftBody && !isEmployeeDirectory) return;
  const remove = actions?.querySelector('[data-directory-delete]');
  const discountRowChange = actions?.querySelector('[data-discount-row-change]');
  const archiveToggle = actions?.querySelector('[data-directory-archive-toggle]');
  const greyToggle = actions?.querySelector('[data-trip-row-grey-toggle]');
  const related = actions?.querySelector('[data-directory-related]');
  const commands = Array.from(actions?.querySelectorAll('[data-directory-command]') ?? []);
  const commandControl = (row,command) => Array.from(row.querySelectorAll('[data-directory-command-target]'))
    .find(control => control.dataset.directoryCommandTarget===command && !control.disabled &&
      (!control.matches('input') || !control.closest('[hidden]')));
  const archive = actions?.hasAttribute('data-archive');
  const archiveActionFor = row => archive || row.hasAttribute('data-directory-archived') ? 'restore' : 'archive';
  const canDeleteTripRows = Boolean(deleteDialog?.hasAttribute('data-trip-selection-delete'));
  const reasonField = deleteDialog?.querySelector('[data-directory-reason-field]');
  const reason = reasonField?.querySelector('textarea');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const endpoint = window.VitrineGridScope.url('/api/vitrine/cell');
  const table = document.querySelector('.vitrine-table');
  const triggerSelector = '[data-directory-row-menu]';
  const feedbackKey = 'dltk-v3.directory-row-feedback';
  let pending = false, target = null, trigger = null, returnFocus = null, tripDeleteKeys = null;

  const notice = (message,tone) => window.PlanexNotifications.show({message,tone});
  const onError = error => notice(error.message || 'Не удалось выполнить действие.',error.code === 'entry_in_use' ? 'info' : 'danger');
  const pluralRows = new Intl.PluralRules('ru');
  const deleteLabel = count => 'Удалить '+count+' '+({one:'строку',few:'строки',many:'строк',other:'строк'})[pluralRows.select(count)];
  const showDate = iso => iso.split('-').reverse().join('.');
  const rowDiscount = row => JSON.parse(row.dataset.discountStop ?? 'null');
  const discountChangeLabel = action => action==='stop' ? 'Снять скидку' : 'Отменить запланированную скидку';

  function closeMenu(restoreFocus = false) {
    if (!trigger) return;
    actions.hidden = true;
    trigger.setAttribute('aria-expanded','false');
    trigger = null;
    tripDeleteKeys = null;
    if (restoreFocus && returnFocus?.isConnected) returnFocus.focus({preventScroll:true});
    returnFocus = null;
  }

  function openMenu(button,cell,origin) {
    if (!actions || pending || window.VitrineGrid.editing()) return;
    if (trigger === button) { closeMenu(true); return; }
    closeMenu();
    if (cell && !selectableOrderRows) window.VitrineGrid.select(cell);
    trigger = button;
    returnFocus = origin ?? (!cell || (selectableOrderRows && document.activeElement!==cell) ? button : cell);
    const row=button.closest('tr');
    const rowHeader=row.querySelector('[data-trip-row-selector]');
    if (remove) {
      tripDeleteKeys=canDeleteTripRows && rowHeader ? window.VitrineRange?.deletionRows(rowHeader)??null : null;
      const count=tripDeleteKeys?.length??1;
      remove.textContent=count>1 ? deleteLabel(count) : 'Удалить строку';
    }
    if (discountRowChange) {
      const discount=rowDiscount(row);
      discountRowChange.hidden=!discount;
      if (discount) discountRowChange.textContent=discountChangeLabel(discount.action);
    }
    if (greyToggle) {
      greyToggle.hidden=!row.dataset.rowToken || row.hasAttribute('data-directory-archived');
      greyToggle.textContent=row.hasAttribute('data-trip-row-manual-grey') ? 'Снять серую заливку' : 'Закрасить строку серым';
    }
    if (archiveToggle) {
      archiveToggle.hidden = isTripGrid && cell.parentElement.hasAttribute('data-trip-draft');
      archiveToggle.textContent = archiveActionFor(cell.parentElement)==='restore' ? 'Восстановить строку' : 'Переместить в архив';
    }
    if (related) {
      const href = cell.parentElement.dataset.relatedUrl;
      related.hidden = !href;
      if (href) related.setAttribute('href',href);
      else related.removeAttribute('href');
    }
    for (const command of commands) {
      const control=commandControl(row,command.dataset.directoryCommand);
      if (staticRows) {
        command.hidden=!control;
        if (control?.getAttribute('aria-label')) command.textContent=control.getAttribute('aria-label');
      }
      command.disabled=!control;
      if (command.dataset.directoryCommand==='toggle' && control) command.textContent=control.getAttribute('aria-label');
    }
    button.setAttribute('aria-expanded','true');
    actions.hidden = false;
    const bounds = button.getBoundingClientRect();
    const x = Math.min(bounds.left,innerWidth-actions.offsetWidth-8);
    const y = bounds.bottom+actions.offsetHeight+8 <= innerHeight ? bounds.bottom : bounds.top-actions.offsetHeight;
    actions.style.setProperty('--vitrine-menu-left',Math.max(8,x)+'px');
    actions.style.setProperty('--vitrine-menu-top',Math.max(8,y)+'px');
    (actions.querySelector('[role="menuitem"]:not([hidden],:disabled)') ?? actions).focus({preventScroll:true});
  }

  table.addEventListener('click', event => {
    const access = isEmployeeDirectory ? event.target.closest('button[data-employee-access-indicator]') : null;
    if (access) {
      changeEmployeeAccess(access);
      return;
    }
    const header = event.target.closest('th[scope="row"]');
    const cell = header?.parentElement.querySelector('td[data-edit-cell]:not([hidden])');
    const button = event.target.closest(triggerSelector);
    if (staticRows) {
      if (button) openMenu(button,null);
      return;
    }
    if (!cell || window.VitrineGrid.editing()) return;
    if (button) openMenu(button,cell);
    else if (!selectableOrderRows) window.VitrineGrid.select(cell);
  });
  table.addEventListener('keydown', event => {
    if (!event.shiftKey || event.key!=='F10') return;
    const origin=staticRows ? event.target.closest('[data-directory-row-menu-shortcut]') : null;
    if (!event.altKey && !origin) return;
    const row=event.target.closest(staticRows ? 'tr' : 'tr[data-row-number]');
    const cell=event.target.closest('td[data-edit-cell]') ?? row?.querySelector('td[data-edit-cell]:not([hidden])');
    const button=(staticRows ? row : cell?.parentElement)?.querySelector(triggerSelector);
    if (!button || window.VitrineGrid.editing()) return;
    event.preventDefault();
    openMenu(button,cell,origin);
  });
  for (const command of commands) command.addEventListener('click',()=>{
    const row=trigger?.closest('tr');
    if (!row) return;
    const control=commandControl(row,command.dataset.directoryCommand);
    closeMenu(true);
    if (!control) return;
    if (control.matches('input')) control.focus({preventScroll:true});
    else if (command.dataset.directoryCommand==='edit-discount') control.dispatchEvent(new MouseEvent('dblclick',{bubbles:true}));
    else control.click();
  });
  actions?.addEventListener('keydown',event=>{
    if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
      event.preventDefault();
      const items = [...actions.querySelectorAll('[role="menuitem"]:not([hidden],:disabled)')];
      const offset = event.key === 'ArrowDown' ? 1 : -1;
      items[(items.indexOf(document.activeElement)+offset+items.length)%items.length]?.focus();
      return;
    }
    if (event.key !== 'Escape' && event.key !== 'Tab') return;
    event.preventDefault();
    event.stopPropagation();
    closeMenu(true);
  });
  on(document,'pointerdown',event=>{
    if (actions && !actions.contains(event.target) && !event.target.closest(triggerSelector)) closeMenu();
  });
  table.closest('.vitrine-table-scroll').addEventListener('scroll',()=>closeMenu());
  on(window,'resize',()=>closeMenu());
  on(window,'vitrine-rows-updated',()=>{ if (trigger && !trigger.isConnected) closeMenu(); });

  try {
    const feedback = sessionStorage.getItem(feedbackKey);
    sessionStorage.removeItem(feedbackKey);
    if (feedback) notice(feedback,'success');
  } catch {}

  async function request(action, data) {
    const response = await fetch(endpoint, {
      method:'POST', credentials:'same-origin',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify({action,...data})
    });
    const result = await response.json();
    if (!response.ok || result.error) {
      throw Object.assign(new Error(result.error?.message || 'Не удалось выполнить действие.'),{code:result.error?.code});
    }
    return result;
  }

  async function changeEmployeeAccess(button) {
    if (button.hasAttribute('aria-busy') || window.VitrineGrid.editing() || window.VitrineRangePaste?.busy()) return;
    const cell = button.closest('td[data-edit-cell]');
    button.setAttribute('aria-busy','true');
    try {
      const state = await request('set_access',{
        row:Number(cell.dataset.row),revision:Number(cell.dataset.revision),baseHash:cell.dataset.base,
        paused:button.dataset.employeeAccessIndicator==='active'
      });
      for (const sibling of cell.parentElement.querySelectorAll('td[data-edit-cell]')) {
        sibling.dataset.revision=state.revision;
        sibling.dataset.base=state.baseHash;
      }
      button.dataset.employeeAccessIndicator=state.paused ? 'paused' : 'active';
      button.setAttribute('aria-label',state.paused
        ? 'Доступ приостановлен. Возобновить доступ' : 'Доступ активен. Приостановить доступ');
      notice(`Доступ для «${state.name}» ${state.paused ? 'приостановлен' : 'доступен'}.`,'success');
    } catch (error) {
      onError(error);
    } finally {
      button.removeAttribute('aria-busy');
    }
  }

  function refresh(message) {
    try { sessionStorage.setItem(feedbackKey,message); } catch {}
    location.reload();
  }

  function bindForm(dialog, submitAction) {
    const form = dialog.querySelector('form');
    const submit = form.querySelector('[type=submit]');
    const cancel = form.querySelector('[data-close]');
    cancel.addEventListener('click',()=>dialog.close());
    dialog.addEventListener('cancel',event=>{ if (submit.disabled) event.preventDefault(); });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (submit.disabled) return;
      submit.disabled = cancel.disabled = true;
      try { await submitAction(new FormData(form)); }
      catch (error) {
        if (error.code === 'entry_in_use' && (!reason || reason.disabled)) dialog.close();
        onError(error);
      } finally { submit.disabled = cancel.disabled = false; }
    });
  }

  const fields = JSON.parse(draftBody?.dataset.draftFields || '{}');
  const draftKey = ['dltk-v3.directory-drafts', document.body.dataset.workspaceUser,
    document.body.dataset.workspaceTable, draftBody?.dataset.draftVersion].filter(Boolean).join('.');
  const legacyKey = draftKey.replace('directory-drafts','flight-status-drafts');
  const isFlight = document.body.dataset.vitrineCatalog === 'flight-statuses';
  let stored = {};
  try {
    const current = sessionStorage.getItem(draftKey);
    stored = JSON.parse(current || (isFlight ? sessionStorage.getItem(legacyKey) : '{}')) || {};
    if (isFlight && !current) {
      stored = Object.fromEntries(Object.entries(stored).map(([slot,{name,color}])=>[slot,{A:name,B:color}]));
    }
  } catch {}
  const drafts = new Map(Array.from(draftBody?.rows || []).map(row=>{
    const slot = stored[row.dataset.rowNumber];
    const values = Object.fromEntries(Object.entries(fields).map(([column,field])=>{
      const value = field.type !== 'password' && typeof slot?.[column] === 'string' ? slot[column] : '';
      const allowed = !isEmployeeDirectory || field.type !== 'choice' || choice(column,value);
      return [column,allowed ? value : ''];
    }));
    const confirmed = new Set(Object.keys(fields).filter(column=>fields[column].allowEmpty && typeof slot?.[column] === 'string'));
    return [row,{values,confirmed,saving:false}];
  }));

  function storeDrafts() {
    const entries = [];
    for (const [row,{values,confirmed}] of drafts) {
      const publicValues = Object.entries(values).filter(([column,value])=>fields[column].type !== 'password' && (value || confirmed.has(column)));
      if (publicValues.length) entries.push([row.dataset.rowNumber,Object.fromEntries(publicValues)]);
    }
    try {
      sessionStorage.setItem(draftKey,JSON.stringify(Object.fromEntries(entries)));
      if (isFlight) sessionStorage.removeItem(legacyKey);
    } catch {}
  }

  function choice(column,value) {
    return fields[column].choices?.find(item=>(typeof item === 'string' ? item : item.value) === value);
  }

  function showDraft(row) {
    const {values} = drafts.get(row);
    for (const cell of row.querySelectorAll('td[data-edit-cell]')) {
      const column = cell.dataset.column;
      const value = values[column];
      const field = fields[column];
      if (!field) continue;
      const display = field.type === 'password' && value ? 'Введён' : value;
      (cell.querySelector('[data-password-cell-value]') ?? cell).textContent = display;
      cell.toggleAttribute('data-draft-allow-empty',Boolean(field.allowEmpty));
      const fill = choice(column,value)?.color;
      if (fill) cell.style.setProperty('--order-status-fill',fill);
      else cell.style.removeProperty('--order-status-fill');
      window.VitrineDisplay?.paintCell(cell);
    }
    row.querySelector('.vitrine-draft-note').hidden = !Object.values(values).some(Boolean);
  }
  for (const row of drafts.keys()) showDraft(row);

  function validateDraftValue(column,value) {
    const field=fields[column];
    if (!field) throw new Error('Сначала добавьте запись в справочник.');
    if (field.type !== 'password') value = value.trim();
    else if (value && (Array.from(value).length < 8 || new TextEncoder().encode(value).length > 72)) {
      throw new Error('Пароль должен содержать от 8 символов и занимать до 72 байт.');
    }
    if (value && field.carrierKpp && !/^[0-9]{9}$/.test(value)) {
      throw new Error('КПП перевозчика должен содержать 9 цифр.');
    }
    if (value && field.compactInput) {
      const input=window.VitrineCompactInput[field.compactInput];
      const raw=input.read(value);
      if (!raw || !input.valid(raw)) throw new Error(input.invalidMessage);
      value=input.format(raw);
    }
    if (value && field.type === 'choice' && !choice(column,value)) throw new Error('Выберите значение из списка.');
    const maxLength=field.maxLength ?? 160;
    if (field.type === 'text' && (Array.from(value).length > maxLength || (field.singleLine !== false && /[\r\n]/.test(value)))) {
      throw new Error(field.singleLine === false
        ? `Введите не более ${maxLength} символов.`
        : `Введите текст одной строкой, до ${maxLength} символов.`);
    }
    return value;
  }

  window.VitrineDirectoryDrafts = Object.freeze({
    secret(cell) {
      return drafts.get(cell.closest('[data-draft-slot]')).values[cell.dataset.column];
    },
    clear(cell) {
      const row=cell.closest('[data-draft-slot]');
      const draft=drafts.get(row);
      if (draft.saving) throw new Error('Дождитесь сохранения строки.');
      const column=cell.dataset.column;
      draft.values[column]='';
      draft.confirmed.delete(column);
      storeDrafts();
      showDraft(row);
    },
    async write(cell,value,group) {
      const row = cell.closest('[data-draft-slot]');
      const draft = drafts.get(row);
      if (draft.saving) throw new Error('Дождитесь сохранения строки.');
      const column = cell.dataset.column;
      const changes=Object.entries(group ?? {[column]:value}).map(([key,input])=>[key,validateDraftValue(key,input)]);
      for (const [key,input] of changes) {
        draft.values[key]=input;
        if (fields[key].allowEmpty) draft.confirmed.add(key);
      }
      storeDrafts();
      showDraft(row);
      const result = {draft:true,value:cell.textContent,original:'',revision:0,baseHash:''};
      if (Object.keys(fields).some(key=>fields[key].required && !draft.values[key] && !draft.confirmed.has(key))) return result;
      draft.saving = true;
      try {
        const saved = await request('add',{values:draft.values});
        for (const key of Object.keys(fields)) draft.values[key] = '';
        draft.confirmed.clear();
        storeDrafts();
        return {...result,draftSaved:saved.id};
      } finally { draft.saving = false; }
    },
    async finish(cell) {
      showDraft(cell.closest('[data-draft-slot]'));
      try {
        await window.VitrineRows.refreshManifest();
        if (isEmployeeDirectory) notice('Учётная запись создана.','success');
        if (cell.classList.contains('is-current-cell') && !window.VitrineGrid.editing()) window.VitrineGrid.reveal(cell);
      } catch (error) { onError(error); }
    },
  });

  async function confirmRow(forcedAction) {
    const cell = trigger?.closest('tr').querySelector('td[data-edit-cell]');
    if (!cell || pending) return;
    const tr = cell.closest('tr');
    const action = forcedAction || archiveActionFor(tr);
    const row = {row:Number(cell.dataset.row),revision:Number(cell.dataset.revision),baseHash:cell.dataset.base,rowToken:tr.dataset.rowToken};
    if (action==='change_discount_row') {
      row.discountRow=rowDiscount(tr);
      if (!row.discountRow) return;
    }
    const keys=tripDeleteKeys;
    if (action==='delete' && canDeleteTripRows) {
      closeMenu(true);
      await deleteRows(keys?.length ? keys : [String(row.row)]);
      return;
    }
    const label = tr.dataset.rowToken ? 'Строка '+row.row : tr.dataset.directoryActionLabel || tr.querySelector('[data-column="A"]').textContent ||
      tr.querySelector('[data-column="B"]')?.textContent || '';
    closeMenu(true);
    pending = true;
    try {
      const result = action==='change_discount_row' ? await request('check_discount_row',row)
        : action==='delete' ? await request('check_delete',row) : {name:label};
      if (window.VitrineGrid.editing()) return;
      target = {action,row};
      const heading = action==='change_discount_row' ? discountChangeLabel(result.action)
        : {restore:'Восстановить запись',archive:'Архивировать запись',delete:'Удалить запись'}[action];
      deleteDialog.querySelector('#directory-delete-title').textContent = heading;
      deleteDialog.querySelector('[type="submit"]').textContent =
        {restore:'Восстановить',archive:'В архив',delete:'Удалить',change_discount_row:'Подтвердить'}[action];
      deleteDialog.querySelector('[data-directory-delete-text]').textContent =
        action==='change_discount_row' ? (result.action==='stop'
          ? `Снять скидку «${result.name}» с ${showDate(result.date)}? Более ранние расчёты сохранятся.`
          : `Отменить скидку «${result.name}», запланированную на ${showDate(result.date)}? Предыдущие условия сохранятся.`)
          : {restore:'Восстановить',archive:'Перенести в архив',delete:'Удалить'}[action]+' «'+result.name+'»?';
      if (reason) {
        reasonField.hidden = reason.disabled = action !== 'delete';
        reason.value = '';
      }
      deleteDialog.showModal();
    } catch (error) {
      onError(error);
    } finally {
      pending = false;
    }
  }
  archiveToggle?.addEventListener('click',()=>confirmRow());
  remove?.addEventListener('click',()=>confirmRow('delete').catch(onError));
  discountRowChange?.addEventListener('click',()=>confirmRow('change_discount_row').catch(onError));
  greyToggle?.addEventListener('click',()=>setRowGrey().catch(onError));
  if (deleteDialog) bindForm(deleteDialog, async fields => {
    if (target.action==='change_discount_row') {
      const result=await request(target.action,target.row);
      refresh(result.action==='stop' ? `Скидка перестанет действовать с ${showDate(result.date)}.`
        : `Запланированная скидка на ${showDate(result.date)} отменена.`);
      return;
    }
    if (target.action==='deleteRows') {
      if (window.VitrineGrid.rangeBusy()) throw new Error('Дождитесь сохранения таблицы.');
      await window.VitrineRange.pendingRowCopy?.()?.catch(()=>{});
      await window.VitrineClipboardHistory?.settled();
      const payload={...target.row,reason:fields.get('reason')?.trim()??''};
      requireVisibleTripRows(payload.rows.map(row=>String(row.row)));
      const write=request(target.action,payload);
      window.VitrineRows.trackRowWrite(payload.requestId,write.then(()=>true,()=>false));
      const {deletedRows}=await write;
      deleteDialog.close();
      window.VitrineRange.clearRows();
      await Promise.all([
        window.VitrineRows.refreshManifest({keepViewport:true,deletedRows,groupDeletion:deletedRows.length>1}),
        window.VitrineClipboardHistory?.refreshAfterWrite(),
      ]);
      notice(deletedRows.length===1 ? 'Строка удалена.' : 'Строки удалены.','success');
      return;
    }
    const payload=reason && !reason.disabled ? {...target.row,reason:fields.get('reason').trim()} : target.row;
    await request(target.action,payload);
    if (target.action==='delete') {
      deleteDialog.close();
      await window.VitrineRows.refreshManifest({keepViewport:true,removedRow:payload.row});
      notice('Запись удалена.','success');
      return;
    }
    refresh({restore:'Запись восстановлена.',archive:'Запись перенесена в архив.'}[target.action]);
  });
  function confirmRows(selection) {
      target={action:'deleteRows',row:{rows:selection,requestId:crypto.randomUUID()}};
      const savedRow=selection.length===1 && selection[0].row>0 ? selection[0].row : null;
      deleteDialog.querySelector('#directory-delete-title').textContent=savedRow ? 'Удалить запись' : 'Удаление строк';
      deleteDialog.querySelector('[data-directory-delete-text]').textContent=savedRow
        ? 'Удалить «Строка '+savedRow+'»?' : deleteLabel(selection.length)+'?';
      deleteDialog.querySelector('[type=submit]').textContent='Удалить';
      if (reason) { reasonField.hidden=reason.disabled=false; reason.value=''; }
      deleteDialog.showModal();
  }

  function requireVisibleTripRows(keys) {
    const visible=new Set(window.VitrineRows.rangeRows());
    if (keys.some(key=>!visible.has(key))) throw new Error('В таблице видны не все выбранные строки. Выберите их снова.');
  }

  async function deleteRows(keys) {
    if (!canDeleteTripRows || pending || deleteDialog.open || window.VitrineGrid.editing() || window.VitrineGrid.rangeBusy()) return;
    if (!keys.length || keys.length>100) throw new Error('Выберите до 100 строк.');
    requireVisibleTripRows(keys);
    const rows=window.VitrineRows;
    const savedKeys=keys.filter(key=>Number(key)>0);
    const draftKeys=keys.filter(key=>Number(key)<0);
    pending=true;
    try {
      await window.VitrineRowOrder?.settled();
      const [saved,blanks]=await Promise.all([
        savedKeys.length ? rows.freshRangeRows(savedKeys) : [],
        draftKeys.length ? rows.readRangeRows(draftKeys) : [],
      ]);
      if (scope?.inactive || window.VitrineGrid.editing()) return;
      requireVisibleTripRows(keys);
      const tokens=new Map([...saved,...blanks].map(row=>[row.dataset.rowNumber,row.dataset.rowToken]));
      if (keys.some(key=>!tokens.get(key))) throw new Error('Выбранные строки изменились. Выберите их снова.');
      confirmRows(keys.map(key=>({row:Number(key),rowToken:tokens.get(key)})));
    } finally { pending=false; }
  }

  async function setRowGrey() {
    const tr=trigger?.closest('tr');
    if (!tr || pending || window.VitrineGrid.editing() || window.VitrineGrid.rangeBusy()) return;
    const row=Number(tr.dataset.rowNumber);
    const draftAnchor=Number(tr.dataset.tripDraftAnchor)||undefined;
    const grey=!tr.hasAttribute('data-trip-row-manual-grey');
    const rows=window.VitrineRows;
    closeMenu(true);
    pending=true;
    try {
      const [current]=row>0 ? await rows.freshRangeRows([String(row)]) : [tr];
      if (scope?.inactive) return;
      const rowToken=current?.dataset.rowToken;
      if (!rowToken) throw new Error('Строка изменилась. Выберите её снова.');
      const requestId=crypto.randomUUID();
      const write=request('setRowGrey',{row,rowToken,grey,requestId,draftAnchor,
        ...(tr.hasAttribute('data-trip-transit-draft') ? {draftTransit:true} : {})});
      rows.trackRowWrite(requestId,write.then(result=>result.changed,()=>false));
      const saved=await write;
      if (scope?.inactive) return;
      if (!saved.draftRow) rows.applyTripRowGrey(saved);
      if (saved.changed) {
        await Promise.all([
          saved.draftRow && rows.refreshManifest({keepViewport:true,filledDrafts:[String(saved.draftRow)]}),
          window.VitrineClipboardHistory?.refreshAfterWrite(),
        ]);
      }
    } finally { pending=false; }
  }

  if (deleteDialog) window.VitrineDirectoryActions=Object.freeze({confirmRows,deleteRows,deleteLabel,canDeleteTripRows});
}, ['VitrineDirectoryActions', 'VitrineDirectoryDrafts']);
