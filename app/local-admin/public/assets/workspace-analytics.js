/* Weekly Avtovyvoz report and its drill-downs. */
(() => {
  'use strict';

  const tabs = {
    summary: 'Сводка', activity: 'Работа в ЛК', exceptions: 'Исключения по марже',
    clients: 'Клиенты', managers: 'Менеджеры', logists: 'Логисты', terminals: 'Терминальная экономика'
  };
  const summaries = ['completed','income','cost','margin','operations','invoices','incomplete'];
  const dateFormat = new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',day:'2-digit',month:'2-digit',year:'numeric'});
  const dateLabel = value => dateFormat.format(new Date(value+'T12:00:00+03:00'));
  const drillKeys = ['primary','secondary','loadingDay','trip','view','side','activityHourDay','detailPage'];
  const weekdays = ['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'];
  const columnWeights = {
    'Рейс':6,'Рейсов':7,'Клиентов':7,'Всего рейсов':8,'Сдано рейсов':8,'Операций':8,
    'День загрузки':14,'День, МСК':24,'Контейнер':15,'Клиент':16,'Постановка':16,'Расчёт ТО':16,
    'Менеджер':18,'Логист':18,'Сотрудник':18,'Отдел':16,'Перевозчик':18
  };

  window.WorkspaceAnalytics = {
    create({root,api,el,button,select,activityDuration,error}) {
      const toolbar = document.querySelector('[data-analytics-toolbar]');
      const nav = document.querySelector('[data-analytics-tabs]');
      let params = new URLSearchParams(location.search);
      let sequence = 0;

      function mainQuery(state, report) {
        const query = new URLSearchParams({report});
        if (state.has('date')) query.set('date',state.get('date'));
        for (const key of ['page','filter']) {
          if (state.has(key)) query.set(key,state.get(key));
        }
        if (report==='activity') {
          const primary = state.get('primary');
          const scope = state.get('activityScope') || (primary && !/^[0-9]+$/.test(primary) ? 'departments' : 'employees');
          query.set('activityScope',scope);
          if (state.has('activityDay')) query.set('activityDay',state.get('activityDay'));
        }
        return query;
      }

      function panelQuery(state, report) {
        const query = mainQuery(state,report);
        query.delete('page');
        for (const key of ['primary','secondary','loadingDay','activityHourDay']) {
          if (state.has(key)) query.set(key,state.get(key));
        }
        if (state.has('trip') || report==='trip') {
          query.set('report','trip');
          for (const key of ['trip','view','side']) {
            if (state.has(key)) query.set(key,state.get(key));
          }
        }
        if (state.has('detailPage')) query.set('page',state.get('detailPage'));
        return query;
      }

      async function load(next = params, {push = false, focus} = {}) {
        const request = ++sequence;
        const report = next.get('report') || 'summary';
        const tab = Object.hasOwn(tabs,report) ? report : 'summary';
        const hasPanel = tab!==report || next.has('primary') || next.has('loadingDay') || next.has('trip');
        try {
          const [data,extra] = await Promise.all([
            api('analytics?'+mainQuery(next,tab)),
            hasPanel ? api('analytics?'+panelQuery(next,report)) : null
          ]);
          if (request!==sequence) return;
          params = new URLSearchParams(next);
          for (const key of ['period','section','activityPeriod']) params.delete(key);
          params.set('date',data.date);
          const url = location.pathname+'?'+params;
          if (push && url!==location.pathname+location.search) history.pushState(null,'',url);
          else if (!push && url!==location.pathname+location.search) history.replaceState(null,'',url);
          render(data,tab,report,extra?.detail,focus);
        } catch (failure) {
          if (request===sequence) throw failure;
        }
      }

      function go(change, focus) {
        const next = new URLSearchParams(params);
        change(next);
        return load(next,{push:true,focus});
      }

      function reportParams(report) {
        const next = new URLSearchParams({date:params.get('date')});
        if (report!=='summary') next.set('report',report);
        return next;
      }

      function openRow(query, location) {
        return go(next => {
          if (query.report && query.report!=='trip') {
            for (const key of [...drillKeys,'page','filter']) next.delete(key);
            next.set('report',query.report);
            if (query.filter) next.set('filter',query.filter);
          } else {
            for (const key of location==='main' ? drillKeys : ['trip','view','side','activityHourDay','detailPage']) next.delete(key);
            for (const [key,value] of Object.entries(query)) {
              if (key!=='report') next.set(key,value);
            }
          }
        },Object.hasOwn(tabs,query.report) ? 'main' : 'panel');
      }

      function back(report) {
        return go(next => {
          if (next.has('trip') && report!=='trip') {
            for (const key of ['trip','view','side','detailPage']) next.delete(key);
          } else if (next.has('activityHourDay')) {
            next.delete('activityHourDay');
            next.delete('detailPage');
          } else if (next.has('secondary') && Object.hasOwn(tabs,report)) {
            next.delete('secondary');
            next.delete('detailPage');
          } else {
            for (const key of drillKeys) next.delete(key);
            if (!Object.hasOwn(tabs,report)) {
              next.delete('report');
              next.delete('filter');
            }
          }
        },'restore');
      }

      function renderPeriod(data) {
        function arrow(direction,glyph,label) {
          const value = data.weeks[direction];
          const control = button(glyph,() => go(next => {
            for (const key of [...drillKeys,'page']) next.delete(key);
            if (next.get('report')==='trip') next.delete('report');
            next.set('date',value);
          },direction));
          control.classList.add('btn-icon','analytics-week-arrow');
          control.dataset.weekDirection = direction;
          control.setAttribute('aria-label',label);
          control.disabled = value===null;
          return control;
        }
        const range = el('strong','analytics-week','с '+dateLabel(data.from)+' по '+dateLabel(data.to));
        range.tabIndex = -1;
        range.setAttribute('role','status');
        toolbar.replaceChildren(arrow('previous','‹','Предыдущая неделя'),range,arrow('next','›','Следующая неделя'));
      }

      function renderActivityControls(data) {
        const controls = el('div','ws-toolbar');
        const scope = select('Разрез',[
          {value:'employees',label:'По сотрудникам'},{value:'departments',label:'По отделам'}
        ],data.activityScope);
        const monday = new Date(data.from+'T00:00:00Z');
        const days = weekdays.map((weekday,index) => {
          const date = new Date(monday);
          date.setUTCDate(date.getUTCDate()+index);
          return {value:String(index+1),label:weekday+' · '+dateLabel(date.toISOString().slice(0,10))};
        });
        const day = select('Период активности',[{value:'',label:'Вся неделя'},...days],data.activityDay??'');
        for (const [name,choice] of [['activityScope',scope],['activityDay',day]]) {
          choice.wrap.dataset.activityControl = name;
          choice.wrap.addEventListener('change',() => go(next => {
            for (const key of [...drillKeys,'page']) next.delete(key);
            next.set('activityScope',scope.field.value);
            if (day.field.value) next.set('activityDay',day.field.value);
            else next.delete('activityDay');
          },name).catch(error));
          controls.append(choice.wrap);
        }
        return controls;
      }

      function externalLink(cell) {
        const link = el('a','vitrine-tariff-back',cell.text);
        link.href = window.DltkPaths.path(cell.href);
        return link;
      }

      function rowSelection(query, location) {
        if (query.report==='trip') {
          return ['trip','view','side'].every(key => params.get(key)===(query[key]??null));
        }
        if (query.report) return params.get('report')===query.report;
        if (query.loadingDay) return params.get('loadingDay')===query.loadingDay;
        if (query.activityHourDay) return params.get('activityHourDay')===query.activityHourDay;
        const key = location==='main' ? 'primary' : 'secondary';
        return Object.hasOwn(query,key) && params.get(key)===query[key];
      }

      function renderTable(detail, location, rowHeaders = false) {
        const wrap = el('div','ws-scroll analytics-table');
        wrap.tabIndex = 0;
        wrap.setAttribute('role','region');
        wrap.setAttribute('aria-label',detail.title);
        const table = el('table','ws-table');
        const columns = el('colgroup');
        const weights = detail.headers.map((label,index) => index===0 && label==='День загрузки'
          ? 24 : columnWeights[label]??12);
        const totalWeight = weights.reduce((sum,weight) => sum+weight,0);
        for (const weight of weights) {
          const column = el('col');
          column.style.setProperty('--analytics-column-width',100*weight/totalWeight+'%');
          columns.append(column);
        }
        table.append(columns);
        const head = el('thead');
        const header = el('tr');
        detail.headers.forEach((label,index) => {
          const th = el('th',detail.numericColumns.includes(index) ? 'analytics-amount' : '');
          th.scope = 'col';
          th.title = label;
          th.append(el('span','vitrine-column-label',label));
          header.append(th);
        });
        head.append(header);
        if (detail.headers.length) table.append(head);
        function renderRow(row, isFooter = false) {
          const tr = el('tr');
          let labelSpan = 1;
          if (isFooter) {
            while (labelSpan<row.length && row[labelSpan]==='') ++labelSpan;
          }
          row.forEach((value,index) => {
            if (index>0 && index<labelSpan) return;
            const td = el((rowHeaders || isFooter) && index===0 ? 'th' : 'td');
            if (td.tagName==='TH') td.scope = 'row';
            if (index===0 && labelSpan>1) td.colSpan = labelSpan;
            const numericColumn = detail.numericColumns.includes(index);
            if (numericColumn || typeof value==='string' && /(?: ₽| %)$/.test(value)) td.className = 'analytics-amount';
            if (value && typeof value==='object') {
              if (value.href) td.append(externalLink(value));
              if (value.query) {
                const link = button(value.text,() => openRow(value.query,location));
                link.className = 'vitrine-tariff-back analytics-text-button';
                if (!Object.hasOwn(tabs,value.query.report)) link.setAttribute('aria-controls','analytics-panel');
                const selected = rowSelection(value.query,location);
                link.setAttribute('aria-expanded',String(selected));
                tr.className = selected ? 'analytics-selectable is-selected' : 'analytics-selectable';
                tr.onclick = event => {
                  if (!event.target.closest('button,a') && !window.getSelection()?.toString()) link.click();
                };
                td.append(link);
              }
              td.title = value.text;
              if (td.firstElementChild) td.firstElementChild.title = value.text;
            } else {
              const duration = detail.durationColumns?.includes(index);
              td.textContent = duration && value!=null ? activityDuration(value)
                : value==null || !isFooter && value==='' ? '—' : value;
              if (td.textContent && td.textContent!=='—') td.title = td.textContent;
            }
            tr.append(td);
          });
          return tr;
        }
        if (detail.rowGroups?.length) {
          let offset = 0;
          for (const group of detail.rowGroups) {
            const body = el('tbody');
            const heading = el('tr','analytics-group-heading');
            const cell = el('th','',group.title);
            cell.scope = 'rowgroup';
            cell.colSpan = detail.headers.length;
            cell.title = group.title;
            heading.append(cell);
            body.append(heading);
            for (const row of detail.rows.slice(offset,offset+group.count)) body.append(renderRow(row));
            if (group.footer) {
              const subtotal = renderRow(group.footer,true);
              subtotal.className = 'analytics-group-subtotal';
              body.append(subtotal);
            }
            offset += group.count;
            table.append(body);
          }
        } else {
          const body = el('tbody');
          for (const row of detail.rows) body.append(renderRow(row));
          if (!detail.rows.length) {
            const row = el('tr');
            const activityDay = params.get('report')==='activity' &&
              (params.has('activityDay') || location==='panel' && params.has('activityHourDay'));
            let message = 'За выбранную неделю записей нет.';
            if (activityDay) message = 'За выбранный день время работы не зафиксировано.';
            else if (location==='panel' && params.has('loadingDay')) message = 'За выбранный день рейсов нет.';
            const cell = el('td','ws-empty',message);
            cell.colSpan = detail.headers.length;
            row.append(cell);
            body.append(row);
          }
          table.append(body);
        }
        const footer = el('tfoot');
        footer.append(renderRow(detail.footer,true));
        table.append(footer);
        wrap.append(table);
        return wrap;
      }

      function renderReport(detail, location, report, activityData) {
        const part = el(location==='panel' ? 'aside' : 'section',location==='panel' ? 'analytics-panel' : 'analytics-list');
        const heading = el('h2','',detail.title);
        heading.id = 'analytics-'+location+'-title';
        heading.tabIndex = -1;
        part.setAttribute('aria-labelledby',heading.id);
        const title = el('header','analytics-report-heading');
        title.append(heading);
        if (location==='panel') {
          part.id = 'analytics-panel';
          const control = button(params.has('trip') &&
            (params.has('primary') || params.has('loadingDay') || summaries.includes(report)) ||
            params.has('secondary') || params.has('activityHourDay')
            ? 'Назад' : 'Закрыть',() => back(report));
          control.classList.add('btn-toolbar');
          title.append(control);
        }
        part.append(title);
        if (activityData) part.append(renderActivityControls(activityData));
        if (detail.note) part.append(el('p','ws-muted analytics-note',detail.note));
        const tools = el('div','ws-toolbar');
        if (detail.options) {
          const choice = select('Выборка',Object.entries(detail.options).map(([value,label]) => ({value,label})),detail.selectedOption);
          tools.append(choice.wrap,button('Показать выборку',() => go(next => {
            next.set('filter',choice.field.value);
            for (const key of [...drillKeys,'page']) next.delete(key);
          },location)));
        }
        for (const link of detail.links??[]) tools.append(externalLink(link));
        if (tools.childElementCount) part.append(tools);
        part.append(renderTable(detail,location));
        if (detail.appendix) {
          part.append(el('h3','analytics-appendix-title',detail.appendix.title),renderTable(detail.appendix,location,true));
        }
        if (detail.pages>1) {
          const pages = el('div','ws-toolbar analytics-pages');
          const page = number => go(next => {
            if (location==='main') {
              for (const key of drillKeys) next.delete(key);
            }
            next.set(location==='main' ? 'page' : 'detailPage',number);
          },location);
          if (detail.page>1) pages.append(button('Предыдущая страница',() => page(detail.page-1)));
          pages.append(el('span','ws-muted','Страница '+detail.page+' из '+detail.pages+' · записей '+detail.count));
          if (detail.page<detail.pages) pages.append(button('Следующая страница',() => page(detail.page+1)));
          part.append(pages);
        }
        return part;
      }

      function renderTabs(data,tab) {
        const items = [];
        for (const [key,label] of Object.entries(tabs)) {
          if (!Object.hasOwn(data.labels,key)) continue;
          const text = key==='exceptions' ? label+' ('+data.cards.exceptions[0]+')' : label;
          const control = el('a','vitrine-tariff-back analytics-tab');
          const next = reportParams(key);
          control.href = location.pathname+'?'+next;
          if (tab===key) {
            control.setAttribute('aria-current','page');
            control.append(el('strong','',text));
          } else {
            control.textContent = text;
          }
          control.onclick = event => {
            if (event.button!==0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
            event.preventDefault();
            load(next,{push:true,focus:'main'}).catch(error);
          };
          const group = el('span','vitrine-catalog-actions');
          if (items.length) {
            const separator = el('span','cell-muted','│');
            separator.setAttribute('aria-hidden','true');
            group.append(separator);
          }
          group.append(control);
          items.push(group);
        }
        nav.replaceChildren(...items);
      }

      function render(data,tab,report,panel,focus) {
        renderPeriod(data);
        renderTabs(data,tab);
        const layout = el('div',panel ? 'analytics-layout has-panel' : 'analytics-layout');
        layout.append(renderReport(data.detail,'main',report,tab==='activity' ? data : null));
        if (panel) layout.append(renderReport(panel,'panel',report));
        else {
          const emptyPanel = el('div');
          emptyPanel.id = 'analytics-panel';
          emptyPanel.hidden = true;
          layout.append(emptyPanel);
        }
        root.replaceChildren(layout);
        if (focus==='panel') root.querySelector('#analytics-panel-title')?.focus();
        if (focus==='main') (root.querySelector('#analytics-main-title')??nav.querySelector('[aria-current]'))?.focus();
        if (focus==='previous' || focus==='next') {
          (toolbar.querySelector('[data-week-direction="'+focus+'"]:enabled')??toolbar.querySelector('.analytics-week'))?.focus();
        }
        if (focus==='activityScope' || focus==='activityDay') {
          root.querySelector('[data-activity-control="'+focus+'"] [role="combobox"]')?.focus();
        }
        if (focus==='restore') {
          const selected = root.querySelector('.analytics-panel .is-selected button, .analytics-layout > :first-child .is-selected button');
          (selected??root.querySelector('#analytics-panel-title, #analytics-main-title')??nav.querySelector('[aria-current]'))?.focus();
        }
      }

      window.addEventListener('popstate',() => load(new URLSearchParams(location.search),{focus:'restore'}).catch(error));
      return () => load();
    }
  };
})();
