'use strict';
(() => {
  const table=document.querySelector('.vitrine-table');
  const reset=document.querySelector('[data-vitrine-column-filter-reset]');
  if (!table || !reset) return;
  const triggers=[...table.querySelectorAll('[data-column-filter-trigger]')];
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const endpoint=column=>window.VitrineGridScope.url('/api/workspace/column-filters',{rowFilters:true,column});
  const report=message=>window.PlanexNotifications.show({tone:'danger',message});
  const clean=value=>value.trim().replace(/\s+/gu,' ');
  const searchKey=value=>clean(value).toLocaleLowerCase('ru').replace(/ё/g,'е');
  let filters=JSON.parse(document.getElementById('vitrine-column-filters').content);
  let editor=null,saving=false;

  function sync(next) {
    filters=next;
    reset.hidden=!Object.keys(filters).length;
    for (const trigger of triggers) {
      const header=trigger.closest('th');
      const active=Object.hasOwn(filters,header.dataset.column);
      trigger.setAttribute('aria-pressed',String(active));
      header.querySelector('[data-column-filter-mark]').hidden=!active;
    }
  }

  function close(restoreFocus=false) {
    if (!editor || saving) return;
    const {panel,trigger,request}=editor;
    editor=null;
    request.abort();
    panel.remove();
    trigger.setAttribute('aria-expanded','false');
    trigger.removeAttribute('aria-controls');
    if (restoreFocus && !trigger.closest('th').hidden) trigger.focus({preventScroll:true});
  }

  async function save(change) {
    if (saving) return;
    saving=true;
    const current=editor;
    const active=document.activeElement;
    reset.disabled=true;
    current?.controls.forEach(control=>{control.disabled=true;});
    try {
      const response=await fetch(endpoint(),{
        method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify(change)
      });
      const result=await response.json();
      if (!response.ok || result.error) throw new Error(result.error?.message || 'Не удалось сохранить фильтр.');
      sync(result.columnFilters);
      await window.VitrineRows.refreshManifest({filtersChanged:true});
      saving=false;
      close(true);
      if (!current && reset.hidden) triggers.find(trigger=>!trigger.closest('th').hidden)?.focus({preventScroll:true});
    } catch (error) {
      report(error.message || 'Не удалось сохранить фильтр.');
      if (current) {
        current.controls.forEach(control=>{control.disabled=false;});
        (active instanceof HTMLElement && current.panel.contains(active) ? active : current.field).focus({preventScroll:true});
      }
    } finally {
      reset.disabled=false;
      saving=false;
    }
  }

  function position() {
    if (!editor) return;
    const {panel,trigger,select}=editor;
    const header=trigger.closest('th');
    const rect=header.getBoundingClientRect();
    const viewport=table.closest('.vitrine-table-scroll').getBoundingClientRect();
    if (header.hidden || rect.right<=viewport.left || rect.left>=viewport.right) return close();
    const width=panel.offsetWidth,height=panel.offsetHeight;
    const left=Math.max(viewport.left,Math.min(rect.left,innerWidth-width-10));
    const top=rect.bottom+3;
    panel.style.setProperty('--vitrine-editor-left',Math.max(10,left)+'px');
    panel.style.setProperty('--vitrine-editor-top',Math.max(10,Math.min(top,innerHeight-height-10))+'px');
    select.position?.();
  }

  async function open(trigger) {
    if (saving || window.VitrineGrid?.editing() || window.VitrineGrid?.rangeBusy()) return;
    if (editor?.trigger===trigger) { editor.field.focus(); return; }
    close();
    const column=trigger.closest('th').dataset.column;
    const initial=filters[column];
    const template=document.getElementById('vitrine-column-filter-form');
    const panel=template.content.firstElementChild.cloneNode(true);
    const inputLabel=trigger.getAttribute('aria-label');
    panel.setAttribute('aria-label',inputLabel);
    const request=new AbortController();
    const initialText=initial?.mode==='equals' && initial.value==='' ? 'Пусто' : (initial?.value??'');
    const select=window.VitrineSelect.create([],initialText,{
      searchable:true,showLabels:true,floating:true,floatingBoundary:panel,showEmpty:true,highlightOnOpen:false,
      onSelect:value=>save({column,filter:{mode:'equals',value:JSON.parse(value)}})
    });
    const {field}=select;
    field.maxLength=20000;
    field.placeholder='Введите текст';
    field.setAttribute('aria-label','Значение фильтра');
    const loading=panel.querySelector('[data-column-filter-loading]');
    const clear=panel.querySelector('[data-column-filter-clear]');
    clear.hidden=!initial;
    clear.addEventListener('click',()=>save({column,filter:null}));
    panel.querySelector('[data-column-filter-cancel]').addEventListener('click',()=>close(true));
    panel.addEventListener('submit',event=>{
      event.preventDefault();
      const value=clean(field.value);
      if (initial?.mode==='equals' && value===initialText && !changed) return close(true);
      if (value) save({column,filter:{mode:'contains',value}});
      else if (initial) save({column,filter:null});
    });
    panel.addEventListener('keydown',event=>{
      event.stopPropagation();
      if (event.key==='Escape') {event.preventDefault();close(true);}
    });
    panel.querySelector('[data-column-filter-select]').append(select.element);
    document.body.append(panel);
    trigger.setAttribute('aria-expanded','true');
    trigger.setAttribute('aria-controls',panel.id);
    editor={trigger,panel,field,controls:[field,...panel.querySelectorAll('button')],request,select};
    position();
    field.focus({preventScroll:true});
    field.select();

    let entries=[],changed=false,loaded=false;
    function showOptions() {
      const query=changed ? searchKey(field.value) : '';
      const matches=[];
      for (const option of entries) {
        if (option.search.includes(query)) matches.push(option);
        if (matches.length===80) break;
      }
      select.replaceOptions(matches);
      field.placeholder='Введите текст';
      if (loaded && field===document.activeElement) select.open();
    }
    field.addEventListener('input',()=>{changed=true;showOptions();});

    try {
      const response=await fetch(endpoint(column),{credentials:'same-origin',signal:request.signal});
      const result=await response.json();
      if (!response.ok || !Array.isArray(result.values)) throw new Error(result.error?.message || 'Не удалось загрузить список значений.');
      if (request.signal.aborted) return;
      loaded=true;
      entries=result.values.map(value=>{
        const label=value || 'Пусто';
        return {value:JSON.stringify(value),label,search:searchKey(label)};
      });
      showOptions();
    } catch (error) {
      if (!request.signal.aborted) report(error.message || 'Не удалось загрузить список значений.');
    } finally {
      loading.hidden=true;
      position();
    }
  }

  table.addEventListener('dblclick',event=>{
    const trigger=event.target.closest('[data-column-filter-trigger]');
    if (trigger) open(trigger);
  });
  table.addEventListener('keydown',event=>{
    const trigger=event.target.closest('[data-column-filter-trigger]');
    if (!trigger || !['Enter',' '].includes(event.key)) return;
    event.preventDefault();
    event.stopPropagation();
    open(trigger);
  });
  reset.addEventListener('click',()=>save({clearAll:true}));
  document.addEventListener('pointerdown',event=>{
    if (editor && !editor.panel.contains(event.target) && !editor.trigger.contains(event.target)) close();
  },true);
  document.addEventListener('scroll',position,true);
  window.addEventListener('resize',position);
  window.addEventListener('vitrine-columns-updated',position);
  window.VitrineColumnFilters=Object.freeze({sync});
})();
