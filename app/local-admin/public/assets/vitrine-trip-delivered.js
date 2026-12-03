'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const dialog=document.querySelector('[data-trip-delivered-dialog]');
  if (!dialog) return;
  const on=scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const override=dialog.hasAttribute('data-trip-delivered-override');
  const message='Рейс в статусе «Сдан». Редактирование ячеек заблокировано. Обратитесь к старшему менеджеру или старшему логисту.';
  let settle=null;

  function lockedRow(row) {
    return !override && row?.hasAttribute('data-trip-delivered');
  }

  function blocked(cell,notify=true) {
    const locked=Boolean(cell?.hasAttribute('data-trip-delivered-field') && lockedRow(cell.closest('tr')));
    if (locked && notify) window.PlanexNotifications.show({tone:'info',message});
    return locked;
  }

  function paint(row,delivered) {
    if (!row || typeof delivered!=='boolean') return;
    const changed=row.hasAttribute('data-trip-delivered')!==delivered;
    row.toggleAttribute('data-trip-delivered',delivered);
    for (const cell of row.querySelectorAll('td[data-trip-delivered-field]')) {
      const lock=cell.querySelector('[data-trip-delivered-lock]');
      if (lock) lock.hidden=!delivered;
      if (delivered && !override) cell.setAttribute('aria-readonly','true');
      else if (!cell.matches('[data-readonly-cell],[data-derived-source]')) cell.removeAttribute('aria-readonly');
    }
    if (changed) window.dispatchEvent(new CustomEvent('vitrine-trip-delivered-changed',{detail:{row:row.dataset.rowNumber}}));
  }

  const cancelled=error=>error?.code==='trip_delivered_cancelled';

  function confirm() {
    if (settle || scope?.inactive) return Promise.resolve(false);
    dialog.returnValue='';
    dialog.showModal();
    return new Promise(resolve=>{settle=resolve;});
  }

  async function write(fetch,endpoint,options) {
    const response=await fetch(endpoint,options);
    if (response.status!==409 || typeof options.body!=='string') return response;
    const {error}=await response.clone().json().catch(()=>({}));
    if (error?.code!=='trip_delivered_confirmation' || typeof error.details?.token!=='string') return response;
    if (!await confirm()) throw Object.assign(new Error('Изменение отменено.'),{code:'trip_delivered_cancelled'});
    const body=JSON.stringify({...JSON.parse(options.body),deliveredConfirmation:error.details.token});
    return fetch(endpoint,{...options,body});
  }

  on(dialog,'click',event=>{
    const button=event.target.closest('button[data-trip-delivered-decision]');
    if (settle && button) dialog.close(button.dataset.tripDeliveredDecision);
  });
  on(dialog,'close',()=>{
    const resolve=settle;
    settle=null;
    resolve?.(dialog.returnValue==='confirm');
  });
  scope?.cleanup(()=>{settle?.(false);settle=null;});
  on(document,'click',event=>{
    const button=event.target.closest('[data-trip-delivered-lock]');
    if (!button) return;
    const cell=button.closest('td');
    if (!blocked(cell)) window.VitrineGrid?.openDeliveredField(cell);
  });

  window.VitrineTripDelivered={message,lockedRow,blocked,paint,write,cancelled};
},['VitrineTripDelivered']);
