'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  const dialog=document.getElementById('trip-services-dialog');
  if (!dialog) return;

  const form=dialog.querySelector('form');
  const errorText=dialog.querySelector('[data-services-message]');
  const tripContext=dialog.querySelector('[data-services-context]');
  const titleFallback=dialog.querySelector('[data-services-title-fallback]');
  const defaultTitle=titleFallback.textContent;
  const terminalTitle=dialog.querySelector('#trip-services-title-terminal');
  const titleDetails=dialog.querySelector('#trip-services-title-details');
  const tariffOpen=dialog.querySelector('[data-services-tariff-open]');
  const tariffDialog=document.getElementById('trip-services-tariff-dialog');
  const tariffForm=tariffDialog.querySelector('form');
  const tariffMessage=tariffForm.querySelector('[data-trip-tariff-message]');
  const tariffContext=tariffForm.querySelector('[data-trip-tariff-context]');
  const tariffRows=tariffForm.querySelector('[data-trip-tariff-rows]');
  const tariffCancel=tariffForm.querySelector('[data-trip-tariff-cancel]');
  const tariffSave=tariffForm.querySelector('[data-trip-tariff-save]');
  const clientHeader=dialog.querySelector('[data-services-client]');
  const clientName=dialog.querySelector('[data-services-client-name]');
  const clientOpen=dialog.querySelector('[data-services-client-open]');
  const clientDialog=document.getElementById('trip-services-client-dialog');
  const clientForm=clientDialog.querySelector('form');
  const clientFields=[...clientForm.querySelectorAll('input[name]')];
  const clientCancel=clientForm.querySelector('[data-services-client-cancel]');
  const clientSave=clientForm.querySelector('[data-services-client-save]');
  window.VitrineCompactInput.decimalMoney.bind(clientForm.elements.H);
  const storageFields=dialog.querySelector('[data-services-storage]');
  const dateMask=window.VitrineCompactInput.date;
  const dateLabels={BA:'Закрытие',BB:'Выпуск',BD:'Убытие'};
  const storagePeriods=[
    ['BC','before_clearance','СВХ'],
    ['BE','after_clearance','После выпуска'],
  ];
  const summaries=dialog.querySelector('[data-terminal-summaries]');
  const storageSummary=summaries.querySelector('[data-terminal-summary="storage"]');
  const serviceSummary=summaries.querySelector('[data-terminal-summary="services"]');
  const storageNotice=dialog.querySelector('[data-storage-notice]');
  const pager=dialog.querySelector('[data-services-pages]');
  const pageStatus=pager.querySelector('[role="status"]');
  const pageButtons=[...pager.querySelectorAll('button')];
  const content=dialog.querySelector('[data-services-items]');
  const tbody=content.querySelector('[data-service-lines]');
  const storageBody=content.querySelector('[data-storage-lines]');
  const storageTable=storageBody.closest('table');
  const serviceTable=tbody.closest('table');
  const commissionColumn=serviceTable.querySelector('.vitrine-service-commission-column');
  const total=dialog.querySelector('[data-services-total]');
  const subtotal=total.querySelector('[data-services-subtotal]');
  const totalAmount=subtotal.querySelector('strong');
  const storageTotals=Object.fromEntries([...total.querySelectorAll('[data-storage-total]')]
    .map(line=>[line.dataset.storageTotal,line]));
  const cancel=dialog.querySelector('[data-services-cancel]');
  const save=dialog.querySelector('[data-services-save]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const currency=new Intl.NumberFormat('ru-RU');
  const limit=99999999999999n;
  const quantityLimit=1000000000000n;
  const storageDayLimit=36600;
  let active=null;
  let clientDraft=null;
  let tariffDraft=null;

  function node(tag,className,text) {
    const el=document.createElement(tag);
    if (className) el.className=className;
    if (text!==undefined) el.textContent=text;
    return el;
  }

  function money(minor) {
    const absolute=minor<0n ? -minor : minor;
    const cents=absolute%100n;
    return (minor<0n ? '−' : '')+currency.format(absolute/100n)
      +(cents ? ','+String(cents).padStart(2,'0') : '');
  }

  function readRate(base) {
    const rate=base.trim().match(/^([+-]?)([0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,]([0-9]{1,2}))?$/);
    if (!rate) return null;
    const whole=rate[2].replace(/\s/g,'');
    if (whole.length>12) return null;
    const minor=BigInt(whole)*100n+BigInt((rate[3]??'').padEnd(2,'0'));
    return rate[1]==='-' ? -minor : minor;
  }

  function readQuantity(value) {
    const factor=(value.trim()==='' ? '0' : value).match(/^([0-9]{1,12})(?:[.,]([0-9]{1,6}))?$/);
    if (!factor) return null;
    const fraction=factor[2]??'';
    return {units:BigInt(factor[1]+fraction),places:fraction.length,scale:10n**BigInt(fraction.length)};
  }

  function sameQuantity(value,initial) {
    if (value===initial) return true;
    const current=readQuantity(value), before=readQuantity(String(initial));
    return Boolean(current && before && current.units*before.scale===before.units*current.scale);
  }

  function markLine(line) {
    const {base,factor,initial,group,quote}=line;
    const originalRate=initial?.base??quote?.amount??'';
    const rate=readRate(base.value);
    const rateChanged=base.value.trim()!==originalRate.trim() && (rate===null || rate!==readRate(originalRate));
    base.toggleAttribute('data-trip-manual',Boolean(initial?.modified?.[group ? 'rate' : 'base'] || rateChanged));
    factor.toggleAttribute('data-trip-manual',Boolean(initial?.modified?.[group ? 'days' : 'factor'] ||
      !sameQuantity(factor.value,initial?.factor??'0')));
  }

  function shiftQuantity(value,step) {
    const current=readQuantity(value);
    if (!current) return step>0 ? '1' : null;
    const {units,places,scale}=current;
    if (step<0 && units===0n) return null;
    const shifted=units+BigInt(step)*scale;
    if (shifted<0n) return '0';
    if (shifted>=quantityLimit*scale) return null;
    const fraction=(shifted%scale).toString().padStart(places,'0').replace(/0+$/,'');
    return (shifted/scale).toString()+(fraction ? ','+fraction : '');
  }

  function lineAmount(rate,quantity) {
    if (rate===null || !quantity) return null;
    const {units,scale}=quantity;
    const absolute=rate<0n ? -rate : rate;
    const result=(absolute*units+scale/2n)/scale;
    return result>limit ? null : (rate<0n ? -result : result);
  }

  function storageDays(value) {
    return /^\d{1,5}$/.test(value) && Number(value)<=storageDayLimit ? Number(value) : null;
  }

  function storageLineAmount(line) {
    const days=storageDays(line.factor.value);
    const input=line.base.value.trim();
    const rate=readRate(input);
    if (days===null || (rate!==null && rate<0n) || (input && rate===null) || (days && !rate)) return null;
    const amount=BigInt(days)*(rate??0n);
    return (days ? amount : (rate??0n))<=limit ? amount : null;
  }

  function showTripHeading() {
    const lines=[...active.lines.values(),...Array.from(active.storageGroups.values()).flatMap(group=>group.lines)];
    const dates=[...new Set(lines.map(line=>line.tariffEdition()).filter(Boolean))].sort();
    const format=date=>date.split('-').reverse().join('.');
    const editions=dates.map((date,index)=>(dates.length>1 ? '['+(index+1)+'] ' : '')+'с '+format(date)).join(', ');
    const {terminal,container}=active.trip;
    tariffOpen.hidden=!(terminal && active.canEditTariff);
    titleFallback.hidden=Boolean(terminal || editions || container);
    titleFallback.textContent=titleFallback.hidden ? '' : defaultTitle;
    tripContext.hidden=!titleFallback.hidden;
    terminalTitle.textContent=terminal??'';
    titleDetails.replaceChildren(
      terminal && editions ? ' - ' : '',
      editions ? node('span','vitrine-services-tariff-edition',editions) : '',
      container ? (terminal || editions ? ' · ' : '')+container : '',
    );
    for (const line of lines) {
      const index=dates.length>1 ? dates.indexOf(line.tariffEdition()) : -1;
      line.tariffMarker.textContent=index===-1 ? '' : '['+(index+1)+']';
      line.tariffMarker.hidden=index===-1;
    }
  }

  function updateServiceChoices() {
    const selected=new Map();
    for (const {item,factor} of active.lines.values()) {
      if (!item.choiceGroup || readQuantity(factor.value)?.units===0n) continue;
      if (!selected.has(item.choiceGroup)) selected.set(item.choiceGroup,new Set());
      selected.get(item.choiceGroup).add(item.code);
    }
    for (const {item,row} of active.lines.values()) {
      const options=selected.get(item.choiceGroup);
      if (row.toggleAttribute('data-service-excluded',Boolean(options && !options.has(item.code)))) row.hidden=true;
    }
  }

  function automaticCommission(quantity) {
    return quantity?.units ? lineAmount(BigInt(active.commission.rate),quantity) : null;
  }

  function showStorageSummary(context,key,scope,days,amount) {
    const output=context.storageSummaries.get(key)?.get(scope);
    if (!output) return;
    output.days.textContent=days===null ? '—' : days+' платн. дн.';
    output.days.hidden=days===null && amount===null;
    output.amount.textContent=amount===null ? '—' : money(amount)+' ₽';
  }

  function previewStorage(context) {
    const totals=new Map();
    for (const scope of ['terminal','client']) {
      const available=Boolean(context.storage?.[scope]);
      totals.set(scope,{days:available ? 0 : null,amount:available ? 0n : null});
    }
    for (const group of context.storageGroups.values()) {
      let days=0, amount=0n;
      for (const line of group.lines) {
        markLine(line);
        const lineDays=storageDays(line.factor.value);
        const cost=storageLineAmount(line);
        line.amount.textContent=cost===null ? '—' : money(cost)+' ₽';
        days=days===null || lineDays===null ? null : days+lineDays;
        amount=amount===null || cost===null ? null : amount+cost;
      }
      if (amount!==null && amount>limit) amount=null;
      showStorageSummary(context,group.column,group.scope,days,amount);
      const total=totals.get(group.scope);
      total.days=total.days===null || days===null ? null : total.days+days;
      total.amount=total.amount===null || amount===null ? null : total.amount+amount;
    }
    for (const [scope,{days,amount}] of totals) showStorageSummary(context,'all',scope,days,amount);
    return totals;
  }

  function serviceAmounts() {
    return {amount:0n,complete:true,commission:0n,commissionComplete:true};
  }

  function sumServiceSections(sections) {
    const total=serviceAmounts();
    for (const section of sections.values()) {
      total.amount+=section.amount;
      total.commission+=section.commission;
      total.complete&&=section.complete;
      total.commissionComplete&&=section.commissionComplete;
    }
    return total;
  }

  function showServiceSummary(row,amounts) {
    const {amount,complete,commission,commissionComplete}=amounts;
    const format=value=>money(value)+' ₽';
    row.amount.textContent=complete ? format(amount) : '—';
    if (row.client) row.client.textContent=complete && commissionComplete ? format(amount+commission) : '—';
    if (row.commission) row.commission.textContent=commissionComplete ? format(commission) : '—';
  }

  function preview() {
    updateServiceChoices();
    showTripHeading();
    const sections=new Map([...active.serviceSummaries.keys()].map(section=>[section,serviceAmounts()]));
    for (const line of active.lines.values()) {
      const section=sections.get(line.item.section);
      markLine(line);
      const quantity=readQuantity(line.factor.value);
      const amount=quantity?.units ? lineAmount(readRate(line.base.value),quantity) : null;
      line.amount.textContent=amount===null ? '—' : money(amount);
      if (amount!==null) section.amount+=amount;
      else if (!quantity || (quantity.units!==0n && line.base.value.trim()!=='')) section.complete=false;
      if (line.commission) {
        const automatic=automaticCommission(quantity);
        const charge=quantity?.units ? (line.commissionOverride===null ? automatic : readRate(line.commissionOverride)) : 0n;
        if (document.activeElement!==line.commission) {
          line.commission.value=quantity?.units ? (charge===null ? line.commissionOverride??'—' : money(charge)) : '';
        }
        line.commission.toggleAttribute('data-trip-manual',Boolean(quantity?.units && line.commissionOverride!==null));
        if (charge===null || charge<0n) section.commissionComplete=false;
        else section.commission+=charge;
      }
    }
    const serviceTotal=sumServiceSections(sections);
    for (const [section,summary] of active.serviceSummaries) showServiceSummary(summary,sections.get(section));
    if (active.allServicesSummary) showServiceSummary(active.allServicesSummary,serviceTotal);
    const {amount:sum,complete,commission,commissionComplete}=serviceTotal;
    const storage=active.storage??{};
    const storageAmounts=previewStorage(active);
    subtotal.hidden=storage.showTotals && Boolean(storage.terminal || storage.client);
    totalAmount.textContent=complete ? money(sum)+' ₽' : '—';
    for (const [scope,line] of Object.entries(storageTotals)) {
      const amount=storageAmounts.get(scope).amount;
      line.hidden=!storage.showTotals || (scope==='client' && !storage.clientVisible);
      const client=scope==='client';
      line.querySelector('strong').textContent=complete && amount!==null && (!client || commissionComplete)
        ? money(sum+amount+(client ? commission : 0n))+' ₽' : '—';
    }
  }

  function lineState(line) {
    const {item,base,factor,decrease,increase}=line;
    const disabled=!item.editable || active.saving;
    factor.disabled=disabled;
    base.disabled=disabled || (!line.group && !readQuantity(factor.value)?.units);
    if (line.commission) line.commission.disabled=base.disabled;
    const days=line.group ? storageDays(factor.value) : null;
    decrease.disabled=disabled || (line.group ? days===null || days===0 : shiftQuantity(factor.value,-1)===null);
    increase.disabled=disabled || (line.group ? days===storageDayLimit : shiftQuantity(factor.value,1)===null);
  }

  function showPage(index) {
    const {pages}=active;
    active.page=index;
    pages.forEach((rows,i)=>rows.forEach(row=>row.hidden=i!==index));
    showTables(pages[index]);
    pager.hidden=pages.length<2;
    pageStatus.textContent=(index+1)+' / '+pages.length;
    pageButtons[0].disabled=index===0;
    pageButtons[1].disabled=index===pages.length-1;
  }

  function showPageWith(row) {
    row=row?.closest('tr');
    const index=active.pages.findIndex(rows=>rows.includes(row));
    showPage(Math.max(0,index));
  }

  function fitPages(anchor) {
    active.fitAnchor=anchor;
    const rows=[...storageBody.rows,...tbody.rows].filter(row=>!row.hasAttribute('data-service-excluded'));
    showTables(rows);
    if (!rows.length) {
      active.pages=[[]];
      showPage(0);
      return;
    }
    rows.forEach(row=>row.hidden=false);
    const room=()=>parseFloat(getComputedStyle(dialog).maxHeight)-form.offsetHeight+content.offsetHeight-7;
    const header=storageTable.tHead.getBoundingClientRect().height;
    const gap=parseFloat(getComputedStyle(serviceTable).marginBlockStart)||0;
    pager.hidden=true;
    if (content.offsetHeight<=room()) {
      active.pages=[rows];
    } else {
      pager.hidden=false;
      const available=room();
      active.pages=[[]];
      let used=0;
      let hasStorage=false;
      rows.forEach((row,index)=>{
        const height=row.getBoundingClientRect().height;
        const next=row.classList.contains('vitrine-service-section') ? (rows[index+1]?.getBoundingClientRect().height??0) : 0;
        const isStorage=row.parentElement===storageBody;
        const space=isStorage ? (hasStorage ? 0 : header) : (hasStorage && row===tbody.firstElementChild ? gap : 0);
        if (used && used+space+height+next>available) {
          active.pages.push([]);
          used=isStorage ? header : 0;
          hasStorage=false;
        } else {
          used+=space;
        }
        active.pages.at(-1).push(row);
        used+=height;
        hasStorage||=isStorage;
      });
    }
    showPageWith(anchor);
  }

  function showTables(rows) {
    storageTable.hidden=!rows.some(row=>row.parentElement===storageBody);
    serviceTable.hidden=!rows.some(row=>row.parentElement===tbody);
  }

  for (const button of pageButtons) {
    button.addEventListener('click',()=>{
      showPage(active.page+Number(button.dataset.servicesStep));
      active.fitAnchor=active.pages[active.page][0];
      if (button.disabled) pageButtons.find(other=>!other.disabled)?.focus();
    });
  }

  on(window,'resize',()=>{
    if (dialog.open && active?.pages) {
      fitPages(document.activeElement?.closest('[data-service-line]')??active.pages[active.page][0]);
    }
  });

  function fitAfterInput(row) {
    const context=active;
    context.fitAnchor=row;
    if (context.fitPending) return;
    context.fitPending=true;
    requestAnimationFrame(()=>{
      if (active!==context || !dialog.open) return;
      context.fitPending=false;
      fitPages(context.fitAnchor);
    });
  }

  function storageDraft(context) {
    const dates={};
    for (const [column,field] of context.dateFields) {
      if (!field.editable || field.input.value===field.initial) continue;
      const value=field.input.value.trim();
      const digits=dateMask.read(value);
      if (value && !dateMask.valid(digits)) return {invalid:field.input};
      dates[column]=value ? dateMask.format(digits) : '';
    }
    return {dates};
  }

  function storageByPeriod(quote) {
    const periods=Object.fromEntries(storagePeriods.map(([,stage])=>[stage,new Map()]));
    for (const segment of quote.segments) {
      if (!Number(segment.rate)) continue;
      const period=periods[segment.stage];
      const key=segment.edition+' '+segment.rate;
      const tier=period.get(key)??{base:money(BigInt(segment.rate)),factor:0,from:segment.edition};
      tier.factor+=segment.days;
      period.set(key,tier);
    }
    return periods;
  }

  function summaryRow(table,label,overall=false) {
    const row=node('tr',overall ? 'vitrine-terminal-summary-total' : '');
    const heading=node('th','',label);
    heading.scope='row';
    row.append(heading);
    table.tBodies[0].append(row);
    return row;
  }

  function appendStorageSummary(context,key,label,sides) {
    const row=summaryRow(storageSummary,label,key==='all');
    const outputs=new Map();
    for (const {scope} of sides) {
      const cell=node('td');
      const days=node('small','','—');
      const amount=node('strong','','—');
      cell.append(amount,days);
      row.append(cell);
      outputs.set(scope,{days,amount});
    }
    context.storageSummaries.set(key,outputs);
  }

  function showStorageQuote(context,days,storage) {
    context.storage=storage;
    context.storageGroups.clear();
    context.storageSummaries=new Map();
    storageBody.replaceChildren();
    storageSummary.tBodies[0].replaceChildren();
    const sides=[
      {scope:'terminal',caption:'Терминалу',visible:Object.hasOwn(storage,'terminal')},
      {scope:'client',caption:'Клиенту',visible:storage.clientVisible},
    ];
    for (const {scope,visible} of sides) {
      storageTable.querySelector('[data-storage-scope="'+scope+'"]').hidden=!visible;
      storageSummary.querySelector('[data-summary-side="'+scope+'"]').hidden=!visible;
    }
    const visibleSides=sides.filter(side=>side.visible)
      .map(side=>({...side,periods:storage[side.scope] ? storageByPeriod(storage[side.scope]) : null}));
    storageSummary.hidden=!visibleSides.length;
    summaries.hidden=storageSummary.hidden && serviceSummary.hidden;
    const hasQuote=visibleSides.some(side=>side.periods);
    for (const [column,stage,label] of storagePeriods) {
      if (visibleSides.length) appendStorageSummary(context,column,label,visibleSides);
      if (!Object.hasOwn(context.initialDays,column) && !hasQuote) continue;
      const row=node('tr');
      const heading=node('th','',label);
      heading.scope='row';
      row.append(heading,node('td','',days[column]||'—'));
      storageBody.append(row);
      for (const {scope,caption,periods} of visibleSides) {
        const cell=node('td');
        row.append(cell);
        if (!periods) {
          cell.textContent='—';
          continue;
        }
        const key=scope+':'+column;
        const saved=storage.overrides?.[key]?.map(({days,rate,from,modified})=>({
          base:rate===null ? '' : money(BigInt(rate)),factor:String(days),from,modified,
        }));
        const draft=context.storageEdits.get(key)??saved;
        const auto=[...periods[stage].values()];
        const entries=draft??(auto.length ? auto : [{base:'',factor:'0',from:null}]);
        const group={scope,key,column,lines:[],row,cell};
        context.storageGroups.set(key,group);
        for (const [index,entry] of entries.entries()) {
          const item={label,accessible:caption+' · '+label+(entries.length>1 ? ' · '+(index+1) : ''),
            editable:storage.editable?.[scope]};
          renderLine(item,key+':'+index,entry,group);
        }
      }
    }
    if (visibleSides.length) appendStorageSummary(context,'all','Итого',visibleSides);
    const messages=[storage.message,storage.clientMessage].filter(Boolean);
    storageNotice.hidden=!messages.length;
    storageNotice.textContent=messages.join(' ');
    preview();
    if (context.pages) {
      const anchor=context.fitAnchor?.isConnected ? context.fitAnchor : undefined;
      fitPages(anchor);
    }
  }

  function sectionRow(label,choiceGroup) {
    const row=node('tr','vitrine-service-section');
    const title=node('th','',label);
    const showCommission=active.commission && choiceGroup==='BK';
    title.colSpan=active.commission && !showCommission ? 5 : 4;
    row.append(title);
    if (showCommission) row.append(node('th','vitrine-services-commission','Наценка ТО'));
    tbody.append(row);
  }

  function serviceSummaryRow(label,includeCommission,overall=false) {
    const row=summaryRow(serviceSummary,label,overall);
    const amount=node('strong','','—');
    const amountCell=node('td');
    amountCell.append(amount);
    row.append(amountCell);
    let commission=null, client=null;
    if (active.commission) {
      const clientCell=node('td');
      client=node('strong','','—');
      clientCell.append(client);
      if (includeCommission) {
        const markup=node('small','','Наценка ТО ');
        commission=node('span','','—');
        markup.append(commission);
        clientCell.append(markup);
      }
      row.append(clientCell);
    }
    return {amount,commission,client};
  }

  function applyServiceRates(context,rates) {
    for (const [id,line] of context.lines) {
      line.quote=rates[id.split(':')[0]]??null;
      if (line.useQuote) line.base.value=line.quote?.amount??'';
    }
    preview();
    const anchor=document.activeElement?.closest('[data-service-line]')??context.pages?.[context.page]?.[0];
    fitAfterInput(anchor);
  }

  async function postServices(body,signal) {
    const response=await fetch(window.VitrineGridScope.url('/api/vitrine/cell'),{
      method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify(body),signal
    });
    const result=await response.json();
    if (!response.ok || result.error) throw new Error(result.error?.message||'Не удалось выполнить действие.');
    return result;
  }

  function requestStorage(context,dates) {
    const key=JSON.stringify(dates);
    if (context.storagePreview?.key===key) return context.storagePreview.promise;
    context.storagePreview?.controller.abort();
    context.storagePreview=null;
    if (key==='{}' && !context.tariffQuotesChanged) {
      showStorageQuote(context,context.initialDays,context.initialStorage);
      applyServiceRates(context,context.initialRates);
      return Promise.resolve('');
    }

    const controller=new AbortController();
    const request={key,controller};
    context.storagePreview=request;
    showStorageQuote(context,{},context.pendingStorage);
    request.promise=postServices({action:'previewTripStorage',row:context.row,dates},controller.signal).then(result=>{
      if (active===context && context.storagePreview===request && !controller.signal.aborted) {
        if (key==='{}' && context.tariffQuotesChanged) {
          context.initialDays=result.days;
          setInitialStorage(context,result.storage);
          context.initialRates=result.rates;
          context.tariffQuotesChanged=false;
        }
        showStorageQuote(context,result.days,result.storage??{});
        applyServiceRates(context,result.rates);
      }
      return '';
    }).catch(error=>{
      if (controller.signal.aborted) return '';
      if (active===context && context.storagePreview===request) {
        context.storagePreview=null;
        showStorageQuote(context,{},{...context.pendingStorage,message:error.message});
        fitAfterInput(context.fitAnchor);
      }
      return error.message;
    });
    return request.promise;
  }

  function showClient(context,client) {
    context.client=client??{};
    clientHeader.hidden=!client?.name;
    clientName.textContent=client?.name??'';
    clientOpen.hidden=!client?.settings;
  }

  function setInitialStorage(context,storage) {
    context.initialStorage=storage??{};
    context.pendingStorage={showTotals:context.initialStorage.showTotals,clientVisible:context.initialStorage.clientVisible};
    if (Object.hasOwn(context.initialStorage,'terminal')) context.pendingStorage.terminal=null;
  }

  function applyClientCalculation(context,{client,storage,commissionRate}) {
    showClient(context,client);
    setInitialStorage(context,storage);
    if (context.commission && Number.isSafeInteger(commissionRate)) context.commission.rate=commissionRate;
    context.storagePreview?.controller.abort();
    context.storagePreview=null;
    const draft=storageDraft(context);
    if (draft.invalid) showStorageQuote(context,{},context.pendingStorage);
    else requestStorage(context,draft.dates);
    window.VitrineRows?.refreshTripStorage(context.row,'BL');
  }

  async function readServices(context,signal) {
    const url=window.VitrineGridScope.url('/api/vitrine/rows',{ids:[context.row],rowFilters:true});
    const response=await fetch(url+'&tripServices=1',{signal,cache:'no-store'});
    const data=await response.json();
    if (!response.ok || !Array.isArray(data.items)) throw new Error(data.error?.message||'Не удалось открыть услуги терминала.');
    return data;
  }

  async function refreshClientCalculation(context) {
    context.clientRefresh?.abort();
    const controller=new AbortController();
    context.clientRefresh=controller;
    try {
      const {client,storage,commission}=await readServices(context,controller.signal);
      if (active===context && context.clientRefresh===controller && !controller.signal.aborted) {
        applyClientCalculation(context,{client,storage,commissionRate:commission?.rate});
      }
    } catch (error) {
      if (!controller.signal.aborted && active===context) {
        window.PlanexNotifications.show({tone:'danger',message:error.message});
      }
    }
  }

  function renderStorage(context,data) {
    context.initialDays=data.days??{};
    setInitialStorage(context,data.storage);
    context.initialRates=Object.fromEntries(data.items.map(item=>[item.code,item.rate]));
    for (const [column,label] of Object.entries(dateLabels)) {
      const state=data.dates?.[column];
      if (!state) continue;
      const group=node('div','vitrine-services-storage-field');
      const caption=node('label','field-label',label);
      const input=node('input','field-input');
      input.type='text';input.id='trip-services-date-'+column;
      caption.htmlFor=input.id;
      input.value=state.value;input.readOnly=!state.editable;
      input.toggleAttribute('data-trip-manual',state.modified);
      group.append(caption,input);
      storageFields.append(group);
      const field={input,editable:state.editable,initial:state.value};
      context.dateFields.set(column,field);
      if (!state.editable) continue;
      dateMask.bind(input,{digitsOnlyPaste:true});
      field.calendar=window.VitrineCalendar.attach(dialog,input,{kind:'date',min:'2000-01-01',max:'2099-12-31'});
      input.addEventListener('input',()=>{
        input.removeAttribute('aria-invalid');
        input.toggleAttribute('data-trip-manual',state.modified || input.value!==state.value);
        const draft=storageDraft(context);
        if (draft.invalid) {
          context.storagePreview?.controller.abort();
          context.storagePreview=null;
          showStorageQuote(context,{},context.pendingStorage);
        } else requestStorage(context,draft.dates);
      });
    }
    storageFields.hidden=!storageFields.childElementCount;
  }

  function renderLine(item,id,entry,group=null) {
    const row=group?.row??node('tr');
    const element=group ? node('div','vitrine-storage-entry') : row;
    element.dataset.serviceLine=id;
    const base=node('input','field-input');base.type='text';base.inputMode='decimal';base.maxLength=22;
    if (group) base.placeholder='Ставка';
    base.value=entry?.base??item.rate?.amount??'';
    const label=item.accessible??item.label;
    base.setAttribute('aria-label','Ставка — '+label);
    const tariffMarker=node('small','cell-muted vitrine-services-rate-date');
    tariffMarker.hidden=true;
    const rateFields=node('div','vitrine-services-rate');
    rateFields.append(base,tariffMarker);
    const factor=node('input','field-input');factor.type='text';factor.inputMode=group ? 'numeric' : 'decimal';factor.maxLength=group ? 5 : 19;
    const unit=group ? 'дни' : 'количество';
    factor.value=entry?.factor??'0';factor.setAttribute('aria-label',(group ? 'Дни' : 'Количество')+' — '+label);
    const decrease=node('button','number-btn','−');
    const increase=node('button','number-btn','+');
    decrease.type=increase.type='button';
    decrease.setAttribute('aria-label','Уменьшить '+unit+' — '+label);
    increase.setAttribute('aria-label','Увеличить '+unit+' — '+label);
    const stepper=node('div','number-input');
    stepper.append(decrease,factor,increase);
    const amount=node(group ? 'span' : 'td','vitrine-services-amount');
    amount.setAttribute('aria-label','Сумма — '+label);
    let commission=null;
    if (group) {
      element.append(rateFields,stepper,amount);
      group.cell.append(element);
    } else {
      const service=node('th','',item.label);
      service.scope='row';
      const rateCell=node('td'), multiplierCell=node('td');
      rateCell.append(rateFields);
      multiplierCell.append(stepper);
      row.append(service,rateCell,multiplierCell,amount);
      if (active.commission) {
        const cell=node('td','vitrine-services-commission');
        if (item.choiceGroup==='BK') {
          commission=node('input','field-input vitrine-money-input');
          commission.type='text';
          window.VitrineCompactInput.decimalMoney.bind(commission);
          commission.maxLength=22;
          commission.setAttribute('aria-label','Наценка ТО — '+label);
          cell.append(commission);
        }
        row.append(cell);
      }
      tbody.append(row);
    }
    const tariffEdition=()=>entry && base.value===entry.base ? entry.from
      : (base.value===line.quote?.amount ? line.quote.from : null);
    const line={item,base,factor,amount,decrease,increase,entry,initial:entry?.initial??entry,commission,
      quote:item.rate,useQuote:!entry,tariffEdition,tariffMarker,group,row};
    if (commission) {
      const saved=active.commission.overrides[id];
      line.commissionOverride=saved===undefined ? null : money(BigInt(saved));
      commission.addEventListener('input',()=>{
        commission.removeAttribute('aria-invalid');
        const value=commission.value.trim();
        const automatic=automaticCommission(readQuantity(factor.value));
        line.commissionOverride=value && (automatic===null || readRate(value)!==automatic) ? value : null;
        line.commissionEdited=true;
        preview();
      });
      commission.addEventListener('blur',()=>{if (active && dialog.open) preview();});
    }
    if (group) group.lines.push(line);
    else active.lines.set(id,line);
    lineState(line);
    const updatePreview=()=>{
      if (group) {
        active.storageEdits.set(group.key,group.lines.map(line=>({base:line.base.value,factor:line.factor.value,initial:line.initial,
          from:line.base.value===line.entry.base ? line.entry.from : null})));
      }
      preview();
      fitAfterInput(row);
    };
    base.addEventListener('input',()=>{
      base.removeAttribute('aria-invalid');
      line.useQuote=false;
      updatePreview();
    });
    function updateQuantity() {
      factor.removeAttribute('aria-invalid');
      lineState(line);
      updatePreview();
    }
    function stepQuantity(step,button) {
      const days=group ? storageDays(factor.value) : null;
      if (group && ((days===0 && step<0) || (days===storageDayLimit && step>0))) return;
      const next=group ? (days===null ? (step>0 ? '1' : null) : String(days+step)) : shiftQuantity(factor.value,step);
      if (next===null) return;
      factor.value=next;
      updateQuantity();
      if (button?.disabled) factor.focus({preventScroll:true});
    }
    factor.addEventListener('input',updateQuantity);
    decrease.addEventListener('click',()=>stepQuantity(-1,decrease));
    increase.addEventListener('click',()=>stepQuantity(1,increase));
    factor.addEventListener('keydown',event=>{
      if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.isComposing) return;
      if (event.key==='ArrowUp' || event.key==='ArrowDown') {
        event.preventDefault();
        stepQuantity(event.key==='ArrowUp' ? 1 : -1);
      }
    });
  }

  function render(data) {
    const {items,trip,version,editable,commission}=data;
    active.version=version;
    errorText.hidden=true;
    active.trip=trip??{};
    active.canEditTariff=data.canEditTariff===true;
    showClient(active,data.client);
    active.commission=commission;
    commissionColumn.hidden=!commission;
    serviceTable.toggleAttribute('data-service-commission',Boolean(commission));
    serviceSummary.querySelector('[data-summary-side="client"]').hidden=!commission;
    serviceSummary.tBodies[0].replaceChildren();
    serviceSummary.hidden=!items.length;
    renderStorage(active,data);
    let section;
    for (const item of items) {
      if (item.section!==section) {
        section=item.section;
        sectionRow(section,item.choiceGroup);
        active.serviceSummaries.set(section,serviceSummaryRow(section,item.choiceGroup==='BK'));
      }
      const entries=Object.entries(item.saved);
      if (entries.length) entries.forEach(([id,entry])=>renderLine(item,id,entry));
      else renderLine(item,item.code,null);
    }
    if (items.length) active.allServicesSummary=serviceSummaryRow('Итого',false,true);
    content.hidden=total.hidden=false;
    save.hidden=!editable;
    save.disabled=!editable;
    cancel.textContent=editable ? 'Отмена' : 'Закрыть';
    showStorageQuote(active,active.initialDays,active.initialStorage);
    fitPages();
  }

  async function load(origin) {
    const controller=new AbortController();
    const row=Number(origin.dataset.row);
    const context={origin,row,controller,lines:new Map(),dateFields:new Map(),serviceSummaries:new Map(),allServicesSummary:null,
      storageGroups:new Map(),storageEdits:new Map(),saving:false,retry:null};
    active=context;
    content.hidden=total.hidden=pager.hidden=tripContext.hidden=storageFields.hidden=storageNotice.hidden=true;
    summaries.hidden=storageSummary.hidden=serviceSummary.hidden=true;
    terminalTitle.textContent=titleDetails.textContent='';
    titleFallback.textContent=defaultTitle;
    titleFallback.hidden=false;
    showClient(context,null);
    errorText.hidden=false;
    errorText.textContent='Загрузка…';
    save.hidden=false;
    save.disabled=true;
    cancel.textContent='Отмена';
    origin.querySelector('[data-trip-services-button]').setAttribute('aria-expanded','true');
    dialog.showModal();
    try {
      const data=await readServices(context,controller.signal);
      if (active===context) render(data);
    } catch (error) {
      if (active===context && !controller.signal.aborted) {
        errorText.textContent='Не удалось открыть услуги терминала.';
        window.PlanexNotifications.show({tone:'danger',message:error.message});
      }
    }
  }

  on(document,'click',event=>{
    const trigger=event.target.closest('[data-trip-services-button]');
    if (!trigger || dialog.open || window.VitrineGrid?.editing() || window.VitrineGrid?.rangeBusy()) return;
    const origin=trigger.closest('td');
    if (origin) load(origin);
  });

  cancel.addEventListener('click',()=>dialog.close());
  dialog.addEventListener('cancel',event=>{if (active?.saving) event.preventDefault();});
  dialog.addEventListener('close',()=>{
    active?.controller.abort();
    active?.storagePreview?.controller.abort();
    active?.clientRefresh?.abort();
    if (clientDialog.open) clientDialog.close();
    if (tariffDialog.open) tariffDialog.close();
    for (const field of active?.dateFields.values()??[]) field.calendar?.close();
    storageFields.replaceChildren();
    active?.origin.querySelector('[data-trip-services-button]')?.setAttribute('aria-expanded','false');
    active?.origin.focus({preventScroll:true});
    active=null;
    storageBody.replaceChildren();
    tbody.replaceChildren();
  });

  clientOpen.addEventListener('click',()=>{
    const client=active?.client;
    if (!client?.settings || active.saving || clientDialog.open) return;
    clientDraft={id:client.id,...client.settings};
    for (const field of clientFields) field.value=clientDraft.values[field.name]??'';
    clientOpen.setAttribute('aria-expanded','true');
    clientDialog.showModal();
  });
  clientCancel.addEventListener('click',()=>clientDialog.close());
  clientDialog.addEventListener('cancel',event=>{if (clientDraft?.saving) event.preventDefault();});
  clientDialog.addEventListener('close',()=>{
    clientDraft=null;
    clientOpen.setAttribute('aria-expanded','false');
    if (dialog.open && !clientOpen.hidden) clientOpen.focus({preventScroll:true});
  });
  clientForm.addEventListener('submit',async event=>{
    event.preventDefault();
    const context=active, draft=clientDraft;
    if (!context || !draft || draft.saving) return;
    const values=Object.fromEntries(clientFields.filter(field=>field.value.trim()!==(draft.values[field.name]??''))
      .map(field=>[field.name,field.value.trim()]));
    if (!Object.keys(values).length) { clientDialog.close(); return; }
    const signature=JSON.stringify(values);
    if (draft.retry?.signature!==signature) draft.retry={signature,id:crypto.randomUUID()};
    draft.saving=true;
    let failed=false;
    for (const control of [...clientFields,clientSave,clientCancel]) control.disabled=true;
    try {
      const result=await postServices({action:'saveTripServiceClientSettings',row:context.row,clientId:draft.id,
        revision:draft.revision,values,requestId:draft.retry.id},context.controller.signal);
      if (active!==context || clientDraft!==draft) return;
      context.clientRefresh?.abort();
      applyClientCalculation(context,result);
      clientDialog.close();
    } catch (error) {
      if (active===context && clientDraft===draft) {
        failed=true;
        window.PlanexNotifications.show({tone:'danger',message:error.message});
      }
    } finally {
      draft.saving=false;
      for (const control of [...clientFields,clientSave,clientCancel]) control.disabled=false;
      if (failed) clientFields.find(field=>Object.hasOwn(values,field.name))?.focus();
      if (active===context && context.clientRefreshPending) {
        context.clientRefreshPending=false;
        refreshClientCalculation(context);
      }
    }
  });

  on(window,'workspace:event',event=>{
    const {event:type,data}=event.detail??{};
    const context=active;
    if (type!=='catalog.changed' || data?.kind!=='clients' || !context?.client?.id
        || Number(data.id)!==context.client.id || Number(data.revision)===context.client.settings?.revision) return;
    if (clientDraft?.saving) context.clientRefreshPending=true;
    else refreshClientCalculation(context);
  });

  function showTariffRates(draft,data) {
    tariffContext.textContent=[data.name,data.size+' футов',data.mode].filter(Boolean).join(' · ');
    tariffContext.hidden=false;
    tariffRows.replaceChildren();
    const groups=new Map();
    for (const rate of [...data.services,...data.storage]) {
      const key=JSON.stringify([rate.label,rate.mode,rate.date]);
      if (!groups.has(key)) groups.set(key,[]);
      groups.get(key).push(rate);
    }
    const descriptions=new Map();
    for (const group of groups.values()) {
      const sources=new Map();
      for (const rate of group) {
        const source=group.length>1 ? rate.source??'' : '';
        if (!sources.has(source)) sources.set(source,[]);
        sources.get(source).push(rate);
      }
      for (const [source,rates] of sources) {
        rates.forEach((rate,index)=>{
          const date='с '+rate.date.split('-').reverse().join('.');
          const position=rates.length>1 ? 'позиция '+(index+1) : '';
          descriptions.set(rate.id,[rate.mode,date,source,position].filter(Boolean).join(' · '));
        });
      }
    }
    const inputs=[];
    for (const [title,rates] of [['Услуги',data.services],['Хранение',data.storage]]) {
      if (!rates.length) continue;
      tariffRows.append(node('h3','field-label',title));
      for (const rate of rates) {
        const label=node('label','vitrine-trip-tariff-field');
        const caption=node('span','field-label',rate.label);
        const input=node('input','field-input');
        input.name=rate.id;
        input.type='text';
        input.value=rate.value;
        input.inputMode=rate.days ? 'numeric' : 'decimal';
        input.maxLength=rate.days ? String(data.maxFreeDays).length : 22;
        input.addEventListener('input',()=>input.removeAttribute('aria-invalid'));
        if (!rate.days) window.VitrineCompactInput.decimalMoney.bind(input);
        caption.append(node('small','cell-muted',descriptions.get(rate.id)));
        label.append(caption,input);
        tariffRows.append(label);
        inputs.push({input,rate});
      }
    }
    draft.inputs=inputs;
    draft.revision=data.revision;
    draft.maxFreeDays=data.maxFreeDays;
    tariffMessage.hidden=true;
    tariffRows.hidden=false;
    tariffSave.disabled=!inputs.length;
    inputs[0]?.input.focus({preventScroll:true});
  }

  tariffOpen.addEventListener('click',async()=>{
    const context=active;
    if (!context?.canEditTariff || context.saving || tariffDialog.open) return;
    const quote=storageDraft(context);
    if (quote.invalid) {
      window.PlanexNotifications.show({tone:'warning',message:'Проверьте даты рейса.'});
      return;
    }
    const draft={dates:quote.dates,controller:new AbortController(),inputs:[],saving:false};
    tariffDraft=draft;
    tariffMessage.textContent='Загрузка…';
    tariffMessage.hidden=false;
    tariffContext.hidden=tariffRows.hidden=tariffSave.disabled=true;
    tariffOpen.setAttribute('aria-expanded','true');
    tariffDialog.showModal();
    try {
      const data=await postServices({action:'readTripServiceTariff',row:context.row,dates:draft.dates},draft.controller.signal);
      if (active===context && tariffDraft===draft) showTariffRates(draft,data);
    } catch (error) {
      if (tariffDraft===draft && !draft.controller.signal.aborted) tariffMessage.textContent=error.message;
    }
  });
  tariffCancel.addEventListener('click',()=>tariffDialog.close());
  tariffDialog.addEventListener('cancel',event=>{if (tariffDraft?.saving) event.preventDefault();});
  tariffDialog.addEventListener('close',()=>{
    tariffDraft?.controller.abort();
    tariffDraft=null;
    tariffRows.replaceChildren();
    tariffOpen.setAttribute('aria-expanded','false');
    if (dialog.open && !tariffOpen.hidden) tariffOpen.focus({preventScroll:true});
  });
  tariffForm.addEventListener('submit',async event=>{
    event.preventDefault();
    const context=active,draft=tariffDraft;
    if (!context || !draft?.revision || draft.saving) return;
    const edits=draft.inputs.filter(({input,rate})=>input.value.trim()!==rate.value);
    if (!edits.length) {tariffDialog.close();return;}
    const bad=edits.find(({input,rate})=>rate.days ? storageDays(input.value.trim())===null || Number(input.value)>draft.maxFreeDays
      : input.value.trim()!=='' && (readRate(input.value)??0n)<=0n);
    if (bad) {
      bad.input.setAttribute('aria-invalid','true');
      bad.input.focus();
      window.PlanexNotifications.show({tone:'warning',message:bad.rate.days
        ? 'Укажите целое число дней от 0 до '+draft.maxFreeDays+'.' : 'Укажите положительную ставку с точностью до копеек.'});
      return;
    }
    const values=Object.fromEntries(edits.map(({input})=>[input.name,input.value.trim()]));
    const signature=JSON.stringify(values);
    if (draft.retry?.signature!==signature) draft.retry={signature,id:crypto.randomUUID()};
    draft.saving=true;
    const controls=[...draft.inputs.map(({input})=>input),tariffSave,tariffCancel];
    controls.forEach(control=>{control.disabled=true;});
    try {
      const data=await postServices({action:'saveTripServiceTariff',row:context.row,dates:draft.dates,
        values,revision:draft.revision,requestId:draft.retry.id},draft.controller.signal);
      if (active!==context || tariffDraft!==draft) return;
      tariffDialog.close();
      if (!data.changed) return;
      context.tariffQuotesChanged=true;
      context.storagePreview?.controller.abort();
      context.storagePreview=null;
      const quote=storageDraft(context);
      if (!quote.invalid) requestStorage(context,quote.dates);
      window.VitrineRows?.refreshTripStorage(context.row,'BL');
    } catch (error) {
      if (tariffDraft===draft) window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      draft.saving=false;
      controls.forEach(control=>{control.disabled=false;});
    }
  });

  function submittedStorage(context) {
    const edits={};
    for (const [key,change] of context.storageEdits) {
      const group=context.storageGroups.get(key);
      if (!group) {
        window.PlanexNotifications.show({tone:'danger',message:'Проверьте даты и тариф хранения перед сохранением ручных правок.'});
        return null;
      }
      let total=0n;
      const entries=[];
      for (const [index,line] of group.lines.entries()) {
        const days=storageDays(line.factor.value);
        const amount=storageLineAmount(line);
        if (amount===null || total+amount>limit) {
          const field=days===null ? line.factor : line.base;
          showPageWith(line.row);
          field.setAttribute('aria-invalid','true');
          field.focus();
          window.PlanexNotifications.show({tone:'danger',
            message:'Проверьте целое количество дней и ставку — '+line.item.accessible+'.'});
          return null;
        }
        total+=amount;
        entries.push({days,base:line.base.value,from:change[index].from??null});
      }
      edits[key]=entries;
    }
    return edits;
  }

  function setStorageEditing(context) {
    for (const group of context.storageGroups.values()) {
      group.lines.forEach(lineState);
    }
  }

  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (!active?.version || active.saving || save.disabled) return;
    const context=active;
    const {dates,invalid:invalidDate}=storageDraft(context);
    if (invalidDate) {
      invalidDate.setAttribute('aria-invalid','true');
      invalidDate.focus();
      window.PlanexNotifications.show({tone:'danger',message:dateMask.invalidMessage});
      return;
    }
    if (Object.keys(dates).length) {
      const error=await requestStorage(context,dates);
      if (active!==context || context.saving || JSON.stringify(storageDraft(context).dates)!==JSON.stringify(dates)) return;
      if (error) {
        window.PlanexNotifications.show({tone:'danger',message:error});
        return;
      }
    }
    context.fitAnchor=document.activeElement?.closest('[data-service-line]')??context.pages?.[context.page]?.[0];
    const items={},commissionEdits={};
    for (const [id,line] of context.lines) {
      if (!line.item.editable) continue;
      let base=line.base.value.trim();
      const factor=line.factor.value.trim()||'0';
      const quantity=readQuantity(factor);
      if (line.item.choiceGroup && quantity?.units===0n && base!=='' && readRate(base)===null) {
        base=line.entry?.base.trim()??line.quote?.amount??'';
      }
      if (quantity?.units===0n && !line.entry && !line.base.hasAttribute('data-trip-manual')) continue;
      const rate=readRate(base);
      const legacy=rate===null && line.entry?.base.trim()===base && quantity &&
        (quantity.units===0n || quantity.units===quantity.scale);
      const validAmount=base==='' || legacy || lineAmount(rate,quantity)!==null;
      const invalid=!quantity ? line.factor : validAmount ? null : rate===null ? line.base : line.factor;
      if (invalid) {
        invalid.setAttribute('aria-invalid','true');
        context.fitAnchor=invalid.closest('tr');
        showPageWith(context.fitAnchor);
        invalid.focus();
        const field=invalid===line.base ? 'ставку' : 'количество';
        window.PlanexNotifications.show({tone:'danger',message:'Проверьте '+field+' услуги «'+line.item.label+'».'});
        return;
      }
      items[id]={base:legacy ? line.entry.base : base,factor};
      if (line.commissionEdited && quantity?.units) {
        const value=line.commissionOverride;
        const amount=value===null ? 0n : readRate(value);
        if (amount===null || amount<0n) {
          line.commission.setAttribute('aria-invalid','true');
          context.fitAnchor=line.row;
          showPageWith(line.row);
          line.commission.focus();
          window.PlanexNotifications.show({tone:'danger',message:'Введите неотрицательную наценку ТО в рублях.'});
          return;
        }
        commissionEdits[id]=value??'';
      }
    }
    const storageEdits=submittedStorage(context);
    if (storageEdits===null) return;
    const focused=document.activeElement;
    context.saving=true;
    const signature=JSON.stringify({items,dates,storageEdits,commissionEdits});
    if (context.retry?.signature!==signature) context.retry={signature,id:crypto.randomUUID()};
    save.disabled=cancel.disabled=true;
    clientOpen.disabled=true;
    for (const line of context.lines.values()) lineState(line);
    setStorageEditing(context);
    for (const field of context.dateFields.values()) {
      if (!field.editable) continue;
      field.calendar.close();
      field.input.disabled=field.calendar.toggle.disabled=true;
    }
    try {
      const data=await postServices({action:'saveTripServices',row:context.row,version:context.version,
        requestId:context.retry.id,items,dates,storageEdits,commissionEdits});
      if (!Array.isArray(data.cells)) throw new Error('Не удалось сохранить услуги терминала.');
      for (const patch of data.cells) window.VitrineRows?.patch(patch);
      window.VitrineRows?.refreshTripStorage(context.row,'BL');
      dialog.close();
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      context.saving=false;
      save.disabled=cancel.disabled=false;
      clientOpen.disabled=false;
      for (const line of context.lines.values()) lineState(line);
      setStorageEditing(context);
      for (const field of context.dateFields.values()) {
        if (field.editable) field.input.disabled=field.calendar.toggle.disabled=false;
      }
      if (dialog.open && focused instanceof HTMLElement) focused.focus({preventScroll:true});
    }
  });
}, []);
