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
  const drillKeys = ['primary','secondary','trip','view','side','detailPage'];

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
        return query;
      }

      function panelQuery(state, report) {
        const query = mainQuery(state,report);
        query.delete('page');
        for (const key of ['primary','secondary']) {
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
        const hasPanel = tab!==report || next.has('primary') || next.has('trip');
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
            for (const key of location==='main' ? drillKeys : ['trip','view','side','detailPage']) next.delete(key);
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
        const form = el('form','ws-toolbar analytics-period');
        const dateField = el('div','ws-field');
        const date = button(dateLabel(data.date),() => {});
        date.classList.add('btn-toolbar');
        date.onclick = null;
        date.setAttribute('aria-haspopup','dialog');
        date.setAttribute('aria-expanded','false');
        date.setAttribute('aria-label','Дата в неделе, МСК: '+dateLabel(data.date));
        dateField.append(el('span','','Дата в неделе, МСК'),date);
        let picked = data.date;
        const apply = value => go(next => {
          for (const key of [...drillKeys,'page']) next.delete(key);
          if (next.get('report')==='trip') next.delete('report');
          next.set('date',value);
        },'period');
        window.VitrineCalendar.attachTrigger(date,{
          label:'Дата в неделе, МСК',min:'2000-01-01',max:data.latestDate,value:() => picked,
          onSelect(value) {
            picked = value;
            date.textContent = dateLabel(value);
            date.setAttribute('aria-label','Дата в неделе, МСК: '+dateLabel(value));
          }
        });
        const submit = button('Показать неделю',() => {},true);
        submit.onclick = null;
        submit.type = 'submit';
        form.onsubmit = event => {
          event.preventDefault();
          apply(picked).catch(error);
        };
        form.append(dateField,submit);
        const info = el('div','analytics-week-info');
        info.append(el('strong','analytics-week',dateLabel(data.from)+' – '+dateLabel(data.to)+' · МСК'));
        if (data.latestCompleted) {
          const latest = button('Последний сданный рейс: '+dateLabel(data.latestCompleted),() => apply(data.latestCompleted));
          latest.className = 'vitrine-tariff-back analytics-text-button';
          info.append(latest);
        }
        toolbar.replaceChildren(form,info);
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
        const key = location==='main' ? 'primary' : 'secondary';
        return Object.hasOwn(query,key) && params.get(key)===query[key];
      }

      function renderTable(detail, location, rowHeaders = false) {
        const wrap = el('div','ws-scroll analytics-table');
        wrap.tabIndex = 0;
        wrap.setAttribute('role','region');
        wrap.setAttribute('aria-label',detail.title);
        const table = el('table','ws-table');
        const head = el('thead');
        const header = el('tr');
        for (const label of detail.headers) {
          const th = el('th');
          th.scope = 'col';
          th.append(el('span','vitrine-column-label',label));
          header.append(th);
        }
        head.append(header);
        if (detail.headers.length) table.append(head);
        const body = el('tbody');
        for (const row of detail.rows) {
          const tr = el('tr');
          row.forEach((value,index) => {
            const td = el(rowHeaders && index===0 ? 'th' : 'td');
            if (td.tagName==='TH') td.scope = 'row';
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
            } else {
              const duration = detail.durationColumns?.includes(index);
              const numeric = duration || typeof value==='number' || typeof value==='string' && /(?: ₽| %)$/.test(value);
              const moneyHeader = /^(?:Клиенту|Терминалу|Всего|Маржа)/.test(detail.headers[index]??'');
              if (td.tagName==='TD' && (rowHeaders || numeric || moneyHeader)) td.className = 'analytics-amount';
              td.textContent = duration && value!=null ? activityDuration(value) : value??'—';
            }
            tr.append(td);
          });
          body.append(tr);
        }
        if (!detail.rows.length) {
          const row = el('tr');
          const cell = el('td','ws-empty','За выбранную неделю записей нет.');
          cell.colSpan = detail.headers.length;
          row.append(cell);
          body.append(row);
        }
        table.append(body);
        wrap.append(table);
        return wrap;
      }

      function renderSummary(data) {
        const summary = el('div','analytics-summary');
        const {cards} = data;
        const groups = [
          {title:'Результат недели',rows:[
            [metric('Сдано по дате рейса','completed'),cards.completed[0]],
            [metric('Расчётный доход','income'),cards.income[0]],
            [metric('Прямые расходы','cost'),cards.cost[0]],
            [metric('Маржа рейсов','margin'),cards.margin[0]]
          ]},
          {title:'Рейсы и клиенты',rows:[
            [{text:'Рейсы за период',query:{report:'operations',filter:'all'}},data.tripCount],
            [metric('Клиенты','clients'),cards.clients[0]]
          ]}
        ];
        for (const group of groups) {
          const box = el('section','analytics-summary-group');
          box.append(el('h2','',group.title),renderTable({...group,headers:[]},'main',true));
          summary.append(box);
        }
        return summary;
      }

      function metric(text,report) {
        return {text,query:{report}};
      }

      function renderReport(detail, location, report) {
        const part = el(location==='panel' ? 'aside' : 'section',location==='panel' ? 'analytics-panel' : 'analytics-list');
        const heading = el('h2','',detail.title);
        heading.id = 'analytics-'+location+'-title';
        heading.tabIndex = -1;
        part.setAttribute('aria-labelledby',heading.id);
        const title = el('header','analytics-report-heading');
        title.append(heading);
        if (location==='panel') {
          part.id = 'analytics-panel';
          const control = button(params.has('trip') && (params.has('primary') || summaries.includes(report)) || params.has('secondary')
            ? 'Назад' : 'Закрыть',() => back(report));
          control.classList.add('btn-toolbar');
          title.append(control);
        }
        part.append(title);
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
        if (detail.totals) {
          const totals = el('dl','analytics-totals');
          for (const [label,value] of detail.totals) totals.append(el('dt','',label),el('dd','',value??'—'));
          part.append(totals);
        }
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
        layout.append(tab==='summary' ? renderSummary(data) : renderReport(data.detail,'main',report));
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
        if (focus==='period') toolbar.querySelector('[aria-haspopup]')?.focus();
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
