/* Shared period toolbar for the freight reports and the employee activity page. */
(() => {
  'use strict';
  const labels = {
    day:'День',week:'Неделя',month:'Месяц',twoMonths:'2 месяца',quarter:'Квартал',custom:'Произвольный период'
  };
  const keys = ['date','analyticsPeriod','analyticsFrom','analyticsTo'];
  const dateLabel = value => value.split('-').reverse().join('.');
  function copy(state,next=new URLSearchParams()) {
    for (const key of keys) if (state.has(key)) next.set(key,state.get(key));
    return next;
  }
  function storageKey(scope) {
    const account = document.querySelector('meta[name="vitrine-navigation-account"]')?.content;
    return account ? 'report-period:'+account+':'+scope : null;
  }
  function restore(params,scope) {
    if (keys.some(key=>params.has(key)) || params.has('period') || params.has('activityPeriod')) return;
    try {
      const key = storageKey(scope);
      if (!key) return;
      const saved = new URLSearchParams(localStorage.getItem(key) || '');
      const mode = saved.get('analyticsPeriod');
      const valid = date => /^20\d\d-\d\d-\d\d$/.test(date) && Number.isFinite(Date.parse(date)) &&
        new Date(date).toISOString().slice(0,10)===date;
      if ((mode==='day' && scope!=='activity') || (mode && !Object.hasOwn(labels,mode)) ||
          !valid(saved.get('date')) || (mode==='custom' && !valid(saved.get('analyticsTo')))) return;
      copy(saved,params);
    } catch { /* Storage is optional when the browser restricts site data. */ }
  }
  function remember(params,scope) {
    try {
      const key = storageKey(scope);
      if (key) localStorage.setItem(key,copy(params).toString());
    } catch { /* Keep explicit URL navigation available. */ }
  }
  function normalize(params,data) {
    params.set('date',data.date);
    params.delete('analyticsFrom');
    if (data.analyticsPeriod==='custom') params.set('analyticsTo',data.to);
    else params.delete('analyticsTo');
    if (data.analyticsPeriod && data.analyticsPeriod!=='week') params.set('analyticsPeriod',data.analyticsPeriod);
    else params.delete('analyticsPeriod');
  }

  function button(text,classes='') {
    const node = document.createElement('button');
    node.type = 'button';
    node.className = classes;
    node.textContent = text;
    return node;
  }

  function customDates(trigger,data,apply) {
    const dialog = document.createElement('dialog');
    dialog.className = 'vitrine-catalog-dialog report-period-dialog';
    dialog.setAttribute('aria-labelledby','report-period-title');
    dialog.innerHTML = '<form><header class="modal-head"><h2 class="modal-title" id="report-period-title">Произвольный период</h2></header>'+
      '<div class="modal-body"><div class="ws-toolbar"></div><p id="report-period-message" role="alert" hidden></p></div>'+
      '<footer class="modal-foot"><button type="button" class="btn btn-secondary">Отмена</button>'+
      '<button type="submit" class="btn btn-primary">Применить</button></footer></form>';
    const fields = dialog.querySelector('.ws-toolbar');
    const message = dialog.querySelector('[role="alert"]');
    const min = data.minDate || '2000-01-01';
    const max = data.maxDate || data.today;
    const dates = [data.from,data.to].map((value,index) => {
      const field = document.createElement('label');
      field.className = 'ws-field';
      field.textContent = index===0 ? 'С' : 'По';
      const input = document.createElement('input');
      input.className = 'field-input';
      input.id = index===0 ? 'report-from' : 'report-to';
      input.placeholder = 'ДД.ММ.ГГГГ';
      input.required = true;
      input.setAttribute('aria-describedby','report-period-message');
      input.maxLength = 10;
      // An explicit period from another report can predate our coverage. Keep the dates visible.
      input.value = dateLabel(data.analyticsPeriod==='custom' ? value : value<min ? min : value>max ? max : value);
      input.setAttribute('aria-label',index===0 ? 'Начало периода' : 'Конец периода');
      input.oninput = () => {
        message.hidden = true;
        for (const other of fields.querySelectorAll('input')) other.removeAttribute('aria-invalid');
      };
      field.append(input);
      fields.append(field);
      const calendar = window.VitrineCalendar.attach(dialog,input,{kind:'date',fullYear:true,min,max,required:true});
      calendar.toggle.setAttribute('aria-label','Открыть календарь · '+input.getAttribute('aria-label'));
      return {input,value:calendar.value};
    });
    dialog.querySelector('footer button').onclick = () => dialog.close();
    dialog.addEventListener('close',() => {
      dialog.remove();
      if (trigger.isConnected) trigger.focus({preventScroll:true});
    },{once:true});
    dialog.querySelector('form').onsubmit = event => {
      event.preventDefault();
      const chosen = dates.map(calendar=>calendar.value());
      const invalid = chosen.findIndex(date => !date || date<min || date>max);
      if (invalid>=0 || chosen[0]>chosen[1]) {
        message.textContent = invalid>=0 ? 'Выберите даты с '+dateLabel(min)+' по '+dateLabel(max)+'.'
          : 'Конец периода не может быть раньше начала.';
        message.hidden = false;
        const field = dates[invalid>=0 ? invalid : 1].input;
        field.setAttribute('aria-invalid','true');
        field.focus();
        return;
      }
      dialog.close();
      apply({analyticsPeriod:'custom',date:chosen[0],analyticsTo:chosen[1]},'range');
    };
    document.body.append(dialog);
    dialog.showModal();
    dates[0].input.focus();
  }

  function periodMenu(trigger,data,allowDay,change) {
    const menu = document.createElement('div');
    menu.className = 'vitrine-select cs-dropdown analytics-period-menu';
    menu.popover = 'auto';
    menu.setAttribute('role','menu');
    menu.setAttribute('aria-label','Период отчёта');
    const list = document.createElement('div');
    list.className = 'cs-options';
    const available = [];
    let selected;
    const hint = data.minDate ? 'Данные с '+dateLabel(data.minDate) : 'Данных пока нет';
    for (const [mode,label] of Object.entries(labels)) {
      if (mode==='day' && !allowDay) continue;
      const item = button(label,'cs-option');
      item.tabIndex = -1;
      const active = mode===data.analyticsPeriod;
      item.setAttribute('role','menuitemradio');
      item.setAttribute('aria-checked',String(active));
      item.classList.toggle('is-selected',active);
      item.disabled = mode==='custom' ? !data.minDate || data.minDate>data.maxDate : !data.presets[mode];
      if (item.disabled) item.setAttribute('aria-description',hint);
      else {
        available.push(item);
        if (active) selected = item;
      }
      item.onclick = () => {
        if (item.disabled) return;
        menu.hidePopover();
        trigger.focus({preventScroll:true});
        if (mode==='custom') customDates(trigger,data,change);
        else change({analyticsPeriod:mode,date:data.presets[mode]},'range');
      };
      list.append(item);
    }
    menu.append(list);
    if (list.querySelector(':disabled')) {
      const note = document.createElement('p');
      note.className = 'ws-muted';
      note.textContent = hint;
      menu.append(note);
    }
    menu.onkeydown = event => {
      const i = available.indexOf(document.activeElement);
      if (event.key==='Escape' || event.key==='Tab') {
        menu.hidePopover();
        trigger.focus({preventScroll:true});
        if (event.key==='Escape') event.preventDefault();
        return;
      }
      const target = {Home:0,End:available.length-1,ArrowDown:i+1,ArrowUp:i-1}[event.key];
      if (Number.isInteger(target)) {
        event.preventDefault();
        available[(target+available.length)%available.length]?.focus();
      }
    };
    menu.addEventListener('toggle',event => {
      if (event.newState==='closed') trigger.setAttribute('aria-expanded','false');
    });
    function open() {
      if (menu.matches(':popover-open')) return;
      menu.showPopover();
      const box = trigger.getBoundingClientRect();
      const left = Math.max(6,Math.min(innerWidth-menu.offsetWidth-6,box.left+(box.width-menu.offsetWidth)/2));
      menu.style.setProperty('--analytics-period-left',left+'px');
      menu.style.setProperty('--analytics-period-top',Math.max(6,Math.min(innerHeight-menu.offsetHeight-6,box.bottom+3))+'px');
      trigger.setAttribute('aria-expanded','true');
      (selected??available[0])?.focus({preventScroll:true});
    }
    trigger.ondblclick = open;
    trigger.onclick = event => { if (!event.detail || event.pointerType==='touch') open(); };
    trigger.onkeydown = event => {
      if (event.key==='ArrowDown') { event.preventDefault(); open(); }
    };
    return menu;
  }

  function render(toolbar,data,{onChange,focus,allowDay=false}) {
    const mode = data.analyticsPeriod || 'week';
    const change = (selection,source) => Promise.resolve().then(()=>onChange(selection,source))
      .catch(error=>window.PlanexNotifications.show({tone:'danger',message:error.message}));
    function arrow(direction,glyph) {
      const previous = direction==='previous';
      const label = previous ? 'Предыдущий период' : 'Следующий период';
      const value = data.weeks[direction];
      const control = button(glyph,'btn btn-icon analytics-week-arrow');
      control.dataset.weekDirection = direction;
      control.setAttribute('aria-label',mode==='week' ? (previous ? 'Предыдущая неделя' : 'Следующая неделя') : label);
      control.disabled = !value;
      if (control.disabled) control.setAttribute('aria-description',previous ? 'Начало доступных данных' : 'Конец доступных данных');
      control.onclick = () => {
        if (value) change({date:value,analyticsPeriod:mode,analyticsTo:data.weeks[direction+'To']},direction);
      };
      return control;
    }
    const label = data.from===data.to ? dateLabel(data.from) : 'с '+dateLabel(data.from)+' по '+dateLabel(data.to);
    const range = button(label,'analytics-week');
    range.setAttribute('aria-label','Выбрать период отчёта, МСК · '+labels[mode]+' · '+label);
    range.setAttribute('aria-haspopup','menu');
    range.setAttribute('aria-expanded','false');
    range.setAttribute('aria-description','Двойной щелчок или Enter — выбрать период');
    const menu = periodMenu(range,data,allowDay,change);
    toolbar.replaceChildren(arrow('previous','‹'),range,arrow('next','›'),menu);
    if (focus==='previous' || focus==='next' || focus==='range') {
      (toolbar.querySelector('[data-week-direction="'+focus+'"]:enabled')??range).focus({preventScroll:true});
    }
  }
  window.WorkspaceReportPeriod = Object.freeze({render,restore,remember,copy,normalize});
})();
