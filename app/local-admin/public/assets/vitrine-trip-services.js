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

  function lineAmount(base,coefficient) {
    const rate=base.trim().match(/^([+-]?)([0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,]([0-9]{1,2}))?$/);
    const factor=coefficient.match(/^([0-9]{1,12})(?:[.,]([0-9]{1,6}))?$/);
    if (!rate || !factor) return null;
    const whole=rate[2].replace(/\s/g,'');
    if (whole.length>12) return null;
    const minor=BigInt(whole)*100n+BigInt((rate[3]??'').padEnd(2,'0'));
    const fraction=factor[2]??'';
    const multiplier=BigInt(factor[1]+fraction);
    if (multiplier===0n) return null;
    const scale=10n**BigInt(fraction.length);
    const result=(minor*multiplier+scale/2n)/scale;
    return result>limit ? null : (rate[1]==='-' ? -result : result);
  }

  function preview() {
    let sum=0n, complete=true;
    for (const line of active.lines.values()) {
      const amount=line.enabled.checked ? lineAmount(line.base.value,line.factor.value) : null;
      line.amount.textContent=amount===null ? '—' : money(amount);
      if (amount!==null) sum+=amount;
      else if (line.enabled.checked) complete=false;
    }
    totalAmount.textContent=complete ? money(sum)+' ₽' : '—';
  }

  function lineState(line) {
    const {item,enabled,base,factor,repeat}=line;
    enabled.disabled=!item.editable || active.saving;
    base.disabled=factor.disabled=repeat.disabled=enabled.disabled || !enabled.checked;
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

  function renderLine(item,id,entry,after=null) {
    const tr=node('tr');
    tr.dataset.serviceLine=id;
    const service=node('th');service.scope='row';
    const label=node('label','checkbox-item');
    const enabled=node('input');enabled.type='checkbox';enabled.checked=Boolean(entry);
    const mark=node('span','checkbox-mark');mark.setAttribute('aria-hidden','true');
    label.append(enabled,mark,node('span','',item.label));service.append(label);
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
    factor.value=entry?.factor??'1';factor.setAttribute('aria-label','Коэффициент — '+item.label);
    multiplierCell.append(factor);
    const amount=node('td','vitrine-services-amount');
    amount.setAttribute('aria-label','Сумма — '+item.label);
    const action=node('td');
    const repeat=node('button','btn btn-secondary btn-icon','+');
    repeat.type='button';
    repeat.setAttribute('aria-label','Добавить ещё — '+item.label);
    if (!item.editable || item.code.startsWith('manual-')) repeat.hidden=true;
    action.append(repeat);tr.append(service,rateCell,multiplierCell,amount,action);
    if (after) after.after(tr); else tbody.append(tr);
    const line={item,enabled,base,factor,amount,repeat,entry};
    active.lines.set(id,line);
    lineState(line);
    const updatePreview=()=>{
      preview();
      fitAfterInput(tr);
    };
    enabled.addEventListener('change',()=>{
      lineState(line);
      updatePreview();
    });
    base.addEventListener('input',()=>{
      base.removeAttribute('aria-invalid');
      showDate();
      updatePreview();
    });
    factor.addEventListener('input',()=>{
      factor.removeAttribute('aria-invalid');
      updatePreview();
    });
    repeat.addEventListener('click',()=>{
      let next=1;
      while (active.lines.has(item.code+':'+next)) next++;
      if (active.lines.size>=100) return;
      const added=renderLine(item,item.code+':'+next,{base:base.value,factor:'1',from:
        base.value===entry?.base ? entry.from : (base.value===item.rate?.amount ? item.rate.from : null)},tr);
      preview();
      fitPages(added);
      added.querySelector('input[inputmode="decimal"]').focus();
    });
    return tr;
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
        title.colSpan=5;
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
      if (!line.item.editable || !line.enabled.checked) continue;
      const base=line.base.value,factor=line.factor.value;
      const legacy=line.entry?.base===base && line.entry.factor==='1' && factor==='1' && lineAmount(base,'1')===null;
      if (!legacy && lineAmount(base,factor)===null) {
        const invalid=lineAmount(base,'1')===null ? line.base : line.factor;
        invalid.setAttribute('aria-invalid','true');
        context.fitAnchor=invalid.closest('tr');
        showPageWith(context.fitAnchor);
        invalid.focus();
        const field=invalid===line.base ? 'ставку' : 'коэффициент';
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
