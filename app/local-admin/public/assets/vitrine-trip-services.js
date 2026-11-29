'use strict';
(() => {
  const dialog=document.getElementById('trip-services-dialog');
  if (!dialog) return;

  const form=dialog.querySelector('form');
  const errorText=dialog.querySelector('[data-services-message]');
  const tripContext=dialog.querySelector('[data-services-context]');
  const storageFields=dialog.querySelector('[data-services-storage]');
  const dateMask=window.VitrineCompactInput.date;
  const dateLabels={BA:'Закрытие',BB:'Выпуск',BD:'Убытие'};
  const dayLabels={BC:'СВХ, факт (дни)',BE:'Терминал, факт (дни)'};
  const storageQuotes=dialog.querySelector('[data-services-storage-quotes]');
  const storageNotice=storageQuotes.querySelector('[data-storage-notice]');
  const quoteDetails=Object.fromEntries([...storageQuotes.querySelectorAll('[data-storage-quote]')]
    .map(details=>[details.dataset.storageQuote,details]));
  const pager=dialog.querySelector('[data-services-pages]');
  const pageStatus=pager.querySelector('[role="status"]');
  const pageButtons=[...pager.querySelectorAll('button')];
  const content=dialog.querySelector('[data-services-items]');
  const tbody=content.querySelector('tbody');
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
  let active=null;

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

  function preview() {
    let sum=0n, complete=true;
    for (const line of active.lines.values()) {
      const quantity=readQuantity(line.factor.value);
      const amount=quantity?.units ? lineAmount(readRate(line.base.value),quantity) : null;
      line.amount.textContent=amount===null ? '—' : money(amount);
      if (amount!==null) sum+=amount;
      else if (quantity?.units!==0n) complete=false;
    }
    const storage=active.storage??{};
    subtotal.hidden=storage.showTotals && Boolean(storage.terminal || storage.client);
    totalAmount.textContent=complete ? money(sum)+' ₽' : '—';
    for (const [scope,line] of Object.entries(storageTotals)) {
      const quote=storage[scope];
      line.hidden=!storage.showTotals || (scope==='client' && !storage.clientVisible);
      line.querySelector('strong').textContent=complete && quote ? money(sum+BigInt(quote.total))+' ₽' : '—';
    }
  }

  function lineState(line) {
    const {item,base,factor,decrease,increase}=line;
    const disabled=!item.editable || active.saving;
    factor.disabled=disabled;
    base.disabled=disabled || !readQuantity(factor.value)?.units;
    decrease.disabled=disabled || shiftQuantity(factor.value,-1)===null;
    increase.disabled=disabled || shiftQuantity(factor.value,1)===null;
  }

  function showPage(index) {
    const {pages}=active;
    active.page=index;
    pages.forEach((rows,i)=>rows.forEach(row=>row.hidden=i!==index));
    pager.hidden=pages.length<2;
    pageStatus.textContent=(index+1)+' / '+pages.length;
    pageButtons[0].disabled=index===0;
    pageButtons[1].disabled=index===pages.length-1;
  }

  function showPageWith(row) {
    const index=active.pages.findIndex(rows=>rows.includes(row));
    showPage(Math.max(0,index));
  }

  function fitPages(anchor) {
    active.fitAnchor=anchor;
    const rows=[...tbody.rows];
    if (!rows.length) return;
    rows.forEach(row=>row.hidden=false);
    const table=tbody.closest('table');
    const room=()=>parseFloat(getComputedStyle(dialog).maxHeight)-form.offsetHeight+table.offsetHeight-4;
    pager.hidden=true;
    if (table.offsetHeight<=room()) {
      active.pages=[rows];
    } else {
      pager.hidden=false;
      const available=room();
      active.pages=[[]];
      let used=0;
      rows.forEach((row,index)=>{
        const height=row.getBoundingClientRect().height;
        const next=row.classList.contains('vitrine-service-section') ? (rows[index+1]?.getBoundingClientRect().height??0) : 0;
        if (used && used+height+next>available) {
          active.pages.push([]);
          used=0;
        }
        active.pages.at(-1).push(row);
        used+=height;
      });
    }
    showPageWith(anchor);
  }

  for (const button of pageButtons) {
    button.addEventListener('click',()=>{
      showPage(active.page+Number(button.dataset.servicesStep));
      active.fitAnchor=active.pages[active.page][0];
      if (button.disabled) pageButtons.find(other=>!other.disabled)?.focus();
    });
  }

  window.addEventListener('resize',()=>{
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

  function showStorageDays(context,days) {
    for (const [column,output] of context.dayFields) output.value=days[column]||'—';
  }

  function showStorageQuote(context,storage) {
    context.storage=storage;
    for (const [scope,details] of Object.entries(quoteDetails)) {
      const quote=storage[scope];
      details.hidden=!quote;
      if (!quote) continue;
      const groups={before_clearance:{label:'СВХ',free:0,paid:0},after_clearance:{label:'После выпуска',free:0,paid:0}};
      const rates=[];
      for (const segment of quote.segments) {
        const group=groups[segment.stage];
        group[Number(segment.rate)===0 ? 'free' : 'paid']+=segment.days;
        if (Number(segment.rate)===0) continue;
        const last=rates.at(-1);
        if (last?.stage===segment.stage && last.rate===segment.rate && last.edition===segment.edition) {
          last.days+=segment.days;
        } else {
          rates.push({...segment,label:group.label});
        }
      }
      const parts=Object.values(groups).filter(group=>group.free+group.paid>0)
        .map(({label,free,paid})=>label+': '+free+' беспл. · '+paid+' платн.');
      const price=money(BigInt(quote.total))+' ₽';
      const rate=rates.length===1 ? ' ('+money(BigInt(rates[0].rate))+' ₽/день)' : '';
      details.querySelector('[data-storage-summary]').textContent=[...parts,price+rate].join(' · ');
      const rule=scope==='client' ? ['По условиям клиента бесплатно '+storage.clientFreeDays+' дн.'] : [];
      const rateLines=rates.map(({label,rate,days,edition})=>
        label+': '+days+' дн. × '+money(BigInt(rate))+' ₽, прайс с '+edition.split('-').reverse().join('.'));
      details.querySelector('[data-storage-rates]').textContent=[...rule,...rateLines].join(' · ') || 'Платных дней нет.';
    }
    const messages=[storage.message,storage.clientMessage].filter(Boolean);
    storageNotice.hidden=!messages.length;
    storageNotice.textContent=messages.join(' ');
    storageQuotes.hidden=!messages.length && !storage.terminal && !storage.client;
    preview();
  }

  storageQuotes.addEventListener('toggle',()=>{
    if (active?.pages) fitAfterInput(active.fitAnchor);
  },true);

  function applyServiceRates(context,rates) {
    for (const [id,line] of context.lines) {
      line.quote=rates[id.split(':')[0]]??null;
      if (line.useQuote) line.base.value=line.quote?.amount??'';
      line.showDate();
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
    if (key==='{}') {
      showStorageDays(context,context.initialDays);
      showStorageQuote(context,context.initialStorage);
      applyServiceRates(context,context.initialRates);
      return Promise.resolve('');
    }

    const controller=new AbortController();
    const request={key,controller};
    context.storagePreview=request;
    showStorageDays(context,{});
    showStorageQuote(context,context.pendingStorage);
    request.promise=postServices({action:'previewTripStorage',row:context.row,dates},controller.signal).then(result=>{
      if (active===context && context.storagePreview===request && !controller.signal.aborted) {
        showStorageDays(context,result.days);
        showStorageQuote(context,result.storage??{});
        applyServiceRates(context,result.rates);
      }
      return '';
    }).catch(error=>{
      if (controller.signal.aborted) return '';
      if (active===context && context.storagePreview===request) {
        context.storagePreview=null;
        showStorageQuote(context,{...context.pendingStorage,message:error.message});
        fitAfterInput(context.fitAnchor);
      }
      return error.message;
    });
    return request.promise;
  }

  function renderStorage(context,data) {
    context.initialDays=data.days??{};
    context.initialStorage=data.storage??{};
    context.pendingStorage={showTotals:context.initialStorage.showTotals,clientVisible:context.initialStorage.clientVisible};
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
      group.append(caption,input);
      storageFields.append(group);
      const field={input,editable:state.editable,initial:state.value};
      context.dateFields.set(column,field);
      if (!state.editable) continue;
      dateMask.bind(input,{digitsOnlyPaste:true});
      field.calendar=window.VitrineCalendar.attach(dialog,input,{kind:'date',min:'2000-01-01',max:'2099-12-31'});
      input.addEventListener('input',()=>{
        input.removeAttribute('aria-invalid');
        const draft=storageDraft(context);
        if (draft.invalid) {
          context.storagePreview?.controller.abort();
          context.storagePreview=null;
          showStorageDays(context,{});
          showStorageQuote(context,context.pendingStorage);
        } else requestStorage(context,draft.dates);
      });
    }
    for (const [column,label] of Object.entries(dayLabels)) {
      if (!Object.hasOwn(context.initialDays,column)) continue;
      const group=node('div','vitrine-services-storage-field');
      const output=node('output','vitrine-services-days');
      output.setAttribute('aria-label',label);
      group.append(node('span','field-label',label),output);
      storageFields.append(group);
      context.dayFields.set(column,output);
    }
    storageFields.hidden=!storageFields.childElementCount;
    showStorageDays(context,context.initialDays);
  }

  function renderLine(item,id,entry) {
    const tr=node('tr');
    tr.dataset.serviceLine=id;
    const service=node('th','',item.label);
    service.scope='row';
    const rateCell=node('td');
    const base=node('input','field-input');base.type='text';base.inputMode='decimal';base.maxLength=22;
    base.value=entry?.base??item.rate?.amount??'';
    base.setAttribute('aria-label','Ставка — '+item.label);
    const rateDate=node('small','cell-muted vitrine-services-rate-date');
    function showDate() {
      const from=entry && base.value===entry.base ? entry.from
        : (base.value===line.quote?.amount ? line.quote.from : null);
      rateDate.textContent=from ? 'с '+from.split('-').reverse().join('.') : '';
      rateDate.hidden=!from;
    }
    const rateFields=node('div','vitrine-services-rate');
    rateFields.append(base,rateDate);
    rateCell.append(rateFields);
    const multiplierCell=node('td');
    const factor=node('input','field-input');factor.type='text';factor.inputMode='decimal';factor.maxLength=19;
    factor.value=entry?.factor??'0';factor.setAttribute('aria-label','Количество — '+item.label);
    const decrease=node('button','number-btn','−');
    const increase=node('button','number-btn','+');
    decrease.type=increase.type='button';
    decrease.setAttribute('aria-label','Уменьшить количество — '+item.label);
    increase.setAttribute('aria-label','Увеличить количество — '+item.label);
    const stepper=node('div','number-input');
    stepper.append(decrease,factor,increase);
    multiplierCell.append(stepper);
    const amount=node('td','vitrine-services-amount');
    amount.setAttribute('aria-label','Сумма — '+item.label);
    tr.append(service,rateCell,multiplierCell,amount);
    tbody.append(tr);
    const line={item,base,factor,amount,decrease,increase,entry,quote:item.rate,useQuote:!entry,showDate};
    active.lines.set(id,line);
    showDate();
    lineState(line);
    const updatePreview=()=>{
      preview();
      fitAfterInput(tr);
    };
    base.addEventListener('input',()=>{
      base.removeAttribute('aria-invalid');
      line.useQuote=false;
      showDate();
      updatePreview();
    });
    function updateQuantity() {
      factor.removeAttribute('aria-invalid');
      lineState(line);
      updatePreview();
    }
    function stepQuantity(step,button) {
      const next=shiftQuantity(factor.value,step);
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
    const {items,trip,version,editable}=data;
    active.version=version;
    errorText.hidden=true;
    tripContext.textContent=[trip?.container,trip?.terminal].filter(Boolean).join(' · ');
    tripContext.hidden=!tripContext.textContent;
    renderStorage(active,data);
    let section;
    for (const item of items) {
      if (item.section!==section) {
        section=item.section;
        const heading=node('tr','vitrine-service-section');
        const title=node('th','',section);
        title.colSpan=4;
        heading.append(title);
        tbody.append(heading);
      }
      const entries=Object.entries(item.saved);
      if (entries.length) entries.forEach(([id,entry])=>renderLine(item,id,entry));
      else renderLine(item,item.code,null);
    }
    content.hidden=total.hidden=false;
    save.hidden=!editable;
    save.disabled=!editable;
    cancel.textContent=editable ? 'Отмена' : 'Закрыть';
    showStorageQuote(active,active.initialStorage);
    fitPages();
  }

  async function load(origin) {
    const controller=new AbortController();
    const row=Number(origin.dataset.row);
    const context={origin,row,controller,lines:new Map(),dateFields:new Map(),dayFields:new Map(),saving:false,retry:null};
    active=context;
    content.hidden=total.hidden=pager.hidden=tripContext.hidden=storageFields.hidden=storageQuotes.hidden=true;
    for (const details of Object.values(quoteDetails)) details.open=false;
    tripContext.textContent='';
    errorText.hidden=false;
    errorText.textContent='Загрузка…';
    save.hidden=false;
    save.disabled=true;
    cancel.textContent='Отмена';
    origin.querySelector('[data-trip-services-button]').setAttribute('aria-expanded','true');
    dialog.showModal();
    try {
      const url=window.VitrineGridScope.url('/api/vitrine/rows',{ids:[row],rowFilters:true});
      const response=await fetch(url+'&tripServices=1',{signal:controller.signal,cache:'no-store'});
      const data=await response.json();
      if (!response.ok || !Array.isArray(data.items)) throw new Error(data.error?.message||'Не удалось открыть услуги терминала.');
      if (active===context) render(data);
    } catch (error) {
      if (active===context && !controller.signal.aborted) {
        errorText.textContent='Не удалось открыть услуги терминала.';
        window.PlanexNotifications.show({tone:'danger',message:error.message});
      }
    }
  }

  document.addEventListener('click',event=>{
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
    for (const field of active?.dateFields.values()??[]) field.calendar?.close();
    storageFields.replaceChildren();
    active?.origin.querySelector('[data-trip-services-button]')?.setAttribute('aria-expanded','false');
    active?.origin.focus({preventScroll:true});
    active=null;
    tbody.replaceChildren();
  });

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
    const items={};
    for (const [id,line] of context.lines) {
      if (!line.item.editable) continue;
      const base=line.base.value,factor=line.factor.value;
      const quantity=readQuantity(factor);
      if (quantity?.units===0n) continue;
      const rate=readRate(base);
      const legacy=rate===null && line.entry?.base===base && line.entry.factor==='1' && factor==='1';
      const invalid=!quantity ? line.factor : legacy || lineAmount(rate,quantity)!==null ? null
        : rate===null ? line.base : line.factor;
      if (invalid) {
        invalid.setAttribute('aria-invalid','true');
        context.fitAnchor=invalid.closest('tr');
        showPageWith(context.fitAnchor);
        invalid.focus();
        const field=invalid===line.base ? 'ставку' : 'количество';
        window.PlanexNotifications.show({tone:'danger',message:'Проверьте '+field+' услуги «'+line.item.label+'».'});
        return;
      }
      items[id]={base,factor};
    }
    const focused=document.activeElement;
    context.saving=true;
    const signature=JSON.stringify({items,dates});
    if (context.retry?.signature!==signature) context.retry={signature,id:crypto.randomUUID()};
    save.disabled=cancel.disabled=true;
    for (const line of context.lines.values()) lineState(line);
    for (const field of context.dateFields.values()) {
      if (!field.editable) continue;
      field.calendar.close();
      field.input.disabled=field.calendar.toggle.disabled=true;
    }
    try {
      const data=await postServices({action:'saveTripServices',row:context.row,version:context.version,
        requestId:context.retry.id,items,dates});
      if (!Array.isArray(data.cells)) throw new Error('Не удалось сохранить услуги терминала.');
      for (const patch of data.cells) window.VitrineRows?.patch(patch);
      window.VitrineRows?.refreshTripStorage(context.row,'BL');
      dialog.close();
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      context.saving=false;
      save.disabled=cancel.disabled=false;
      for (const line of context.lines.values()) lineState(line);
      for (const field of context.dateFields.values()) {
        if (field.editable) field.input.disabled=field.calendar.toggle.disabled=false;
      }
      if (dialog.open && focused instanceof HTMLElement) focused.focus({preventScroll:true});
    }
  });
})();
