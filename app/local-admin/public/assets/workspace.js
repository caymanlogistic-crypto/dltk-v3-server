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
   const response=await fetch(window.DltkPaths.path('/api/workspace/'+path),{credentials:'same-origin',...(body===undefined?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)})});
   const data=await response.json();
   if (!usable()) throw new DOMException('Витрина закрыта.', 'AbortError');
   if (!response.ok||data.error) throw Error(data.error?.message||'Ошибка запроса.');
   return data;
 }
 function button(text,fn,primary=false){const b=el('button','btn'+(primary?' btn-primary':''),text);b.type='button';b.onclick=()=>Promise.resolve().then(fn).catch(error);return b;}
 function input(label,type='text',value=''){const wrap=el('label','ws-field',label),field=el('input','ws-input');field.type=type;field.value=value;wrap.append(field);return{wrap,field};}
 function select(label,options,value=''){const wrap=el('label','ws-field',label),selected=options.find(o=>String(o.value)===String(value)),s=window.VitrineSelect.create(options.map(o=>({value:o.label,label:o.label})),selected?.label||'');wrap.append(s.element);return{wrap,field:{get value(){return String(options.find(o=>o.label===s.field.value)?.value??'');}}};}
 function table(headers,rows){const wrap=el('div','ws-scroll'),t=el('table','ws-table'),head=el('thead'),hr=el('tr');headers.forEach(h=>hr.append(el('th','',h)));head.append(hr);t.append(head);const body=el('tbody');rows.forEach(row=>{const tr=el('tr');row.forEach(v=>{const td=el('td');td.append(v instanceof Node?v:document.createTextNode(String(v??'—')));tr.append(td);});body.append(tr);});t.append(body);wrap.append(t);if(!rows.length)wrap.append(el('div','ws-empty','Записей пока нет.'));return wrap;}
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
   const titles={history:'Журнал изменений',catalogs:'Справочники',reports:'Сводные'};
   document.getElementById('ws-title').textContent=titles[section]||titles.history;
   for (const a of document.querySelectorAll('.ws-sections a')) {
     if (new URL(a.href).searchParams.get('section')===section) a.setAttribute('aria-current','page');
   }
   await({history,catalogs,reports}[section]||history)();
 }
 window.addEventListener('workspace:event',event=>{if(['preferences.changed','grid.layout.changed','grid.color_default.changed','undo.available'].includes(event.detail?.event))return;clearTimeout(liveTimer);liveTimer=setTimeout(()=>{if(!document.querySelector('dialog[open]'))Promise.resolve(liveRefresh?.()).catch(error);},200);});
 start().catch(error);
})();
