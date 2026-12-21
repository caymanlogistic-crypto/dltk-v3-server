'use strict';
(() => {
  const card = document.getElementById('directory-address-card');
  if (!card) return;
  const form = card.querySelector('form');
  const source = form.elements.address;
  const terminalName = form.elements.name;
  const contact = form.elements.contact;
  const checkButton = card.querySelector('[data-address-check]');
  const saveButton = form.querySelector('[type=submit]');
  const message = card.querySelector('[data-address-message]');
  const status = card.querySelector('[data-address-status]');
  const confirmed = card.querySelector('[data-address-confirmed]');
  const details = card.querySelector('[data-address-result]');
  const choicesBox = card.querySelector('[data-address-choices]');
  const indexAction = card.querySelector('[data-address-index-action]');
  const indexButton = card.querySelector('[data-address-index]');
  const actions = card.querySelector('[data-address-actions]');
  const leave = card.querySelector('[data-address-leave]');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  let context, initial, clientPicker, choicePicker, candidates, selection, focusBeforeLeave, indexConflict;
  let storedConfirmation = false;
  let busy = false;

  function notice(message, tone = 'danger') {
    window.PlanexNotifications?.show({message, tone});
  }

  function showStatus(text = '', tone = '') {
    status.textContent = text;
    status.hidden = tone === 'success';
    confirmed.hidden = tone !== 'success';
    message.classList.toggle('is-error',tone === 'error');
    message.classList.toggle('is-success',tone === 'success');
  }

  async function request(context, body = null) {
    const url = new URL(card.dataset.url, location.href);
    const options = {credentials:'same-origin'};
    const {catalogId,entryId,clientId,fromClient} = context;
    const target = {catalogId,entryId,clientId,fromClient:fromClient ? 1 : 0};
    if (body === null) {
      for (const [name,value] of Object.entries(target)) url.searchParams.set(name,value);
    } else {
      Object.assign(options,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({...target,...body,fromClient})});
    }
    const response = await fetch(url,options);
    const result = await response.json();
    if (!response.ok || result.error) {
      const error = new Error(result.error?.message || 'Не удалось обработать адрес.');
      error.code = result.error?.code;
      throw error;
    }
    return result;
  }

  function renderDetails(result) {
    details.hidden = !result;
    for (const field of details.querySelectorAll('[data-address-value]')) {
      const key = field.dataset.addressValue;
      const value = key === 'fiasId' ? result?.konturFiasId : result?.parts[key];
      field.textContent = value || '—';
      field.parentElement.hidden = key === 'fiasId' && !value;
    }
  }

  function buttons() {
    saveButton.disabled = busy || !(storedConfirmation || selection);
    checkButton.disabled = busy || !source.value.trim();
    card.toggleAttribute('aria-busy',busy);
  }

  function current() {
    return {address:source.value.trim(), name:terminalName.value.trim(), contact:contact.value.trim(),
      clientId:Number(clientPicker?.resolveValue() ?? context.clientId)};
  }

  function clearCheck() {
    storedConfirmation = false;
    selection = '';
    choicesBox.hidden = true;
    indexAction.hidden = true;
    indexConflict = null;
    renderDetails(null);
    showStatus('Проверьте адрес в Контуре, чтобы сохранить карточку.');
    buttons();
  }

  async function open({entryId=0, clientId=0, fromClient=false, opener, onSaved, focusContact=false, firstCharacter=null}) {
    if (busy || card.open) return;
    const target = {catalogId:Number(card.dataset.catalog), entryId, clientId, fromClient, opener, onSaved};
    busy = true;
    try {
      const result = await request(target);
      context = {...target,clientId:Number(result.clientId),revision:result.revision};
      const terminal = result.kind === 'terminals-main';
      card.querySelector('h2').textContent = terminal ? (entryId ? 'Терминал' : 'Добавить терминал')
        : (entryId ? 'Точка выгрузки' : 'Добавить точку выгрузки');
      card.querySelector('[data-address-label]').textContent = terminal ? 'Адрес погрузки' : 'Адрес выгрузки';
      card.querySelector('[data-address-terminal]').hidden = !terminal;
      card.querySelector('[data-address-client]').hidden = terminal;
      card.querySelector('[data-address-contact]').hidden = !result.editContact;
      terminalName.required = terminal;
      terminalName.value = terminal ? result.name : '';
      contact.required = result.requireContact;
      card.querySelector('[data-address-contact-label]').textContent = contact.required ? 'Контакты *' : 'Контакты';
      contact.value = result.contact;
      source.value = result.address;
      source.maxLength = terminal ? 1024 : 6000;
      const clientSlot = card.querySelector('[data-address-client-select]');
      clientPicker = null;
      if (!terminal && !context.clientId && !entryId) {
        const options = result.clients.map(client=>({value:String(client.id),label:client.name}));
        clientPicker = window.VitrineSelect.create([{value:'',label:'Выберите клиента'},...options],'',
          {showLabels:true,onSelect:clearCheck});
        clientPicker.field.setAttribute('aria-labelledby','directory-address-client-label');
        clientSlot.replaceChildren(clientPicker.element);
      } else clientSlot.textContent = result.clients[0]?.name || '';
      clearCheck();
      if (result.normalized) {
        renderDetails(result.normalized);
        storedConfirmation = Boolean(result.normalized.konturFiasId);
        if (storedConfirmation) showStatus('', 'success');
      }
      initial = JSON.stringify(current());
      if (firstCharacter!==null) {
        source.value = firstCharacter;
        clearCheck();
      }
      actions.hidden = false;
      leave.hidden = true;
      card.showModal();
      (focusContact && result.editContact ? contact : terminal && !entryId ? terminalName : clientPicker?.field || source).focus();
    } catch (error) {
      notice(error.message);
    } finally {
      busy = false;
      buttons();
    }
  }

  async function verify(candidate, values, fingerprint, acceptedZip='') {
    selection = '';
    indexAction.hidden = true;
    indexConflict = null;
    renderDetails(candidate);
    if (candidate.konturFiasId) {
      selection = candidate.token;
      showStatus('', 'success');
      return;
    }
    showStatus('Сверяем выбранный адрес с Контуром…');
    choicesBox.inert = true;
    try {
      const result = await request(context,{action:'verify',choice:candidate.token,acceptedZip,...values});
      if (JSON.stringify([current().address,current().clientId]) !== fingerprint) return;
      if (result.confirmed) {
        selection = candidate.token;
        showStatus('', 'success');
        renderDetails({...candidate,parts:result.parts,konturFiasId:result.konturFiasId});
      } else {
        showStatus(result.message,'error');
        if (result.officialZip) {
          indexConflict = {candidate,values,fingerprint,zip:result.officialZip};
          indexAction.hidden = false;
          indexButton.focus();
        }
      }
    } catch (error) {
      if (JSON.stringify([current().address,current().clientId]) === fingerprint) showStatus(error.message,'error');
    } finally {
      choicesBox.inert = false;
    }
  }

  async function check(values) {
    const fingerprint = JSON.stringify([values.address,values.clientId]);
    busy = true;
    storedConfirmation = false;
    selection = '';
    choicesBox.hidden = true;
    indexAction.hidden = true;
    indexConflict = null;
    showStatus('Проверяем адрес…');
    buttons();
    try {
      const result = await request(context,{action:'check',...values});
      if (JSON.stringify([current().address,current().clientId]) !== fingerprint) return;
      candidates = new Map(result.choices.map(option=>[option.token,option]));
      if (result.automatic) {
        await verify(result.choices[0],values,fingerprint);
      } else if (result.choices.length) {
        const options = result.choices.map(option=>({value:option.token,label:
          [option.parts.Zip, option.parts.City, option.parts.Street, option.parts.Building].filter(Boolean).join(', ')}));
        choicePicker = window.VitrineSelect.create([{value:'',label:'Выберите нужный адрес'},...options],'',
          {showLabels:true,onSelect:async()=>{
            const candidate=candidates.get(choicePicker.resolveValue());
            if (!candidate) {
              selection = '';
              indexConflict = null;
              indexAction.hidden = true;
              renderDetails(null);
              showStatus('Выберите точный адрес для проверки в Контуре.');
              buttons();
              return;
            }
            busy = true;
            buttons();
            try { await verify(candidate,values,fingerprint); }
            finally {
              busy = false;
              buttons();
              if (!card.contains(document.activeElement)) choicePicker.field.focus();
            }
          }});
        choicePicker.field.setAttribute('aria-labelledby','directory-address-choices-label');
        card.querySelector('[data-address-choice-select]').replaceChildren(choicePicker.element);
        choicesBox.hidden = false;
        renderDetails(null);
        showStatus('Проверьте дом и строение в предложенных вариантах.');
        choicePicker.field.focus();
      } else {
        renderDetails(null);
        showStatus(result.notice,'error');
      }
    } catch (error) {
      if (JSON.stringify([current().address,current().clientId]) !== fingerprint) return;
      showStatus(error.message,'error');
    } finally {
      busy = false;
      buttons();
      if (!card.contains(document.activeElement)) (checkButton.disabled ? source : checkButton).focus();
    }
  }

  checkButton.addEventListener('click',()=>check(current()));
  indexButton.addEventListener('click',async()=>{
    if (busy || !indexConflict) return;
    const {candidate,values,fingerprint,zip}=indexConflict;
    busy = true;
    buttons();
    try { await verify(candidate,values,fingerprint,zip); }
    finally {
      busy = false;
      buttons();
      if (selection) saveButton.focus();
      else if (!card.contains(document.activeElement)) (indexAction.hidden ? checkButton : indexButton).focus();
    }
  });
  source.addEventListener('input',clearCheck);
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (saveButton.disabled || !leave.hidden) return;
    const values = current();
    if (clientPicker && !values.clientId) {
      notice('Выберите клиента.');
      clientPicker.field.focus();
      return;
    }
    const returnTarget = document.activeElement;
    let recoverFocus = false;
    busy = true;
    buttons();
    const body = card.querySelector('.modal-body');
    body.inert = true;
    try {
      const result = await request(context,{action:'save',revision:context.revision,choice:selection,...values});
      card.close();
      try {
        if (context.onSaved) await context.onSaved(result.id);
        else await window.VitrineRows?.refreshManifest({keepViewport:true,rowIds:[result.id]});
        notice('Карточка сохранена.','success');
      } catch {
        notice('Карточка сохранена. Обновите список.','info');
      }
    } catch (error) {
      recoverFocus = true;
      if (['address_choice','address_unconfirmed'].includes(error.code)) {
        clearCheck();
        showStatus(error.message,'error');
      } else {
        notice(error.message);
      }
    } finally {
      busy = false;
      body.inert = false;
      buttons();
      if (recoverFocus) {
        const target = card.contains(returnTarget) ? returnTarget : saveButton;
        (target.disabled ? checkButton : target).focus();
      }
    }
  });

  function askToClose() {
    if (busy) return;
    if (JSON.stringify(current())===initial && !selection) { card.close(); return; }
    focusBeforeLeave = document.activeElement;
    actions.hidden = true;
    leave.hidden = false;
    card.querySelector('[data-address-stay]').focus();
  }
  function stay() {
    leave.hidden = true;
    actions.hidden = false;
    focusBeforeLeave?.focus();
  }
  for (const button of card.querySelectorAll('[data-address-cancel]')) button.addEventListener('click',askToClose);
  card.querySelector('[data-address-discard]').addEventListener('click',()=>card.close());
  card.querySelector('[data-address-stay]').addEventListener('click',stay);
  card.addEventListener('cancel',event=>{event.preventDefault();leave.hidden ? askToClose() : stay();});
  card.addEventListener('close',()=>context?.opener?.focus({preventScroll:true}));

  const add = document.querySelector('[data-directory-address-add]');
  if (add) {
    add.addEventListener('click',()=>open({opener:add,clientId:Number(card.dataset.client)}));
    window.addEventListener('vitrine-tab-ready',()=>{ add.disabled = false; },{once:true});
  }
  function openCell(cell,firstCharacter) {
    if (!card.dataset.editColumn || cell.dataset.column!==card.dataset.editColumn || cell.getAttribute('aria-readonly')==='true') return false;
    const entryId = Number(cell.closest('tr[data-row-number]')?.dataset.rowNumber);
    if (!(entryId>0)) return false;
    open({entryId,opener:cell,clientId:Number(card.dataset.client),firstCharacter});
    return true;
  }
  window.VitrineDirectoryAddress = Object.freeze({open,openCell,isOpen:()=>card.open});
})();
