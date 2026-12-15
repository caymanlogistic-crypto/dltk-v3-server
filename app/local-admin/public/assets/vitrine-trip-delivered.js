'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const dialog=document.querySelector('[data-trip-delivered-dialog]');
  if (!dialog) return;
  const on=scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const override=dialog.hasAttribute('data-trip-delivered-override');
  const orderDialog=document.querySelector('[data-trip-order-dialog]');
  const orderTitle=orderDialog?.querySelector('.modal-title');
  const orderMessage=orderDialog?.querySelector('[data-trip-order-message]');
  const orderSteps=orderDialog?.querySelector('[data-trip-order-steps]');
  const orderEffects=orderDialog?.querySelector('[data-trip-order-effects]');
  const orderCancel=orderDialog?.querySelector('[data-trip-order-cancel]');
  const orderConfirm=orderDialog?.querySelector('[data-trip-order-confirm]');
  const message='Рейс в статусе «Сдан». Редактирование ячеек заблокировано. Обратитесь к старшему менеджеру или старшему логисту.';
  let settle=null;
  let settleOrder=null;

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

  function showOrder(title,message,{steps=false,effects=[],confirmation='',transportExpenseClear=false,transportAssignmentClear=false}={}) {
    if (!orderDialog || orderDialog.open || scope?.inactive) return false;
    orderDialog.toggleAttribute('data-trip-transport-expense-clear',transportExpenseClear);
    orderDialog.toggleAttribute('data-trip-transport-assignment-clear',transportAssignmentClear);
    orderTitle.textContent=title;
    orderMessage.textContent=message;
    orderMessage.hidden=!message;
    orderSteps.hidden=!steps;
    orderEffects.replaceChildren(...effects.map(effect=>{
      const item=document.createElement('li');
      item.textContent=effect;
      return item;
    }));
    orderEffects.hidden=!effects.length;
    orderCancel.textContent=confirmation ? 'Отмена' : 'Понятно';
    orderCancel.classList.toggle('btn-secondary',Boolean(confirmation));
    orderCancel.classList.toggle('btn-primary',!confirmation);
    orderConfirm.hidden=!confirmation;
    orderConfirm.textContent=confirmation;
    orderDialog.returnValue='';
    orderDialog.showModal();
    orderCancel.focus({preventScroll:true});
    return true;
  }

  function tripOrderHint(message) {
    return showOrder('Что сделать сначала',message,{steps:true});
  }

  function tripError(message) {
    return showOrder('Не удалось внести данные',message);
  }

  function confirmCarrier(details) {
    const multiple=details.count>1;
    const remove=details.removeCarrier;
    const description=[];
    if (details.expense) description.push(multiple ? 'Сохранённые расходы по заменяемым перевозчикам будут удалены.' :
      'Ранее введённый расход будет удалён.');
    if (details.transport) description.push(remove || details.allTransport ? 'Тягач и полуприцеп будут сняты с рейса.' :
      'Тягач или прицеп, которых нет у нового перевозчика, снимутся с рейса.');
    if (details.driver) description.push('Водитель будет снят с рейса. Его телефон и документы в рейсе будут очищены.');
    const title=multiple ? 'Поменять перевозчиков?' : (remove ? 'Убрать перевозчика?' : 'Поменять перевозчика?');
    const action=remove ? 'Убрать перевозчика' : 'Поменять';
    if (!showOrder(title,'',{effects:description,confirmation:action})) return Promise.resolve(false);
    return new Promise(resolve=>{settleOrder=resolve;});
  }

  function confirmTransportClear(withExpense) {
    const action=withExpense ? 'Снять перевозчика и очистить расход' : 'Снять машину и водителя';
    const message=withExpense ? 'С рейса снимутся перевозчик, тягач, полуприцеп и водитель. Телефон и данные документов водителя в рейсе очистятся вместе с расходом. Доход останется.' :
      'Из рейса уберём тягач, полуприцеп, водителя, его телефон и документы. Перевозчик, доход и расход сохранятся. Карточка водителя сохранится в справочнике со всеми данными.';
    if (!showOrder(action+'?',message,{
      confirmation:action,transportExpenseClear:Boolean(withExpense),transportAssignmentClear:!withExpense,
    })) return Promise.resolve(false);
    return new Promise(resolve=>{settleOrder=resolve;});
  }

  function notifyCarrierExpenseReset(resets) {
    const affected=resets.filter(Boolean);
    if (!affected.length) return false;
    const removed=affected.includes('removed');
    let message='Перевозчик изменён. Внесите расход заново.';
    if (affected.length>1) {
      message=removed ? 'Внесите заново расход по затронутым рейсам. Если перевозчик снят, сначала выберите нового.'
        : 'Перевозчики изменены. Внесите заново расход по затронутым рейсам.';
    } else if (removed) {
      message='Перевозчик снят. Выберите нового перевозчика и внесите расход заново.';
    }
    window.PlanexNotifications.show({tone:'danger',title:'Расход сброшен',message});
    return true;
  }

  async function write(fetch,endpoint,options,{inlineExpenseHint=false}={}) {
    for (let attempt=0;;attempt++) {
      const response=await fetch(endpoint,options);
      if (response.ok || typeof options.body!=='string') return response;
      const {error}=await response.clone().json().catch(()=>({}));
      const showOrderHint=error?.code==='carrier_required' || (!inlineExpenseHint && error?.code==='trip_transport_expense_required');
      if (showOrderHint && tripOrderHint(error.message)) {
        throw Object.assign(new Error(error.message),{code:error.code,tripOrderExplained:true});
      }
      const delivered=error?.code==='trip_delivered_confirmation';
      const carrier=orderDialog && error?.code==='trip_carrier_expense_confirmation';
      const clearTransport=orderDialog && error?.code==='trip_transport_clear_confirmation';
      if (response.status!==409 || (!delivered && !carrier && !clearTransport) || attempt>=3 || typeof error.details?.token!=='string') return response;
      const key=delivered ? 'deliveredConfirmation' : clearTransport ? 'transportClearConfirmation' : 'carrierExpenseConfirmation';
      const body=JSON.parse(options.body);
      if (body[key]===error.details.token) return response;
      if (!await (delivered ? confirm() : clearTransport ? confirmTransportClear(error.details.withExpense) : confirmCarrier(error.details))) {
        throw Object.assign(new Error('Изменение отменено.'),{code:'trip_delivered_cancelled'});
      }
      options={...options,body:JSON.stringify({...body,[key]:error.details.token})};
    }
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
  if (orderDialog) {
    on(orderDialog,'keydown',event=>{
      if (event.key!=='Tab' || event.altKey || event.ctrlKey || event.metaKey ||
          !orderDialog.hasAttribute('data-trip-transport-assignment-clear')) return;
      if (event.shiftKey && document.activeElement===orderCancel) {
        event.preventDefault();
        orderConfirm.focus();
      } else if (!event.shiftKey && document.activeElement===orderConfirm) {
        event.preventDefault();
        orderCancel.focus();
      }
    });
    on(orderDialog,'close',()=>{
      const resolve=settleOrder;
      settleOrder=null;
      resolve?.(orderDialog.returnValue==='confirm');
    });
  }
  scope?.cleanup(()=>{settle?.(false);settleOrder?.(false);settle=settleOrder=null;});
  on(document,'click',event=>{
    const button=event.target.closest('[data-trip-delivered-lock]');
    if (!button) return;
    const cell=button.closest('td');
    if (!blocked(cell)) window.VitrineGrid?.openDeliveredField(cell);
  });

  window.VitrineTripDelivered={message,lockedRow,blocked,paint,write,cancelled,tripOrderHint,tripError,notifyCarrierExpenseReset};
},['VitrineTripDelivered']);
