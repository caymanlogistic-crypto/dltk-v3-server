'use strict';
(() => {
  const table=document.querySelector('.vitrine-table');
  const reset=document.querySelector('[data-vitrine-column-filter-reset]');
  const bar=document.querySelector('[data-column-filter-bar]');
  if (!table || !reset || !bar) return;
  const viewport=table.closest('.vitrine-table-scroll');
  const triggers=[...table.querySelectorAll('[data-column-filter-trigger]')];
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const endpoint=column=>window.VitrineGridScope.url('/api/workspace/column-filters',{rowFilters:true,column});
  const report=message=>window.PlanexNotifications.show({tone:'danger',message});
  const clean=value=>value.trim().replace(/\s+/gu,' ');
  const searchKey=value=>clean(value).toLocaleLowerCase('ru').replace(/ё/g,'е');
  const conditionKey=({mode,value})=>JSON.stringify([mode,mode==='contains' ? searchKey(value) : value]);
  const conditionLabel=({mode,value})=>mode==='contains' ? 'Содержит «'+value+'»' : value || 'Пусто';
  const asConditions=filter=>Array.isArray(filter) ? filter : (filter ? [filter] : []);
  const groups=triggers.map(trigger=>{
    const column=trigger.closest('th').dataset.column;
    const label=clean(trigger.textContent)||column;
    const group=document.createElement('div');
    group.className='vitrine-active-column-filter-group';
    group.dataset.columnFilterChips=column;
    group.setAttribute('role','group');
    group.setAttribute('aria-label','Условия фильтра столбца '+column+' '+label);
    group.hidden=true;
    const title=document.createElement('span');
    title.className='filter-chips-label';
    title.textContent=label;
    bar.append(group);
    return {trigger,group,title,column};
  });
  let filters=JSON.parse(document.getElementById('vitrine-column-filters').content);
  let editor=null,saving=false;

  function conditionChip(condition,removeCondition,compact=false) {
    const label=conditionLabel(condition);
    const chip=document.createElement('span');
    chip.className=compact ? 'filter-chip vitrine-select' : 'filter-chip';
    const text=document.createElement('span');
    const characters=compact ? null : Array.from(label);
    text.className=compact ? 'cs-value' : '';
    text.textContent=characters?.length>30 ? characters.slice(0,29).join('')+'…' : label;
    const remove=document.createElement('button');
    remove.type='button';
    remove.className='chip-remove';
    remove.setAttribute('aria-label','Убрать условие «'+label+'»');
    if (compact) {
      const symbol=document.createElement('span');
      symbol.className='chip-remove';
      symbol.textContent='×';
      symbol.setAttribute('aria-hidden','true');
      remove.append(symbol);
      remove.disabled=saving;
      remove.addEventListener('keydown',event=>event.stopPropagation());
    } else remove.textContent='×';
    remove.addEventListener('click',removeCondition);
    if (compact) chip.append(remove,text);
    else chip.append(text,remove);
    return chip;
  }

  function focusCondition(group,trigger,index) {
    const buttons=group.querySelectorAll('button');
    const button=buttons[Math.min(index,buttons.length-1)];
    if (button) {
      button.focus({preventScroll:true});
      const {left,right}=bar.getBoundingClientRect();
      const chip=button.closest('.filter-chip').getBoundingClientRect();
      if (chip.left<left) bar.scrollLeft+=chip.left-left;
      else if (chip.right>right) bar.scrollLeft+=chip.right-right;
      return;
    }
    const target=visibleTrigger(trigger) ? trigger : (reset.hidden ? viewport : reset);
    target.focus({preventScroll:true});
  }

  function visibleTrigger(trigger) {
    if (trigger.closest('th').hidden) return false;
    const label=trigger.getBoundingClientRect(), grid=viewport.getBoundingClientRect();
    const left=Math.max(0,label.left,grid.left), right=Math.min(innerWidth,label.right,grid.right);
    const top=Math.max(0,label.top,grid.top), bottom=Math.min(innerHeight,label.bottom,grid.bottom);
    return left<right && top<bottom && trigger.contains(document.elementFromPoint((left+right)/2,(top+bottom)/2));
  }

  function sync(next) {
    filters=next;
    reset.hidden=!Object.keys(filters).length;
    let active=false,focus=null;
    for (const {trigger,group,title,column} of groups) {
      const conditions=asConditions(filters[column]);
      active ||= conditions.length>0;
      const state=JSON.stringify(conditions);
      if (group.dataset.conditions===state) continue;
      const focusIndex=[...group.querySelectorAll('button')].indexOf(document.activeElement);
      group.dataset.conditions=state;
      trigger.setAttribute('aria-pressed',String(conditions.length>0));
      group.hidden=conditions.length===0;
      group.replaceChildren(title,...conditions.map((condition,index)=>conditionChip(condition,()=>{
        save({column,removeCondition:condition},{group,trigger,index});
      },true)));
      if (focusIndex!==-1 && !saving) focus={group,trigger,index:focusIndex};
    }
    bar.hidden=!active;
    if (focus) focusCondition(focus.group,focus.trigger,focus.index);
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

  async function save(change,chipFocus=null) {
    if (saving) return;
    saving=true;
    const current=editor;
    const active=document.activeElement;
    const controls=current?.panel.querySelectorAll('input,button')??[];
    reset.disabled=true;
    controls.forEach(control=>{control.disabled=true;});
    bar.querySelectorAll('button').forEach(button=>{button.disabled=true;});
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
      if (!current && !chipFocus && reset.hidden) triggers.find(trigger=>!trigger.closest('th').hidden)?.focus({preventScroll:true});
    } catch (error) {
      report(error.message || 'Не удалось сохранить фильтр.');
      if (current) {
        controls.forEach(control=>{control.disabled=false;});
        (active instanceof HTMLElement && current.panel.contains(active) ? active : current.field).focus({preventScroll:true});
      }
    } finally {
      reset.disabled=false;
      saving=false;
      bar.querySelectorAll('button').forEach(button=>{button.disabled=false;});
      if (chipFocus) focusCondition(chipFocus.group,chipFocus.trigger,chipFocus.index);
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

  function open(trigger) {
    if (saving || window.VitrineGrid?.editing() || window.VitrineGrid?.rangeBusy()) return;
    if (editor?.trigger===trigger) { editor.field.focus(); return; }
    close();
    const column=trigger.closest('th').dataset.column;
    const initial=filters[column];
    const conditions=[...asConditions(initial)];
    const template=document.getElementById('vitrine-column-filter-form');
    const panel=template.content.firstElementChild.cloneNode(true);
    panel.querySelector('h2').textContent='Фильтр ячейки — '+(clean(trigger.textContent)||column);
    const request=new AbortController();
    let entries=null,pending=false,showSuggestions=false;
    const select=window.VitrineSelect.create([],'',{
      searchable:true,floating:true,floatingBoundary:panel,highlightOnOpen:false,
      onSelect:value=>{
        const condition=JSON.parse(value);
        if (!conditions.some(item=>conditionKey(item)===conditionKey(condition))) conditions.push(condition);
        field.value='';
        showSuggestions=false;
        renderConditions();
        showOptions();
      }
    });
    const {field}=select;
    field.maxLength=20000;
    field.placeholder='Введите текст';
    field.setAttribute('aria-label','Значение фильтра');
    const loading=panel.querySelector('[data-column-filter-loading]');
    const conditionList=panel.querySelector('[data-column-filter-conditions]');
    const clear=panel.querySelector('[data-column-filter-clear]');
    clear.hidden=!initial;
    clear.addEventListener('click',()=>save({column,filter:null}));
    panel.querySelector('[data-column-filter-cancel]').addEventListener('click',()=>close(true));
    panel.addEventListener('submit',event=>{
      event.preventDefault();
      const value=clean(field.value);
      const filter=value ? [...conditions,{mode:'contains',value}] : conditions;
      if (filter.length || initial) save({column,filter:filter.length ? filter : null});
      else close(true);
    });
    panel.addEventListener('keydown',event=>{
      event.stopPropagation();
      if (event.key==='Escape') {event.preventDefault();close(true);}
    });
    field.addEventListener('keydown',event=>{
      if (event.key!=='Escape' || field.getAttribute('aria-expanded')!=='true') return;
      event.preventDefault();
      event.stopImmediatePropagation();
      showSuggestions=false;
      showOptions();
    },true);
    panel.querySelector('[data-column-filter-select]').append(select.element);
    document.body.append(panel);
    trigger.setAttribute('aria-expanded','true');
    trigger.setAttribute('aria-controls',panel.id);
    editor={trigger,panel,field,request,select};
    renderConditions();
    field.focus({preventScroll:true});

    function renderConditions() {
      conditionList.replaceChildren();
      conditionList.hidden=conditions.length===0;
      conditions.forEach((condition,index)=>{
        conditionList.append(conditionChip(condition,()=>{
          conditions.splice(index,1);
          renderConditions();
          (conditionList.querySelectorAll('button')[index]??field).focus({preventScroll:true});
        }));
      });
      position();
    }

    function showOptions() {
      const value=showSuggestions ? clean(field.value) : '';
      const query=searchKey(value);
      const matches=value ? [{value:JSON.stringify({mode:'contains',value}),label:conditionLabel({mode:'contains',value})}] : [];
      if (query && entries) {
        const selected=new Set(conditions.filter(item=>item.mode==='equals').map(item=>item.value));
        for (const option of entries) {
          if (option.search.includes(query) && !selected.has(option.exact)) matches.push(option);
          if (matches.length===80) break;
        }
      }
      select.replaceOptions(matches);
      field.placeholder='Введите текст';
      loading.hidden=!query || !pending;
      position();
      if (query && field===document.activeElement) select.open();
    }
    field.addEventListener('input',()=>{
      showSuggestions=Boolean(clean(field.value));
      if (showSuggestions && !entries && !pending) loadOptions();
      else showOptions();
    });

    async function loadOptions() {
      pending=true;
      showOptions();
      try {
        const response=await fetch(endpoint(column),{credentials:'same-origin',signal:request.signal});
        const result=await response.json();
        if (!response.ok || !Array.isArray(result.values)) throw new Error(result.error?.message || 'Не удалось загрузить список значений.');
        entries=result.values.map(exact=>{
          const label=exact || 'Пусто';
          return {exact,value:JSON.stringify({mode:'equals',value:exact}),label,search:searchKey(label)};
        });
      } catch (error) {
        if (!request.signal.aborted) report(error.message || 'Не удалось загрузить список значений.');
      } finally {
        pending=false;
        if (!request.signal.aborted) showOptions();
      }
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
  sync(filters);
  window.VitrineColumnFilters=Object.freeze({sync});
})();
