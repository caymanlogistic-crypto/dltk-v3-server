/* Weekly Avtovyvoz report and its drill-downs. */
(() => {
  'use strict';

  const tabs = {
    summary: 'Сводка', activity: 'Работа в ЛК',
    clients: 'Клиенты', carriers: 'Перевозчики', managers: 'Менеджеры', logists: 'Логисты',
    'logist-transfers': 'Кто за кого работает', terminals: 'Терминальная экономика',
    exceptions: 'Исключения по марже', 'expense-attempts': 'Подбор ставки'
  };
  const summaries = ['completed','income','cost','margin','operations','invoices','incomplete'];
  const dateFormat = new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',day:'2-digit',month:'2-digit',year:'numeric'});
  const dateLabel = value => dateFormat.format(new Date(value+'T12:00:00+03:00'));
  const tripKeys = ['trip','view','side','cardView','transfer'];
  const drillKeys = ['primary','secondary','loadingDay',...tripKeys,'activityDate','activityHourDay','detailPage'];
  const columnWeights = {
    'Рейс':6,'Рейсов':7,'Клиентов':7,'Всего рейсов':8,'Сдано рейсов':8,'Операций':8,
    'День загрузки':14,'День, МСК':24,'Контейнер':15,'Клиент':16,'Постановка':16,'Расчёт ТО':16,
    'Менеджер':18,'Логист':18,'Сотрудник':18,'Отдел':16,'Перевозчик':18,'Услуга и сторона':22,'Номер счёта':14
  };

  window.WorkspaceAnalytics = {
    create({root,api,el,button,select,activityDuration,error}) {
      const toolbar = document.querySelector('[data-analytics-toolbar]');
      const nav = document.querySelector('[data-analytics-tabs]');
      const marginCatalogUrl = document.querySelector('[data-analytics-margin-catalog]')?.dataset.analyticsMarginCatalog;
      const marginMenu = document.querySelector('[data-analytics-margin-menu]');
      let params = new URLSearchParams(location.search);
      const openMarginRules = params.get('editMarginRules')==='1';
      params.delete('editMarginRules');
      let sequence = 0;

      function openMarginCatalog(trigger,focus) {
        window.VitrineQuickCatalog.open(marginCatalogUrl,() => {
          trigger.focus();
          if (params.get('report')==='exceptions') load(params,{focus}).catch(error);
        });
      }

      marginMenu?.addEventListener('click',() => {
        const folder = marginMenu.closest('details');
        const trigger = folder.querySelector('summary');
        folder.open = false;
        trigger.focus();
        openMarginCatalog(trigger);
      });

      function mainQuery(state, report) {
        const query = new URLSearchParams({report});
        if (state.has('date')) query.set('date',state.get('date'));
        for (const key of ['page','filter']) {
          if (state.has(key)) query.set(key,state.get(key));
        }
        return query;
      }

      function panelQuery(state, report) {
        const query = mainQuery(state,report);
        query.delete('page');
        for (const key of ['primary','secondary','loadingDay','activityDate','activityHourDay']) {
          if (state.has(key)) query.set(key,state.get(key));
        }
        if (state.has('trip') || report==='trip') {
          query.set('report','trip');
          for (const key of tripKeys) {
            if (state.has(key)) query.set(key,state.get(key));
          }
        }
        if (state.has('detailPage')) query.set('page',state.get('detailPage'));
        return query;
      }

      async function load(next = params, {push = false, focus} = {}) {
        const request = ++sequence;
        const started = performance.now();
        let response, panelResponse;
        const report = next.get('report') || 'summary';
        next = new URLSearchParams(next);
        if (report==='activity') {
          const primary = next.get('primary');
          if (next.get('activityScope')==='departments' || (primary!==null && !/^[0-9]+$/.test(primary))) {
            for (const key of [...drillKeys,'page']) next.delete(key);
          } else if (next.has('activityDay')) {
            next.delete('detailPage');
          }
          next.delete('activityScope');
          next.delete('activityDay');
        }
        const tab = Object.hasOwn(tabs,report) ? report : 'summary';
        const hasPanel = tab!==report || ['primary','loadingDay','activityDate','trip'].some(key => next.has(key));
        try {
          const [data,extra] = await Promise.all([
            api('analytics?'+mainQuery(next,tab), undefined, value => { response = value; }),
            hasPanel ? api('analytics?'+panelQuery(next,report), undefined, value => { panelResponse = value; }) : null
          ]);
          if (request!==sequence) return;
          params = new URLSearchParams(next);
          for (const key of ['period','section','activityPeriod']) params.delete(key);
          params.set('date',data.date);
          const url = location.pathname+'?'+params;
          if (push && url!==location.pathname+location.search) history.pushState(null,'',url);
          else if (!push && url!==location.pathname+location.search) history.replaceState(null,'',url);
          const renderStarted = performance.now();
          render(data,tab,report,extra?.detail,focus);
          window.DltkPerformance?.reportPaint?.(panelResponse ?? response,started,renderStarted,() => request===sequence);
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
            for (const key of location==='main' ? drillKeys : [...tripKeys,'activityHourDay','detailPage']) next.delete(key);
            for (const [key,value] of Object.entries(query)) {
              if (key!=='report') next.set(key,value);
            }
          }
        },Object.hasOwn(tabs,query.report) ? 'main' : 'panel');
      }

      function back(report) {
        return go(next => {
          if (next.has('trip') && report!=='trip') {
            for (const key of [...tripKeys,'detailPage']) next.delete(key);
          } else if (next.has('activityHourDay')) {
            next.delete('activityHourDay');
            next.delete('detailPage');
          } else if (next.has('activityDate') && next.has('primary')) {
            for (const key of ['primary','secondary','detailPage']) next.delete(key);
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

      function rowSelection(query, location) {
        if (query.report==='trip') {
          return ['trip','view','side','transfer'].every(key => params.get(key)===(query[key]??null));
        }
        if (query.report) return params.get('report')===query.report;
        if (query.loadingDay) return params.get('loadingDay')===query.loadingDay;
        if (query.activityDate) return params.get('activityDate')===query.activityDate;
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
              const link = button(value.text,() => openRow(value.query,location));
              link.className = 'vitrine-tariff-back analytics-text-button';
              if (!Object.hasOwn(tabs,value.query.report)) link.setAttribute('aria-controls','analytics-panel');
              const selected = rowSelection(value.query,location);
              link.setAttribute('aria-expanded',String(selected));
              tr.className = selected ? 'analytics-selectable is-selected' : 'analytics-selectable';
              tr.onclick = event => {
                if (!event.target.closest('button,a') && !window.getSelection()?.toString()) link.click();
              };
              td.title = value.text;
              link.title = value.text;
              td.append(link);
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
            const activityDay = params.get('report')==='activity' && location==='panel' &&
              (params.has('activityDate') || params.has('activityHourDay'));
            let message = 'За выбранную неделю записей нет.';
            if (activityDay) message = 'За выбранный день время работы не зафиксировано.';
            else if (location==='panel' && params.has('loadingDay')) message = 'За выбранный день рейсов нет.';
            const cell = el('td','ws-empty',detail.emptyMessage??message);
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

      function renderTripViews(views, active) {
        const group = el('div','vitrine-catalog-actions analytics-trip-views');
        group.setAttribute('role','group');
        group.setAttribute('aria-label','Разделы карточки рейса');
        for (const [key,label] of Object.entries(views)) {
          const control = button(label,() => go(next => {
            next.set('cardView',key);
            next.delete('detailPage');
          },'card-view'));
          control.className = 'vitrine-tariff-back analytics-text-button';
          control.setAttribute('aria-pressed',String(key===active));
          group.append(control);
        }
        return group;
      }

      function renderReport(detail, location, report) {
        const part = el(location==='panel' ? 'aside' : 'section',location==='panel' ? 'analytics-panel' : 'analytics-list');
        const heading = el('h2','',detail.title);
        heading.id = 'analytics-'+location+'-title';
        heading.tabIndex = -1;
        part.setAttribute('aria-labelledby',heading.id);
        const title = el('header','analytics-report-heading');
        title.append(heading);
        if (location==='main' && report==='exceptions' && marginCatalogUrl) {
          const editRules = button('Редактировать правила минимальной маржи',() => openMarginCatalog(editRules,'margin-rules'));
          editRules.classList.add('btn-toolbar');
          editRules.dataset.analyticsMarginRules = '';
          editRules.setAttribute('aria-haspopup','dialog');
          title.append(editRules);
        }
        if (location==='panel') {
          part.id = 'analytics-panel';
          const control = button(params.has('trip') &&
            (params.has('primary') || params.has('loadingDay') || summaries.includes(report)) ||
            params.has('secondary') || params.has('activityHourDay') ||
            params.has('activityDate') && params.has('primary')
            ? 'Назад' : 'Закрыть',() => back(report));
          control.classList.add('btn-toolbar');
          title.append(control);
        }
        part.append(title);
        if (detail.tripViews) part.append(renderTripViews(detail.tripViews,detail.activeTripView));
        if (detail.note && (location!=='main' || report!=='activity')) part.append(el('p','ws-muted analytics-note',detail.note));
        const tools = el('div','ws-toolbar');
        if (detail.options) {
          const choice = select('Выборка',Object.entries(detail.options).map(([value,label]) => ({value,label})),detail.selectedOption);
          tools.append(choice.wrap,button('Показать выборку',() => go(next => {
            next.set('filter',choice.field.value);
            for (const key of [...drillKeys,'page']) next.delete(key);
          },location)));
        }
        if (tools.childElementCount) part.append(tools);
        part.append(renderTable(detail,location));
        if (detail.appendix) {
          part.append(el('h3','analytics-appendix-title',detail.appendix.title));
          if (detail.appendix.note) part.append(el('p','ws-muted analytics-note',detail.appendix.note));
          part.append(renderTable(detail.appendix,location,true));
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
          const counted = key==='exceptions' || key==='expense-attempts';
          const text = counted ? label+' ('+data.cards[key][0]+')' : label;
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
        layout.append(renderReport(data.detail,'main',report));
        if (panel) layout.append(renderReport(panel,'panel',report));
        else {
          const emptyPanel = el('div');
          emptyPanel.id = 'analytics-panel';
          emptyPanel.hidden = true;
          layout.append(emptyPanel);
        }
        const restoreMarginFocus = focus==='margin-rules' && document.activeElement?.hasAttribute('data-analytics-margin-rules');
        root.replaceChildren(layout);
        if (focus==='panel') root.querySelector('#analytics-panel-title')?.focus();
        if (restoreMarginFocus) root.querySelector('[data-analytics-margin-rules]')?.focus();
        if (focus==='main') (root.querySelector('#analytics-main-title')??nav.querySelector('[aria-current]'))?.focus();
        if (focus==='previous' || focus==='next') {
          (toolbar.querySelector('[data-week-direction="'+focus+'"]:enabled')??toolbar.querySelector('.analytics-week'))?.focus();
        }
        if (focus==='card-view') {
          root.querySelector('.analytics-trip-views [aria-pressed="true"]')?.focus();
        }
        if (focus==='restore') {
          const selected = root.querySelector('.analytics-panel .is-selected button, .analytics-layout > :first-child .is-selected button');
          (selected??root.querySelector('#analytics-panel-title, #analytics-main-title')??nav.querySelector('[aria-current]'))?.focus();
        }
      }

      window.addEventListener('popstate',() => load(new URLSearchParams(location.search),{focus:'restore'}).catch(error));
      return async () => {
        await load();
        if (openMarginRules) root.querySelector('[data-analytics-margin-rules]')?.click();
      };
    }
  };
})();
