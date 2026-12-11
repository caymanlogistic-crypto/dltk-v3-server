'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const dialog=document.querySelector('[data-trip-cell-history]');
  if (!dialog) return;
  const on=scope?.on ?? ((target,type,listener) => target.addEventListener(type,listener));
  const fetch=scope?.request ?? window.fetch.bind(window);
  const title=dialog.querySelector('h2');
  const body=dialog.querySelector('[data-cell-history-body]');
  const container=dialog.querySelector('[data-cell-history-container]');
  const status=dialog.querySelector('[data-cell-history-status]');
  const results=dialog.querySelector('[data-cell-history-results]');
  const field=dialog.querySelector('[data-cell-history-field]');
  const events=dialog.querySelector('[data-cell-history-events]');
  const more=dialog.querySelector('[data-cell-history-more]');
  const close=dialog.querySelector('[data-cell-history-close]');
  const time=new Intl.DateTimeFormat('ru-RU',{
    timeZone:'Europe/Moscow',dateStyle:'short',timeStyle:'medium'
  });
  let origin=null;
  let request=null;
  let cursor=null;
  let composite=false;

  function canOpen(cell) {
    return Boolean(dialog.isConnected && !dialog.open && cell?.isConnected && !cell.hidden &&
      cell.matches('#workspace td[data-column][data-row]') && Number(cell.dataset.row)>0);
  }

  function displayValue(value) {
    return value===null || value==='' ? 'Пусто' : value;
  }

  function renderEvent(event) {
    const row=document.createElement('tr');
    const values=[time.format(new Date(event.createdAt)),event.actorName || 'Не указан'];
    if (composite) values.push(event.field);
    values.push(displayValue(event.beforeValue),displayValue(event.afterValue));
    for (const value of values) {
      const cell=document.createElement('td');
      cell.textContent=value;
      row.append(cell);
    }
    return row;
  }

  async function load() {
    if (!origin || request) return;
    const controller=new AbortController();
    request=controller;
    const current=origin;
    status.textContent='Загрузка…';
    status.hidden=false;
    more.setAttribute('aria-disabled','true');
    const parameters=new URLSearchParams({row:current.dataset.row,column:current.dataset.column});
    const page=new URLSearchParams(location.search);
    for (const key of ['archive','tripView']) {
      if (page.has(key)) parameters.set(key,page.get(key));
    }
    if (cursor) parameters.set('before',cursor);
    const url='/api/workspace/trip-cell-history?'+parameters;
    try {
      const response=await fetch(window.DltkPaths?.path(url) ?? url,{cache:'no-store',signal:controller.signal});
      const result=await response.json();
      if (!response.ok || result.error) {
        throw new Error(result.error?.message ?? 'Не удалось загрузить историю ячейки.');
      }
      if (controller.signal.aborted || current!==origin) return;
      composite=result.composite;
      field.hidden=!composite;
      container.hidden=!result.container;
      container.textContent=result.container ? 'Контейнер '+result.container : '';
      for (const item of result.events) events.append(renderEvent(item));
      cursor=result.nextCursor;
      if (!cursor && document.activeElement===more) close.focus();
      more.hidden=!cursor;
      results.hidden=!events.childElementCount;
      status.hidden=Boolean(events.childElementCount);
      status.textContent='Изменений пока нет.';
    } catch (error) {
      if (controller.signal.aborted || current!==origin) return;
      status.textContent=error.message==='Failed to fetch'
        ? 'Не удалось загрузить историю ячейки.' : error.message;
      window.PlanexNotifications?.show({tone:'danger',message:status.textContent});
    } finally {
      if (request===controller) {
        request=null;
        more.removeAttribute('aria-disabled');
      }
    }
  }

  function focusCell(cell) {
    if (!cell?.isConnected) return;
    if (window.VitrineRange?.focusKeepingSelection) window.VitrineRange.focusKeepingSelection(cell);
    else cell.focus({preventScroll:true});
  }

  function open(cell) {
    if (!canOpen(cell)) return;
    origin=cell;
    const column=cell.dataset.column;
    const label=cell.dataset.label;
    title.textContent='История ячейки · '+column+(label ? ' «'+label+'»' : '');
    container.hidden=true;
    results.hidden=true;
    more.hidden=true;
    events.replaceChildren();
    focusCell(cell);
    dialog.showModal();
    body.scrollTop=0;
    void load();
  }

  on(dialog,'close',()=>{
    request?.abort();
    request=null;
    cursor=null;
    events.replaceChildren();
    const cell=window.VitrineRows?.resolveCell(origin) ?? origin;
    origin=null;
    focusCell(cell);
  });
  on(dialog,'keydown',event=>{
    if (event.key!=='Tab' || event.altKey || event.ctrlKey || event.metaKey) return;
    if (event.shiftKey && document.activeElement===body) {
      event.preventDefault();
      close.focus();
    } else if (!event.shiftKey && document.activeElement===close) {
      event.preventDefault();
      body.focus();
    }
  });
  on(more,'click',()=>void load());
  window.VitrineTripCellHistory=Object.freeze({canOpen,open});
},['VitrineTripCellHistory']);
