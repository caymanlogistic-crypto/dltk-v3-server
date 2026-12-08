'use strict';
(() => {
  const dialog = document.getElementById('unload-contacts-dialog');
  if (!dialog) return;
  const catalogId = Number(dialog.dataset.catalogId);
  const form = dialog.querySelector('form');
  const list = dialog.querySelector('[data-unload-contact-list]');
  const add = dialog.querySelector('[data-unload-contact-add]');
  const save = dialog.querySelector('button[type="submit"]');
  const close = dialog.querySelector('[data-close]');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  let entryId, revision, opener, editable=false, loading=false, saving=false;
  const notice = (message,tone='danger') => window.PlanexNotifications.show({message,tone});
  const node = (tag, cls, text) => {
    const result = document.createElement(tag);
    if (cls) result.className = cls;
    if (text) result.textContent = text;
    return result;
  };
  function identifyPrimary() {
    const primary = list.querySelectorAll('input[type="radio"]');
    if (primary.length && !Array.from(primary).some(input=>input.checked)) primary[0].checked=true;
  }
  function row(contact) {
    const section = node('fieldset');
    section.dataset.contactId = contact.id ?? '';
    const layout = node('div','vitrine-unload-contact-fields');
    const fields = [['name','Имя','text',160],['phone','Телефон','tel',100],['phone_extension','Добавочный','text',12],['email','E-mail','email',254]];
    for (const [key,label,type,max] of fields) {
      const line = node('label','field');
      const input = node('input','field-input');
      input.dataset.contactField=key; input.type=type; input.maxLength=max;
      input.value=contact[key]??''; input.readOnly=!editable;
      if (key==='phone') window.VitrineCompactInput.phone.bind(input);
      if (key==='phone_extension') { input.inputMode='numeric'; input.pattern='[0-9]{1,12}'; }
      if (key==='name' || key==='email') line.classList.add('vitrine-unload-contact-field-full');
      line.append(node('span','field-label',label),input);
      layout.append(line);
    }
    section.append(layout);
    const actions = node('div','vitrine-unload-contact-actions');
    const preferred = node('label','radio-item');
    const radio = node('input');
    radio.type='radio'; radio.name='primary-contact'; radio.disabled=!editable;
    radio.checked=Boolean(Number(contact.is_primary));
    const mark = node('span','radio-mark');
    mark.setAttribute('aria-hidden','true');
    preferred.append(radio,mark,node('span','radio-label','Основной контакт'));
    actions.append(preferred);
    if (editable) {
      const remove = node('button','btn btn-secondary','Убрать контакт');
      remove.type='button';
      remove.addEventListener('click',()=>{
        const neighbor=section.nextElementSibling ?? section.previousElementSibling;
        section.remove();
        identifyPrimary();
        (neighbor?.querySelector('[data-contact-field]') ?? add).focus();
      });
      actions.append(remove);
    }
    section.append(actions);
    if (contact.original) {
      const details = node('details');
      details.append(node('summary',null,'Запись из исходных данных'),node('p',null,contact.original));
      section.append(details);
    }
    return section;
  }
  async function request(query='',body=null) {
    const path='/api/workspace/catalogs'+query;
    const options={credentials:'same-origin'};
    if (body) Object.assign(options,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});
    const response=await fetch(window.DltkPaths?.path(path)??path,options);
    const result=await response.json();
    if (!response.ok || result.error) throw new Error(result.error?.message||'Не удалось открыть контакты точки.');
    return result;
  }
  async function open(cell) {
    if (loading || dialog.open) return;
    entryId=Number(cell.dataset.row);
    if (entryId<=0) { notice('Сначала заполните клиента и адрес.','info'); return; }
    opener=cell;
    loading=true;
    opener.setAttribute('aria-busy','true');
    try {
      const data=await request('?id='+catalogId+'&unloadContacts='+entryId);
      revision=data.revision;
      editable=Boolean(save && data.active!==false);
      if (save) save.hidden=!editable;
      if (add) add.hidden=!editable;
      close.textContent=editable ? 'Отмена' : 'Закрыть';
      dialog.querySelector('h2').textContent='Контакты точки · '+data.point;
      list.replaceChildren(...data.contacts.map(row));
      if (!data.contacts.length && !editable) list.append(node('p',null,'Контакты не указаны.'));
      dialog.showModal();
      (editable ? list.querySelector('[data-contact-field]') ?? add : close).focus();
    } catch (error) { notice(error.message); }
    finally { loading=false;opener.removeAttribute('aria-busy'); }
  }
  window.VitrineUnloadContacts=Object.freeze({open});
  add?.addEventListener('click',()=>{
    if (!editable || saving) return;
    const section=row({});
    list.append(section);
    identifyPrimary();
    section.querySelector('[data-contact-field]').focus();
  });
  close.addEventListener('click',()=>dialog.close());
  dialog.addEventListener('cancel',event=>{ if (saving) event.preventDefault(); });
  dialog.addEventListener('close',()=>{
    const cell=window.VitrineRows?.resolveCell(opener)??opener;
    if (cell?.isConnected) cell.focus({preventScroll:true});
  });
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (!editable || saving) return;
    const restoreFocus=document.activeElement;
    const contacts=Array.from(list.querySelectorAll('fieldset'),section=>{
      const values=Object.fromEntries(Array.from(section.querySelectorAll('[data-contact-field]'),input=>[input.dataset.contactField,input.value]));
      return {id:Number(section.dataset.contactId)||null,primary:section.querySelector('input[type="radio"]').checked,...values};
    });
    saving=save.disabled=close.disabled=add.disabled=list.inert=true;
    try {
      const result=await request('',{action:'save_unload_contacts',catalogId,entryId,revision,contacts});
      for (const cell of document.querySelectorAll('td[data-row="'+entryId+'"]')) {
        cell.dataset.revision=String(result.revision);
        if (cell.dataset.kind!=='unload-contacts') continue;
        cell.textContent=result.summary;
        cell.dataset.original=result.summary;
        cell.classList.remove('just-saved');
        void cell.offsetWidth;
        cell.classList.add('just-saved');
      }
      dialog.close();
      notice('Контакты сохранены.','success');
    } catch (error) { notice(error.message); }
    finally {
      saving=save.disabled=close.disabled=add.disabled=list.inert=false;
      if (dialog.open) restoreFocus?.focus();
    }
  });
})();
