'use strict';

(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const trigger=document.querySelector('[data-trip-day-calendar]');
  const rows=window.VitrineRows;
  const calendar=window.VitrineCalendar;
  if (!trigger || !rows || !calendar) return;

  const messages={
    editing:'Сначала завершите редактирование или вставку.',
    unavailable:'Календарные группы недоступны в текущем виде.',
    missing:'В текущей выборке нет группы на эту дату.',
  };
  function notify(message,tone='warning') {
    window.PlanexNotifications.show({message,tone});
  }
  async function jump(day) {
    try {
      const result=await rows.jumpToTripDay(day);
      if (result && !scope?.inactive) notify(messages[result]);
    } catch {
      if (!scope?.inactive) notify('Не удалось перейти к выбранной дате. Повторите попытку.','danger');
    }
  }
  const picker=calendar.attachTrigger(trigger,{
    label:'Перейти к дате',
    min:'0001-01-01',
    max:'9999-12-31',
    value:rows.currentTripDay,
    canOpen() {
      if (!rows.tripDayJumpBlocked()) return true;
      notify(messages.editing);
      return false;
    },
    onSelect:jump,
  });
  scope?.beforeLeave(() => picker.close());
  scope?.cleanup(() => picker.close());
});
