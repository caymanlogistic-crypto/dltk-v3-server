'use strict';
(() => {
  const dialog=document.getElementById('trip-services-dialog');
  if (!dialog) return;

  const form=dialog.querySelector('form');
  const errorText=dialog.querySelector('[data-services-message]');
  const tripContext=dialog.querySelector('[data-services-context]');
  const pager=dialog.querySelector('[data-services-pages]');
  const pageStatus=pager.querySelector('[role="status"]');
  const pageButtons=[...pager.querySelectorAll('button')];
  const content=dialog.querySelector('[data-services-items]');
  const tbody=content.querySelector('tbody');
  const total=dialog.querySelector('[data-services-total]');
  const totalAmount=total.querySelector('strong');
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
    totalAmount.textContent=complete ? money(sum)+' ₽' : '—';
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
        : (base.value===item.rate?.amount ? item.rate.from : null);
      rateDate.textContent=from ? 'с '+from.split('-').reverse().join('.') : '';
      rateDate.hidden=!from;
    }
    const rateFields=node('div','vitrine-services-rate');
    showDate();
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
    const line={item,base,factor,amount,decrease,increase,entry};
    active.lines.set(id,line);
    lineState(line);
    const updatePreview=()=>{
      preview();
      fitAfterInput(tr);
    };
    base.addEventListener('input',()=>{
      base.removeAttribute('aria-invalid');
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
    preview();
    fitPages();
  }

  async function load(origin) {
    const controller=new AbortController();
    const row=Number(origin.dataset.row);
    const context={origin,row,controller,lines:new Map(),saving:false,retry:null};
    active=context;
    content.hidden=total.hidden=pager.hidden=tripContext.hidden=true;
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
    active?.origin.querySelector('[data-trip-services-button]')?.setAttribute('aria-expanded','false');
    active?.origin.focus({preventScroll:true});
    active=null;
    tbody.replaceChildren();
  });

  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (!active?.version || active.saving || save.disabled) return;
    const context=active;
    context.fitAnchor=document.activeElement?.closest('[data-service-line]')??context.pages[context.page][0];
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
    const signature=JSON.stringify(items);
    if (context.retry?.signature!==signature) context.retry={signature,id:crypto.randomUUID()};
    save.disabled=cancel.disabled=true;
    for (const line of context.lines.values()) lineState(line);
    try {
      const response=await fetch(window.VitrineGridScope.url('/api/vitrine/cell'),{
        method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({action:'saveTripServices',row:context.row,version:context.version,requestId:context.retry.id,items})
      });
      const data=await response.json();
      if (!response.ok || !Array.isArray(data.cells)) throw new Error(data.error?.message||'Не удалось сохранить услуги терминала.');
      for (const patch of data.cells) window.VitrineRows?.patch(patch);
      window.VitrineRows?.refreshTripStorage(context.row,'BL');
      dialog.close();
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      context.saving=false;
      save.disabled=cancel.disabled=false;
      for (const line of context.lines.values()) lineState(line);
      if (dialog.open && focused instanceof HTMLElement) focused.focus({preventScroll:true});
    }
  });
})();
