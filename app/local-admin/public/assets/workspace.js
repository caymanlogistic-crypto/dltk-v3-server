/* Shared administration UI. All output uses textContent; errors use the showroom notification. */
(() => {
 'use strict';
 const root=document.getElementById('ws-content');if(!root)return;
 const csrf=document.querySelector('meta[name="csrf-token"]').content;
 const usable=()=>!window.VitrineTabGate || window.VitrineTabGate.active();
 document.querySelector('form[action$="/logout"]')?.addEventListener('submit',async event=>{
   event.preventDefault();
   try {
     const response=await fetch(window.DltkPaths.path('/logout'),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:'{}'});
     const result=await response.json();
     if(!response.ok)throw Error(result.error?.message||'Не удалось выйти.');
     if (window.VitrineTabGate) window.VitrineTabGate.announceSessionChange();
     else {
       try {
         const channel = new BroadcastChannel('dltk-vitrine-session:' + window.DltkPaths.base);
         channel.postMessage(null);
         channel.close();
       } catch { /* The other tab verifies the session when focused. */ }
     }
     location.href=window.DltkPaths.path(result.redirect||'/login');
   } catch(e) { error(e); }
 });
 const params=new URLSearchParams(location.search),section=document.body.dataset.workspaceSection;let boot,liveRefresh=null,liveTimer=0;
 function el(tag,cls,text){const n=document.createElement(tag);if(cls)n.className=cls;if(text!==undefined)n.textContent=String(text??'');return n;}
 function error(e){if(usable())window.PlanexNotifications.show({tone:'danger',message:e.message||'Не удалось выполнить действие.'});}
 async function api(path,body) {
   if (!usable()) throw new DOMException('Витрина закрыта.', 'AbortError');
   const response=await fetch(window.DltkPaths.path('/api/workspace/'+path),{credentials:'same-origin',...(body===undefined?{}:{method:'POST',keepalive:/^analytics-(?:widths|order)\?/.test(path),headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)})});
   const data=await response.json();
   if (!usable()) throw new DOMException('Витрина закрыта.', 'AbortError');
   if (!response.ok||data.error) {
     const {message,code,details}=data.error??{};
     throw Object.assign(Error(message||'Ошибка запроса.'),{code,details});
   }
   return data;
 }
 function button(text,fn,primary=false){const b=el('button','btn'+(primary?' btn-primary':''),text);b.type='button';b.onclick=()=>Promise.resolve().then(fn).catch(error);return b;}
 function input(label,type='text',value=''){const wrap=el('label','ws-field',label),field=el('input','ws-input');field.type=type;field.value=value;wrap.append(field);return{wrap,field};}
 function select(label,options,value=''){const wrap=el('label','ws-field',label),selected=options.find(o=>String(o.value)===String(value)),s=window.VitrineSelect.create(options.map(o=>({value:o.label,label:o.label})),selected?.label||'');wrap.append(s.element);return{wrap,field:{get value(){return String(options.find(o=>o.label===s.field.value)?.value??'');}}};}
 function table(headers,rows){const wrap=el('div','ws-scroll'),t=el('table','ws-table'),head=el('thead'),hr=el('tr');headers.forEach(h=>hr.append(el('th','',h)));head.append(hr);t.append(head);const body=el('tbody');rows.forEach(row=>{const tr=el('tr');row.forEach(v=>{const td=el('td');td.append(v instanceof Node?v:document.createTextNode(String(v??'—')));tr.append(td);});body.append(tr);});t.append(body);wrap.append(t);if(!rows.length)wrap.append(el('div','ws-empty','Записей пока нет.'));return wrap;}
 if (root.dataset?.vitrineAnalytics!==undefined) {
   const analytics=window.WorkspaceAnalytics.create({root,api,el,table,button,select,activityDuration,error});
   const ready=analytics().catch(error);
   window.VitrinePageNavigation?.waitFor(ready);
   return;
 }
 if (root.hasAttribute('data-vitrine-ip-reports')) {
   const {attachColumns,attachDivider}=window.WorkspaceAnalyticsColumns.create(api,error);
   const editable=root.closest('.analytics-page').dataset.analyticsWidthScope!=='readonly';
   const monthLayout=root.querySelector('[data-ip-panel-minimum]');
   if (monthLayout) monthLayout.style.setProperty('--analytics-panel-min',`${monthLayout.dataset.ipPanelMinimum}px`);
   for (const wrap of root.querySelectorAll('[data-ip-column-layout]')) {
     const table=wrap.querySelector('table');
     const columns=Array.from(table.querySelectorAll('col'));
     const headers=Array.from(table.tHead.rows[0].cells);
     if (columns.length!==headers.length) continue;
     const weights=columns.map(column=>Number(column.dataset.ipColumnWeight));
     table.dataset.ipColumnsReady='';
     const minimumTableWidth=Number(wrap.dataset.ipTableWidth)||0;
     if (minimumTableWidth && monthLayout && wrap.closest('.analytics-panel')) {
       table.style.setProperty('--ip-table-minimum',`${minimumTableWidth}px`);
     }
     const minimumColumnWidths=columns.map(column=>Number(column.dataset.ipColumnMinimum)||0);
     attachColumns({scope:wrap.dataset.ipColumnLayout,wrap,columns,headers,weights,editable,minimumTableWidth,minimumColumnWidths});
   }
   const gutter=root.querySelector('[data-ip-month-divider]');
   if (gutter) {
     const container=gutter.parentElement;
     attachDivider({scope:gutter.dataset.ipMonthDivider,container,gutter,list:gutter.previousElementSibling,editable});
     const panel=gutter.nextElementSibling;
     const close=panel.querySelector('[data-ip-month-close]');
     const closePanel=()=>location.replace(close.href);
     close.addEventListener('click',event=>{
       if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
       event.preventDefault();
       closePanel();
     });
     root.addEventListener('keydown',event=>{
       if (event.key!=='Escape' || event.defaultPrevented) return;
       event.preventDefault();
       closePanel();
     });
     panel.querySelector('h2').focus();
   } else if (location.hash.startsWith('#ip-month-')) {
     const monthLink=document.getElementById(location.hash.slice(1));
     if (root.contains(monthLink)) monthLink.focus({preventScroll:true});
   }
   return;
 }
 function modal(title){const d=el('dialog','ws-dialog'),h=el('header','modal-head'),b=el('div','modal-body'),f=el('footer','modal-foot');h.append(el('h2','',title),button('Закрыть',()=>d.close()));d.append(h,b,f);document.body.append(d);d.addEventListener('close',()=>d.remove());d.showModal();return{d,b,f};}
 const roleName=r=>typeof r==='string'?r:r.name;
 async function history(){let cursor=null,loadVersion=0;root.replaceChildren();const toolbar=el('div','ws-toolbar'),tab=select('Таблица',[{value:'',label:'Все таблицы'},...boot.tables.map(t=>({value:t.slug,label:t.title}))],params.get('table')||''),row=input('Номер строки','number',params.get('row')||'');row.field.min='1';const users=root.hasAttribute('data-employee-filter') ? await api('users') : null;
 const person=users ? select('Сотрудник',[{value:'',label:'Все сотрудники'},...users.users.map(u=>({value:u.id,label:u.name+' ('+u.login+')'}))]) : null;const holder=el('div');let events=[];
 async function load(more=false){const generation=++loadVersion;const query=new URLSearchParams({limit:'50'});if(tab.field.value)query.set('table',tab.field.value);if(row.field.value){if(!/^[1-9]\d*$/.test(row.field.value))throw Error('Введите положительный номер строки.');query.set('row',row.field.value);}if(person?.field.value)query.set('user',person.field.value);if(more&&cursor)query.set('before',cursor);const data=await api('history?'+query);if(generation!==loadVersion)return;events=more?events.concat(data.events):data.events;cursor=data.nextCursor;holder.replaceChildren(table(['Время МСК','Сотрудник','Таблица','№ строки','Поле','Было','Стало','Действие'],events.map(e=>[time(e.createdAt),e.actorName||'Не установлен',e.tableTitle,e.rowNumber,e.columnLabel,format(e.beforeValue),format(e.afterValue),action(e.action)])));if(cursor)holder.append(button('Показать ещё',()=>load(true)));}
 toolbar.append(tab.wrap,row.wrap);if(person)toolbar.append(person.wrap);toolbar.append(button('Показать изменения',()=>load(),true));root.append(toolbar,el('p','ws-muted','Выберите таблицу и номер строки, чтобы увидеть всю её историю. Пустой номер — общий журнал.'),holder);liveRefresh=()=>load();await load();}
 function time(value){if(!value)return'—';const d=new Date(String(value).replace(' ','T')+(/Z$|[+]\d\d:\d\d$/.test(value)?'':'Z'));return Number.isNaN(+d)?value:d.toLocaleString('ru-RU',{timeZone:'Europe/Moscow'});}
 function format(value){return value===null?'∅':typeof value==='object'?JSON.stringify(value):String(value??'');}
 function action(v){return({edit:'Изменение',save:'Изменение',create:'Создание',reset:'Исходное',archive:'Архивация',restore:'Восстановление',delete:'Удаление',paste:'Вставка',undo:'Отмена',redo:'Возврат',import:'Импорт'})[v]||v;}
 function check(label,checked){const wrap=el('label','checkbox-item'),field=el('input');field.type='checkbox';field.checked=checked;wrap.append(field,el('span','',label));return{wrap,field};}
 const renderCatalogs = window.WorkspaceCatalogs.create({root,api,el,button,input,check,table,modal});
 async function catalogs() { liveRefresh = catalogs; await renderCatalogs(); }
 async function reports(){liveRefresh=reports;const d=await api('reports'),cards=el('div','ws-cards');for(const [title,count] of [['Таблиц',d.totals.tables],['Строк',d.totals.rows],['Изменений',d.totals.changes]]){const c=el('div','ws-card',title);c.append(el('strong','',count));cards.append(c);}root.replaceChildren(cards,el('h2','','Наборы данных'),table(['Таблица','Строк',''],d.tables.map(t=>{const a=el('a','','Открыть');a.href=window.DltkPaths.path('/vitrine?table='+encodeURIComponent(t.slug));return[t.title,t.rowCount,a];})),el('h2','','Изменения по сотрудникам'),table(['Сотрудник','Изменений'],d.byUser.map(u=>[u.name,u.count])),el('h2','','Изменения по таблицам'),table(['Таблица','Изменений'],d.byTable.map(t=>[t.title,t.count])));}
 function activityDuration(seconds) {
   const hours=Math.floor(seconds/3600),minutes=Math.floor(seconds/60)%60,remainder=seconds%60;
   return [hours && hours+' ч',minutes && minutes+' мин',remainder && remainder+' с'].filter(Boolean).join(' ') || '0 с';
 }
 const activityKinds = {
   edit:'Правка ячейки',paste:'Вставка',clear:'Очистка',create_row:'Создание строки',rows:'Действия со строками',
   catalog:'Правка справочника',form:'Сохранение формы',management:'Управление',import:'Импорт',undo:'Отмена',redo:'Возврат',
 };
 function activityOperationButton(employee) {
   if (!employee.operations) return '0';
   const details=button(String(employee.operations),()=> {
     const {b}=modal('Операции · '+employee.name);
     b.append(table(['Действие','Операции','Изменено ячеек'],
       Object.entries(activityKinds).filter(([key])=>employee.details[key]).map(([key,title])=> {
         const {count,changedCells}=employee.details[key];
         return [title,count,changedCells || '—'];
       })));
   });
   details.setAttribute('aria-label','Операции сотрудника '+employee.name+', '+employee.operations);
   return details;
 }
 const activityClock = new Intl.DateTimeFormat('ru-RU', {
   timeZone:'Europe/Moscow',hour:'2-digit',minute:'2-digit',second:'2-digit',
 });
 function activityLocalDate(value) {
   return new Date(value+'T00:00:00Z').toLocaleDateString('ru-RU',{timeZone:'Europe/Moscow'});
 }
 function activityDayChart(hours,date) {
   const day=Array(24).fill(0);
   for (const hour of hours) {
     if (hour.hour.startsWith(date+' ')) day[Number(hour.hour.slice(11,13))]=hour.readingSeconds+hour.activeSeconds;
   }
   const figure=el('figure','ws-activity-chart');
   const caption=el('figcaption','','Время в системе · '+activityLocalDate(date));
   const scales=el('div','ws-activity-chart-scales');
   const minutes=el('div','ws-activity-chart-minutes');
   const plot=el('div','ws-activity-chart-plot');
   const times=el('div','ws-activity-chart-times');
   const selected=el('div','ws-muted','Итого за день · '+activityDuration(day.reduce((total,seconds)=>total+seconds,0)));
   selected.setAttribute('aria-live','polite');
   minutes.setAttribute('aria-hidden','true');
   times.setAttribute('aria-hidden','true');
   for (const tick of ['60 мин','45','30','15','0']) minutes.append(el('span','',tick));
   function hourLabel(hour) { return String(hour).padStart(2,'0')+':00'; }
   for (let hour=0;hour<=24;hour+=4) times.append(el('span','',hourLabel(hour)));
   day.forEach((seconds,hour)=>{
     if (seconds===0) {
       plot.append(el('span'));
       return;
     }
     const label=hourLabel(hour)+'–'+hourLabel(hour+1)+' · '+activityDuration(seconds);
     const bar=el('button','ws-activity-chart-bar');
     const fill=el('span');
     bar.type='button';
     bar.setAttribute('aria-label',label);
     bar.style.setProperty('--hour-use',(seconds/36)+'%');
     bar.append(fill);
     bar.addEventListener('click',()=>{selected.textContent=label;});
     plot.append(bar);
   });
   scales.append(minutes,plot,times);
   figure.append(caption,scales,selected);
   return figure;
 }
 function activityTimeButton(employee,query,dates) {
   if (!employee.totalSeconds) return activityDuration(0);
   const details=button(activityDuration(employee.totalSeconds),async()=>{
     const {d,b}=modal('Время работы · '+employee.name);
     const status=el('p','ws-muted','Загрузка…');
     status.setAttribute('role','status');
     d.addEventListener('close',()=>{if (details.isConnected) details.focus();},{once:true});
     const employeeQuery=new URLSearchParams(query);
     employeeQuery.set('user',String(employee.userId));
     b.append(el('p','ws-muted',dates+' · МСК'),status);
     try {
       const {hours}=await api('employee-activity?'+employeeQuery);
       if (!d.open) return;
       status.remove();
       b.append(activityDayChart(hours,employeeQuery.get('date')));
       if (!hours.length) {
         b.append(el('p','ws-empty','За этот период время работы не зафиксировано.'));
         return;
       }
       b.append(table(['Дата','Первая отметка','Последняя отметка','Просмотр таблиц','Активное время'],hours.map(hour=>[
         activityLocalDate(hour.hour.slice(0,10)),activityClock.format(hour.firstSecond*1000),
         activityClock.format(hour.lastSecond*1000),activityDuration(hour.readingSeconds),activityDuration(hour.activeSeconds),
       ])));
     } catch(e) {
       if (!d.open) return;
       status.textContent='Не удалось загрузить время работы.';
       error(e);
     }
   });
   details.setAttribute('aria-haspopup','dialog');
   details.setAttribute('aria-label','Время работы сотрудника '+employee.name+', '+details.textContent);
   return details;
 }
 async function activity() {
   const toolbar=el('div','ws-toolbar');
   const period=select('Период',[{value:'day',label:'День'},{value:'week',label:'Неделя'}],
     params.get('period')==='week' ? 'week' : 'day');
   const dateField=el('div','ws-field');
   const date=el('button','btn','Выбрать дату');
   date.type='button';
   date.setAttribute('aria-haspopup','dialog');
   date.setAttribute('aria-expanded','false');
   dateField.append(el('span','','Дата, МСК'),date);
   const holder=el('div');
   let generation=0,selected=params.get('date')||'';
   const calendar={
     label:'Дата отчёта, МСК',min:'2000-01-01',max:window.VitrineCalendar.todayKey(),
     value:()=>selected,
     onSelect(value) {
       selected=value;
       load().catch(error);
     },
   };
   window.VitrineCalendar.attachTrigger(date,calendar);
   toolbar.append(period.wrap,dateField);
   root.replaceChildren(toolbar,holder);
   async function load() {
     const request=++generation;
     const query=new URLSearchParams({period:period.field.value});
     if (selected) query.set('date',selected);
     const report=await api('employee-activity?'+query);
     if (request!==generation) return;
     calendar.max=report.today;
     selected=report.date;
     date.textContent=activityLocalDate(selected);
     date.setAttribute('aria-label','Дата, МСК · '+date.textContent);
     const dates=report.from===report.to ? activityLocalDate(report.from) : activityLocalDate(report.from)+' – '+activityLocalDate(report.to);
     holder.replaceChildren(el('h2','',dates));
     if (!report.hasCoverage) {
       holder.append(el('p','ws-empty',report.startedAt
         ? 'За этот период данных нет. Сбор начат '+time(report.startedAt)+'.'
         : 'Сбор активности ещё не включён.'));
       return;
     }
     if (report.startedAt.slice(0,10)>=report.from && report.startedAt.slice(0,10)<=report.to) {
       holder.append(el('p','ws-empty','Сбор данных в этом периоде начат '+time(report.startedAt)+'.'));
     }
     holder.append(table(['Сотрудник','Итого работа в системе','Просмотр таблиц','Активное время','Операции'],
       report.employees.map(employee=>[employee.name,activityTimeButton(employee,new URLSearchParams({period:period.field.value,date:report.date}),dates),
         activityDuration(employee.readingSeconds),activityDuration(employee.activeSeconds),activityOperationButton(employee)])));
   }
   period.wrap.addEventListener('change',()=>load().catch(error));
   await load();
 }
 if (section==='connections') {
   root.addEventListener('click',event=>{
     const button=event.target.closest('button[data-connection-details]');
     if (!button) return;
     const details=document.getElementById(button.getAttribute('aria-controls'));
     if (!details) return;
     const open=details.hidden;
     details.hidden=!open;
     button.setAttribute('aria-expanded',String(open));
     button.textContent=open ? 'Свернуть' : 'Подробнее';
   });
 }
 async function start() {
   boot=await api('bootstrap');
   if (!usable()) return;
   const nav=document.getElementById('ws-tables');
   for (const t of boot.tables) {
     const a=el('a','',t.title);
     a.href=window.DltkPaths.path('/vitrine?table='+encodeURIComponent(t.slug));
     nav.append(a);
   }
   document.getElementById('ws-user').textContent=boot.user.name+' · '+boot.user.roles.map(roleName).join(', ');
   for (const a of document.querySelectorAll('.ws-sections a')) {
     if (new URL(a.href).searchParams.get('section')===section) a.setAttribute('aria-current','page');
   }
   if (!['tickets','connections'].includes(section)) await({history,catalogs,reports,activity}[section]||history)();
 }
 window.addEventListener('workspace:event',event=>{if(['preferences.changed','grid.layout.changed','grid.color_default.changed','undo.available'].includes(event.detail?.event))return;clearTimeout(liveTimer);liveTimer=setTimeout(()=>{if(!document.querySelector('dialog[open]'))Promise.resolve(liveRefresh?.()).catch(error);},200);});
 const ready = start().catch(error);
 window.VitrinePageNavigation?.waitFor(ready);
})();
