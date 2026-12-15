'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const dialog=document.getElementById('trip-services-dialog');
  if (!dialog) return;

  const form=dialog.querySelector('form');
  const errorText=dialog.querySelector('[data-services-message]');
  const tripContext=dialog.querySelector('[data-services-context]');
  const titleFallback=dialog.querySelector('[data-services-title-fallback]');
  const containerTitle=dialog.querySelector('[data-services-container]');
  const terminalTitle=dialog.querySelector('#trip-services-title-terminal');
  const titleDetails=dialog.querySelector('#trip-services-title-details');
  const tariffOpen=dialog.querySelector('[data-services-tariff-open]');
  const tariffDialog=document.getElementById('trip-services-tariff-dialog');
  const tariffMessage=tariffDialog.querySelector('[data-trip-tariff-message]');
  const tariffContext=tariffDialog.querySelector('[data-trip-tariff-context]');
  const tariffEditions=tariffDialog.querySelector('[data-trip-tariff-editions]');
  const tariffRows=tariffDialog.querySelector('[data-trip-tariff-rows]');
  const tariffClose=tariffDialog.querySelector('[data-trip-tariff-close]');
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
  const storageNotice=dialog.querySelector('[data-storage-notice]');
  const content=dialog.querySelector('[data-services-items]');
  const contentScroll=content.closest('.modal-body');
  const collapsedServiceSections=new Set(['Таможенный досмотр','Дополнительные услуги']);
  const tbody=content.querySelector('[data-service-lines]');
  const storageBody=content.querySelector('[data-storage-lines]');
  const storageTable=storageBody.closest('table');
  const serviceTable=tbody.closest('table');
  const commissionColumn=serviceTable.querySelector('.vitrine-service-commission-column');
  const commissionHeading=serviceTable.querySelector('[data-services-commission-heading]');
  const total=dialog.querySelector('[data-services-total]');
  const subtotal=total.querySelector('[data-services-subtotal]');
  const totalAmount=subtotal.querySelector('strong');
  const storageTotals=Object.fromEntries([...total.querySelectorAll('[data-storage-total]')]
    .map(line=>[line.dataset.storageTotal,line]));
  const cancel=dialog.querySelector('[data-services-cancel]');
  const save=dialog.querySelector('[data-services-save]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const currency=new Intl.NumberFormat('ru-RU');
  const discountPercent=new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2});
  const limit=99999999999999n;
  const quantityLimit=1000000000000n;
  const storageDayLimit=36600;
  let active=null;
  let clientDraft=null;
  let tariffRead=null;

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
    const originalRate=(!group && line.useQuote ? quote?.amount : initial?.base??quote?.amount)??'';
    const rate=readRate(base.value);
    const rateChanged=base.value.trim()!==originalRate.trim() && (rate===null || rate!==readRate(originalRate));
    const savedManual=(group || !line.useQuote) && initial?.modified?.[group ? 'rate' : 'base'];
    base.toggleAttribute('data-trip-manual',line.item.manualAmount ? rate!==0n && rateChanged
      : Boolean(savedManual || rateChanged || line.baseEdited));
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

  function tariffDateLabel(date) {
    return date.split('-').reverse().join('.');
  }

  function discountLabel(discount) {
    return 'Скидка '+discountPercent.format(discount.percent/100)+'%';
  }

  function appliedServiceRate(line) {
    if (line.baseEdited) return null;
    return line.useQuote ? line.quote : line.entry;
  }

  function showTripHeading() {
    const lines=[...active.lines.values(),...Array.from(active.storageGroups.values()).flatMap(group=>group.lines)];
    const dates=[...new Set(lines.map(line=>line.tariffEdition()).filter(Boolean))].sort();
    const editions=dates.map((date,index)=>(dates.length>1 ? '['+(index+1)+'] ' : '')+'с '+tariffDateLabel(date)).join(', ');
    const {terminal,container}=active.trip;
    tariffOpen.hidden=!(terminal && active.canViewTariff);
    const available=!active.ratesPending && [...active.lines.values()].some(line=>!line.row.hidden && line.quote?.discount);
    tariffOpen.toggleAttribute('data-tariff-discount',available);
    const tariffLabel='Посмотреть тарифы терминала'+(available ? ' · доступна скидка' : '');
    tariffOpen.title=tariffLabel;
    tariffOpen.setAttribute('aria-label',tariffLabel);
    titleFallback.hidden=Boolean(container);
    containerTitle.hidden=!container;
    containerTitle.textContent=container??'';
    tripContext.hidden=!(terminal || editions);
    terminalTitle.hidden=!terminal;
    terminalTitle.textContent=terminal??'';
    titleDetails.hidden=!editions;
    titleDetails.textContent=editions;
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
      row.hidden=!active.serviceSummaries.get(item.section).expanded || Boolean(options && !options.has(item.code));
    }
  }

  function setServiceSectionExpanded(section,expanded) {
    section.expanded=expanded;
    section.toggle.setAttribute('aria-expanded',String(expanded));
    updateServiceChoices();
  }

  function focusServiceField(line,field) {
    const section=active.serviceSummaries.get(line.item.section);
    if (!section.expanded) setServiceSectionExpanded(section,true);
    field.focus();
  }

  function automaticCommission(quantity) {
    return quantity?.units ? lineAmount(BigInt(active.commission.rate),quantity) : null;
  }

  function showStorageSummary(context,key,scope,days,amount) {
    const output=context.storageSummaries.get(key)?.get(scope);
    if (!output) return;
    output.days.textContent=days===null ? '—' : days+' платн. дн.';
    output.days.hidden=days===null && amount===null;
    output.amount.textContent=amount===null ? '—' : money(amount);
  }

  function previewStorage(context) {
    const totals=new Map();
    for (const scope of ['terminal','client']) {
      const available=Boolean(context.storage?.[scope]);
      const stored=scope==='terminal' && Number.isSafeInteger(context.storage?.storedTerminalAmount)
        ? BigInt(context.storage.storedTerminalAmount) : null;
      totals.set(scope,{days:available ? 0 : null,amount:available ? 0n : stored});
    }
    for (const group of context.storageGroups.values()) {
      let days=0, amount=0n;
      for (const line of group.lines) {
        markLine(line);
        const lineDays=storageDays(line.factor.value);
        const cost=storageLineAmount(line);
        line.amount.textContent=cost===null ? '—' : money(cost);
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
    return {amount:0n,complete:true,commission:0n,commissionComplete:true,discountDelta:0n,discounted:false};
  }

  function sumServiceSections(sections) {
    const total=serviceAmounts();
    for (const section of sections.values()) {
      total.amount+=section.amount;
      total.commission+=section.commission;
      total.discountDelta+=section.discountDelta;
      total.discounted||=section.discounted;
      total.complete&&=section.complete;
      total.commissionComplete&&=section.commissionComplete;
    }
    return total;
  }

  function showServiceSummary(row,amounts) {
    const {amount,complete,commission,commissionComplete,discountDelta,discounted}=amounts;
    row.amount.textContent=complete ? money(amount) : '—';
    row.amount.toggleAttribute('data-service-discount',complete && discounted);
    if (row.client) row.client.textContent=complete && commissionComplete ? money(amount+discountDelta+commission) : '—';
    if (row.commission) row.commission.textContent=commissionComplete ? money(commission) : '—';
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
      const {discount}=appliedServiceRate(line)??{};
      const discounted=Boolean(discount && amount!==null);
      const showDiscount=discounted && !active.ratesPending;
      const missingRate=line.missingQuote && Boolean(quantity?.units) && amount===null;
      line.base.toggleAttribute('data-service-discount',showDiscount);
      line.amount.toggleAttribute('data-service-discount',showDiscount);
      line.discountNote.toggleAttribute('data-service-discount',showDiscount);
      line.discountNote.hidden=!showDiscount && !missingRate;
      line.discountNote.textContent=showDiscount ? discountLabel(discount) : (missingRate ? 'На эту дату нет тарифа' : '');
      let discountDelta=0n;
      if (discounted) {
        section.discounted||=showDiscount;
        const baseAmount=lineAmount(BigInt(discount.baseMinor),quantity);
        if (baseAmount===null) section.commissionComplete=false;
        else discountDelta=baseAmount-amount;
        section.discountDelta+=discountDelta;
      }
      line.amount.textContent=amount===null ? '—' : money(amount);
      line.amount.toggleAttribute('data-service-zero',quantity?.units===0n);
      if (amount!==null) section.amount+=amount;
      else if (missingRate || !quantity || (quantity.units!==0n && line.base.value.trim()!=='')) section.complete=false;
      if (line.clientPrice && quantity?.units) {
        const manual=line.clientPriceOverride;
        const legacy=line.clientPriceEdited ? null : line.legacyCommission;
        const autoCharge=legacy??automaticCommission(quantity);
        const clientBase=amount===null ? null : amount+discountDelta;
        const price=manual===null ? (clientBase===null || autoCharge===null ? null : clientBase+autoCharge) : readRate(manual);
        if (document.activeElement!==line.clientPrice) {
          line.clientPrice.value=price===null ? manual??'' : money(price);
        }
        line.clientPrice.toggleAttribute('data-trip-manual',manual!==null || legacy!==null);
        if (price===null || (manual!==null && price<0n) || clientBase===null) section.commissionComplete=false;
        else section.commission+=price-clientBase;
      } else if (line.clientPrice) {
        line.clientPrice.value='';
        line.clientPrice.removeAttribute('data-trip-manual');
      }
    }
    const serviceTotal=sumServiceSections(sections);
    for (const [section,summary] of active.serviceSummaries) showServiceSummary(summary,sections.get(section));
    if (active.allServicesSummary) showServiceSummary(active.allServicesSummary,serviceTotal);
    const {amount:sum,complete,commission,commissionComplete,discountDelta,discounted}=serviceTotal;
    const storage=active.storage??{};
    const storageAmounts=previewStorage(active);
    subtotal.hidden=storage.showTotals && Boolean(storage.terminal || storage.client);
    totalAmount.textContent=complete ? money(sum)+'\u00a0₽' : '—';
    totalAmount.toggleAttribute('data-service-discount',complete && discounted);
    for (const [scope,line] of Object.entries(storageTotals)) {
      const amount=storageAmounts.get(scope).amount;
      line.hidden=!storage.showTotals || (scope==='client' && !storage.clientVisible);
      const client=scope==='client';
      const totalValue=line.querySelector('strong');
      const savedStorage=!client && Number.isSafeInteger(storage.storedTerminalAmount);
      if (savedStorage) {
        totalValue.textContent=Number.isSafeInteger(storage.storedTerminalTotal)
          ? money(BigInt(storage.storedTerminalTotal))+'\u00a0₽' : '—';
      } else {
        totalValue.textContent=complete && amount!==null && (!client || commissionComplete)
          ? money(sum+amount+(client ? discountDelta+commission : 0n))+'\u00a0₽' : '—';
      }
      totalValue.toggleAttribute('data-service-discount',!savedStorage && !client && complete && amount!==null && discounted);
    }
  }

  function lineState(line) {
    const {item,base,factor,decrease,increase}=line;
    const disabled=!item.editable || active.saving;
    factor.disabled=disabled;
    base.disabled=disabled || (!line.group && !item.manualAmount && !readQuantity(factor.value)?.units);
    if (line.clientPrice) line.clientPrice.disabled=base.disabled;
    const days=line.group ? storageDays(factor.value) : null;
    decrease.disabled=disabled || (line.group ? days===null || days===0 : shiftQuantity(factor.value,-1)===null);
    increase.disabled=disabled || (line.group ? days===storageDayLimit : shiftQuantity(factor.value,1)===null);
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

  function storageSideCell(row,scope) {
    const cell=node('td');
    cell.dataset.storageSide=scope;
    row.append(cell);
    return cell;
  }

  function storageSummary(context,key,label,fact,sides) {
    const overall=key==='all';
    const row=node('tr',overall ? 'vitrine-storage-total' : 'vitrine-storage-period');
    const heading=node('th','',label);
    heading.scope='row';
    row.append(heading,node('td','',overall ? '' : fact));
    const outputs=new Map();
    for (const {scope} of sides) {
      const cell=storageSideCell(row,scope);
      const values=node('div','vitrine-storage-summary-values');
      const days=node('small','','—');
      const amount=node('strong','','—');
      days.hidden=true;
      values.append(days,amount);
      cell.append(values);
      outputs.set(scope,{days,amount});
    }
    context.storageSummaries.set(key,outputs);
    storageBody.append(row);
  }

  function showStorageQuote(context,days,storage) {
    context.storage=storage;
    context.storageGroups.clear();
    context.storageSummaries=new Map();
    storageBody.replaceChildren();
    const sides=[
      {scope:'terminal',caption:'Терминалу',visible:Object.hasOwn(storage,'terminal')},
      {scope:'client',caption:'Клиенту',visible:storage.clientVisible},
    ];
    for (const {scope,visible} of sides) {
      storageTable.querySelector('[data-storage-side="'+scope+'"]').hidden=!visible;
      storageTable.querySelector('[data-storage-side-column="'+scope+'"]').hidden=!visible;
    }
    const visibleSides=sides.filter(side=>side.visible)
      .map(side=>({...side,periods:storage[side.scope] ? storageByPeriod(storage[side.scope]) : null}));
    const hasQuote=visibleSides.some(side=>side.periods);
    for (const [column,stage,label] of storagePeriods) {
      if (!Object.hasOwn(context.initialDays,column) && !hasQuote) continue;
      storageSummary(context,column,label,days[column]==='' ? '—' : days[column]??'—',visibleSides);
      const tariffs=visibleSides.map(({scope,caption,periods})=>{
        if (!periods) return {scope,entries:[]};
        const key=scope+':'+column;
        const saved=storage.overrides?.[key]?.map(({days,rate,from,modified})=>({
          base:rate===null ? '' : money(BigInt(rate)),factor:String(days),from,modified,
        }));
        const auto=[...periods[stage].values()];
        const entries=context.storageEdits.get(key)??saved??(auto.length ? auto : [{base:'',factor:'0',from:null}]);
        const group={scope,key,column,lines:[]};
        context.storageGroups.set(key,group);
        return {scope,caption,entries,group};
      });
      const rowCount=Math.max(0,...tariffs.map(tariff=>tariff.entries.length));
      for (let index=0;index<rowCount;index++) {
        const row=node('tr','vitrine-storage-rate-row');
        row.append(node('td'),node('td'));
        for (const {scope,caption,entries,group} of tariffs) {
          const cell=storageSideCell(row,scope);
          if (!entries[index]) continue;
          const item={label,accessible:caption+' · '+label+(entries.length>1 ? ' · '+(index+1) : ''),
            editable:storage.editable?.[scope]};
          renderLine(item,group.key+':'+index,entries[index],group,cell);
        }
        storageBody.append(row);
      }
    }
    if (visibleSides.length) storageSummary(context,'all','Итого хранение',null,visibleSides);
    storageTable.hidden=!storageBody.rows.length;
    const messages=[storage.message,storage.clientMessage].filter(Boolean);
    storageNotice.hidden=!messages.length;
    storageNotice.textContent=messages.join(' ');
    preview();
  }

  function serviceSummarySide(row) {
    const cell=node('td','vitrine-service-summary-side');
    const amount=node('strong','','—');
    cell.append(amount);
    row.append(cell);
    return {cell,amount};
  }

  function serviceSummaryRow(label,includeCommission,overall=false) {
    const row=node('tr',overall ? 'vitrine-service-total' : 'vitrine-service-section');
    const title=node('th');
    title.scope='row';
    title.colSpan=3;
    const collapsed=!overall && collapsedServiceSections.has(label);
    const toggle=collapsed ? node('button','vitrine-service-toggle',label) : null;
    if (toggle) {
      toggle.type='button';
      toggle.setAttribute('aria-expanded','false');
      title.append(toggle);
    } else title.textContent=label;
    row.append(title);
    const {amount}=serviceSummarySide(row);
    let commission=null, client=null;
    if (active.commission) {
      const side=serviceSummarySide(row);
      client=side.amount;
      if (includeCommission) {
        const markup=node('small','vitrine-service-summary-commission','Наценка ТО ');
        commission=node('span','','—');
        markup.append(commission);
        side.cell.append(markup);
      }
    }
    tbody.append(row);
    const section={amount,commission,client,expanded:!collapsed,toggle};
    toggle?.addEventListener('click',()=>{
      const top=contentScroll.scrollTop;
      setServiceSectionExpanded(section,!section.expanded);
      contentScroll.scrollTop=top;
    });
    return section;
  }

  function isSavedBlankProcessing(line) {
    return line.item.choiceGroup==='BK' && line.item.editable && line.entry?.base.trim()==='';
  }

  function showServiceRate(line,reprice=false) {
    if (line.baseEdited) return;
    const fillSaved=isSavedBlankProcessing(line) && line.quote && (readQuantity(line.factor.value)?.units??0n)>0n;
    line.useQuote=Boolean(!line.entry || reprice || fillSaved);
    line.base.value=line.useQuote ? line.quote?.amount??'' : line.entry.base;
  }

  function applyServiceRates(context,rates,repriceSaved=false) {
    context.ratesPending=false;
    for (const [id,line] of context.lines) {
      line.quote=rates[id.split(':')[0]]??null;
      const reprice=Boolean(repriceSaved && line.item.choiceGroup==='BK' && line.entry?.from && !line.entry?.modified?.base);
      line.missingQuote=reprice && !line.quote;
      showServiceRate(line,reprice);
    }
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
    if (key==='{}') {
      applyServiceRates(context,context.initialRates);
      showStorageQuote(context,context.initialDays,context.initialStorage);
      return Promise.resolve('');
    }

    const controller=new AbortController();
    const request={key,controller};
    const repriceSaved=Object.hasOwn(dates,'BB');
    context.ratesPending=repriceSaved;
    context.storagePreview=request;
    showStorageQuote(context,{},context.pendingStorage);
    request.promise=postServices({action:'previewTripStorage',row:context.row,dates},controller.signal).then(result=>{
      if (active===context && context.storagePreview===request && !controller.signal.aborted) {
        applyServiceRates(context,result.rates,repriceSaved);
        showStorageQuote(context,result.days,result.storage??{});
      }
      return '';
    }).catch(error=>{
      if (controller.signal.aborted) return '';
      if (active===context && context.storagePreview===request) {
        context.storagePreview=null;
        showStorageQuote(context,{},{...context.pendingStorage,message:error.message});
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
    const timing=window.DltkPerformance?.http?.('trip_services_open','dialog');
    let response, data;
    try {
      response=await fetch(url+'&tripServices=1',{signal,cache:'no-store'});
      timing?.headers(response);
      data=await response.json();
    } catch (error) {
      timing?.failed(error);
      throw error;
    }
    const valid=Array.isArray(data?.items);
    timing?.complete(valid);
    if (!response.ok || !valid) throw new Error(data?.error?.message||'Не удалось открыть услуги терминала.');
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
          context.ratesPending=true;
          showStorageQuote(context,{},context.pendingStorage);
        } else requestStorage(context,draft.dates);
      });
    }
    storageFields.hidden=!storageFields.childElementCount;
  }

  function renderLine(item,id,entry,group=null,storageCell=null) {
    const row=storageCell?.parentElement??node('tr');
    const element=group ? node('div','vitrine-storage-entry') : row;
    element.dataset.serviceLine=id;
    const base=node('input','field-input');base.type='text';base.inputMode='decimal';base.maxLength=22;
    if (group) base.placeholder='Ставка';
    base.value=entry?.base??item.rate?.amount??'';
    const label=item.accessible??item.label;
    base.setAttribute('aria-label',(item.manualAmount ? 'Сумма — ' : 'Ставка — ')+label);
    if (item.manualAmount) {
      window.VitrineCompactInput.decimalMoney.bind(base);
      base.placeholder='Сумма';
    }
    const tariffMarker=node('small','cell-muted vitrine-services-rate-date');
    tariffMarker.hidden=true;
    const rateFields=node('div','vitrine-services-rate');
    rateFields.append(base,tariffMarker);
    const factor=node('input','field-input');factor.type='text';factor.inputMode=group ? 'numeric' : 'decimal';factor.maxLength=group ? 5 : 19;
    const unit=group ? 'дни' : 'количество';
    factor.value=item.manualAmount ? (base.value.trim() ? '1' : '0') : (entry?.factor??'0');
    factor.setAttribute('aria-label',(group ? 'Дни' : 'Количество')+' — '+label);
    const decrease=node('button','number-btn','−');
    const increase=node('button','number-btn','+');
    decrease.type=increase.type='button';
    decrease.setAttribute('aria-label','Уменьшить '+unit+' — '+label);
    increase.setAttribute('aria-label','Увеличить '+unit+' — '+label);
    const stepper=node('div','number-input');
    stepper.append(decrease,factor,increase);
    const amount=node(group ? 'span' : 'td','vitrine-services-amount');
    amount.setAttribute('aria-label',(item.manualAmount ? 'Терминалу — ' : 'Сумма — ')+label);
    let clientPrice=null, discountNote=null;
    if (group) {
      element.append(rateFields,stepper,amount);
      storageCell.append(element);
    } else {
      const service=node('th','',item.label);
      service.scope='row';
      discountNote=node('small','vitrine-service-discount-note');
      discountNote.hidden=true;
      service.append(discountNote);
      const rateCell=node('td'), multiplierCell=node('td');
      rateCell.append(rateFields);
      if (item.manualAmount) multiplierCell.textContent='—';
      else multiplierCell.append(stepper);
      row.append(service,rateCell,multiplierCell,amount);
      if (active.commission) {
        const cell=node('td','vitrine-services-commission');
        if (item.choiceGroup==='BK') {
          clientPrice=node('input','field-input vitrine-money-input');
          clientPrice.type='text';
          window.VitrineCompactInput.decimalMoney.bind(clientPrice);
          clientPrice.maxLength=22;
          clientPrice.setAttribute('aria-label','Сумма обработки для клиента — '+label);
          clientPrice.title='Сумма обработки для клиента. Очистите поле, чтобы вернуть автоматический расчёт.';
          cell.append(clientPrice);
        }
        row.append(cell);
      }
      tbody.append(row);
    }
    const tariffEdition=()=>group ? (base.value===entry.base ? entry.from : null) : appliedServiceRate(line)?.from;
    const line={item,base,factor,amount,decrease,increase,entry,initial:entry?.initial??entry,clientPrice,
      quote:item.rate,useQuote:!entry,baseEdited:false,tariffEdition,tariffMarker,discountNote,group,row};
    if (isSavedBlankProcessing(line)) showServiceRate(line);
    if (clientPrice) {
      const saved=active.commission.clientPrices?.[id];
      const legacy=active.commission.overrides[id];
      line.clientPriceOverride=saved===undefined ? null : money(BigInt(saved));
      line.legacyCommission=legacy===undefined ? null : BigInt(legacy);
      clientPrice.addEventListener('input',()=>{
        clientPrice.removeAttribute('aria-invalid');
        line.clientPriceOverride=clientPrice.value.trim()||null;
        line.clientPriceEdited=true;
        preview();
      });
      clientPrice.addEventListener('blur',()=>{if (active && dialog.open) preview();});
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
    };
    base.addEventListener('input',()=>{
      base.removeAttribute('aria-invalid');
      line.useQuote=false;
      if (!group) line.baseEdited=true;
      if (item.manualAmount) factor.value=base.value.trim() ? '1' : '0';
      updatePreview();
    });
    function updateQuantity() {
      factor.removeAttribute('aria-invalid');
      if (isSavedBlankProcessing(line)) showServiceRate(line);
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
    active.canViewTariff=data.canViewTariff===true;
    showClient(active,data.client);
    active.commission=commission;
    commissionColumn.hidden=commissionHeading.hidden=!commission;
    serviceTable.toggleAttribute('data-service-commission',Boolean(commission));
    serviceTable.hidden=!items.length;
    renderStorage(active,data);
    let section;
    for (const item of items) {
      if (item.section!==section) {
        section=item.section;
        active.serviceSummaries.set(section,serviceSummaryRow(section,item.choiceGroup==='BK'));
      }
      const entries=Object.entries(item.saved);
      if (entries.length) entries.forEach(([id,entry])=>renderLine(item,id,entry));
      else renderLine(item,item.code,null);
    }
    if (items.length) active.allServicesSummary=serviceSummaryRow('Итого услуги',false,true);
    content.hidden=total.hidden=false;
    save.hidden=!editable;
    save.disabled=!editable;
    cancel.textContent=editable ? 'Отмена' : 'Закрыть';
    showStorageQuote(active,active.initialDays,active.initialStorage);
  }

  async function load(origin) {
    const controller=new AbortController();
    const row=Number(origin.dataset.row);
    const context={origin,row,controller,lines:new Map(),dateFields:new Map(),serviceSummaries:new Map(),allServicesSummary:null,
      storageGroups:new Map(),storageEdits:new Map(),saving:false,retry:null};
    active=context;
    content.hidden=total.hidden=tripContext.hidden=storageFields.hidden=storageNotice.hidden=true;
    containerTitle.hidden=true;
    terminalTitle.textContent=titleDetails.textContent=containerTitle.textContent='';
    titleFallback.hidden=false;
    showClient(context,null);
    errorText.hidden=false;
    errorText.textContent='Загрузка…';
    save.hidden=false;
    save.disabled=true;
    cancel.textContent='Отмена';
    origin.querySelector('[data-trip-services-button]').setAttribute('aria-expanded','true');
    dialog.showModal();
    contentScroll.scrollTop=0;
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
    if (!trigger || trigger.hidden || dialog.open || window.VitrineGrid?.editing() || window.VitrineGrid?.rangeBusy()) return;
    const origin=trigger.closest('td');
    if (origin) load(origin);
  });

  cancel.addEventListener('click',()=>dialog.close());
  dialog.addEventListener('cancel',event=>{if (active?.saving) event.preventDefault();});
  dialog.addEventListener('keydown',event=>{
    if (event.key!=='Tab' || event.defaultPrevented) return;
    const controls=[...dialog.querySelectorAll('button,input,select,textarea,a[href],[tabindex]')]
      .filter(control=>control.tabIndex>=0 && !control.matches(':disabled') && control.getClientRects().length);
    if (!controls.length) return;
    const first=controls[0],last=controls.at(-1);
    const boundary=event.shiftKey ? first : last;
    if (document.activeElement!==boundary) return;
    event.preventDefault();
    (event.shiftKey ? last : first).focus();
  });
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

  function tariffTable(title,rateTitle,valueTitle,rates) {
    const table=node('table','vitrine-trip-tariff-table');
    const header=node('thead');
    const headerRow=node('tr');
    for (const text of [rateTitle,valueTitle]) {
      const cell=node('th','',text);
      cell.scope='col';
      headerRow.append(cell);
    }
    header.append(headerRow);
    const body=node('tbody');
    const matchingRates=new Map();
    for (const rate of rates) {
      if (!matchingRates.has(rate.label)) matchingRates.set(rate.label,[]);
      matchingRates.get(rate.label).push(rate);
    }
    for (const rate of rates) {
      const label=node('th','',rate.label);
      label.scope='row';
      const matching=matchingRates.get(rate.label);
      if (matching.length>1) {
        const sameDate=matching.filter(other=>other.date===rate.date);
        const sameEdition=sameDate.filter(other=>other.mode===rate.mode);
        const sameSource=sameEdition.filter(other=>other.source===rate.source);
        const context=[
          sameDate.length<matching.length ? 'с '+tariffDateLabel(rate.date) : '',
          sameEdition.length<sameDate.length ? rate.mode : '',
          sameEdition.length>1 ? rate.source : '',
          sameSource.length>1 ? 'позиция '+(sameSource.indexOf(rate)+1) : '',
        ].filter(Boolean).join(' · ');
        if (context) label.append(node('small','vitrine-trip-tariff-source',context));
      }
      const row=node('tr');
      const value=node('td','',rate.value==='' || rate.value==null ? '—' : rate.value);
      if (rate.discount) {
        const used=[...active.lines.values()].some(line=>{
          const entry=appliedServiceRate(line);
          return readQuantity(line.factor.value)?.units>0n && entry?.from===rate.date
            && entry.discount?.key===rate.discount.key && entry.discount.percent===rate.discount.percent
            && entry.discount.baseMinor===rate.discount.baseMinor;
        });
        const discounted=node('strong','vitrine-trip-tariff-discount',rate.discountedValue);
        const note=node('small','vitrine-trip-tariff-source');
        note.append(node('strong','vitrine-trip-tariff-discount',discountLabel(rate.discount)));
        if (used) {
          value.replaceChildren(discounted);
          note.append(' · без скидки '+rate.value);
        } else {
          note.append(' · ',discounted);
        }
        value.append(note);
      }
      row.append(label,value);
      body.append(row);
    }
    table.append(node('caption','',title),header,body);
    return table;
  }

  function showTariffRates(data) {
    const rates=[...data.services,...data.storage];
    const editionLabels=[...new Set(rates.map(rate=>rate.date))].sort().map(date=>'с '+tariffDateLabel(date));
    tariffContext.textContent=[data.name,data.size+' футов',data.mode].filter(Boolean).join(' · ');
    tariffContext.hidden=false;
    tariffEditions.textContent=editionLabels.length
      ? (editionLabels.length===1 ? 'Тарифы ' : 'Редакции тарифов ')+editionLabels.join(', ') : '';
    tariffEditions.hidden=!editionLabels.length;
    const tables=[];
    if (data.services.length) tables.push(tariffTable('Услуги','Услуга','Ставка',data.services));
    if (data.storage.length) tables.push(tariffTable('Хранение','Период','Значение',data.storage));
    tariffRows.replaceChildren(...tables);
    tariffRows.hidden=!tables.length;
    tariffMessage.hidden=Boolean(tables.length);
    if (!tables.length) tariffMessage.textContent='Для этого рейса нет доступных тарифов.';
  }

  tariffOpen.addEventListener('click',async()=>{
    const context=active;
    if (!context?.canViewTariff || context.saving || tariffDialog.open) return;
    const quote=storageDraft(context);
    if (quote.invalid) {
      window.PlanexNotifications.show({tone:'warning',message:'Проверьте даты рейса.'});
      return;
    }
    tariffRead?.abort();
    const controller=new AbortController();
    tariffRead=controller;
    tariffMessage.textContent='Загрузка…';
    tariffMessage.hidden=false;
    tariffContext.hidden=tariffEditions.hidden=tariffRows.hidden=true;
    tariffOpen.setAttribute('aria-expanded','true');
    tariffDialog.showModal();
    try {
      const data=await postServices({action:'readTripServiceTariff',row:context.row,dates:quote.dates},controller.signal);
      if (active===context && tariffRead===controller && !controller.signal.aborted) showTariffRates(data);
    } catch (error) {
      if (tariffRead===controller && !controller.signal.aborted) tariffMessage.textContent=error.message;
    }
  });
  tariffClose.addEventListener('click',()=>tariffDialog.close());
  tariffDialog.addEventListener('close',()=>{
    if (tariffDialog.open) return;
    tariffRead?.abort();
    tariffRead=null;
    tariffRows.replaceChildren();
    tariffOpen.setAttribute('aria-expanded','false');
    if (dialog.open && !tariffOpen.hidden) tariffOpen.focus({preventScroll:true});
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
    const items={},clientPriceEdits={};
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
      if (quantity?.units && line.missingQuote && rate===null) {
        line.base.setAttribute('aria-invalid','true');
        focusServiceField(line,line.base);
        window.PlanexNotifications.show({tone:'danger',
          message:'Для услуги «'+line.item.label+'» нет тарифа на выбранную дату. Укажите ставку вручную или измените дату выпуска.'});
        return;
      }
      const legacy=rate===null && line.entry?.base.trim()===base && quantity &&
        (quantity.units===0n || quantity.units===quantity.scale);
      const validAmount=base==='' || legacy || lineAmount(rate,quantity)!==null;
      const invalid=!quantity ? line.factor : validAmount ? null : line.item.manualAmount || rate===null ? line.base : line.factor;
      if (invalid) {
        invalid.setAttribute('aria-invalid','true');
        focusServiceField(line,invalid);
        const field=invalid===line.base ? (line.item.manualAmount ? 'сумму' : 'ставку') : 'количество';
        window.PlanexNotifications.show({tone:'danger',message:'Проверьте '+field+' услуги «'+line.item.label+'».'});
        return;
      }
      items[id]={base:legacy ? line.entry.base : base,factor};
      if (line.baseEdited && !line.item.manualAmount) items[id].manualRate=true;
      if (line.useQuote && line.quote && rate===readRate(line.quote.amount)) {
        items[id].quotedRate={from:line.quote.from,discount:line.quote.discount??null};
      }
      if (line.clientPrice && quantity?.units) {
        const value=line.clientPriceOverride;
        const price=value===null ? null : readRate(value);
        if (value!==null && (price===null || price<0n || lineAmount(rate,quantity)===null)) {
          line.clientPrice.setAttribute('aria-invalid','true');
          focusServiceField(line,line.clientPrice);
          window.PlanexNotifications.show({tone:'danger',
            message:'Укажите ставку терминала и неотрицательную сумму обработки для клиента.'});
          return;
        }
        if (line.clientPriceEdited) clientPriceEdits[id]=value??'';
      }
    }
    const storageEdits=submittedStorage(context);
    if (storageEdits===null) return;
    const focused=document.activeElement;
    context.saving=true;
    const signature=JSON.stringify({items,dates,storageEdits,clientPriceEdits});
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
        requestId:context.retry.id,items,dates,storageEdits,clientPriceEdits});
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
