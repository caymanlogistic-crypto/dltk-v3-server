'use strict';
(() => {
  const form=document.querySelector('[data-registry-filters]');
  if (!form) return;
  const body=document.querySelector('[data-registry-rows]');
  const table=body.closest('table');
  const all=table.querySelector('[data-registry-all]');
  const count=form.querySelector('[data-registry-count]');
  const exportButton=form.querySelector('button[type="button"]');
  const {carrier,start,end}=form.elements;
  const url=new URL(location.href);
  const filters=[carrier,start,end];
  for (const input of filters) {
    const value=url.searchParams.get(input.name);
    if (value!==null) input.value=value;
  }
  const options=[...carrier.options].map(option=>({value:option.value,label:option.textContent}));
  const picker=window.VitrineSelect.create(options,carrier.value,{
    searchable:true,showLabels:true,floating:true,onSelect:value=>{
      carrier.value=value;
      refresh();
    }
  });
  picker.field.setAttribute('aria-label','Перевозчик');
  carrier.hidden=true;
  carrier.after(picker.element);
  const restoreCarrier=()=>{ picker.field.value=carrier.selectedOptions[0]?.textContent??''; };
  picker.field.addEventListener('blur',restoreCarrier);
  picker.field.addEventListener('keydown',event=>{ if (event.key==='Escape') restoreCarrier(); });
  const selected=new Set();
  let trips=[],loading=false,controller,loaded=new Set(),currentFilter='';
  const headers=()=>[...table.querySelectorAll('thead th[data-column]:not([hidden])')];
  const notify=message=>window.PlanexNotifications.show({tone:'danger',message});
  function sync() {
    all.disabled=loading || !trips.length;
    all.checked=!all.disabled && trips.length===selected.size;
    all.indeterminate=!all.disabled && selected.size>0 && !all.checked;
    exportButton.disabled=loading || !selected.size || !trips.length;
    count.textContent=loading ? 'Загрузка…' : 'Выбрано '+(trips.length ? selected.size : 0)+' из '+trips.length;
  }
  function message(text,retry=false) {
    const cell=document.createElement('td');
    cell.colSpan=headers().length+1;
    cell.textContent=text;
    if (retry) {
      const button=document.createElement('button');
      button.type='button';
      button.className='btn btn-secondary';
      button.textContent='Повторить';
      button.addEventListener('click',()=>refresh());
      cell.append(' ',button);
    }
    const row=document.createElement('tr');
    row.append(cell);
    body.replaceChildren(row);
  }
  function render() {
    if (!trips.length) return message('Нет рейсов за выбранный период.');
    const columns=headers().map(header=>header.dataset);
    const rows=trips.map((trip,index)=>{
      const row=document.createElement('tr');
      row.dataset.vitrineRow='';
      const number=document.createElement('th');
      number.scope='row';
      number.className='vitrine-row-number';
      const label=document.createElement('label');
      label.className='vitrine-billing-row-number';
      const check=document.createElement('input');
      check.className='ui-checkbox';
      check.type='checkbox';
      check.value=trip.id;
      check.checked=selected.has(trip.id);
      check.setAttribute('aria-label','Выбрать рейс '+trip.row);
      const text=document.createElement('span');
      text.textContent=trip.row;
      label.append(check,text);
      number.append(label);
      row.append(number);
      for (const {column,field} of columns) {
        const cell=row.insertCell();
        cell.dataset.column=column;
        if (['Y','W','J','DM'].includes(field)) cell.className='registry-ui-number';
        const value=trip.values[field];
        cell.textContent=field==='number' ? index+1 : value==null || value==='' ? '—' : value;
      }
      return row;
    });
    window.VitrineDisplay.prepareRows(rows);
    body.replaceChildren(...rows);
  }
  function params() {
    return new URLSearchParams(filters.map(input=>[input.name,input.value]));
  }
  function remember(query) {
    const page=new URL(location.href);
    for (const [name,value] of query) page.searchParams.set(name,value);
    history.replaceState(history.state,'',page);
    for (const link of document.querySelectorAll('[data-grid-layout-switch]')) {
      const target=new URL(link.href);
      for (const [name,value] of query) target.searchParams.set(name,value);
      link.href=target.href;
    }
  }
  async function refresh() {
    controller?.abort();
    controller=null;
    const query=params();
    const changed=currentFilter!==query.toString();
    loaded.clear();
    trips=[];
    const invalid=!start.value ? start : !end.value || start.value>end.value ? end :
      carrier.selectedIndex<0 ? picker.field : null;
    if (invalid) {
      loading=false;
      sync();
      const reason=invalid===picker.field ? 'Выберите перевозчика из списка.' :
        !start.value || !end.value ? 'Укажите обе даты периода.' : 'Дата окончания раньше начала периода.';
      message(reason);
      notify(reason);
      if (document.activeElement!==start && document.activeElement!==end) invalid.focus();
      return;
    }
    if (changed) selected.clear();
    currentFilter=query.toString();
    remember(query);
    const request=new AbortController();
    controller=request;
    const columns=headers().map(header=>header.dataset.column);
    query.set('columns',columns.join(','));
    loading=true;
    sync();
    message('Загружаем рейсы…');
    try {
      const response=await fetch(form.dataset.endpoint+'?'+query,{cache:'no-store',signal:request.signal});
      const result=await response.json().catch(()=>null);
      if (request!==controller) return;
      if (!response.ok || !Array.isArray(result?.rows)) throw new Error(result?.error?.message || 'Не удалось загрузить рейсы.');
      trips=result.rows;
      loaded=new Set(columns);
      const ids=new Set(trips.map(trip=>trip.id));
      for (const id of selected) if (!ids.has(id)) selected.delete(id);
      render();
      if (changed) body.closest('.table-scroll').scrollTop=0;
    } catch (error) {
      if (request!==controller) return;
      trips=[];
      message('Не удалось загрузить рейсы.',true);
      notify(error.message);
    } finally {
      if (request===controller) {
        loading=false;
        sync();
      }
    }
  }
  all.addEventListener('change',()=>{
    selected.clear();
    if (all.checked) for (const trip of trips) selected.add(trip.id);
    for (const check of body.querySelectorAll('input')) check.checked=all.checked;
    sync();
  });
  body.addEventListener('change',event=>{
    if (!event.target.matches('input[type="checkbox"]')) return;
    const id=Number(event.target.value);
    if (event.target.checked) selected.add(id);
    else selected.delete(id);
    sync();
  });
  for (const date of [start,end]) {
    date.addEventListener('input',()=>{ exportButton.disabled=true; });
    date.addEventListener('change',()=>refresh());
  }
  form.addEventListener('submit',event=>{ event.preventDefault(); refresh(); });
  window.addEventListener('vitrine-columns-updated',()=>{
    if (headers().some(header=>!loaded.has(header.dataset.column))) refresh();
  });
  exportButton.addEventListener('click',()=>{
    if (loading || !selected.size || currentFilter!==params().toString()) return;
    const columns=headers().map(header=>({
      field:header.dataset.field,label:header.querySelector('.vitrine-column-label').textContent
    }));
    const period=[start,end].map(input=>input.value.split('-').reverse().join('.')).join(' – ');
    const title='Реестр рейсов · '+carrier.selectedOptions[0].textContent+' · '+period;
    try {
      window.VitrineTableExport.downloadTripRegistry(columns,trips.filter(trip=>selected.has(trip.id)),title,title);
    } catch {
      notify('Не удалось создать файл Excel. Повторите выгрузку.');
    }
  });
  refresh();
})();
