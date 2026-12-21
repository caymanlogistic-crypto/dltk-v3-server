'use strict';
(() => {
  const dialog=document.getElementById('client-unload-dialog');
  if (!dialog) return;
  const list=dialog.querySelector('[data-client-unload-list]');
  const rows=dialog.querySelector('[data-client-unload-rows]');
  const add=dialog.querySelector('[data-client-unload-add]');
  const close=dialog.querySelector('[data-client-unload-close]');
  const pointForm=dialog.querySelector('[data-client-unload-form]');
  const address=pointForm.elements.address;
  const contact=pointForm.elements.contact;
  const deleteForm=dialog.querySelector('[data-client-unload-delete]');
  const confirmLabel=deleteForm.querySelector('[data-client-unload-confirm]');
  const deleteReason=deleteForm.elements.reason;
  const menu=dialog.querySelector('[data-client-unload-menu]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  let opener, clientId, data, selectedPoint, returnFocus, menuTrigger, menuPoint, menuReturnFocus;
  let busy=false, restoreFocus=true;

  const notice=(message,tone='danger')=>window.PlanexNotifications.show({message,tone});
  function node(tag,text,cls) {
    const element=document.createElement(tag);
    if (text) element.textContent=text;
    if (cls) element.className=cls;
    return element;
  }
  function action(text,run,cls='vitrine-client-relations-cell') {
    const button=node('button',text,cls);
    button.type='button';
    const activate=event=>run(button,event);
    if (cls==='vitrine-client-relations-cell') window.VitrineClientRelationsKeyboard.bindCellActivation(button,activate);
    else button.addEventListener('click',activate);
    return button;
  }
  async function request(body=null,targetClientId=clientId) {
    const query=body ? '' : '?clientUnloadPoints='+targetClientId;
    const path='/api/workspace/catalogs'+query;
    const options={credentials:'same-origin'};
    if (body) Object.assign(options,{method:'POST',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify({clientId:targetClientId,...body})});
    const response=await fetch(window.DltkPaths?.path(path)??path,options);
    const result=await response.json();
    if (!response.ok || result.error) throw new Error(result.error?.message||'Не удалось обновить точки выгрузки.');
    return result;
  }
  function showOnly(section) {
    for (const part of [list,pointForm,deleteForm]) part.hidden=part!==section;
    position();
  }
  function position() {
    if (dialog.open && opener?.isConnected) window.VitrineGrid.positionPanel(dialog,opener);
  }
  function closeMenu(focus=false) {
    if (!menuTrigger) return;
    menuTrigger.setAttribute('aria-expanded','false');
    if (focus) (menuReturnFocus?.isConnected ? menuReturnFocus : menuTrigger).focus({preventScroll:true});
    menu.hidden=true;
    menuTrigger=null;
  }
  function rowMenu(point,button,event) {
    if (busy) return;
    if (menuTrigger===button) { closeMenu(true);return; }
    closeMenu();
    menuTrigger=button;
    menuReturnFocus=dialog.contains(document.activeElement) ? document.activeElement : button;
    menuPoint=point;
    button.setAttribute('aria-expanded','true');
    menu.hidden=false;
    const bounds=button.getBoundingClientRect();
    const byPointer=event.detail>0;
    const x=byPointer ? event.clientX : bounds.left;
    const y=byPointer ? event.clientY : bounds.bottom;
    menu.style.setProperty('--vitrine-menu-left',Math.max(8,Math.min(x,innerWidth-menu.offsetWidth-8))+'px');
    menu.style.setProperty('--vitrine-menu-top',Math.max(8,Math.min(y,innerHeight-menu.offsetHeight-8))+'px');
    menu.querySelector('button').focus({preventScroll:true});
  }
  async function editAddress(point,button) {
    if (busy) return;
    const pointClientId=clientId;
    const parentCell=opener;
    const sameList=()=>dialog.open && clientId===pointClientId && opener===parentCell;
    returnFocus=button;
    busy=true;
    try {
      await window.VitrineDirectoryAddress.open({entryId:point.id,clientId:pointClientId,fromClient:true,opener:button,
        onSaved:async id=>{
          if (!sameList()) return;
          busy=true;
          try {
            const updated=await request(null,pointClientId);
            if (!sameList()) return;
            data=updated;
            render();
            focusList(id);
          } finally { busy=false; }
        }});
    } finally { busy=false; }
  }
  function openPointForm(point,button) {
    if (busy) return;
    selectedPoint=point;
    returnFocus=button;
    address.value='';
    address.required=!point;
    pointForm.querySelector('[data-client-unload-new-address]').hidden=Boolean(point);
    contact.value=point?.contact??'';
    contact.required=!point || Boolean(point.contact);
    showOnly(pointForm);
    (point ? contact : address).focus({preventScroll:true});
  }
  function askDelete(point,button) {
    selectedPoint=point;
    returnFocus=button;
    confirmLabel.textContent='Удалить точку «'+point.address+'»?';
    deleteReason.value='';
    showOnly(deleteForm);
    deleteForm.querySelector('[data-client-unload-cancel]').focus();
  }
  function focusList(savedId) {
    if (savedId && keyboard.focusRow(savedId,returnFocus?.closest('td')?.cellIndex??1)) return;
    if (returnFocus?.isConnected) { returnFocus.focus({preventScroll:true});return; }
    keyboard.focusFirst(add.hidden ? close : add);
  }
  function render() {
    dialog.querySelector('h2').textContent='Точки выгрузки: '+data.name;
    add.hidden=!data.canEdit;
    rows.replaceChildren();
    for (const point of data.points) {
      const row=node('tr');
      row.dataset.relationId=String(point.id);
      const actions=node('td');
      if (data.canDelete) {
        const more=action('⋯',(button,event)=>rowMenu(point,button,event),'vitrine-row-menu-trigger');
        more.setAttribute('aria-label','Действия со строкой');
        more.setAttribute('aria-haspopup','menu');
        more.setAttribute('aria-expanded','false');
        actions.append(more);
      }
      const location=node('td');
      const addressCell=data.canEdit ? action(point.address,button=>editAddress(point,button))
        : node('span',point.address,'vitrine-client-relations-cell');
      location.append(addressCell);
      const contactCell=node('td');
      const contacts=data.canEdit ? action(point.contact||'—',button=>openPointForm(point,button))
        : node('span',point.contact||'—','vitrine-client-relations-cell');
      contactCell.append(contacts);
      row.append(actions,location,contactCell);
      rows.append(row);
    }
    if (!data.points.length) {
      const row=node('tr');
      const empty=node('td','У клиента пока нет точек выгрузки.','vitrine-client-relations-empty');
      empty.colSpan=3;
      row.append(empty);
      rows.append(row);
    }
    const cell=window.VitrineRows?.resolveCell(opener)??opener;
    cell.textContent=data.summary;
    cell.dataset.original=data.summary;
  }
  async function open(cell) {
    if (busy || dialog.open) return;
    clientId=Number(cell.dataset.row);
    if (clientId<=0) { notice('Сначала сохраните клиента.','info'); return; }
    opener=cell;
    busy=true;
    cell.setAttribute('aria-busy','true');
    try {
      data=await request();
      restoreFocus=true;
      returnFocus=null;
      render();
      showOnly(list);
      dialog.show();
      position();
      focusList();
    } catch (error) { notice(error.message); }
    finally { busy=false;cell.removeAttribute('aria-busy'); }
  }
  async function submit(form,payload,message) {
    if (busy) return;
    const controls=[...form.querySelectorAll('button, textarea, input')].filter(control=>!control.disabled);
    const previousFocus=document.activeElement;
    busy=true;
    controls.forEach(control=>control.disabled=true);
    try {
      data=await request(payload);
      if (form===deleteForm) {
        showOnly(list);
        await window.VitrineRows.animateRowRemoval(rows.querySelector('tr[data-relation-id="'+payload.entryId+'"]'));
        dialog.close();
      } else {
        render();
        const savedId=selectedPoint?.id??data.points.find(point=>point.address===payload.address.trim())?.id;
        showOnly(list);
        focusList(savedId);
      }
      notice(message,'success');
    } catch (error) {
      controls.forEach(control=>control.disabled=false);
      previousFocus.focus({preventScroll:true});
      notice(error.message,'info');
    }
    finally { busy=false;controls.forEach(control=>control.disabled=false); }
  }
  pointForm.addEventListener('submit',event=>{
    event.preventDefault();
    const fields=selectedPoint ? {entryId:selectedPoint.id,revision:selectedPoint.revision} : {address:address.value};
    submit(pointForm,{action:'save_client_unload_point',contact:contact.value,...fields},
      selectedPoint ? 'Контакты сохранены.' : 'Точка добавлена.');
  });
  deleteForm.addEventListener('submit',event=>{
    event.preventDefault();
    submit(deleteForm,{action:'delete_client_unload_point',entryId:selectedPoint.id,revision:selectedPoint.revision,reason:deleteReason.value},
      'Точка удалена.');
  });
  add.addEventListener('click',()=>openPointForm(null,add));
  close.addEventListener('click',()=>{if (!busy) dialog.close();});
  menu.querySelector('[data-client-unload-remove]').addEventListener('click',()=>{
    const button=menuReturnFocus??menuTrigger;
    closeMenu();
    askDelete(menuPoint,button);
  });
  for (const cancel of dialog.querySelectorAll('[data-client-unload-cancel]')) {
    cancel.addEventListener('click',()=>{showOnly(list);focusList();});
  }
  const keyboard=window.VitrineClientRelationsKeyboard.bind(dialog,{
    rows,menu,closeMenu,isBusy:()=>busy,onEscape:()=>{
      if (list.hidden) { showOnly(list);focusList(); }
      else dialog.close();
    },
  });
  dialog.addEventListener('keydown',event=>{
    if (event.key==='Enter' && event.target===address && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      pointForm.requestSubmit();
    }
  });
  dialog.addEventListener('close',()=>{
    closeMenu();
    const cell=window.VitrineRows?.resolveCell(opener)??opener;
    if (restoreFocus && cell?.isConnected) cell.focus({preventScroll:true});
  });
  document.addEventListener('click',event=>{
    if (window.VitrineDirectoryAddress?.isOpen()) return;
    if (!dialog.open || dialog.contains(event.target)) {
      if (menuTrigger && !menu.contains(event.target) && !menuTrigger.contains(event.target)) closeMenu();
      return;
    }
    const hasDraft=(!pointForm.hidden && (address.value!=='' || contact.value!==(selectedPoint?.contact??''))) ||
      (!deleteForm.hidden && Boolean(deleteReason.value.trim()));
    if (hasDraft || busy) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (hasDraft) notice('Сначала сохраните изменения или нажмите «Отмена».','info');
      return;
    }
    restoreFocus=false;
    dialog.close();
  },true);
  dialog.querySelector('[data-client-unload-scroll]').addEventListener('scroll',()=>closeMenu());
  document.querySelector('.vitrine-table-scroll')?.addEventListener('scroll',()=>{closeMenu();position();});
  window.addEventListener('resize',()=>{closeMenu();position();});
  window.VitrineClientUnloadPoints=Object.freeze({open});
})();
