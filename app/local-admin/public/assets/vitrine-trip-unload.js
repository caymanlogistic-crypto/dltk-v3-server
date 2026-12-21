'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const contactDialog=document.getElementById('trip-unload-contacts-dialog');
  const contactList=contactDialog?.querySelector('[data-trip-unload-contact-list]');
  let contactOrigin;
  const on=scope?.on ?? ((target,...event) => target.addEventListener(...event));
  if (contactDialog) on(contactDialog,'close',() => {
    contactList.textContent='';
    const cell=window.VitrineRows?.resolveCell(contactOrigin) ?? contactOrigin;
    contactOrigin=null;
    if (cell?.isConnected) cell.focus({preventScroll:true});
  });
  function openContacts(cell) {
    if (!contactDialog || contactDialog.open || !cell.dataset.unloadValue) return;
    contactOrigin=cell;
    contactList.textContent=cell.dataset.unloadValue;
    contactDialog.showModal();
  }
  function element(tag,className='',text='') {
    const node=document.createElement(tag);
    if (className) node.className=className;
    if (text) node.textContent=text;
    return node;
  }
  const addressLabel=address=>address.replace(/\s+/g,' ').trim();
  function stored(cell) {
    return JSON.parse(cell.dataset.unloadPoints || '[]');
  }
  function initialAddress(cell,choices) {
    return stored(cell)[0]?.address ?? (choices.includes(cell.textContent) ? cell.textContent : '');
  }
  function refreshEdoAddress(cell) {
    const address=cell.parentElement.querySelector('[data-column="EUA"]');
    const row=Number(cell.dataset.row);
    if (!address || !row) return;
    address.textContent='';
    window.VitrineRows?.refreshManifest({rowIds:[row],keepViewport:true,keepVisible:true}).catch(()=>{});
  }
  function update(cell,result) {
    if (cell.dataset.column!=='K' || (!Object.hasOwn(result,'tripUnload') && result.value!=='')) return;
    refreshEdoAddress(cell);
    const route=result.tripUnload;
    cell.toggleAttribute('data-unload-redirected',Boolean(route?.redirected));
    if (route?.pointId) cell.dataset.unloadPrimaryPoint=String(route.pointId);
    else delete cell.dataset.unloadPrimaryPoint;
    if (route) {
      cell.dataset.unloadPoints=JSON.stringify(route.details);
      cell.dataset.unloadValue=route.value;
    } else {
      delete cell.dataset.unloadPoints;
      delete cell.dataset.unloadValue;
    }
  }
  function attach(panel,firstControl,cell,options,initialAddress,reposition) {
    const saved=stored(cell);
    const list=element('div','vitrine-unload-list');
    const add=element('button','btn btn-secondary vitrine-unload-add','Добавить точку');
    add.type='button';
    const rows=[];
    function renumber() {
      rows.forEach((row,index)=>{
        const title='Точка '+(index+1);
        row.heading.textContent=title;
        row.control.field.setAttribute('aria-label',title);
        row.remove.setAttribute('aria-label','Удалить точку '+(index+1));
      });
      add.disabled=rows.length>=50;
    }
    function remove(row) {
      const index=rows.indexOf(row);
      if (index===0) {
        const second=rows[1];
        row.control.field.value=second?.control.field.value ?? '';
        row.check.checked=second?.check.checked ?? false;
        if (second) { second.group.remove(); rows.splice(1,1); }
      } else {
        row.group.remove();
        rows.splice(index,1);
      }
      renumber();
      rows[Math.max(0,index-1)].control.field.focus();
      reposition();
    }
    function append(item,control) {
      const group=element('div','vitrine-editor-field-group');
      if (!control) {
        control=window.VitrineSelect.create(options(),item.address,{searchable:true,floating:true,showLabels:true});
        control.field.classList.add('vitrine-editor-field');
      }
      const heading=element('span','field-label');
      const actions=element('div','vitrine-unload-options');
      const label=element('label','checkbox-item');
      const check=element('input');
      check.type='checkbox';
      check.checked=item.redirected;
      const mark=element('span','checkbox-mark');
      mark.setAttribute('aria-hidden','true');
      label.append(check,mark,element('span','checkbox-label','Переадр'));
      const removeButton=element('button','btn btn-secondary','Удалить');
      removeButton.type='button';
      const row={group,heading,control,check,remove:removeButton};
      removeButton.addEventListener('click',()=>remove(row));
      actions.append(label,removeButton);
      group.append(heading,control.element,actions);
      list.append(group);
      rows.push(row);
      renumber();
      return row;
    }
    if (!saved.length && !initialAddress && cell.textContent) {
      panel.append(element('p','vitrine-editor-note vitrine-dropoff-profile',cell.textContent));
    }
    append(saved[0]??{address:initialAddress,redirected:false},firstControl);
    saved.slice(1).forEach(item=>append(item));
    add.addEventListener('click',()=>{
      const next=append({address:'',redirected:false});
      next.control.field.focus();
      reposition();
    });
    panel.append(list,add);

    const draft=()=>rows.map(({control,check})=>({address:control.field.value,redirected:check.checked}));
    const original=JSON.stringify((saved.length ? saved : [{address:initialAddress,redirected:false}])
      .map(item=>({...item,address:addressLabel(item.address)})));
    return {
      dirty:()=>JSON.stringify(draft())!==original,
      values:()=>{
        const selection=rows.map(({control,check})=>({address:control.resolveValue(),redirected:check.checked}));
        if (selection.length===1 && selection[0].address==='' && !selection[0].redirected) return [];
        const invalid=selection.findIndex(point=>!point.address);
        if (invalid===-1) return selection;
        rows[invalid].control.field.focus();
        return null;
      },
      isAddress:node=>rows.some(row=>row.control.field===node),
      disable:disabled=>{
        add.disabled=disabled || rows.length>=50;
        rows.forEach(({control,check,remove})=>{control.field.disabled=check.disabled=remove.disabled=disabled;});
      },
      refresh:()=>rows.forEach(({control})=>control.replaceOptions(options(),control.resolveValue())),
    };
  }
  const orderedPartySelector='[data-trip-observers],[data-trip-consignees]';
  const savedParties=cell=>JSON.parse(cell.dataset.tripConsignees ?? cell.dataset.tripObservers ?? '[]');

  function attachParties(panel,firstControl,cell,options,reposition) {
    const saved=savedParties(cell);
    const consignee=cell.dataset.column==='AE';
    const name=consignee ? 'Грузополучатель' : 'Наблюдатель';
    const objectName=consignee ? 'грузополучателя' : 'наблюдателя';
    const original=JSON.stringify(saved.length ? saved : ['']);
    const list=element('div','vitrine-unload-list vitrine-observer-list');
    const add=element('button','btn btn-secondary vitrine-unload-add','Добавить '+objectName);
    add.type='button';
    const rows=[];
    function renumber(disabled=false) {
      rows.forEach((row,index)=>{
        const title=name+' '+(index+1);
        row.heading.textContent=title;
        row.control.field.setAttribute('aria-label',title);
        row.up.setAttribute('aria-label',title+' вверх');
        row.down.setAttribute('aria-label',title+' вниз');
        row.remove.setAttribute('aria-label','Удалить '+objectName+' '+(index+1));
        row.control.field.disabled=row.remove.disabled=disabled;
        row.up.disabled=disabled || index===0;
        row.down.disabled=disabled || index===rows.length-1;
      });
      add.disabled=disabled || rows.length>=50;
    }
    function swap(row,offset) {
      const next=rows[rows.indexOf(row)+offset];
      if (!next) return;
      const field=row.control.field;
      const nextField=next.control.field;
      [field.value,nextField.value]=[nextField.value,field.value];
      nextField.focus();
    }
    function remove(row) {
      const index=rows.indexOf(row);
      const removed=index===0 ? rows[1] : row;
      if (index===0) row.control.field.value=removed?.control.field.value ?? '';
      if (removed) {
        removed.group.remove();
        rows.splice(Math.max(1,index),1);
      }
      renumber();
      rows[Math.max(0,index-1)].control.field.focus();
      reposition();
    }
    function append(value,control) {
      const group=element('div','vitrine-editor-field-group');
      if (!control) {
        control=window.VitrineSelect.create(options(),value,{searchable:true,floating:true,showLabels:true});
        control.field.classList.add('vitrine-editor-field');
      }
      const heading=element('span','field-label');
      const actions=element('div','vitrine-unload-options');
      const up=element('button','btn btn-secondary','↑');
      const down=element('button','btn btn-secondary','↓');
      const removeButton=element('button','btn btn-secondary','Удалить');
      const row={group,heading,control,up,down,remove:removeButton};
      for (const button of [up,down,removeButton]) button.type='button';
      up.addEventListener('click',()=>swap(row,-1));
      down.addEventListener('click',()=>swap(row,1));
      removeButton.addEventListener('click',()=>remove(row));
      actions.append(up,down,removeButton);
      group.append(heading,control.element,actions);
      list.append(group);
      rows.push(row);
      return row;
    }
    if (!saved.length && cell.textContent) {
      panel.append(element('p','vitrine-editor-note vitrine-dropoff-profile',cell.textContent));
    }
    append('',firstControl);
    for (const value of saved.slice(1)) append(value);
    renumber();
    add.addEventListener('click',()=>{
      const next=append('');
      renumber();
      next.control.field.focus();
      reposition();
    });
    panel.append(list,add);
    return {
      dirty:()=>JSON.stringify(rows.map(row=>row.control.field.value))!==original,
      values:()=>{
        const selection=rows.map(({control})=>control.resolveValue());
        if (selection.length===1 && selection[0]==='') return [];
        const invalid=selection.findIndex((value,index)=>!value || selection.indexOf(value)!==index);
        if (invalid===-1) return selection;
        rows[invalid].control.field.focus();
        return null;
      },
      hasField:node=>rows.some(row=>row.control.field===node),
      disable:renumber,
      refresh:()=>rows.forEach(({control})=>control.replaceOptions(options(),control.resolveValue())),
    };
  }
  window.VitrineTripUnload=Object.freeze({attach,update,initialAddress,addressLabel,openContacts,orderedPartySelector,savedParties,attachParties});
}, ['VitrineTripUnload']);
