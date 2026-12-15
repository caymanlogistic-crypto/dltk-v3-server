'use strict';
(() => {
  const dialog=document.getElementById('carrier-fleet-dialog');
  if (!dialog) return;
  const title=dialog.querySelector('h2');
  const list=dialog.querySelector('[data-carrier-fleet-list]');
  const search=list.querySelector('[data-carrier-fleet-search]');
  const rows=list.querySelector('tbody');
  const emptyRow=rows.querySelector('[data-carrier-fleet-empty]');
  const emptyMessage=emptyRow.querySelector('[role="status"]');
  const add=Array.from(list.querySelectorAll('[data-carrier-fleet-add]'));
  const close=list.querySelector('[data-carrier-fleet-close]');
  const form=dialog.querySelector('[data-carrier-fleet-form]');
  const removal=dialog.querySelector('[data-carrier-fleet-delete]');
  const menu=dialog.querySelector('[data-carrier-fleet-menu]');
  const plate=form.elements.plate;
  const brand=form.elements.brand;
  const labels={tractors:'Тягач',trailers:'Полуприцеп'};
  const plateLetters={'а':'a','в':'b','е':'e','і':'i','к':'k','м':'m','н':'h','о':'o','р':'p','с':'c','т':'t','у':'y','х':'x'};
  const catalogId=Number(dialog.dataset.catalogId);
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  let opener,card,selected,returnFocus,menuSelection,menuTrigger;
  let busy=false,restoreFocus=true;

  const notice=(message,tone='danger')=>window.PlanexNotifications.show({message,tone});
  function node(tag,text='',className='') {
    const element=document.createElement(tag);
    element.textContent=text;
    if (className) element.className=className;
    return element;
  }
  async function request(entryId,payload) {
    const endpoint='/api/workspace/catalogs';
    const path=payload ? endpoint : endpoint+'?'+new URLSearchParams({id:catalogId,carrierFleet:entryId});
    const options={credentials:'same-origin',cache:'no-store'};
    if (payload) Object.assign(options,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify({action:'save_carrier_fleet',catalogId,entryId,revision:card.revision,...payload})});
    const response=await fetch(window.DltkPaths?.path(path)??path,options);
    const result=await response.json();
    if (!response.ok || result.error) throw new Error(result.error?.message||'Не удалось открыть транспорт перевозчика.');
    return result;
  }
  function position() {
    if (dialog.open && opener?.isConnected) window.VitrineGrid.positionPanel(dialog,opener);
  }
  function showOnly(section) {
    for (const part of [list,form,removal]) part.hidden=part!==section;
    title.textContent=(section===form ? (selected.vehicle ? 'Изменить транспорт' : 'Добавить транспорт') : 'Транспорт перевозчика')+': '+card.name;
    position();
  }
  function closeMenu(focus=false) {
    if (!menuTrigger) return;
    menuTrigger.setAttribute('aria-expanded','false');
    if (focus) menuTrigger.focus({preventScroll:true});
    menu.hidden=true;
    menuTrigger=null;
  }
  function showMenu(entry,button,event) {
    if (menuTrigger===button) { closeMenu(true);return; }
    closeMenu();
    menuSelection=entry;
    menuTrigger=button;
    button.setAttribute('aria-expanded','true');
    menu.hidden=false;
    const bounds=button.getBoundingClientRect();
    const x=event.detail ? event.clientX : bounds.left;
    const y=event.detail ? event.clientY : bounds.bottom;
    menu.style.setProperty('--vitrine-menu-left',Math.max(8,Math.min(x,innerWidth-menu.offsetWidth-8))+'px');
    menu.style.setProperty('--vitrine-menu-top',Math.max(8,Math.min(y,innerHeight-menu.offsetHeight-8))+'px');
    menu.querySelector('button').focus({preventScroll:true});
  }
  function edit(entry,button,field=plate) {
    selected=entry;
    returnFocus=button;
    plate.value=entry.vehicle?.plate??'';
    brand.value=entry.vehicle?.brand??'';
    showOnly(form);
    field.focus({preventScroll:true});
  }
  const searchKey=value=>value.trim().toLowerCase().replaceAll('ё','е');
  const plateSearchKey=value=>value.replace(/[\s\p{Pd}]+/gu,'').replace(/[авеікмнорстух]/g,letter=>plateLetters[letter]);

  function filterRows() {
    const query=searchKey(search.value);
    const plateQuery=plateSearchKey(query);
    const fleetRows=rows.querySelectorAll('[data-relation-id]');
    let hasMatches=false;
    for (const row of fleetRows) {
      const plateText=searchKey(row.cells[1].textContent);
      const brandText=searchKey(row.cells[2].textContent);
      const typeText=searchKey(row.cells[3].textContent);
      const plateMatches=plateQuery!=='' && plateSearchKey(plateText).includes(plateQuery);
      row.hidden=!(plateMatches || brandText.includes(query) || typeText.includes(query));
      hasMatches ||= !row.hidden;
    }
    emptyRow.hidden=hasMatches;
    emptyMessage.textContent=hasMatches ? '' : fleetRows.length ? 'Техника не найдена.' : 'У перевозчика пока нет транспорта.';
  }

  function render() {
    rows.replaceChildren();
    for (const button of add) button.hidden=!card.canEdit;
    for (const [type,label] of Object.entries(labels)) {
      card[type].forEach((vehicle,index)=>{
        const row=rows.insertRow();
        row.dataset.relationId=type+'-'+index;
        const entry={type,index,vehicle};
        const actions=row.insertCell();
        if (card.canEdit) {
          const button=node('button','⋯','vitrine-row-menu-trigger');
          button.type='button';
          button.setAttribute('aria-label','Действия со строкой');
          button.setAttribute('aria-haspopup','menu');
          button.setAttribute('aria-expanded','false');
          button.addEventListener('click',event=>showMenu(entry,button,event));
          actions.append(button);
        }
        for (const field of [plate,brand]) {
          const control=node(card.canEdit ? 'button' : 'span',vehicle[field.name]||'—','vitrine-client-relations-cell');
          if (card.canEdit) {
            control.type='button';
            window.VitrineClientRelationsKeyboard.bindCellActivation(control,()=>edit(entry,control,field));
          }
          row.insertCell().append(control);
        }
        row.insertCell().append(node('span',label,'vitrine-client-relations-cell'));
      });
    }
    rows.append(emptyRow);
    filterRows();
    const cell=window.VitrineRows?.resolveCell(opener)??opener;
    cell.textContent=cell.dataset.original=card.summary;
  }
  function focusList() {
    if (returnFocus?.isConnected && returnFocus.getClientRects().length) returnFocus.focus({preventScroll:true});
    else keyboard.focusFirst(search.value.trim() ? search : card.canEdit ? add[0] : close);
  }
  async function open(cell) {
    if (busy || dialog.open) return;
    const entryId=Number(cell.dataset.row);
    if (entryId<=0) { notice('Сначала сохраните перевозчика.','info');return; }
    busy=true;
    opener=cell;
    cell.setAttribute('aria-busy','true');
    try {
      card=await request(entryId);
      if (!cell.isConnected) return;
      returnFocus=null;
      restoreFocus=true;
      search.value='';
      render();
      showOnly(list);
      dialog.show();
      position();
      focusList();
    } catch (error) { notice(error.message); }
    finally { busy=false;cell.removeAttribute('aria-busy'); }
  }
  async function submit(section,deleting=false) {
    if (busy || !card.canEdit) return;
    const {type,index,vehicle}=selected;
    const payload={tractors:[...card.tractors],trailers:[...card.trailers]};
    if (deleting) payload[type].splice(index,1);
    else payload[type].splice(index,vehicle ? 1 : 0,{plate:plate.value,brand:brand.value});
    const controls=Array.from(section.querySelectorAll('button,input'));
    const focused=document.activeElement;
    busy=true;
    for (const control of controls) control.disabled=true;
    try {
      card=await request(card.id,payload);
      render();
      showOnly(list);
      if (!keyboard.focusRow(type+'-'+index) && !keyboard.focusRow(type+'-'+(index-1))) focusList();
      notice(deleting ? 'Строка удалена.' : 'Транспорт сохранён.','success');
    } catch (error) {
      for (const control of controls) control.disabled=false;
      focused?.focus({preventScroll:true});
      notice(error.message);
    } finally { busy=false;for (const control of controls) control.disabled=false; }
  }

  for (const button of add) button.addEventListener('click',()=>{
    const type=button.dataset.carrierFleetAdd;
    edit({type,index:card[type].length},button);
  });
  search.addEventListener('input',()=>{
    closeMenu();
    filterRows();
    position();
  });
  close.addEventListener('click',()=>dialog.close());
  form.addEventListener('submit',event=>{event.preventDefault();submit(form);});
  removal.addEventListener('submit',event=>{event.preventDefault();submit(removal,true);});
  menu.querySelector('button').addEventListener('click',()=>{
    selected=menuSelection;
    returnFocus=menuTrigger;
    closeMenu();
    removal.querySelector('p').textContent='Удалить транспорт «'+selected.vehicle.plate+'»?';
    showOnly(removal);
    removal.querySelector('[data-carrier-fleet-cancel]').focus();
  });
  function cancel() { showOnly(list);focusList(); }
  for (const button of dialog.querySelectorAll('[data-carrier-fleet-cancel]')) button.addEventListener('click',cancel);
  const keyboard=window.VitrineClientRelationsKeyboard.bind(dialog,{rows,menu,closeMenu,isBusy:()=>busy,
    onEscape:()=>list.hidden ? cancel() : dialog.close()});
  dialog.addEventListener('close',()=>{
    closeMenu();
    const cell=window.VitrineRows?.resolveCell(opener)??opener;
    if (restoreFocus && cell?.isConnected) cell.focus({preventScroll:true});
  });
  document.addEventListener('click',event=>{
    if (!dialog.open) return;
    if (dialog.contains(event.target)) {
      if (menuTrigger && !menu.contains(event.target) && !menuTrigger.contains(event.target)) closeMenu();
      return;
    }
    const hasDraft=!form.hidden && (plate.value!==(selected.vehicle?.plate??'') || brand.value!==(selected.vehicle?.brand??''));
    if (busy || hasDraft) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (hasDraft) notice('Сначала сохраните изменения или нажмите «Отмена».','info');
      return;
    }
    restoreFocus=false;
    dialog.close();
  },true);
  list.querySelector('.vitrine-client-relations-scroll').addEventListener('scroll',()=>closeMenu());
  document.querySelector('.vitrine-table-scroll')?.addEventListener('scroll',()=>{closeMenu();position();});
  window.addEventListener('resize',()=>{closeMenu();position();});
  window.VitrineCarrierFleet=Object.freeze({open});
})();
