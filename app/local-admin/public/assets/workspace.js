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
 async function api(path,body,observeResponse) {
   if (!usable()) throw new DOMException('Витрина закрыта.', 'AbortError');
   const response=await fetch(window.DltkPaths.path('/api/workspace/'+path),{credentials:'same-origin',...(body===undefined?{}:{method:'POST',keepalive:/^analytics-(?:widths|order)\?/.test(path),headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)})});
   const data=await response.json().catch(()=>null);
   if (!usable()) throw new DOMException('Витрина закрыта.', 'AbortError');
   if (!data || typeof data!=='object') {
     if (response.status===429) throw Error('Слишком много запросов. Повторите действие через несколько секунд.');
     if (response.status===401 || response.redirected) throw Error('Войдите в систему ещё раз.');
     throw Error('Сервер не подтвердил действие. Повторите попытку.');
   }
   if (!response.ok||data.error) {
     const {message,code,details}=data.error??{};
     throw Object.assign(Error(message||'Ошибка запроса.'),{code,details});
   }
   observeResponse?.(response);
   return data;
 }
 function button(text,fn,primary=false){const b=el('button','btn'+(primary?' btn-primary':''),text);b.type='button';b.onclick=()=>Promise.resolve().then(fn).catch(error);return b;}
 function input(label,type='text',value=''){const wrap=el('label','ws-field',label),field=el('input','ws-input');field.type=type;field.value=value;wrap.append(field);return{wrap,field};}
 function select(label,options,value=''){const wrap=el('label','ws-field',label),selected=options.find(o=>String(o.value)===String(value)),s=window.VitrineSelect.create(options.map(o=>({value:o.label,label:o.label})),selected?.label||'');wrap.append(s.element);return{wrap,field:{get value(){return String(options.find(o=>o.label===s.field.value)?.value??'');}}};}
 function appendTableRows(body,rows) {
   for (const row of rows) {
     const tr=el('tr');
     for (const value of row) {
       const td=el('td');
       td.append(value instanceof Node ? value : document.createTextNode(String(value??'—')));
       tr.append(td);
     }
     body.append(tr);
   }
 }
 function table(headers,rows) {
   const wrap=el('div','ws-scroll'),t=el('table','ws-table'),head=el('thead'),header=el('tr');
   headers.forEach(title=>header.append(el('th','',title)));
   head.append(header);
   t.append(head);
   wrap.append(t);
   if (rows) {
     const body=el('tbody');
     appendTableRows(body,rows);
     t.append(body);
     if (!rows.length) wrap.append(el('div','ws-empty','Записей пока нет.'));
   }
   return wrap;
 }
 if (root.dataset?.vitrineAnalytics!==undefined) {
   const analytics=window.WorkspaceAnalytics.create({root,api,el,table,button,select,activityDuration,error});
   const ready=analytics().catch(error);
   window.VitrinePageNavigation?.waitFor(ready);
   return;
 }
 if (root.hasAttribute('data-vitrine-ip-reports')) {
   const {attachColumns,attachDivider,flushWidths}=window.WorkspaceAnalyticsColumns.create(api,error);
   // A hard reload can request the document before the outgoing page's keepalive POST.
   // Carry only the affected scope names across that navigation, never the values.
   const pendingKey='ip-widths:'+window.DltkPaths.base+':'+document.querySelector('meta[name="vitrine-navigation-account"]').content;
   let interrupted=[];
   try {
     interrupted=JSON.parse(sessionStorage.getItem(pendingKey)||'[]');
     sessionStorage.removeItem(pendingKey);
   } catch { /* Storage is optional. */ }
   const initialWidths=element=>{
     const {ipWidths,ipColumnLayout,ipMonthDivider}=element.dataset;
     if (Array.isArray(interrupted) && interrupted.includes(ipColumnLayout||ipMonthDivider)) return undefined;
     return ipWidths ? JSON.parse(ipWidths) : undefined;
   };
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
     attachColumns({scope:wrap.dataset.ipColumnLayout,initialWidths:initialWidths(wrap),wrap,columns,headers,weights,editable,
       minimumTableWidth,minimumColumnWidths});
   }
   // The next page reads preferences during rendering. Finish outstanding edits first.
   let navigation=0;
   function navigateAfterSave(go) {
     const ticket=++navigation;
     let {pending}=flushWidths(true);
     if (!pending) return false;
     const finish=async ()=>{
       // Edits can continue while another column is being saved.
       while (pending) {
         if (!await pending || ticket!==navigation) return;
         pending=flushWidths().pending;
       }
       go();
     };
     finish().catch(error);
     return true;
   }
   window.addEventListener('pagehide',()=>{
     const scopes=flushWidths().scopes;
     if (scopes.length) {
       try { sessionStorage.setItem(pendingKey,JSON.stringify(scopes)); } catch { /* Storage is optional. */ }
     }
   });
   const gutter=root.querySelector('[data-ip-month-divider]');
   if (gutter) {
     const container=gutter.parentElement;
     attachDivider({scope:gutter.dataset.ipMonthDivider,initialWidths:initialWidths(gutter),container,gutter,
       list:gutter.previousElementSibling,editable});
     const panel=gutter.nextElementSibling;
     const close=panel.querySelector('[data-ip-month-close]');
     const closePanel=()=>location.replace(close.href);
     close.addEventListener('click',event=>{
       if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
       event.preventDefault();
       if (!navigateAfterSave(closePanel)) closePanel();
     });
     root.addEventListener('keydown',event=>{
       if (event.key!=='Escape' || event.defaultPrevented) return;
       event.preventDefault();
       if (!navigateAfterSave(closePanel)) closePanel();
     });
     panel.querySelector('h2').focus();
   } else if (location.hash.startsWith('#ip-month-')) {
     const monthLink=document.getElementById(location.hash.slice(1));
     if (root.contains(monthLink)) monthLink.focus({preventScroll:true});
   }
   root.addEventListener('click',event=>{
     if (event.defaultPrevented || event.button!==0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
     const link=event.target.closest('a[href]');
     if (!link || link.target || link.hasAttribute('download')) return;
     if (navigateAfterSave(()=>location.assign(link.href))) event.preventDefault();
   });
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
 const activityGroupLabels=new Map([
   ['managers','Менеджеры'],['logists','Логисты'],['dispatchers','Диспетчеры'],
 ]);
 function activityHourLabel(hour) { return String(hour).padStart(2,'0')+':00'; }
 function activityGroupMark(group) {
   const mark=el('span','ws-activity-chart-swatch');
   mark.dataset.activityGroup=group;
   mark.setAttribute('aria-hidden','true');
   return mark;
 }
 function activityHourlyChart(day,title,{step=15,legend,openHour}={}) {
   const figure=el('figure','ws-activity-chart');
   const caption=el('figcaption','',title);
   const scales=el('div','ws-activity-chart-scales');
   const minutes=el('div','ws-activity-chart-minutes');
   const plot=el('div','ws-activity-chart-plot');
   const times=el('div','ws-activity-chart-times');
   const maxSeconds=step*4*60;
   const totals=day.map(segments=>segments.reduce((total,segment)=>total+segment.seconds,0));
   const dailyTotal=totals.reduce((total,seconds)=>total+seconds,0);
   const selected=el('div','ws-muted',dailyTotal || !openHour
     ? 'Итого за день · '+activityDuration(dailyTotal) : 'За эту дату время работы не зафиксировано.');
   selected.setAttribute('aria-live','polite');
   minutes.setAttribute('aria-hidden','true');
   times.setAttribute('aria-hidden','true');
   for (let tick=4;tick>=0;tick--) minutes.append(el('span','',tick*step+(tick===4?' мин':'')));
   for (let hour=0;hour<=24;hour+=4) times.append(el('span','',activityHourLabel(hour)));
   day.forEach((segments,hour)=>{
     const seconds=totals[hour];
     if (seconds===0) {
       plot.append(el('span'));
       return;
     }
     const label=activityHourLabel(hour)+'–'+activityHourLabel(hour+1)+' · '+activityDuration(seconds);
     const bar=el('button','ws-activity-chart-bar');
     const fill=el('span','ws-activity-chart-fill');
     bar.type='button';
     const groupTimes=segments.filter(segment=>segment.group).map(({group,seconds})=>
       activityGroupLabels.get(group)+' · '+activityDuration(seconds));
     bar.title=[label,...groupTimes].join('\n');
     bar.setAttribute('aria-label',[label,...groupTimes].join(', '));
     bar.style.setProperty('--hour-use',(seconds/maxSeconds*100)+'%');
     for (const {group,seconds:segmentSeconds} of segments) {
       const segment=el('span','ws-activity-chart-segment');
       if (group) segment.dataset.activityGroup=group;
       segment.style.setProperty('--segment-seconds',String(segmentSeconds));
       fill.append(segment);
     }
     fill.setAttribute('aria-hidden','true');
     bar.append(fill);
     if (openHour) bar.setAttribute('aria-haspopup','dialog');
     bar.addEventListener('click',()=>{
       if (openHour) openHour(hour,label,bar);
       else selected.textContent=label;
     });
     plot.append(bar);
   });
   scales.append(minutes,plot,times);
   figure.append(caption);
   if (legend) figure.append(legend);
   figure.append(scales,selected);
   return figure;
 }
 function activityDayChart(hours,date) {
   const day=Array.from({length:24},()=>[]);
   for (const hour of hours) {
     if (hour.hour.startsWith(date+' ')) {
       day[Number(hour.hour.slice(11,13))].push({seconds:hour.readingSeconds+hour.activeSeconds});
     }
   }
   return activityHourlyChart(day,'Время в системе · '+activityLocalDate(date));
 }
 function activityGroupChart(groups,date) {
   const legend=el('ul','ws-activity-chart-legend');
   const day=Array.from({length:24},()=>[]);
   for (const [group,title] of activityGroupLabels) {
     const item=el('li');
     item.append(activityGroupMark(group),title);
     legend.append(item);
     const members=groups.get(group);
     day.forEach((segments,hour)=>{
       const seconds=members.reduce((total,employee)=>total+employee.dayHours[hour],0);
       if (seconds) segments.push({group,seconds});
     });
   }
   const peak=Math.max(...day.map(segments=>segments.reduce((total,segment)=>total+segment.seconds,0)));
   const step=15*Math.max(1,Math.ceil(peak/3600));
   const displayDate=activityLocalDate(date);
   const chart=activityHourlyChart(day,'Время в системе по отделам · '+displayDate+' · МСК',{
     step,legend,
     openHour(hour,label,bar) {
       const {d,b}=modal(label);
       d.addEventListener('close',()=>{if (bar.isConnected) bar.focus();},{once:true});
       const rows=[];
       for (const [group,members] of groups) {
         for (const employee of members) {
           const seconds=employee.dayHours[hour];
           if (seconds) rows.push([employee.name,activityGroupLabels.get(group),activityDuration(seconds)]);
         }
       }
       b.append(el('p','ws-muted',displayDate+' · МСК'),table(['Сотрудник','Отдел','Время в системе'],rows));
     },
   });
   chart.classList.add('ws-activity-chart-overview');
   return chart;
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
 function activityTotalsRow(label,employees) {
   let total=0,reading=0,active=0,operations=0;
   for (const employee of employees) {
     total+=employee.totalSeconds;
     reading+=employee.readingSeconds;
     active+=employee.activeSeconds;
     operations+=employee.operations;
   }
   const row=el('tr');
   const heading=el('th','',label);
   heading.scope='row';
   row.append(heading,el('td'));
   for (const value of [activityDuration(total),activityDuration(reading),activityDuration(active),operations]) {
     row.insertCell().append(el('strong','',value));
   }
   return row;
 }
 function activityReportTable(groups,query,dates) {
   const headers=['Сотрудник','Роль','Итого работа в системе','Просмотр таблиц','Активное время','Операции'];
   const visible=[...groups.values()].flat();
   const wrap=table(headers,visible.length ? undefined : []);
   const report=wrap.querySelector('table');
   for (const [group,members] of groups) {
     if (!members.length) continue;
     const title=activityGroupLabels.get(group);
     const body=report.createTBody();
     const heading=el('th','',title);
     heading.scope='rowgroup';
     heading.colSpan=headers.length;
     body.insertRow().append(heading);
     appendTableRows(body,members.map(employee=>[employee.name,employee.roles.join(', ') || '—',
       activityTimeButton(employee,query,dates),activityDuration(employee.readingSeconds),
       activityDuration(employee.activeSeconds),activityOperationButton(employee)]));
     const subtotal=activityTotalsRow('Итого · '+title,members);
     subtotal.classList.add('ws-activity-subtotal');
     body.append(subtotal);
   }
   report.createTFoot().append(activityTotalsRow('ИТОГО',visible));
   return wrap;
 }
 async function activity() {
   const toolbar=el('div','ws-toolbar analytics-period');
   toolbar.dataset.analyticsToolbar='';
   toolbar.setAttribute('role','group');
   toolbar.setAttribute('aria-label','Период активности, МСК');
   const holder=el('div');
   let generation=0;
   const period=window.WorkspaceReportPeriod;
   root.replaceChildren(toolbar,holder);
   function readSelection() {
     const current=new URLSearchParams(location.search);
     if (current.has('period') && !current.has('analyticsPeriod')) current.set('analyticsPeriod',current.get('period'));
     period.restore(current,'activity');
     return Object.fromEntries(current);
   }
   async function load({date,analyticsPeriod='day',analyticsTo},focus) {
     const request=++generation;
     const query=new URLSearchParams({analyticsPeriod});
     if (date) query.set('date',date);
     if (analyticsPeriod==='custom' && analyticsTo) query.set('analyticsTo',analyticsTo);
     const report=await api('employee-activity?'+query);
     if (request!==generation) return;
     query.set('date',report.date);
     const next=new URLSearchParams(location.search);
     next.delete('period');
     next.delete('analyticsFrom');
     next.delete('analyticsTo');
     query.forEach((value,key)=>next.set(key,value));
     period.remember(next,'activity');
     const url=location.pathname+'?'+next+location.hash;
     if (url!==location.pathname+location.search+location.hash) {
       if (focus) window.history.pushState(null,'',url);
       else window.history.replaceState(window.history.state,'',url);
     }
     period.render(toolbar,report,{allowDay:true,onChange:load,focus});
     const dates=report.from===report.to ? activityLocalDate(report.from) : activityLocalDate(report.from)+' – '+activityLocalDate(report.to);
     holder.replaceChildren();
     if (!report.hasCoverage) {
       holder.append(el('p','ws-empty',report.startedAt
         ? 'За этот период данных нет. Сбор начат '+time(report.startedAt)+'.'
         : 'Сбор активности ещё не включён.'));
       return;
     }
     if (report.startedAt.slice(0,10)>=report.from && report.startedAt.slice(0,10)<=report.to) {
       holder.append(el('p','ws-empty','Сбор данных в этом периоде начат '+time(report.startedAt)+'.'));
     }
     const groups=new Map([...activityGroupLabels.keys()].map(group=>[group,[]]));
     for (const employee of report.employees) groups.get(employee.group)?.push(employee);
     holder.append(activityGroupChart(groups,report.date),activityReportTable(groups,query,dates));
   }
   window.addEventListener('popstate',()=>load(readSelection()).catch(error));
   await load(readSelection());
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
