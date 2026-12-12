'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const dialog = document.getElementById('client-invoice-dialog');
  if (!dialog) return;
  dialog.style.setProperty('--vitrine-editor-left','0px');
  dialog.style.setProperty('--vitrine-editor-top','0px');
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const find = name => dialog.querySelector('[data-client-invoice-'+name+']');
  const title = dialog.querySelector('h2');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const endpoint = document.querySelector('meta[name="app-base-path"]').content + '/api/workspace/client-invoices';
  const requisites = find('requisites');
  const rowList = find('lines');
  const productBox = find('product');
  const draftBox = find('draft-list');
  const content = find('content');
  const close = find('close');
  const back = find('back');
  const save = find('save');
  const create = find('create');
  const history = find('history');
  const previewButton = find('preview');
  const draftList = find('list');
  const searchForm = document.querySelector('[data-invoice-search]');
  const notice = (message,tone) => window.PlanexNotifications.show({message,tone});
  const errorNotice = error => notice(error.message || 'Не удалось сохранить счёт.','danger');
  const dateDisplay = new Intl.DateTimeFormat('ru-RU',{dateStyle:'short',timeZone:'Europe/Moscow'});
  let state, template, draft, current, productPicker, client, returnFocus;
  let busy = false, dirty = false, searchVersion = 0, searchTimer, requestKey = null;
  let compose = false, preview = false, fromDraftList = false;
  const isBase=()=>client===0;

  if (searchForm) {
    const field=searchForm.elements.q;
    const progress=searchForm.querySelector('[data-vitrine-search-progress]');
    const list=document.querySelector('[data-invoice-register]');
    let timer, pendingSearch, appliedQuery=location.search;

    async function updateRegister() {
      clearTimeout(timer);
      if (dialog.open) return;
      const url=new URL(searchForm.action);
      url.search=new URLSearchParams(new FormData(searchForm));
      const query=field.value.trim();
      if (query) url.searchParams.set('q',query); else url.searchParams.delete('q');
      if (url.search===appliedQuery) return;
      const controller=new AbortController();
      pendingSearch=controller;
      field.setAttribute('aria-busy','true');
      progress.hidden=false;
      try {
        const response=await fetch(url,{credentials:'same-origin',signal:controller.signal});
        if (!response.ok) throw new Error('Не удалось обновить список.');
        const page=new DOMParser().parseFromString(await response.text(),'text/html');
        const rows=page.querySelector('[data-invoice-register]');
        if (!rows) throw new Error('Не удалось обновить список.');
        if (controller.signal.aborted || dialog.open || query!==field.value.trim()) return;
        list.replaceChildren(...rows.children);
        for (const selector of ['[data-invoice-empty]','[data-invoice-pagination]']) {
          document.querySelector(selector).replaceWith(page.querySelector(selector));
        }
        list.closest('.vitrine-table-scroll').scrollTop=0;
        window.dispatchEvent(new Event('vitrine-rows-updated'));
        appliedQuery=url.search;
        window.history.replaceState(window.history.state,'',url);
      } catch (error) {
        if (!controller.signal.aborted && !scope?.inactive) errorNotice(error);
      } finally {
        if (pendingSearch===controller) {
          field.removeAttribute('aria-busy');
          progress.hidden=true;
        }
      }
    }

    function scheduleRegister() {
      pendingSearch?.abort();
      clearTimeout(timer);
      timer=setTimeout(updateRegister,220);
    }
    on(searchForm,'submit',event=>{
      event.preventDefault();
      pendingSearch?.abort();
      void updateRegister();
    });
    on(field,'input',event=>{ if (!event.isComposing) scheduleRegister(); });
    on(field,'compositionend',scheduleRegister);
    on(dialog,'close',()=>{
      if (field.value.trim()!==(new URLSearchParams(appliedQuery).get('q')??'')) scheduleRegister();
    });
    scope?.cleanup?.(()=>{ clearTimeout(timer);pendingSearch?.abort(); });
  }

  async function request(query={},body=null) {
    const url = endpoint+'?'+new URLSearchParams({client,...query});
    const options = body===null ? {} : {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify({client,...body})};
    const response = await fetch(url,{credentials:'same-origin',...options});
    const result = await response.json();
    if (!response.ok || result.error) {
      const error=new Error(result.error?.message || 'Не удалось выполнить действие.');
      error.invoiceField=result.error?.details;
      throw error;
    }
    return result;
  }

  async function perform(task) {
    if (busy) return;
    const previousFocus=document.activeElement;
    let nextFocus;
    busy=true;
    dialog.setAttribute('aria-busy','true');
    close.disabled=back.disabled=save.disabled=create.disabled=history.disabled=previewButton.disabled=true;
    content.inert=true;
    try { nextFocus=await task(); }
    catch (error) {
      const {line,field}=error.invoiceField ?? {};
      const row=rowList.rows[line];
      nextFocus=row && [...row.querySelectorAll('[data-invoice-line-field]')]
        .find(input=>input.dataset.invoiceLineField===field);
      nextFocus?.setAttribute('aria-invalid','true');
      errorNotice(error);
    }
    finally {
      busy=false;
      dialog.removeAttribute('aria-busy');
      content.inert=false;
      close.disabled=back.disabled=save.disabled=create.disabled=history.disabled=previewButton.disabled=false;
      const focus=nextFocus ?? previousFocus;
      if (dialog.open) (focus?.isConnected ? focus : close).focus({preventScroll:!focus?.hasAttribute('aria-invalid')});
    }
  }

  function markDirty(value=true) {
    dirty=value;
    close.textContent=value ? 'Отмена' : 'Закрыть';
    create.textContent=value && !compose ? 'Сохранить и создать черновик' : 'Создать черновик';
    if (draft && value) {
      previewButton.textContent='Сохранить и проверить';
      find('stage').textContent='Сохраните изменения, чтобы обновить готовность данных.';
      showTotals(null);
    }
  }

  function newLabel(text) {
    const label=document.createElement('label');
    const name=document.createElement('span');
    name.className='field-label';
    name.textContent=text;
    label.append(name);
    return label;
  }

  function select(label,values,selected,onSelect,emptyLabel='Не выбран') {
    const options=[{value:'',label:emptyLabel},...Object.entries(values).map(([value,label])=>({value,label}))];
    const picker=window.VitrineSelect.create(options,selected,{showLabels:true,floating:true,onSelect});
    picker.field.setAttribute('aria-label',label);
    picker.field.disabled=!state.client.canEdit || Boolean(draft);
    openSelectOnEnter(picker);
    return picker;
  }

  function input(label,value,onInput,{maxLength=1000,decimal=false,lineField,multiline=false}={}) {
    const field=document.createElement(multiline ? 'textarea' : 'input');
    field.className=multiline ? 'field-textarea' : 'field-input';
    if (multiline) field.rows=3;
    else field.type='text';
    field.value=value;
    field.maxLength=maxLength;
    if (decimal) field.inputMode='decimal';
    field.readOnly=!state.client.canEdit;
    field.setAttribute('aria-label',label);
    if (lineField) field.dataset.invoiceLineField=lineField;
    field.addEventListener('input',()=>{
      field.removeAttribute('aria-invalid');
      onInput(field.value);
      markDirty();
    });
    return field;
  }

  function namedField(label,node) {
    const field=newLabel(label);
    field.append(node);
    return field;
  }

  function openSelectOnEnter(picker) {
    picker.field.addEventListener('keydown',event=>{
      if (event.key!=='Enter' || event.defaultPrevented || event.isComposing) return;
      event.preventDefault();
      picker.open();
    });
  }

  function buyerLabel(value) {
    return [value.name,value.inn,value.kpp].filter(Boolean).join(' · ');
  }

  function renderRequisites() {
    requisites.replaceChildren();
    if (draft) {
      for (const [label,value] of [
        ['Покупатель',buyerLabel(current.buyerDetails)],
        ['Договор',current.contractLabel],
        ['Поставщик',current.sellerLabel],
        ['Валюта',current.currencyLabel],
      ]) {
        const field=document.createElement('div');
        const caption=document.createElement('span');
        caption.className='field-label';
        caption.textContent=label;
        const text=document.createElement('div');
        text.textContent=value || '—';
        field.append(caption,text);
        requisites.append(field);
      }
      return;
    }
    if (!isBase()) {
      const buyers=Object.fromEntries(Object.entries(state.buyers).map(([key,value])=>
        [key,[value.kpp ? 'КПП '+value.kpp : '',value.name].filter(Boolean).join(' · ')]));
      const buyer=select('Покупатель 1С',buyers,current.buyer,changeBuyer,
        Object.keys(buyers).length ? 'Выберите покупателя' : 'Покупатель 1С с таким ИНН не найден');
      const buyerField=namedField('Покупатель 1С',buyer.element);
      const buyerDetails=state.buyers[current.buyer];
      if (buyerDetails) {
        const identification=document.createElement('span');
        identification.className='field-label';
        identification.textContent='ИНН '+buyerDetails.inn+(buyerDetails.kpp ? ' · КПП '+buyerDetails.kpp : '');
        buyerField.append(identification);
      }
      requisites.append(buyerField);
    }
    const header=isBase() ? [] : [['contract','Договор','contracts']];
    header.push(['seller','Поставщик','organizations'],['currency','Валюта','currencies']);
    for (const [field,label,resource] of header) {
      const picker=select(label,state.references[resource],current[field],value=>{current[field]=value;markDirty();});
      requisites.append(namedField(label,picker.element));
    }
  }

  async function changeBuyer(buyer) {
    await perform(async()=>{
      const next=await request({buyer});
      state={...state,references:next.references,defaults:next.defaults};
      current.buyer=buyer;
      current.contract=buyer ? next.defaults.contract || '' : '';
      current.seller=next.defaults.seller || current.seller;
      current.currency=next.defaults.currency || current.currency;
      renderRequisites();
      updateHistoryAction();
      markDirty();
      return requisites.querySelector('[role=combobox]');
    });
    if (current.buyer!==buyer) {
      renderRequisites();
      requisites.querySelector('[role=combobox]').focus();
    }
  }

  function addProduct(ref,value) {
    if (!draft && current.lines.some(line=>line.product===ref)) {
      notice('Эта услуга уже есть в шаблоне.','info');
      return;
    }
    const preset=template.lines.find(line=>line.product===ref);
    current.lines.push(preset ? {...preset,included:true} : {
      product:ref,name:value.name,code:value.code,text:value.name,included:true,quantity:'1',unit:'',price:'',vat:'',
    });
    markDirty();
    renderRows();
    productPicker.field.value='';
    const added=rowList.lastElementChild;
    (added?.querySelector('[data-invoice-line-text]') ?? added?.querySelector('input[type="checkbox"]'))?.focus();
  }

  function renderProductPicker() {
    clearTimeout(searchTimer);
    searchVersion++;
    productBox.querySelector('.vitrine-select')?.remove();
    productBox.hidden=preview || !state.client.canEdit;
    let products=draft ? Object.fromEntries(template.lines.map(line=>[line.product,line])) : {};
    const options=()=>Object.entries(products).map(([value,p])=>({value,label:p.name+' · '+p.code}));
    productPicker=window.VitrineSelect.create(options(),'',{
      searchable:true,showLabels:true,floating:true,showEmpty:true,
      onSelect:ref=>addProduct(ref,products[ref]),
    });
    productPicker.field.placeholder='Название или код услуги';
    productPicker.field.setAttribute('aria-label','Добавить услугу из 1С');
    openSelectOnEnter(productPicker);
    productPicker.field.addEventListener('input',()=>{
      const query=productPicker.field.value.trim();
      const version=++searchVersion;
      clearTimeout(searchTimer);
      searchTimer=setTimeout(async()=>{
        try {
          const result=query ? await request({search:query}) : {products:{}};
          if (version!==searchVersion || document.activeElement!==productPicker.field
              || productPicker.field.getAttribute('aria-expanded')!=='true') return;
          products=query ? result.products : (draft ? Object.fromEntries(template.lines.map(line=>[line.product,line])) : {});
          productPicker.replaceOptions(options());
          productPicker.field.placeholder='Название или код услуги';
          productPicker.open();
        } catch (error) {
          if (version===searchVersion && dialog.open) errorNotice(error);
        }
      },180);
    });
    productBox.append(productPicker.element);
  }

  function renderRows() {
    rowList.replaceChildren();
    const picking=compose && !draft;
    const empty=find('empty');
    empty.hidden=current.lines.length!==0;
    if (!empty.hidden) {
      empty.textContent=!state.client.canEdit ? 'Услуг пока нет.' : preview ?
        'Услуг пока нет. Нажмите «К черновику», чтобы добавить услугу.' :
        'Добавьте услуги из номенклатуры 1С.';
    }
    for (const column of dialog.querySelectorAll('[data-client-invoice-included]')) column.hidden=Boolean(draft);
    for (const column of dialog.querySelectorAll('[data-client-invoice-detail]')) {
      column.hidden=picking || (preview && column.hasAttribute('data-client-invoice-edit-actions'));
    }
    current.lines.forEach((line,index)=>{
      const row=document.createElement('tr');
      const number=index+1;
      const name=document.createElement('span');
      name.textContent=line.name;
      const code=document.createElement('small');
      code.className='vitrine-trip-tariff-source';
      code.textContent=line.code;
      row.insertCell().append(name,code);
      if (preview) {
        for (const value of [line.text,line.quantity,line.unit,line.price,state.vatOptions[line.vat]]) {
          row.insertCell().textContent=value || '—';
        }
        rowList.append(row);
        return;
      }
      const include=document.createElement('input');
      include.type='checkbox';
      include.checked=line.included;
      include.disabled=!state.client.canEdit;
      include.setAttribute('aria-label','Включить в черновик, строка '+number);
      include.addEventListener('change',()=>{line.included=include.checked;markDirty();});
      const included=row.insertCell();
      included.hidden=Boolean(draft);
      const inclusion=document.createElement('label');
      inclusion.className='checkbox-item';
      const mark=document.createElement('span');
      mark.className='checkbox-mark';
      mark.setAttribute('aria-hidden','true');
      inclusion.append(include,mark);
      included.append(inclusion);
      if (picking) {
        rowList.append(row);
        return;
      }
      const desc=input('Текст в счёте, строка '+number,line.text,value=>line.text=value,{multiline:true});
      desc.dataset.invoiceLineText='';
      row.insertCell().append(desc);
      row.insertCell().append(input('Количество, строка '+number,line.quantity,value=>line.quantity=value,
        {maxLength:10,decimal:true,lineField:'quantity'}));
      row.insertCell().append(input('Единица, строка '+number,line.unit,value=>line.unit=value,{maxLength:30}));
      row.insertCell().append(input('Цена без НДС, строка '+number,line.price,value=>line.price=value,
        {maxLength:24,decimal:true,lineField:'price'}));
      const vat=select('НДС, строка '+number,state.vatOptions,line.vat,value=>{
        vat.field.removeAttribute('aria-invalid');
        line.vat=value;
        markDirty();
      },'—');
      vat.field.dataset.invoiceLineField='vat';
      vat.field.disabled=!state.client.canEdit;
      row.insertCell().append(vat.element);
      const remove=document.createElement('button');
      remove.type='button';
      remove.className='btn btn-secondary';
      remove.setAttribute('aria-label','Убрать услугу, строка '+number);
      remove.textContent='×';
      remove.hidden=!state.client.canEdit;
      remove.addEventListener('click',()=>{
        current.lines.splice(index,1);
        markDirty();
        renderRows();
        (rowList.children[index]?.querySelector('[data-invoice-line-text]') ?? productPicker.field).focus();
      });
      row.insertCell().append(remove);
      rowList.append(row);
    });
    updateHistoryAction();
  }

  function updateHistoryAction() {
    const existing=new Set(current.lines.map(line=>line.product));
    history.hidden=Boolean(draft) || !state.client.canEdit || !current.buyer
      || !state.defaults.lines.some(line=>!existing.has(line.product));
  }

  function showTotals(totals) {
    const summary=find('totals');
    summary.hidden=!draft || current.lines.length===0;
    summary.replaceChildren();
    if (summary.hidden) return;
    if (!totals || dirty) {
      summary.textContent=dirty ? 'Сохраните изменения для пересчёта итога.' :
        'Для итога заполните цены и ставки НДС во всех строках.';
      return;
    }
    for (const [label,amount] of [['Без НДС',totals.net],['НДС',totals.vat],['К оплате',totals.gross+' '+current.currencyLabel]]) {
      const value=document.createElement('span');
      const figure=document.createElement('strong');
      figure.textContent=amount;
      value.append(label+' ',figure);
      summary.append(value);
    }
  }

  function renderDraftPicker() {
    draftBox.querySelector('.vitrine-select')?.remove();
    draftBox.hidden=compose || Boolean(draft) || state.drafts.length===0;
    if (draftBox.hidden) return;
    const choices=state.drafts.map(item=>({value:String(item.id),label:'№'+item.id+' от '+
      dateDisplay.format(new Date(item.created_at.replace(' ','T')+'Z'))}));
    const picker=window.VitrineSelect.create(choices,'',{
      searchable:true,showLabels:true,floating:true,showEmpty:true,
      onSelect:async value=>{
        if (dirty) {
          notice('Сохраните шаблон, чтобы перейти к черновику.','info');
          renderDraftPicker();
          draftBox.querySelector('[role="combobox"]').focus();
          return;
        }
        await perform(async()=>{
          const result=await request({draft:value});
          draft=result.draft;
          render();
          return close;
        });
      },
    });
    picker.field.setAttribute('aria-label','Сохранённые черновики');
    picker.field.placeholder='Номер или дата черновика';
    openSelectOnEnter(picker);
    draftBox.append(picker.element);
  }

  function render() {
    current=draft?.details ?? template;
    title.textContent=isBase() ? state.client.name :
      (draft ? (preview ? 'Проверка черновика №' : 'Черновик №')+draft.id+' · ' :
        (compose ? 'Новый черновик · ' : 'Шаблон счёта · '))+state.client.name;
    const created=find('created');
    created.hidden=!draft;
    if (draft) {
      created.dateTime=draft.date;
      created.textContent='Создан '+dateDisplay.format(new Date(draft.date));
    }
    const stage=find('stage');
    stage.hidden=!compose && !draft;
    stage.textContent=draft ? (draft.missing.length ? 'Нужно заполнить: '+draft.missing.join(' · ') : 'Данные заполнены') :
      'Отметьте услуги для разового счёта.';
    renderRequisites();
    renderProductPicker();
    renderRows();
    renderDraftPicker();
    content.hidden=false;
    find('loading').hidden=true;
    back.hidden=!draft || (!preview && (compose || fromDraftList));
    back.textContent=preview ? 'К черновику' : 'К шаблону';
    save.hidden=preview || (compose && !draft) || !state.client.canEdit;
    save.classList.toggle('btn-primary',Boolean(draft) || isBase());
    save.classList.toggle('btn-secondary',!draft && !isBase());
    save.textContent=draft ? 'Сохранить черновик' : 'Сохранить шаблон';
    create.hidden=Boolean(draft) || isBase() || !state.client.canEdit;
    previewButton.hidden=!draft || preview;
    previewButton.textContent='Проверить данные';
    draftList.hidden=!draft || fromDraftList;
    find('print').hidden=!preview;
    markDirty(false);
    showTotals(draft?.totals);
  }

  function readTemplate() {
    const saved=state.template.lines ? state.template : state.initial;
    return {buyer:'',contract:'',seller:'',currency:'',lines:[],...structuredClone(saved)};
  }

  on(document,'click',event=>{
    const trigger=event.target.closest('[data-invoice-template-open]');
    if (!trigger || dialog.open) return;
    client=Number(trigger.dataset.invoiceTemplateOpen);
    compose=trigger.hasAttribute('data-invoice-compose');
    const selectedDraft=Number(trigger.dataset.invoiceDraftOpen);
    fromDraftList=Boolean(selectedDraft);
    preview=false;
    const activeElement=document.activeElement;
    returnFocus=activeElement?.matches('[data-directory-row-menu-shortcut]') && activeElement.closest('tr')===trigger.closest('tr')
      ? activeElement : trigger;
    state=template=draft=current=null;
    requestKey=null;
    title.textContent=isBase() ? 'Базовый шаблон счёта' : 'Шаблон счёта';
    content.hidden=back.hidden=save.hidden=create.hidden=previewButton.hidden=draftList.hidden=true;
    find('created').hidden=find('totals').hidden=true;
    find('loading').hidden=false;
    find('loading').textContent='Загрузка…';
    markDirty(false);
    dialog.showModal();
    void perform(async()=>{
      try {
        const [loaded,result]=await Promise.all([request(),selectedDraft ? request({draft:selectedDraft}) : null]);
        state=loaded;
        template=readTemplate();
        draft=result?.draft ?? null;
        render();
        if (draft) return draftFocus();
        return compose ? rowList.querySelector('input[type="checkbox"]:not(:disabled)') ?? productPicker.field : close;
      } catch (error) {
        find('loading').textContent='Не удалось открыть шаблон. Закройте окно и повторите.';
        throw error;
      }
    });
  });
  on(dialog,'close',()=>{
    clearTimeout(searchTimer);
    searchVersion++;
    if (returnFocus?.isConnected) returnFocus.focus({preventScroll:true});
  });
  on(dialog,'cancel',event=>{
    if (!busy && !dirty) return;
    event.preventDefault();
    if (!busy) notice('Сохраните изменения или закройте окно кнопкой «Отмена».','info');
  });
  close.addEventListener('click',()=>dialog.close());
  draftList.addEventListener('click',event=>{
    if (!dirty && !busy) return;
    event.preventDefault();
    if (!busy) notice('Сохраните черновик перед переходом к списку.','info');
  });
  back.addEventListener('click',()=>{
    if (preview) {
      preview=false;
      render();
      draftFocus().focus();
      return;
    }
    if (dirty) { notice('Сохраните черновик перед возвратом к шаблону.','info');return; }
    draft=null;
    render();
    create.focus();
  });
  history.addEventListener('click',()=>{
    const added=new Set(current.lines.map(line=>line.product));
    current.lines.push(...state.defaults.lines.filter(line=>!added.has(line.product)).map(line=>({...line})));
    renderRows();
    markDirty();
  });
  function updateTemplateRow() {
    const row=returnFocus?.closest('[data-invoice-template-row]');
    const count=row?.querySelector('[data-invoice-template-count]');
    if (!count) return;
    count.textContent=String(template.lines.length);
    const open=row.querySelector('[data-directory-command-target="open"]');
    if (compose || !open) return;
    open.setAttribute('aria-label','Открыть шаблон · '+open.textContent.trim());
    const newDraft=row.querySelector('[data-directory-command-target="compose"]');
    if (newDraft) newDraft.disabled=false;
  }
  function updateDraftRow() {
    const row=returnFocus?.closest('[data-invoice-draft-row]');
    if (!row || Number(row.dataset.invoiceDraftRow)!==draft.id) return;
    row.querySelector('[data-invoice-draft-status]').textContent=draft.missing.length ? 'Нужно заполнить' : 'Данные заполнены';
    row.querySelector('[data-invoice-draft-missing]').textContent=draft.missing.join(' · ');
    row.querySelector('[data-invoice-draft-total]').textContent=draft.totals ?
      draft.totals.gross+' '+draft.details.currencyLabel : '—';
  }
  function draftFocus() {
    if (!state.client.canEdit) return title;
    if (!current.lines.length) return productPicker.field;
    const fields=[...rowList.querySelectorAll('input[aria-label^="Цена без НДС"],input[aria-label^="НДС"]')];
    return fields.find(field=>field.value==='' || field.value==='—') ?? title;
  }
  async function saveDraft() {
    const result=await request({},{action:'draft',draft:draft.id,revision:draft.revision,details:current});
    draft=result.draft;
    updateDraftRow();
  }
  previewButton.addEventListener('click',()=>{
    void perform(async()=>{
      if (dirty) await saveDraft();
      preview=true;
      render();
      return title;
    });
  });
  dialog.querySelector('form').addEventListener('submit',event=>{
    event.preventDefault();
    if (!state?.client.canEdit || save.hidden) return;
    void perform(async()=>{
      if (draft) {
        await saveDraft();
      } else {
        const result=await request({},{action:'template',revision:state.revision,details:current});
        state=result.state;
        template=readTemplate();
        updateTemplateRow();
      }
      render();
      notice(draft ? 'Черновик сохранён.' : 'Шаблон сохранён.','success');
      return save;
    });
  });
  create.addEventListener('click',()=>{
    if (!current.lines.some(line=>line.included)) {
      notice('Отметьте хотя бы одну услугу для черновика.','info');
      return;
    }
    void perform(async()=>{
      requestKey??=crypto.randomUUID();
      const saveTemplate=!compose && dirty;
      const result=await request({},{action:saveTemplate ? 'create' : 'copy',revision:state.revision,details:current,request:requestKey});
      state=result.state;
      draft=result.draft;
      template=readTemplate();
      if (saveTemplate) updateTemplateRow();
      requestKey=null;
      render();
      notice('Черновик создан.','success');
      return draftFocus();
    });
  });
});
