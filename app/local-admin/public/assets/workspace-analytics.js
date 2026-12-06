/* Owner report uses the same controls and tables as the workspace reports. */
(() => {
  'use strict';

  const reportKeys = ['report','primary','secondary','filter','trip','view','side','operating','page'];
  const dateFormat = new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',dateStyle:'short'});
  const dateLabel = value => dateFormat.format(new Date(value+'T12:00:00+03:00'));

  window.WorkspaceAnalytics = {
    create({root,api,el,table,button,select,activityDuration,error}) {
      let params = new URLSearchParams(location.search);
      let sequence = 0;
      let lastReport = null;

      async function load(next = params, {push = false, focus = false} = {}) {
        const request = ++sequence;
        const data = await api('analytics?'+next);
        if (request!==sequence) return;
        params = next;
        params.set('date',data.date);
        if (push) {
          params.set('section','analytics');
          history.pushState(null,'',location.pathname+'?'+params);
        }
        render(data,focus);
      }

      function openReport(report, options = {}) {
        const next = new URLSearchParams(params);
        for (const key of reportKeys) next.delete(key);
        next.set('report',report);
        return navigate(next,options);
      }

      function navigate(next, options = {}) {
        Object.entries(options).forEach(([key,value]) => next.set(key,value));
        return load(next,{push:true,focus:true});
      }

      function render(data, focus) {
        const {selected,labels,cards,detail} = data;
        const toolbar = el('div','ws-toolbar');
        const period = select('Период',[{value:'month',label:'С начала месяца'},{value:'week',label:'С начала недели'}],params.get('period')??'month');
        const dateField = el('div','ws-field');
        const date = button(dateLabel(data.date),() => {});
        date.onclick = null;
        date.setAttribute('aria-haspopup','dialog');
        date.setAttribute('aria-expanded','false');
        const dateText = el('span','','Дата отчёта, МСК');
        date.setAttribute('aria-label','Дата отчёта, МСК: '+dateLabel(data.date));
        dateField.append(dateText,date);
        let picked = data.date;
        function applyPeriod(value = picked, periodValue = period.field.value) {
          const next = new URLSearchParams(params);
          for (const key of reportKeys) if (key!=='report') next.delete(key);
          if (selected==='trip') next.delete('report');
          next.set('period',periodValue);
          next.set('date',value);
          return load(next,{push:true});
        }
        window.VitrineCalendar.attachTrigger(date,{
          label:'Дата отчёта, МСК',min:'2000-01-01',max:data.today,value:() => picked,
          onSelect(value) {
            picked = value;
            date.textContent = dateLabel(value);
            date.setAttribute('aria-label','Дата отчёта, МСК: '+dateLabel(value));
          }
        });
        toolbar.append(period.wrap,dateField,button('Показать',() => applyPeriod(),true),
          el('span','ws-muted',dateLabel(data.from)+' – '+dateLabel(data.date)));
        if (data.latestCompleted && data.latestCompleted!==data.date) {
          toolbar.append(button('Последний период со сданными рейсами · '+dateLabel(data.latestCompleted),
            () => applyPeriod(data.latestCompleted,'month')));
        }

        const cardsGroup = el('div','ws-cards');
        for (const [report,[value,note]] of Object.entries(cards)) {
          const card = el('div','ws-card');
          const control = button(labels[report],() => openReport(report),selected===report);
          control.setAttribute('aria-pressed',String(selected===report));
          card.append(control,el('strong','',report==='activity' ? activityDuration(data.activitySeconds) : value??'—'));
          if (note) card.append(el('span','ws-muted',note));
          cardsGroup.append(card);
        }

        const tools = el('div','ws-toolbar');
        for (const key of ['operations','invoices','incomplete']) {
          const control = button(labels[key],() => openReport(key),selected===key);
          control.setAttribute('aria-pressed',String(selected===key));
          tools.append(control);
        }
        const report = el('section');
        const heading = el('h2','',detail.title);
        heading.id = 'analytics-detail';
        heading.tabIndex = -1;
        report.setAttribute('aria-labelledby',heading.id);
        report.append(heading);
        if (detail.note) report.append(el('p','ws-muted',detail.note));
        const controls = el('div','ws-toolbar');

        if (selected==='trip') {
          controls.append(button('К отчёту',() => lastReport
            ? load(new URLSearchParams(lastReport),{push:true,focus:true}) : openReport('completed')));
        } else if (params.has('primary') || params.has('secondary')) {
          controls.append(button('Назад',() => {
            const next = new URLSearchParams(params);
            next.delete(next.has('secondary') ? 'secondary' : 'primary');
            next.delete('page');
            return navigate(next);
          }));
        }
        if (detail.options) {
          const choice = select('Выборка',Object.entries(detail.options).map(([value,label]) => ({value,label})),detail.selectedOption);
          controls.append(choice.wrap,button('Показать выборку',() => openReport(selected,{filter:choice.field.value})));
        }
        if (selected==='activity') {
          const choice = select('Период активности',[{value:'week',label:'Неделя'},{value:'day',label:'День'}],params.get('activityPeriod')??'week');
          controls.append(choice.wrap,button('Показать активность',() => openReport('activity',{activityPeriod:choice.field.value})));
        }
        const externalLink = cell => {
          const link = el('a','btn',cell.text);
          link.href = window.DltkPaths.path(cell.href);
          return link;
        };
        for (const link of detail.links??[]) controls.append(externalLink(link));
        if (controls.childElementCount) report.append(controls);

        const viewCell = (cell,index) => {
          if (cell && typeof cell==='object') {
            if (cell.href) return externalLink(cell);
            return button(cell.text,() => {
              if (cell.query.report==='trip') {
                lastReport = params.toString();
                return openReport('trip',cell.query);
              }
              const next = new URLSearchParams(params);
              for (const key of ['primary','secondary','page']) next.delete(key);
              return navigate(next,cell.query);
            });
          }
          return detail.durationColumns?.includes(index) ? activityDuration(cell) : cell;
        };
        report.append(table(detail.headers,detail.rows.map(row => row.map(viewCell))));
        if (detail.pages>1) {
          const pages = el('div','ws-toolbar');
          const go = page => navigate(new URLSearchParams(params),{page});
          if (detail.page>1) pages.append(button('Предыдущая страница',() => go(detail.page-1)));
          pages.append(el('span','ws-muted','Страница '+detail.page+' из '+detail.pages+' · записей '+detail.count));
          if (detail.page<detail.pages) pages.append(button('Следующая страница',() => go(detail.page+1)));
          report.append(pages);
        }
        root.replaceChildren(toolbar,cardsGroup,tools,report);
        if (focus) heading.focus();
      }

      window.addEventListener('popstate',() => load(new URLSearchParams(location.search),{focus:true}).catch(error));
      return () => load();
    }
  };
})();
