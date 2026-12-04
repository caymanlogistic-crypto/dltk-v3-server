'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  const table=document.querySelector('.vitrine-table');
  const reset=document.querySelector('[data-vitrine-column-filter-reset]');
  const layer=document.querySelector('[data-column-filter-layer]');
  if (!table || !reset || !layer) return;
  const viewport=table.closest('.vitrine-table-scroll');
  const rowHeading=table.querySelector('thead .vitrine-row-number');
  const hiddenGroups=document.createElement('div');
  hiddenGroups.className='vitrine-hidden-column-filters';
  hiddenGroups.setAttribute('role','group');
  hiddenGroups.setAttribute('aria-label','Фильтры скрытых столбцов');
  hiddenGroups.hidden=true;
  layer.append(hiddenGroups);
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
    const header=trigger.closest('th');
    const column=header.dataset.column;
    const label=clean(trigger.textContent)||column;
    const group=document.createElement('div');
    group.className='vitrine-active-column-filter-group';
    group.dataset.columnFilterChips=column;
    group.setAttribute('role','group');
    group.setAttribute('aria-label','Условия фильтра столбца '+column+' '+label);
    group.hidden=true;
    const title=document.createElement('span');
    title.className='filter-chips-label';
    title.textContent=column;
    layer.append(group);
    return {trigger,header,group,title,column};
  });
  let filters=JSON.parse(document.getElementById('vitrine-column-filters').content);
  let editor=null,saving=false,layoutFrame=0;
  let latestSavedFilter=0;
  let groupOrder='';
  let frozen=[];

  function positionGroups() {
    layoutFrame=0;
    if (layer.hidden) return;
    const bounds=layer.getBoundingClientRect();
    const frame=viewport.getBoundingClientRect();
    const view=window.visualViewport;
    const viewportLeft=frame.left+viewport.clientLeft;
    const viewportTop=frame.top+viewport.clientTop;
    const left=Math.max(bounds.left,viewportLeft,view?.offsetLeft??0);
    const right=Math.min(bounds.right,viewportLeft+viewport.clientWidth,(view?.offsetLeft??0)+(view?.width??innerWidth));
    const top=Math.max(bounds.top,viewportTop,view?.offsetTop??0);
    const bottom=Math.min(bounds.bottom,viewportTop+viewport.clientHeight,(view?.offsetTop??0)+(view?.height??innerHeight));
    const rowBounds=rowHeading?.getBoundingClientRect();
    const rowEnd=Math.max(left,rowBounds?.right??left);
    let frozenEnd=rowEnd;
    for (const header of frozen) {
      if (!header.hidden) frozenEnd=Math.max(frozenEnd,header.getBoundingClientRect().right);
    }
    const active=groups.filter(({group})=>!group.hidden);
    const layout=active.map(item=>{
      if (item.header.hidden) return {item,hidden:true};
      const pinned=item.header.hasAttribute('data-frozen-column');
      const rect=item.header.getBoundingClientRect();
      const label=item.trigger.getBoundingClientRect();
      const end=Math.min(right,rect.right);
      const start=Math.max(pinned ? rowEnd : frozenEnd,rect.left,Math.min(label.left,end-30));
      const y=Math.max(top,label.bottom+2);
      const height=label.bottom>=top ? Math.max(0,bottom-y) : 0;
      return {item,start,y,width:Math.max(0,end-start),height};
    });
    layout.sort((a,b)=>a.item.header.cellIndex-b.item.header.cellIndex);
    const order=layout.map(({item,hidden})=>item.column+(hidden?'h':'v')).join(',');
    const focused=order===groupOrder ? null : document.activeElement;
    hiddenGroups.hidden=!layout.some(entry=>entry.hidden);
    const hiddenTop=Math.max(top,(rowBounds?.bottom??top)+2);
    hiddenGroups.style.setProperty('--vitrine-filter-left',(left-bounds.left)+'px');
    hiddenGroups.style.setProperty('--vitrine-filter-top',(hiddenTop-bounds.top)+'px');
    hiddenGroups.style.setProperty('--vitrine-filter-width',Math.max(0,Math.min(right,rowEnd)-left)+'px');
    hiddenGroups.style.setProperty('--vitrine-filter-height',Math.max(0,bottom-hiddenTop)+'px');
    if (order!==groupOrder) {
      for (const {item,hidden} of layout) {
        (hidden ? hiddenGroups : layer).append(item.group);
      }
      groupOrder=order;
    }
    for (const {item,hidden,start,y,width,height} of layout) {
      item.group.inert=!hidden && (width<30 || height<22);
      item.group.classList.toggle('is-hidden-column',Boolean(hidden));
      if (!hidden) {
        item.group.style.setProperty('--vitrine-filter-left',(start-bounds.left)+'px');
        item.group.style.setProperty('--vitrine-filter-top',(y-bounds.top)+'px');
        item.group.style.setProperty('--vitrine-filter-width',width+'px');
        item.group.style.setProperty('--vitrine-filter-height',height+'px');
      }
    }
    if (focused instanceof HTMLElement && focused!==document.activeElement && layer.contains(focused) && !focused.closest('[inert]')) {
      focused.focus({preventScroll:true});
    }
    const headings=layout.filter(entry=>!entry.hidden).map(({item})=>item.header);
    if (headings.length && (draggingColumns() || headings.some(movingHeader) || frozen.some(movingHeader))) {
      scheduleGroups();
    }
  }

  function draggingColumns() {
    return document.body.classList.contains('display-column-dragging');
  }

  function movingHeader(header) {
    return !header.hidden && header.classList.contains('vitrine-column-moving') &&
      header.getAnimations().some(animation=>animation.animationName==='vitrine-column-move' && animation.playState==='running');
  }

  function scheduleGroups() {
    if (!layer.hidden && !layoutFrame) layoutFrame=requestAnimationFrame(positionGroups);
  }

  function updateColumns() {
    frozen=[...table.querySelectorAll('thead th[data-frozen-column]')];
    scheduleGroups();
  }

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
    if (button && !group.inert) {
      button.focus({preventScroll:true});
      const lane=group.classList.contains('is-hidden-column') ? hiddenGroups : group;
      const {top,bottom}=lane.getBoundingClientRect();
      const rect=button.getBoundingClientRect();
      if (rect.top<top) lane.scrollTop+=rect.top-top;
      else if (rect.bottom>bottom) lane.scrollTop+=rect.bottom-bottom;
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
    layer.hidden=!active;
    scheduleGroups();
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
    layer.querySelectorAll('button').forEach(button=>{button.disabled=true;});
    let saved=false;
    try {
      const response=await fetch(endpoint(),{
        method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify(change)
      });
      const result=await response.json();
      if (!response.ok || result.error) throw new Error(result.error?.message || 'Не удалось сохранить фильтр.');
      sync(result.columnFilters);
      saved=true;
    } catch (error) {
      report(error.message || 'Не удалось сохранить фильтр.');
      if (current) {
        controls.forEach(control=>{control.disabled=false;});
        (active instanceof HTMLElement && current.panel.contains(active) ? active : current.field).focus({preventScroll:true});
      }
    } finally {
      reset.disabled=false;
      saving=false;
      layer.querySelectorAll('button').forEach(button=>{button.disabled=false;});
      if (chipFocus) focusCondition(chipFocus.group,chipFocus.trigger,chipFocus.index);
    }
    if (!saved) return;
    close(true);
    if (!current && !chipFocus && reset.hidden) triggers.find(trigger=>!trigger.closest('th').hidden)?.focus({preventScroll:true});
    // The filter is already committed. Let the next change supersede the pending window read.
    const revision=++latestSavedFilter;
    window.VitrineRows.refreshManifest({filtersChanged:true,replacePendingRead:true}).catch(error=>{
      if (!scope?.inactive && revision===latestSavedFilter) report(error.message || 'Не удалось обновить список строк.');
    });
  }

  function position() {
    if (!editor) return;
    const {panel,trigger,select,field}=editor;
    const header=trigger.closest('th');
    const rect=header.getBoundingClientRect();
    const viewport=table.closest('.vitrine-table-scroll').getBoundingClientRect();
    if (header.hidden || rect.right<=viewport.left || rect.left>=viewport.right) return close();
    const view=window.visualViewport;
    const leftEdge=view?.offsetLeft??0, topEdge=view?.offsetTop??0;
    const viewWidth=view?.width??innerWidth;
    const rightEdge=leftEdge+viewWidth, bottomEdge=topEdge+(view?.height??innerHeight);
    panel.style.setProperty('--vitrine-editor-width',Math.max(0,Math.min(380,viewWidth-20))+'px');
    const width=panel.offsetWidth,height=panel.offsetHeight;
    const left=Math.max(leftEdge+10,Math.min(Math.max(viewport.left,rect.left),rightEdge-width-10));
    const fieldBottom=field.getBoundingClientRect().bottom-panel.getBoundingClientRect().top;
    const availableTop=bottomEdge-Math.max(height+10,fieldBottom+82);
    panel.style.setProperty('--vitrine-editor-left',left+'px');
    panel.style.setProperty('--vitrine-editor-top',Math.max(topEdge+10,Math.min(rect.bottom+3,availableTop))+'px');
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
      searchable:true,floating:true,floatingGap:0,preferBelow:true,highlightOnOpen:false,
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
    select.element.querySelector('.cs-dropdown').append(loading);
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
  on(document,'pointerdown',event=>{
    if (editor && !editor.panel.contains(event.target) && !editor.trigger.contains(event.target)) close();
  },true);
  on(document,'scroll',position,true);
  on(viewport,'scroll',scheduleGroups,{passive:true});
  on(table,'pointermove',()=>{
    if (draggingColumns()) scheduleGroups();
  },{passive:true});
  on(window,'resize',position);
  if (window.visualViewport) {
    for (const event of ['resize','scroll']) on(window.visualViewport,event,()=>{
      scheduleGroups();
      position();
    });
  }
  on(window,'vitrine-columns-updated',position);
  on(window,'vitrine-columns-updated',updateColumns);
  const resizeObserver=new ResizeObserver(() => {
    if (!scope?.inactive) scheduleGroups();
  });
  scope?.observe(resizeObserver);
  scope?.cleanup(() => close(false));
  resizeObserver.observe(viewport);
  resizeObserver.observe(table);
  updateColumns();
  sync(filters);
  window.VitrineColumnFilters=Object.freeze({sync});
}, ['VitrineColumnFilters']);
