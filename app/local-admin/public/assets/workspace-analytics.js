/* Weekly Avtovyvoz report and its drill-downs. */
(() => {
  'use strict';

  const tabs = {
    summary: 'Сводка', activity: 'Работа в ЛК', exceptions: 'Исключения по марже',
    'diadoc-discrepancies': 'Входящие счета с расхождениями',
    clients: 'Клиенты', carriers: 'Перевозчики', terminals: 'Терминалы', managers: 'Менеджеры', logists: 'Логисты',
    'expense-attempts': 'Подбор ставки', receivables: 'Дебиторка и лимиты'
  };
  const summaries = ['completed','income','cost','margin','operations','invoices','incomplete'];
  const headerReports = ['receivables','exceptions','diadoc-discrepancies','expense-attempts','activity'];
  const manualReceivableStatus = 'РАБОТА ЗАБЛОКИРОВАНА';
  const dateFormat = new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',day:'2-digit',month:'2-digit',year:'numeric'});
  const dateLabel = value => dateFormat.format(new Date(value+'T12:00:00+03:00'));
  const tripKeys = ['trip','view','side','cardView'];
  const drillKeys = ['primary','secondary','loadingDay',...tripKeys,'activityDate','activityHourDay','detailPage'];
  const freightLoadingSummaryGroup = 'ХАР + Горенье';
  const freightLoadingSummaryWeights = {
    'Загрузка':165,'Рейсов':72,[freightLoadingSummaryGroup]:151,'Остальные':94,'Доход':77,'Расход':77,'Маржа':77
  };
  const diadocReviewWidths = [112,130,179,111,178,142];
  const diadocReviewMinimums = [105,112,128,110,148,142];
  const diadocListBesidePanelMinimums = [96,83,98,94,115,133];
  const diadocServiceWidths = [142,95,101,101,101];
  const diadocServiceMinimums = [118,68,88,88,88];
  const columnWeights = {
    'Рейс':9,'Рейсов':10,'Клиентов':11,'Рейсы':10,'Сдано':10,'Операций':8,'Доля, %':14,
    'С расч.':11,'Без расч.':13,'Расчёт ТО':13,'Готово':10,'Без пары':13,'Маржа, %':14,
    'Доход':17,'Расход':17,'Маржа':17,'Маржа / рейс':16,'Клиенту':17,'Терминалу':17,'Маржа ТО':16,
    'Лимит':18,'Мин. маржа':18,'До порога':15,'Редакция':17,'Правка':25,'Автор':10,
    'Загрузка':17,'День, МСК':32,'Контейнер':20,'Клиент':17,'Постановка':15,'Статус':11,
    'Всего в ЛК':16,'Просмотр':16,'Активно':16,'Попытка, МСК':30,'Время попытки, МСК':23,'Попыток':10,'Посл. ввод':17,
    'Менеджер':18,'Логист':18,'Сотрудник':18,'Отдел':16,'Перевозчик':18,'Терминал':18,'Услуга / сторона':22,'Номер счёта':14
  };

  window.WorkspaceAnalytics = {
    create({root,api,el,button,select,activityDuration,error}) {
      const page = root.closest('.analytics-page');
      const theme = window.VitrineTheme;
      const presets = theme.palettePresets([page.dataset.analyticsRed]);
      const preset = presets.find(item => item.id===page.dataset.analyticsPreset)??presets[0];
      const red = preset.colors[0];
      page.style.setProperty('--analytics-today-fill',red);
      page.style.setProperty('--analytics-today-text',theme.paletteInk(preset.id,red));
      const widthScope = page.dataset.analyticsWidthScope;
      const {attachColumns,attachDivider,attachOrder} = window.WorkspaceAnalyticsColumns.create(api,error);
      let detachLayout = [];
      const toolbar = document.querySelector('[data-analytics-toolbar]');
      const nav = document.querySelector('[data-analytics-tabs]');
      const directionNav = document.querySelector('[data-analytics-directions]');
      const receivableEditor = document.querySelector('[data-receivable-editor]');
      const receivableEditIcon = document.querySelector('[data-receivable-edit-icon]');
      let receivableDialogClosing = false;
      if (receivableEditor) {
        window.VitrineCompactInput.decimalMoney.bind(receivableEditor.querySelector('input[name=amount]'),{rejectInvalid:true});
        receivableEditor.addEventListener('keydown', event => {
          if (event.key!=='Tab') return;
          const controls = [...receivableEditor.querySelectorAll('input,button')].filter(control=>
            control.tabIndex>=0 && !control.disabled && !control.closest('[hidden]') && control.getClientRects().length);
          const first = controls[0], last = controls.at(-1);
          const active = document.activeElement;
          if (event.shiftKey ? active===first : active===last) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
          }
        });
      }
      const eyeIcon = document.querySelector('[data-analytics-eye-icon]');
      const columnGrip = document.querySelector('[data-analytics-column-grip]');
      const access = eyeIcon ? el('div','analytics-access') : null;
      if (access) {
        access.dataset.analyticsAccess = '';
        access.setAttribute('role','group');
        access.setAttribute('aria-label','Доступ к выбранному отчёту');
      }
      let accessScope = null;
      const pendingGrants = new Set();
      const marginCatalogUrl = document.querySelector('[data-analytics-margin-catalog]')?.dataset.analyticsMarginCatalog;
      const marginMenu = document.querySelector('[data-analytics-margin-menu]');
      let params = new URLSearchParams(location.search);
      const openMarginRules = params.get('editMarginRules')==='1';
      params.delete('editMarginRules');
      let sequence = 0;
      const diadocCountRequests = new Map();
      let recentDiadocCount = null;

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
        for (const key of ['direction','page','filter']) {
          if (state.has(key)) query.set(key,state.get(key));
        }
        return query;
      }

      function panelQuery(state, report) {
        const query = mainQuery(state,report);
        query.set('panel','1');
        query.delete('page');
        for (const key of ['primary','secondary','loadingDay','activityDate','activityHourDay']) {
          if (state.has(key)) query.set(key,state.get(key));
        }
        if (state.has('trip') || report==='trip') {
          query.set('report','trip');
          if (report!=='trip') query.set('sourceReport',report);
          for (const key of tripKeys) {
            if (state.has(key)) query.set(key,state.get(key));
          }
        }
        if (state.has('detailPage')) query.set('page',state.get('detailPage'));
        return query;
      }

      async function load(next = params, {push = false, focus} = {}) {
        const request = ++sequence;
        next = new URLSearchParams(next);
        if (next.get('report')==='receivables') {
          for (const key of ['direction','q',...drillKeys]) next.delete(key);
        }
        if (next.get('report')==='terminals' ||
            next.get('report')==='operations' && next.get('filter')==='storage') next.set('direction','terminal');
        const terminal = next.get('direction')==='terminal';
        if (terminal && next.get('report')==='logists') {
          for (const key of ['page',...drillKeys]) next.delete(key);
          next.set('report','managers');
        }
        if (next.get('cardView')===(terminal ? 'main' : 'terminal')) next.delete('cardView');
        const report = next.get('report') || 'summary';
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
        const query = mainQuery(next,tab);
        if (tab!=='diadoc-discrepancies') query.set('deferDiadoc','1');
        try {
          const [data,extra] = await Promise.all([
            api('analytics?'+query),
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
          if (data.deferredDiadocCount) renderDeferredDiadocCount(data,tab,request);
          else if (data.cards['diadoc-discrepancies']) {
            rememberDiadocCount(data.from,{
              count:data.cards['diadoc-discrepancies'][0],todayCount:data.todayCounts['diadoc-discrepancies']
            });
          }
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
        if (params.get('direction')==='terminal') next.set('direction','terminal');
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
        const invoice = report==='diadoc-discrepancies' ? params.get('primary') : null;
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
        },invoice===null ? 'restore' : {invoice});
      }

      function renderPeriod(data,tab) {
        toolbar.hidden = tab==='receivables';
        if (toolbar.hidden) return;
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
          return ['trip','view','side'].every(key => params.get(key)===(query[key]??null));
        }
        if (query.report) return params.get('report')===query.report;
        if (query.loadingDay) return params.get('loadingDay')===query.loadingDay;
        if (query.activityDate) return params.get('activityDate')===query.activityDate;
        if (query.activityHourDay) return params.get('activityHourDay')===query.activityHourDay;
        const key = location==='main' ? 'primary' : 'secondary';
        return Object.hasOwn(query,key) && params.get(key)===query[key];
      }

      function layoutScope(report,part) {
        const scope = new URLSearchParams({direction:params.get('direction')==='terminal' ? 'terminal' : 'freight',report,part});
        if (widthScope==='system') scope.set('layoutScope','system');
        return String(scope);
      }

      function renderTable(detail, location, report, appendix = null) {
        const wrap = el('div','ws-scroll analytics-table');
        wrap.tabIndex = 0;
        wrap.setAttribute('role','region');
        wrap.setAttribute('aria-label',detail.title);
        const table = el('table','ws-table');
        const columns = el('colgroup');
        const orderable = Boolean(detail.columnOrder);
        const moveColumns = orderable && page.dataset.analyticsPersonalLayout==='1';
        const diadocReviews = report==='diadoc-discrepancies';
        const columnKeys = detail.columnOrder?.columns;
        const part = appendix ?? (detail.activeTripView ? 'trip-'+detail.activeTripView
          : location==='main' ? 'main'
          : ['activityHourDay','secondary','primary','loadingDay','activityDate'].find(key=>params.has(key))??'detail');
        if (moveColumns || diadocReviews) {
          table.dataset.analyticsColumnOrder = '';
          table.style.setProperty('--analytics-column-count',String(detail.headers.length));
        }
        const freightLoadingSummary = detail.headers.includes(freightLoadingSummaryGroup);
        const weightsByLabel = detail.headers.includes('Рейс')
          ? {...columnWeights,'Клиент':13,'Перевозчик':15} : columnWeights;
        const weights = diadocReviews ? (location==='panel' ? diadocServiceWidths : diadocReviewWidths) : detail.headers.map((label,index) => freightLoadingSummary
          ? freightLoadingSummaryWeights[label]??12
          : index===0 && label==='Загрузка' ? 32 : weightsByLabel[label]??12);
        const totalWeight = weights.reduce((sum,weight) => sum+weight,0);
        weights.forEach((weight,index) => {
          const column = el('col');
          if (orderable) column.dataset.analyticsColumnKey = columnKeys[index];
          column.style.setProperty('--analytics-column-width',100*weight/totalWeight+'%');
          columns.append(column);
        });
        table.append(columns);
        const head = el('thead');
        const header = el('tr');
        detail.headers.forEach((label,index) => {
          const th = el('th',detail.numericColumns.includes(index) ? 'analytics-amount' : '');
          th.scope = 'col';
          th.title = label;
          if (orderable) th.dataset.analyticsColumnKey = columnKeys[index];
          if (moveColumns) {
            const controls = el('div','display-column-controls');
            const grip = el('button','display-column-drag');
            grip.type = 'button';
            grip.dataset.columnDrag = '';
            grip.setAttribute('aria-label','Переместить столбец '+label);
            grip.setAttribute('aria-keyshortcuts','ArrowLeft ArrowRight');
            grip.append(columnGrip.content.cloneNode(true));
            controls.append(grip);
            th.append(controls);
          }
          th.append(el('span','vitrine-column-label',label));
          header.append(th);
        });
        head.append(header);
        if (detail.headers.length) {
          table.append(head);
          const diadocMinimums = location==='panel' ? diadocServiceMinimums
            : params.has('primary') ? diadocListBesidePanelMinimums : diadocReviewMinimums;
          detachLayout.push(attachColumns({scope:layoutScope(report,part),wrap,columns:[...columns.children],
            headers:[...header.children],keys:detail.columnKeys,weights,editable:widthScope!=='readonly',
            ...(diadocReviews ? {minimumColumnWidths:diadocMinimums} : {})}));
        }
        function renderRow(row, isFooter = false) {
          const tr = el('tr');
          if (isFooter && orderable) tr.dataset.analyticsTotal = '';
          let labelSpan = 1;
          if (isFooter && !orderable) {
            while (labelSpan<row.length && row[labelSpan]==='') ++labelSpan;
          }
          row.forEach((value,index) => {
            if (index>0 && index<labelSpan) return;
            const td = el((appendix || isFooter) && index===0 ? 'th' : 'td');
            if (td.tagName==='TH') td.scope = 'row';
            if (index===0 && labelSpan>1) td.colSpan = labelSpan;
            const numericColumn = detail.numericColumns.includes(index);
            if (orderable) {
              td.dataset.analyticsColumnKey = columnKeys[index];
              if (isFooter && index>0 && !numericColumn && value==='') td.dataset.analyticsFooterGap = '';
            }
            if (numericColumn || typeof value==='string' && /(?: ₽| %)$/.test(value)) td.className = 'analytics-amount';
            if (value?.today) tr.classList.add('analytics-today');
            if (value?.receivableBalanceWarning) td.classList.add('analytics-receivable-warning');
            if (value?.receivableOverdue) {
              const label = el('span','analytics-blocked-client');
              label.append(el('span','analytics-blocked-client-name',value.text),
                el('strong','analytics-receivable-warning','Долг выше лимита'));
              td.append(label);
            } else if (value?.receivableWorkBlocked) {
              const status = el('strong');
              const breakAt = value.text.indexOf('РОВАНА');
              status.append(value.text.slice(0,breakAt),el('wbr'),value.text.slice(breakAt));
              td.classList.add('analytics-wrap-text');
              td.append(status);
            } else if (value?.receivableLimit) {
              td.append(receivableLimitControl(value, (current,trigger) => {
                const currentRow = trigger?.closest('tr');
                if (!currentRow || !Object.hasOwn(current,'limitText')) return false;
                const {key,client} = value.receivableLimit;
                const {amount,blocked,overdue,limitText,debtText,balance} = current;
                const name = overdue ? {text:client,receivableOverdue:true} : client;
                const updated = renderRow([name,debtText,{text:limitText,receivableLimit:{key,client,amount,blocked,overdue}},balance]);
                if (orderable) {
                  const cells = new Map(Array.from(updated.children, cell => [cell.dataset.analyticsColumnKey,cell]));
                  updated.append(...Array.from(currentRow.children, cell => cells.get(cell.dataset.analyticsColumnKey)));
                }
                currentRow.replaceWith(updated);
                return true;
              }));
            } else if (value?.query) {
              const link = button(value.text,() => openRow(value.query,location));
              link.className = 'vitrine-tariff-back analytics-text-button';
              if (!Object.hasOwn(tabs,value.query.report)) link.setAttribute('aria-controls','analytics-panel');
              if (diadocReviews && value.query.primary) link.dataset.analyticsInvoice = value.query.primary;
              const selected = rowSelection(value.query,location);
              link.setAttribute('aria-expanded',String(selected));
              tr.classList.add('analytics-selectable');
              tr.classList.toggle('is-selected',selected);
              tr.onclick = event => {
                if (!event.target.closest('button,a') && !window.getSelection()?.toString()) link.click();
              };
              td.title = value.text;
              link.title = value.text;
              if (value.emphasized) link.replaceChildren(el('strong','',value.text));
              td.append(link);
            } else {
              const duration = detail.durationColumns?.includes(index);
              const content = value?.text??value;
              td.textContent = duration && value!=null ? activityDuration(value)
                : content==null || !isFooter && content==='' ? '—' : content;
              const differenceSign=detail.signedDifferenceColumns?.includes(index) && typeof value==='string' ? value[0] : '';
              if (differenceSign==='−' || differenceSign==='+') {
                const tone=differenceSign==='−' ? 'negative' : 'positive';
                td.replaceChildren(el('strong','invoice-difference--'+tone,value));
              } else if (['negative','positive'].includes(value?.statusTone)) {
                td.replaceChildren(el('strong','invoice-difference--'+value.statusTone,value.text));
              } else if (value?.emphasized) td.replaceChildren(el('strong','',value.text));
              if (value?.wrap) td.classList.add('analytics-wrap-text');
              else if (td.textContent && td.textContent!=='—') td.title = td.textContent;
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
        if (orderable) {
          const scope = new URLSearchParams({...detail.columnOrder,part});
          detachLayout.push(attachOrder({scope:String(scope),wrap,table,keys:columnKeys,editable:moveColumns}));
        }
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

      function receivableLimitControl(value, applySavedRow) {
        const {key,client,amount,blocked,overdue} = value.receivableLimit;
        const edit = button(value.text,() => {
          const dialog = receivableEditor;
          if (!dialog || dialog.open || receivableDialogClosing) return;
          const form = dialog.querySelector('form');
          const input = form.elements.amount;
          const block = form.elements.blocked;
          const warning = dialog.querySelector('[data-receivable-warning]');
          const save = dialog.querySelector('[data-receivable-save]');
          const cancel = dialog.querySelector('[data-receivable-cancel]');
          let expected = {amount,blocked};
          let confirmation;
          let conflictMessage = '';
          let latestSaved;
          let saved = false;
          dialog.querySelector('[data-receivable-client-name]').textContent = client;
          const reason = dialog.querySelector('[data-receivable-reason]');
          input.value = amount;
          block.checked = blocked;

          function showSavedReasons(manual, limitExceeded) {
            const reasons = [];
            if (limitExceeded) reasons.push('Долг выше лимита');
            if (manual) reasons.push(manualReceivableStatus);
            reason.hidden = reasons.length===0;
            reason.textContent = reasons.join(' · ');
          }
          function showFeedback(message, warningTone = false) {
            warning.textContent = message;
            warning.hidden = !message;
            warning.classList.toggle('analytics-receivable-warning',warningTone);
          }
          function resetConfirmation() {
            confirmation = undefined;
            save.type = conflictMessage ? 'button' : 'submit';
            save.textContent = conflictMessage ? 'Сохранить мои изменения' : 'Сохранить';
            const draftMessage = block.checked && !expected.blocked ? 'Ручная отметка появится после сохранения.' : '';
            showFeedback(conflictMessage || draftMessage,Boolean(conflictMessage));
          }
          showSavedReasons(blocked,overdue);
          resetConfirmation();
          form.oninput = resetConfirmation;
          function closeEditor() {
            receivableDialogClosing = true;
            dialog.close();
          }
          cancel.onclick = closeEditor;
          dialog.oncancel = event => {
            event.preventDefault();
            if (!save.disabled) closeEditor();
          };
          dialog.onclose = async () => {
            const findTrigger = () => root.querySelector('[data-receivable-party="'+key+'"]');
            const rowUpdated = latestSaved && applySavedRow(latestSaved,findTrigger());
            receivableDialogClosing = false;
            const trigger = findTrigger();
            if (!dialog.open) (trigger??edit).focus();
            if ((!saved && !latestSaved) || !trigger) return;
            const request = sequence+1;
            try {
              await load();
              if (sequence===request && !dialog.open && (document.activeElement===document.body || document.activeElement===trigger)) {
                (findTrigger()??root.querySelector('#analytics-main-title'))?.focus();
              }
            } catch {
              error(new Error(saved
                ? 'Лимит сохранён. Не удалось обновить отчёт. Обновите страницу, чтобы сверить итоги.'
                : rowUpdated
                  ? 'Строка клиента обновлена. Не удалось обновить отчёт. Обновите страницу, чтобы сверить итоги.'
                  : 'Не удалось обновить отчёт. Обновите страницу, чтобы увидеть актуальные данные.'));
            }
          };
          async function saveLimit() {
            if (save.disabled) return;
            const amount = input.value.replace(/^,(?=\d)/,'0,').replace(/(?<=\d),$/,'');
            const changeAmount = amount!==expected.amount;
            const changeBlock = block.checked!==expected.blocked;
            if (!changeAmount && !changeBlock) {
              closeEditor();
              return;
            }
            const payload = {party:key,expected,confirmation};
            if (changeAmount) payload.amount = amount;
            if (changeBlock) payload.blocked = block.checked;
            save.disabled = cancel.disabled = input.disabled = block.disabled = true;
            try {
              const result = await api('analytics-receivable-limit',payload);
              if (result.confirmation) {
                confirmation = result.confirmation;
                conflictMessage = '';
                showFeedback('Новый лимит ниже текущего долга клиента «'+client+'». После сохранения в отчёте будет отмечено превышение.',true);
                save.type = 'button';
                save.textContent = 'Подтвердить и сохранить';
                return;
              }
              latestSaved = result.current ?? latestSaved;
              saved = true;
            } catch (failure) {
              const current = failure.details?.current;
              if (failure.code==='revision_conflict' && current) {
                latestSaved = current;
                if (!changeAmount) input.value = current.amount;
                if (!changeBlock) block.checked = current.blocked;
                expected = {amount:current.amount,blocked:current.blocked};
                showSavedReasons(current.blocked,current.overdue);
                const currentLimit = current.amount==='' ? 'лимит снят' : 'лимит '+current.amount+' ₽';
                const currentBlock = current.blocked ? 'есть ручная отметка' : 'ручной отметки нет';
                conflictMessage = 'Коллега изменил настройки клиента. Сейчас '+currentLimit+', '+currentBlock+'. Ваши изменения ещё не записаны. Введённые значения остались в форме.';
              } else {
                error(failure);
              }
              resetConfirmation();
              return;
            } finally {
              save.disabled = cancel.disabled = input.disabled = block.disabled = false;
              if (dialog.open) (confirmation || conflictMessage ? cancel : input).focus();
            }
            closeEditor();
          }
          form.onsubmit = event => {
            event.preventDefault();
            if (!confirmation && !conflictMessage) void saveLimit();
          };
          save.onclick = () => {
            if (confirmation || conflictMessage) void saveLimit();
          };
          dialog.showModal();
          input.focus();
          input.setSelectionRange(input.value.length,input.value.length);
        });
        edit.className = 'vitrine-tariff-back analytics-text-button';
        edit.dataset.receivableParty = key;
        edit.setAttribute('aria-label','Изменить лимит клиента «'+client+'» · '+(blocked ? 'работа заблокирована' : value.text));
        edit.setAttribute('aria-haspopup','dialog');
        if (blocked) {
          edit.classList.add('analytics-receivable-dash');
          edit.append(receivableEditIcon.content.cloneNode(true));
        }
        return edit;
      }

      function renderReport(detail, location, report, layoutReport=report, sharing=null) {
        const part = el(location==='panel' ? 'aside' : 'section',location==='panel' ? 'analytics-panel' : 'analytics-list');
        const heading = el('h2','',detail.title);
        heading.id = 'analytics-'+location+'-title';
        heading.tabIndex = -1;
        part.setAttribute('aria-labelledby',heading.id);
        const title = el('header','analytics-report-heading');
        const note = detail.note && (location!=='main' || report!=='activity')
          ? el('p','ws-muted analytics-note',detail.note) : null;
        if (sharing) {
          title.classList.add('analytics-heading-with-access');
          const intro = el('div','analytics-report-intro');
          intro.append(heading);
          if (note) intro.append(note);
          title.append(intro,sharing);
        } else {
          title.append(heading);
        }
        if (report==='receivables') {
          title.classList.add('analytics-receivables-heading');
          if (detail.receivablesUpdatedAt) {
            const updated = el('span','analytics-receivables-updated',' (последнее обновление ');
            updated.append(el('strong','',detail.receivablesUpdatedAt),')');
            heading.append(updated);
          }
          const total = el('p','analytics-receivables-total','Общая задолженность');
          total.append(el('strong','',detail.receivablesTotal??'—'));
          title.append(total);
        }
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
          if (report==='diadoc-discrepancies') control.dataset.analyticsInvoiceClose = '';
          title.append(control);
        }
        part.append(title);
        if (detail.tripViews) part.append(renderTripViews(detail.tripViews,detail.activeTripView));
        if (note && !sharing) part.append(note);
        const tools = el('div','ws-toolbar');
        if (detail.options) {
          const choice = select('Выборка',Object.entries(detail.options).map(([value,label]) => ({value,label})),detail.selectedOption);
          tools.append(choice.wrap,button('Показать выборку',() => go(next => {
            next.set('filter',choice.field.value);
            for (const key of [...drillKeys,'page']) next.delete(key);
          },location)));
        }
        if (tools.childElementCount) part.append(tools);
        part.append(renderTable(detail,location,layoutReport));
        if (detail.appendix) {
          part.append(el('h3','analytics-appendix-title',detail.appendix.title));
          if (detail.appendix.note) part.append(el('p','ws-muted analytics-note',detail.appendix.note));
          const appendix = detail.activeTripView ? 'appendix-'+detail.activeTripView : 'appendix';
          part.append(renderTable(detail.appendix,location,layoutReport,appendix));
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

      function renderNavigationLabel(label,text,total,today) {
        label.textContent = text;
        if (total===undefined) return;
        label.append(' '+total);
        if (today) {
          const addition = el('span','analytics-today-count','+'+today);
          addition.title = 'Сегодня, МСК · '+today;
          label.append(' (',addition,' сегодня)');
        }
      }

      function rememberDiadocCount(week,counts) {
        recentDiadocCount = {week,counts,expires:Date.now()+15000};
      }

      function renderDeferredDiadocCount(data,tab,request) {
        const label = directionNav.querySelector('[data-analytics-diadoc-count]');
        if (!label) return;
        const update = ({count,todayCount}) => {
          if (sequence===request && label.isConnected) renderNavigationLabel(label,tabs['diadoc-discrepancies'],count,todayCount);
        };
        const week = data.from;
        if (recentDiadocCount?.week===week && recentDiadocCount.expires>Date.now()) {
          update(recentDiadocCount.counts);
          return;
        }
        if (!diadocCountRequests.has(week)) {
          const query = new URLSearchParams({report:tab,date:data.date,diadocCount:'1'});
          const pending = api('analytics?'+query).then(counts => {
            rememberDiadocCount(week,counts);
            return counts;
          }).finally(() => diadocCountRequests.delete(week));
          diadocCountRequests.set(week,pending);
        }
        diadocCountRequests.get(week).then(update).catch(() => {
          if (sequence===request && label.isConnected) label.title = 'Количество счетов временно недоступно';
        });
      }

      function renderNavigation(target,links) {
        const items = [];
        for (const {text,next,active,total,today,deferredDiadoc} of links) {
          const control = el('a','vitrine-tariff-back analytics-tab');
          if (widthScope==='system') next.set('layoutScope','system');
          control.href = location.pathname+'?'+next;
          const label = el(active ? 'strong' : 'span');
          if (deferredDiadoc) label.dataset.analyticsDiadocCount = '';
          renderNavigationLabel(label,text,total,today);
          if (active) control.setAttribute('aria-current','page');
          control.append(label);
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
        target.replaceChildren(...items);
      }

      function renderTabs(data,tab) {
        const terminal = params.get('direction')==='terminal';
        const directionActive = !headerReports.includes(tab);
        const date = params.get('date');
        const reportLinks = headerReports.filter(key => ['activity','receivables','diadoc-discrepancies'].includes(key)
          ? Object.hasOwn(data.labels,key) : Object.hasOwn(data.cards,key)).map(key => ({
          text:tabs[key],total:data.cards[key] && key!=='activity' ? data.cards[key][0] : undefined,today:data.todayCounts?.[key]??0,
          deferredDiadoc:key==='diadoc-discrepancies' && data.deferredDiadocCount,
          next:new URLSearchParams({date,report:key}),active:tab===key
        }));
        const directions = Object.entries({freight:'Автовывоз',terminal:'Терминальная обработка'}).flatMap(([direction,text]) => {
          const first = data.accessibleReports ? data.accessibleReports[direction]?.[0] : 'summary';
          if (!first) return [];
          const next = new URLSearchParams({date});
          if (direction==='terminal') next.set('direction',direction);
          if (first!=='summary') next.set('report',first);
          return [{text,next,active:directionActive && (direction==='terminal')===terminal}];
        });
        renderNavigation(directionNav,[...directions,...reportLinks]);
        const sectionLinks = directionActive
          ? Object.entries(tabs).filter(([key]) => !headerReports.includes(key) && Object.hasOwn(data.labels,key))
            .map(([key,label]) => ({text:label,next:reportParams(key),active:tab===key}))
          : [];
        renderNavigation(nav,sectionLinks);
      }

      function renderSharing(sharing) {
        accessScope = sharing;
        if (!access || !sharing) return null;
        const {direction,report,roles} = sharing;
        access.replaceChildren(...roles.map(({role,label,allowed}) => {
          const key = [direction,report,role].join(':');
          const control = button('',async () => {
            if (pendingGrants.has(key)) return;
            pendingGrants.add(key);
            control.setAttribute('aria-busy','true');
            try {
              const saved = await api('analytics-access',{direction,report,role,allowed:control.getAttribute('aria-pressed')!=='true'});
              if (accessScope?.direction===direction && accessScope.report===report) {
                const current = access.querySelector('[data-analytics-role="'+role+'"]');
                update(current,saved.allowed);
              }
            } finally {
              pendingGrants.delete(key);
              control.removeAttribute('aria-busy');
            }
          });
          control.className = 'vitrine-tariff-back analytics-access-toggle';
          control.dataset.analyticsRole = role;
          control.setAttribute('aria-label',label);
          control.append(eyeIcon.content.cloneNode(true),el('span'));
          function update(target,enabled) {
            target.setAttribute('aria-pressed',String(enabled));
            target.querySelector('span').textContent = label+(enabled ? ' видит отчёт' : ' · открыть доступ');
          }
          update(control,allowed);
          return control;
        }));
        return access;
      }

      function render(data,tab,report,panel,focus) {
        renderPeriod(data,tab);
        renderTabs(data,tab);
        detachLayout.forEach(detach=>detach());
        detachLayout = [];
        const layout = el('div',panel ? 'analytics-layout has-panel' : 'analytics-layout');
        if (panel && data.detail.headers.includes(freightLoadingSummaryGroup)) {
          layout.style.setProperty('--analytics-default-list-width','max(738px,calc(var(--analytics-panel-space) * .4))');
        }
        const list = renderReport(data.detail,'main',report,tab,renderSharing(data.sharing));
        layout.append(list);
        if (panel) {
          const gutter = el('div','analytics-panel-divider');
          layout.append(gutter,renderReport(panel,'panel',report));
          detachLayout.push(attachDivider({scope:layoutScope(tab,'divider'),container:layout,gutter,list,
            editable:widthScope!=='readonly'}));
        } else {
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
        if (focus?.invoice) {
          const trigger = [...root.querySelectorAll('[data-analytics-invoice]')]
            .find(control => control.dataset.analyticsInvoice===focus.invoice);
          (trigger??root.querySelector('#analytics-main-title'))?.focus();
        }
      }

      root.addEventListener('keydown',event => {
        if (event.key!=='Escape' || event.defaultPrevented || !root.querySelector('[data-analytics-invoice-close]')) return;
        event.preventDefault();
        back('diadoc-discrepancies').catch(error);
      });
      window.addEventListener('popstate',() => {
        const next = new URLSearchParams(location.search);
        const invoice = params.get('report')==='diadoc-discrepancies' && next.get('report')==='diadoc-discrepancies'
          && !next.has('primary') ? params.get('primary') : null;
        load(next,{focus:invoice===null ? 'restore' : {invoice}}).catch(error);
      });
      return async () => {
        await load();
        if (openMarginRules) root.querySelector('[data-analytics-margin-rules]')?.click();
      };
    }
  };
})();
