'use strict';
(() => {
  const card = document.getElementById('directory-address-card');
  if (!card) return;
  const form = card.querySelector('form');
  const source = form.elements.address;
  const checkButton = card.querySelector('[data-address-check]');
  const saveButton = form.querySelector('[type=submit]');
  const message = card.querySelector('[data-address-message]');
  const status = card.querySelector('[data-address-status]');
  const confirmed = card.querySelector('[data-address-confirmed]');
  const choicesBox = card.querySelector('[data-address-choices]');
  const indexAction = card.querySelector('[data-address-index-action]');
  const indexButton = card.querySelector('[data-address-index]');
  const actions = card.querySelector('[data-address-actions]');
  const leave = card.querySelector('[data-address-leave]');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  let context, initialAddress, selection, focusBeforeLeave, indexConflict;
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

  function buttons() {
    saveButton.disabled = busy || !(storedConfirmation || selection);
    checkButton.disabled = busy || !source.value.trim();
    card.toggleAttribute('aria-busy',busy);
  }

  const currentAddress = ()=>source.value.trim();

  function clearCheck() {
    storedConfirmation = false;
    selection = '';
    choicesBox.hidden = true;
    indexAction.hidden = true;
    indexConflict = null;
    showStatus('Проверьте адрес в Контуре, чтобы сохранить карточку.');
    buttons();
  }

  async function open({entryId, clientId=0, fromClient=false, opener, onSaved, firstCharacter=null}) {
    if (busy || card.open) return;
    const target = {catalogId:Number(card.dataset.catalog), entryId, clientId, fromClient, opener, onSaved};
    busy = true;
    try {
      const result = await request(target);
      context = {...target,clientId:Number(result.clientId),revision:result.revision};
      const terminal = result.kind === 'terminals-main';
      card.querySelector('h2').textContent = terminal ? 'Адрес погрузки' : 'Адрес выгрузки';
      source.value = result.address;
      source.maxLength = terminal ? 1024 : 6000;
      clearCheck();
      storedConfirmation = result.confirmed;
      if (storedConfirmation) showStatus('', 'success');
      initialAddress = currentAddress();
      if (firstCharacter!==null) {
        source.value = firstCharacter;
        clearCheck();
      }
      actions.hidden = false;
      leave.hidden = true;
      card.showModal();
      source.focus();
    } catch (error) {
      notice(error.message);
    } finally {
      busy = false;
      buttons();
    }
  }

  async function verify(candidate, address, acceptedZip='') {
    selection = '';
    indexAction.hidden = true;
    indexConflict = null;
    if (candidate.konturFiasId) {
      selection = candidate.token;
      showStatus('', 'success');
      return;
    }
    showStatus('Сверяем выбранный адрес с Контуром…');
    choicesBox.inert = true;
    try {
      const result = await request(context,{action:'verify',choice:candidate.token,acceptedZip,address});
      if (currentAddress() !== address) return;
      if (result.confirmed) {
        selection = candidate.token;
        showStatus('', 'success');
      } else {
        showStatus(result.message,'error');
        if (result.officialZip) {
          indexConflict = {candidate,address,zip:result.officialZip};
          indexAction.hidden = false;
          indexButton.focus();
        }
      }
    } catch (error) {
      if (currentAddress() === address) showStatus(error.message,'error');
    } finally {
      choicesBox.inert = false;
    }
  }

  async function check(address) {
    busy = true;
    storedConfirmation = false;
    selection = '';
    choicesBox.hidden = true;
    indexAction.hidden = true;
    indexConflict = null;
    showStatus('Проверяем адрес…');
    buttons();
    try {
      const result = await request(context,{action:'check',address});
      if (currentAddress() !== address) return;
      if (result.automatic) {
        await verify(result.choices[0],address);
      } else if (result.choices.length) {
        const candidates = new Map(result.choices.map(option=>[option.token,option]));
        const options = result.choices.map(option=>({value:option.token,label:
          [option.parts.Zip, option.parts.City, option.parts.Street, option.parts.Building].filter(Boolean).join(', ')}));
        const choicePicker = window.VitrineSelect.create([{value:'',label:'Выберите нужный адрес'},...options],'',
          {showLabels:true,onSelect:async()=>{
            const candidate=candidates.get(choicePicker.resolveValue());
            if (!candidate) {
              selection = '';
              indexConflict = null;
              indexAction.hidden = true;
              showStatus('Выберите точный адрес для проверки в Контуре.');
              buttons();
              return;
            }
            busy = true;
            buttons();
            try { await verify(candidate,address); }
            finally {
              busy = false;
              buttons();
              if (!card.contains(document.activeElement)) choicePicker.field.focus();
            }
          }});
        choicePicker.field.setAttribute('aria-labelledby','directory-address-choices-label');
        card.querySelector('[data-address-choice-select]').replaceChildren(choicePicker.element);
        choicesBox.hidden = false;
        showStatus('Проверьте дом и строение в предложенных вариантах.');
        choicePicker.field.focus();
      } else {
        showStatus(result.notice,'error');
      }
    } catch (error) {
      if (currentAddress() !== address) return;
      showStatus(error.message,'error');
    } finally {
      busy = false;
      buttons();
      if (!card.contains(document.activeElement)) (checkButton.disabled ? source : checkButton).focus();
    }
  }

  checkButton.addEventListener('click',()=>check(currentAddress()));
  indexButton.addEventListener('click',async()=>{
    if (busy || !indexConflict) return;
    const {candidate,address,zip}=indexConflict;
    busy = true;
    buttons();
    try { await verify(candidate,address,zip); }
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
    const returnTarget = document.activeElement;
    let recoverFocus = false;
    busy = true;
    buttons();
    const body = card.querySelector('.modal-body');
    body.inert = true;
    try {
      const result = await request(context,{action:'save',revision:context.revision,choice:selection,address:currentAddress()});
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
    if (currentAddress()===initialAddress && !selection) { card.close(); return; }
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

  function openCell(cell,firstCharacter) {
    if (!card.dataset.editColumn || cell.dataset.column!==card.dataset.editColumn || cell.getAttribute('aria-readonly')==='true') return false;
    const entryId = Number(cell.closest('tr[data-row-number]')?.dataset.rowNumber);
    if (!(entryId>0)) return false;
    open({entryId,opener:cell,clientId:Number(card.dataset.client),firstCharacter});
    return true;
  }
  window.VitrineDirectoryAddress = Object.freeze({open,openCell,isOpen:()=>card.open});
})();
