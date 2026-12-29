'use strict';
window.VitrineDriverFields = {
  bind(dialog, container) {
    const restrictDates=document.querySelector('meta[name="workspace-date-restrictions"]')?.content!=='off';
    const driverCalendars=Array.from(container.querySelectorAll('[data-calendar-kind]'),field=>{
      const kind=field.dataset.calendarKind;
      window.VitrineCompactInput.documentDate.bind(field);
      const max=restrictDates && ['birth-date','passport-issued'].includes(kind) ? window.VitrineCalendar.todayKey() : '9999-12-31';
      return window.VitrineCalendar.attach(dialog,field,{kind,min:restrictDates ? '1900-01-01' : '1000-01-01',max});
    });
    for (const phone of container.querySelectorAll('input[type="tel"]')) window.VitrineCompactInput.phone.bind(phone);
    const passportNumber=container.querySelector('[name=G]');
    window.VitrineCompactInput.passportNumber.bind(passportNumber);
    window.VitrineCompactInput.passportDepartment.bind(container.querySelector('[name=J]'));
    return driverCalendars;
  },
};
