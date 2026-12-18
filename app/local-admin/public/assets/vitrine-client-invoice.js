'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const list=document.querySelector('[data-invoice-register]');
  const billingRepair=document.getElementById('trip-client-billing-repair');
  if (!list && !billingRepair) return;
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const endpoint = document.querySelector('meta[name="app-base-path"]').content + '/api/workspace/client-invoices';
  const searchForm = document.querySelector('[data-invoice-search]');
  const notice = (message,tone) => window.PlanexNotifications.show({message,tone});
  const errorNotice = error => notice(error.message || 'Не удалось сохранить счёт.','danger');
  if (billingRepair) {
    bindBillingRepair(billingRepair);
    return;
  }
  const invoiceTextTokens=new Set(JSON.parse(list.dataset.invoiceTextTokens));
  const templateRequisites=document.getElementById('invoice-template-requisites');
  const templateGroups=document.getElementById('invoice-template-groups');
  const deleteDialog=document.getElementById('invoice-template-delete-dialog');
  let companyPicker, pendingDelete;
  const registerBusy=()=>templateRequisites?.open || templateGroups?.open || deleteDialog?.open || Boolean(companyPicker)
    || list.dataset.invoiceBaseBusy==='1' || list.dataset.invoiceBaseEditing==='1' || list.dataset.invoiceStatusBusy==='1';
  async function loadRegister(url,signal) {
    const response=await fetch(url,{credentials:'same-origin',signal});
    if (!response.ok) throw new Error('Не удалось обновить список.');
    const page=new DOMParser().parseFromString(await response.text(),'text/html');
    if (!page.querySelector('[data-invoice-register]')) throw new Error('Не удалось обновить список.');
    return page;
  }
  function replaceRegister(page) {
    const incoming=page.querySelector('[data-invoice-register]');
    if (incoming.hasAttribute('data-invoice-base-state')) {
      list.dataset.invoiceBaseState=incoming.dataset.invoiceBaseState;
      list.dataset.invoiceBaseOptions=incoming.dataset.invoiceBaseOptions;
    }
    list.replaceChildren(...incoming.children);
    window.VitrineDisplay?.prepareRows?.(list.rows);
    document.querySelector('[data-invoice-empty]').replaceWith(page.querySelector('[data-invoice-empty]'));
    window.dispatchEvent(new Event('vitrine-rows-updated'));
  }

  if (searchForm) {
    const field=searchForm.elements.q;
    const progress=searchForm.querySelector('[data-vitrine-search-progress]');
    let timer, pendingSearch, appliedQuery=location.search;

    async function updateRegister() {
      clearTimeout(timer);
      if (registerBusy()) return;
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
        const page=await loadRegister(url,controller.signal);
        if (controller.signal.aborted || registerBusy() || query!==field.value.trim()) return;
        replaceRegister(page);
        list.closest('.vitrine-table-scroll').scrollTop=0;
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
    const resumeSearch=()=>{
      if (field.value.trim()!==(new URLSearchParams(appliedQuery).get('q')??'')) scheduleRegister();
    };
    if (templateRequisites) on(templateRequisites,'close',resumeSearch);
    on(list,'invoice-base-edit-end',resumeSearch);
    on(list,'invoice-status-end',resumeSearch);
    scope?.cleanup?.(()=>{ clearTimeout(timer);pendingSearch?.abort(); });
  }

  async function request(query={},body=null) {
    const url = endpoint+'?'+new URLSearchParams(query);
    const options = body===null ? {} : {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify(body)};
    const response = await fetch(url,{credentials:'same-origin',...options});
    const result = await response.json();
    if (!response.ok || result.error) {
      const error=new Error(result.error?.message || 'Не удалось выполнить действие.');
      throw error;
    }
    return result;
  }

  function bindBillingRepair(dialog) {
    const grid=document.querySelector('[data-trip-billing]');
    const form=dialog.querySelector('form');
    const title=dialog.querySelector('h2');
    const reason=dialog.querySelector('[data-billing-repair-reason]');
    const fields=dialog.querySelector('[data-billing-repair-fields]');
    const templateLink=dialog.querySelector('[data-billing-repair-template]');
    const clientLink=dialog.querySelector('[data-billing-repair-client]');
    const syncLink=dialog.querySelector('[data-billing-repair-sync]');
    const replacement=dialog.querySelector('[data-billing-repair-replacement]');
    const replaceText=dialog.querySelector('[data-billing-repair-replacement-text]');
    const confirmReplacement=dialog.querySelector('[data-billing-repair-confirm]');
    const save=form.querySelector('button[type="submit"]');
    const close=form.querySelector('[data-billing-repair-close]');
    let opener, snapshot, details, selection, client, sourceField, saving=false, version=0;
    const sourceMode=()=>opener?.dataset.billingRepair==='service';
    const lineMode=()=>opener?.dataset.billingRepair==='template';
    const chosenProduct=()=>opener.dataset.billingRepairProduct;
    const query=()=>({client,[sourceMode()?'billingSource':'billingRequisites']:1});
    const previousSources=()=>Object.entries(snapshot?.billingSources?.products[selection]??{});
    const previousProduct=()=>Object.entries(snapshot?.billingSources?.products??{})
      .find(([,sources])=>Object.hasOwn(sources,sourceField))?.[0]??null;
    const replacesUnavailableProduct=()=>Boolean(selection && previousProduct() && previousProduct()!==selection);
    const replacesSource=()=>previousSources().some(([key])=>key!==sourceField);

    function picker(label,items,value,onSelect,empty='Не выбрано') {
      const options=[{value:'',label:empty},...Object.entries(items).map(([value,label])=>({value,label}))];
      const control=window.VitrineSelect.create(options,value,{searchable:true,showLabels:true,floating:true,onSelect});
      control.field.setAttribute('aria-label',label);
      openSelectOnEnter(control);
      return control;
    }

    function updateSave() {
      const missing=sourceMode() || lineMode() ? !selection : !details?.buyer || !details.contract || !details.seller || !details.currency;
      const needsConfirmation=sourceMode() && (replacesSource() || replacesUnavailableProduct());
      replacement.hidden=!needsConfirmation;
      if (needsConfirmation) {
        const from=previousSources().map(([,label])=>label).join(', ');
        const target=snapshot.billingSources.options[sourceField];
        const changes=[];
        if (replacesUnavailableProduct()) changes.push('Заменить недоступную услугу для '+target);
        if (replacesSource()) changes.push('Перенести выбранную услугу с '+from+' на '+target);
        replaceText.textContent=changes.join('. ')+'. Изменение действует для всех рейсов этого клиента.';
      }
      save.textContent=needsConfirmation ? 'Заменить привязку' : 'Сохранить';
      save.disabled=saving || !snapshot || missing || (needsConfirmation && !confirmReplacement.checked);
    }

    function render() {
      fields.replaceChildren();
      if (sourceMode()) {
        const products=Object.fromEntries(Object.entries(snapshot.billingProducts)
          .filter(([ref])=>sourceField==='X' || !snapshot.billingSources.products[ref]?.X)
          .map(([ref,product])=>[ref,product.name+' · '+product.code]));
        if (!Object.hasOwn(products,selection)) selection='';
        const label='Услуга 1С';
        const control=picker(label,products,selection,value=>{selection=value;confirmReplacement.checked=false;updateSave();},
          Object.keys(products).length ? 'Выберите услугу из шаблона' : 'В шаблоне нет доступных услуг');
        fields.append(namedField(label,control.element));
      } else if (lineMode()) {
        const label=sourceField==='I' ? 'НДС' : 'Текст в счёте';
        if (sourceField==='I') {
          fields.append(namedField(label,picker(label,snapshot.vatOptions,selection,value=>{selection=value;updateSave();}).element));
        } else {
          const input=document.createElement('textarea');
          input.className='field-input';
          input.value=selection;
          input.maxLength=1000;
          input.rows=3;
          input.addEventListener('input',()=>{selection=input.value.trim();updateSave();});
          fields.append(namedField(label,input));
        }
      } else {
        const noContracts=Boolean(details.buyer) && Object.keys(snapshot.references.contracts).length===0;
        syncLink.hidden=!noContracts;
        reason.textContent=noContracts
          ? 'У покупателя нет доступного договора. Если договор уже завели в 1С, обновите данные. Если его ещё нет, заведите договор в 1С.'
          : opener.dataset.billingRepairReason;
        renderPartyFields(fields,snapshot,details,picker,async buyer=>{
          const current=++version;
          saving=true;
          fields.inert=true;
          updateSave();
          try {
            const refreshed=await request({...query(),buyer});
            if (current!==version || !dialog.open) return;
            snapshot={...snapshot,references:refreshed.references};
            applyBuyer(details,buyer,refreshed.defaults);
          } catch (error) {
            if (current===version) errorNotice(error);
          } finally {
            if (current===version) {
              saving=false;
              fields.inert=false;
              render();
              fields.querySelector('[role="combobox"]')?.focus();
            }
          }
        },updateSave);
      }
      updateSave();
    }

    on(grid,'click',async event=>{
      const button=event.target.closest('[data-billing-repair]');
      if (!button || dialog.open || document.getElementById('trip-client-billing-dialog')?.open) return;
      const current=++version;
      opener=button;
      client=Number(button.closest('[data-billing-client]').dataset.billingClient);
      sourceField=button.dataset.billingRepairField;
      selection=button.dataset.billingRepairProduct;
      snapshot=null;
      fields.replaceChildren();
      confirmReplacement.checked=false;
      title.textContent=sourceMode() ? 'Привязка услуги в шаблоне клиента' : lineMode() ? 'Услуга в шаблоне клиента' : 'Реквизиты счёта';
      reason.textContent=sourceMode() ? button.dataset.billingRepairReason+' для всех рейсов этого клиента.' : button.dataset.billingRepairReason;
      templateLink.href=button.dataset.billingTemplateUrl;
      templateLink.hidden=!sourceMode() && !lineMode();
      clientLink.href=button.dataset.billingClientUrl;
      clientLink.hidden=true;
      syncLink.hidden=true;
      updateSave();
      dialog.showModal();
      close.focus();
      fields.setAttribute('aria-busy','true');
      try {
        const loaded=await request(query());
        if (current!==version || !dialog.open) return;
        if (!loaded.client.canEdit || loaded.archived) throw new Error('Шаблон этого клиента недоступен для правки.');
        snapshot=loaded;
        details={...(loaded.revision ? loaded.template : loaded.initial)};
        clientLink.hidden=sourceMode() || lineMode() || Object.keys(snapshot.buyers).length>0;
        if (!details.contract && Object.keys(snapshot.references.contracts).length===1) {
          details.contract=Object.keys(snapshot.references.contracts)[0];
        }
        if (sourceMode() && !snapshot.billingSources?.options?.[sourceField]) {
          snapshot=null;
          throw new Error('Для этой графы откройте шаблон счёта.');
        }
        if (lineMode()) {
          const line=snapshot.invoiceLines.findLast(item=>item.product===chosenProduct());
          if (!line) {
            snapshot=null;
            throw new Error('Услуга больше не входит в шаблон счёта.');
          }
          selection=line[sourceField==='I' ? 'vat' : 'text'] || '';
        }
        const restoreFocus=document.activeElement===close;
        render();
        if (restoreFocus) fields.querySelector('[role="combobox"],textarea')?.focus();
      } catch (error) {
        if (current===version && dialog.open) errorNotice(error);
      } finally {
        if (current===version) fields.removeAttribute('aria-busy');
      }
    });

    on(close,'click',()=>{ if (!saving) dialog.close(); });
    on(confirmReplacement,'change',updateSave);
    on(dialog,'cancel',event=>{ if (saving) event.preventDefault(); });
    on(dialog,'close',()=>{
      version++;
      fields.removeAttribute('aria-busy');
      opener?.focus({preventScroll:true});
    });
    on(form,'submit',async event=>{
      event.preventDefault();
      if (save.disabled) return;
      saving=true;
      updateSave();
      fields.inert=true;
      close.disabled=true;
      try {
        const common={client,revision:snapshot.revision};
        if (sourceMode()) {
          const selectedLines=snapshot.invoiceLines.filter(item=>item.product===selection);
          const expected=previousSources().map(([key])=>key);
          const lines=snapshot.templateKind==='history' ? snapshot.invoiceLines : selectedLines;
          await request({},{...common,action:'tripSource',product:selection,fields:[sourceField],expected,billingRepair:true,
            expectedSource:previousProduct(),confirmReplacement:confirmReplacement.checked,
            details:{...details,lines}});
        } else if (lineMode()) {
          await request({},{...common,action:'billingService',product:chosenProduct(),field:sourceField,value:selection});
        } else await request({},{...common,action:'billingRequisites',details});
        const row=opener.closest('[data-trip-billing-row]').dataset.tripBillingRow;
        try { sessionStorage.setItem('vitrine-billing-repair-row',row); } catch {}
        location.reload();
      } catch (error) {
        errorNotice(error);
        fields.inert=false;
        close.disabled=false;
        saving=false;
        updateSave();
        fields.querySelector('[role="combobox"],textarea')?.focus();
      }
    });
  }

  function wireCellEditor(form,firstInput,submit,cancel,saveLabel='Сохранить',enterSubmits=false) {
    const actions=document.createElement('div');
    actions.className='vitrine-editor-actions';
    const saveButton=document.createElement('button');
    saveButton.type='submit';
    saveButton.className='btn btn-primary';
    saveButton.textContent=saveLabel;
    const cancelButton=document.createElement('button');
    cancelButton.type='button';
    cancelButton.className='btn btn-secondary';
    cancelButton.textContent='Отмена';
    cancelButton.addEventListener('click',cancel);
    actions.append(saveButton,cancelButton);
    form.append(actions);
    form.addEventListener('submit',event=>{ event.preventDefault(); submit(); });
    form.addEventListener('keydown',event=>{
      if (event.defaultPrevented) return;
      if (event.key==='Escape') {
        event.preventDefault();
        event.stopPropagation();
        cancel();
      } else if (event.target===firstInput && enterSubmits && event.key==='Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        submit();
      } else if (event.key==='Tab') {
        const fields=[...form.querySelectorAll('input,textarea,button,select')].filter(node=>
          node.tabIndex>=0 && !node.disabled && !node.closest('[hidden]') && node.getClientRects().length);
        const first=fields[0],last=fields.at(-1);
        if (event.shiftKey && document.activeElement===first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement===last) { event.preventDefault(); first.focus(); }
      }
    });
    return saveButton;
  }

  async function deleteTemplate(button) {
    if (list.dataset.invoiceStatusBusy==='1') return;
    const row=button.closest('[data-invoice-template-row]');
    const revision=Number(button.dataset.invoiceTemplateRevision);
    const index=row.sectionRowIndex;
    list.dataset.invoiceStatusBusy='1';
    list.setAttribute('aria-busy','true');
    let updated=false;
    try {
      await request({},{action:'deleteTemplate',client:Number(row.dataset.invoiceTemplateRow),revision});
      replaceRegister(await loadRegister(location.href));
      updated=true;
    } catch (error) {
      if (!scope?.inactive) errorNotice(error);
    } finally {
      delete list.dataset.invoiceStatusBusy;
      list.removeAttribute('aria-busy');
      if (!scope?.inactive) {
        const next=updated ? list.rows[Math.min(index,list.rows.length-1)] : row;
        (next?.querySelector('[data-directory-row-menu]') ?? searchForm?.elements.q)?.focus({preventScroll:true});
      }
      list.dispatchEvent(new Event('invoice-status-end'));
    }
  }

  function closeCompanyPicker(restore=false) {
    if (!companyPicker) return;
    const {button,panel,cleanup}=companyPicker;
    companyPicker=null;
    cleanup();
    panel.remove();
    button.closest('td').classList.remove('is-editing');
    if (restore) button.focus({preventScroll:true});
    list.dispatchEvent(new Event('invoice-status-end'));
  }

  function positionCompanyPicker() {
    if (companyPicker) window.VitrineGrid.positionPanel(companyPicker.panel,companyPicker.button.closest('td'));
  }

  function openCompanyPicker(button) {
    const panel=document.createElement('section');
    panel.className='vitrine-editor';
    panel.setAttribute('role','dialog');
    panel.setAttribute('aria-label','Выбрать компанию');
    const form=document.createElement('form');
    let selected, timer, version=0;
    const control=window.VitrineSelect.create([],'',{searchable:true,showLabels:true,floating:true,showEmpty:true,
      onSelect:value=>{
        clearTimeout(timer);
        version++;
        selected=value;
        createButton.disabled=false;
      }});
    control.field.classList.add('vitrine-editor-field');
    control.field.setAttribute('aria-label','Компания');
    control.field.placeholder='Название клиента или ИНН';
    openSelectOnEnter(control);
    form.append(control.element);
    panel.append(form);
    const createButton=wireCellEditor(form,control.field,async()=>{
      if (!selected || list.dataset.invoiceStatusBusy==='1') return;
      list.dataset.invoiceStatusBusy='1';
      form.inert=true;
      try {
        await request({},{action:'createTemplate',client:Number(selected)});
        const url=new URL(button.dataset.invoiceTemplateUrl,location.href);
        url.searchParams.set('client',selected);
        const filter=searchForm.elements.q.value.trim();
        if (filter) url.searchParams.set('clientQ',filter);
        location.assign(url);
      } catch (error) {
        if (!scope?.inactive) {
          errorNotice(error);
          form.inert=false;
          control.field.focus();
        }
      } finally {
        delete list.dataset.invoiceStatusBusy;
      }
    },()=>{ if (list.dataset.invoiceStatusBusy!=='1') closeCompanyPicker(true); },'Создать шаблон');
    createButton.disabled=true;

    async function loadCompanies(search) {
      const requestVersion=++version;
      try {
        const result=await request({companySearch:search});
        if (requestVersion!==version || !panel.isConnected) return;
        const keepOpen=control.field.getAttribute('aria-expanded')==='true';
        control.replaceOptions(result.companies.map(({id,name,inn})=>({
          value:String(id),label:inn ? name+' · '+inn : name,
        })));
        control.field.placeholder='Название клиента или ИНН';
        if (keepOpen && document.activeElement===control.field) control.open();
      } catch (error) {
        if (requestVersion===version && panel.isConnected) errorNotice(error);
      }
    }

    control.field.addEventListener('input',()=>{
      clearTimeout(timer);
      version++;
      selected=null;
      createButton.disabled=true;
      timer=setTimeout(()=>void loadCompanies(control.field.value.trim()),180);
    });
    companyPicker={button,panel,cleanup:()=>{clearTimeout(timer);version++;}};
    button.closest('td').classList.add('is-editing');
    document.body.append(panel);
    positionCompanyPicker();
    control.field.focus({preventScroll:true});
    control.open();
    void loadCompanies('');
  }

  on(list.closest('.vitrine-table-scroll'),'scroll',positionCompanyPicker,{passive:true});
  on(window,'resize',positionCompanyPicker);
  scope?.cleanup?.(()=>closeCompanyPicker());
  on(list,'click',event=>{
    const button=event.target.closest('[data-invoice-template-delete],[data-invoice-company-open]');
    if (!button || registerBusy()) return;
    if (button.hasAttribute('data-invoice-company-open')) {
      openCompanyPicker(button);
      return;
    }
    pendingDelete=button;
    deleteDialog.querySelector('[data-invoice-template-delete-name]').textContent=button.dataset.invoiceTemplateName;
    deleteDialog.returnValue='cancel';
    deleteDialog.showModal();
  });
  if (deleteDialog) on(deleteDialog,'close',()=>{
    const button=pendingDelete;
    pendingDelete=null;
    if (!button?.isConnected) return;
    if (deleteDialog.returnValue==='confirm') {
      void deleteTemplate(button);
    } else {
      button.closest('tr').querySelector('[data-directory-row-menu]').focus({preventScroll:true});
      list.dispatchEvent(new Event('invoice-status-end'));
    }
  });

  function newLabel(text) {
    const label=document.createElement('label');
    const name=document.createElement('span');
    name.className='field-label';
    name.textContent=text;
    label.append(name);
    return label;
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

  function showInvoiceText(target,value) {
    let hasTokens=false;
    const text=document.createDocumentFragment();
    for (const part of value.split(/(\{[^{}]*\})/u)) {
      if (invoiceTextTokens.has(part)) {
        const token=document.createElement('strong');
        token.className='vitrine-invoice-token';
        token.textContent=part;
        text.append(token);
        hasTokens=true;
      } else {
        text.append(part);
      }
    }
    target.replaceChildren(text);
    return hasTokens;
  }

  function invoiceTextField(field) {
    const wrapper=document.createElement('div');
    wrapper.className='vitrine-invoice-text-edit';
    const preview=document.createElement('div');
    preview.className='vitrine-invoice-text-preview';
    preview.setAttribute('aria-hidden','true');
    wrapper.append(field,preview);
    const syncScroll=()=>{
      preview.scrollTop=field.scrollTop;
      preview.scrollLeft=field.scrollLeft;
    };
    const update=()=>{
      preview.hidden=!showInvoiceText(preview,field.value);
      if (field.value.endsWith('\n')) preview.append('\u200b');
      syncScroll();
    };
    field.addEventListener('input',update);
    field.addEventListener('scroll',syncScroll,{passive:true});
    update();
    return wrapper;
  }

  if (!list.hasAttribute('data-invoice-base-state')) {
    on(list,'invoice-row-move',event=>{
      if (registerBusy()) return;
      const {row,target,after}=event.detail;
      const source=Number(row.dataset.invoiceTemplateRow);
      const destination=Number(target.dataset.invoiceTemplateRow);
      const url=new URL(location.href);
      const search=url.searchParams.get('q')??'';
      list.dataset.invoiceBaseBusy='1';
      event.detail.settlement=(async()=>{
        try {
          const result=await request({},{client:0,action:'reorderTemplates',source,target:destination,after,search});
          if (result.changed) replaceRegister(await loadRegister(url));
        } catch (error) {
          errorNotice(error);
        } finally {
          delete list.dataset.invoiceBaseBusy;
          list.querySelector('[data-invoice-template-row="'+source+'"] [data-quick-row-drag]')?.focus({preventScroll:true});
          list.dispatchEvent(new Event('invoice-base-edit-end'));
        }
      })();
    });
  }

  if (list.hasAttribute('data-invoice-base-state')) {
    const toolbar=document.querySelector('[data-invoice-base-controls]');
    const templateClient=Number(list.dataset.invoiceTemplateClient);
    const base=()=>JSON.parse(list.dataset.invoiceBaseState);
    const gridDetails=snapshot=>({
      buyer:'',contract:'',seller:'',currency:'',lines:[],
      ...(snapshot.template.lines ? snapshot.template : snapshot.initial)
    });
    const baseLine=(row)=>Number(row.dataset.invoiceBaseLine);
    const focusCell=(row,selector)=>list.querySelector(
      `tr[data-invoice-base-row="${CSS.escape(row.dataset.invoiceBaseRow)}"] ${selector}`
    )?.focus({preventScroll:true});
    const removeDialog=document.getElementById('invoice-base-remove-dialog');
    let activeEditor, pendingRemoval;

    const picker=(label,items,value,onSelect,empty='Не выбрано')=>{
      const options=[{value:'',label:empty},...Object.entries(items).map(([value,label])=>({value,label}))];
      const control=window.VitrineSelect.create(options,value,{showLabels:true,floating:true,onSelect});
      control.field.setAttribute('aria-label',label);
      openSelectOnEnter(control);
      return control;
    };

    async function saveBase(body,restore,failure,trigger=document.activeElement) {
      if (list.dataset.invoiceBaseBusy==='1') return;
      list.dataset.invoiceBaseBusy='1';
      toolbar.setAttribute('aria-busy','true');
      try {
        await request({},{client:templateClient,...body});
        replaceRegister(await loadRegister(location.href));
        closeBaseEditor();
        restore?.();
      } catch (error) {
        errorNotice(error);
        if (failure) failure();
        else trigger?.focus();
      } finally {
        delete list.dataset.invoiceBaseBusy;
        toolbar.removeAttribute('aria-busy');
        if (!activeEditor) list.dispatchEvent(new Event('invoice-base-edit-end'));
      }
    }

    if (templateGroups) {
      const opener=document.querySelector('[data-invoice-groups-open]');
      const fields=templateGroups.querySelector('[data-invoice-groups-fields]');
      const submit=templateGroups.querySelector('[type="submit"]');
      const cancel=templateGroups.querySelector('[data-invoice-groups-close]');
      templateGroups.style.setProperty('--vitrine-editor-left','0px');
      templateGroups.style.setProperty('--vitrine-editor-top','0px');
      const standardGroups=[
        {id:'transport-processing',label:'Автоперевозка и ТО'},
        {id:'storage-before',label:'Хранение до выпуска'},
        {id:'storage-after',label:'Хранение после выпуска'},
        {id:'inspection',label:'Досмотр и КФК'},
        {id:'idle',label:'Сверхнормативный простой'},
        {id:'other',label:'Прочие расходы'}
      ];
      let labels, assigned, revision;
      on(opener,'click',() => {
        if (registerBusy()) return;
        const snapshot=base();
        revision=snapshot.revision;
        const groups=snapshot.template.billingGroups ?? [];
        const sources=snapshot.billingGroupSources ?? [];
        labels=Object.fromEntries([...standardGroups,...groups].map(group => [group.id,group.label]));
        assigned=new Map(groups.flatMap(group => group.services.map(code => [code,group.id])));
        fields.replaceChildren(...sources.map(source => {
          const control=picker(source.label,labels,assigned.get(source.code) ?? '',value => {
            if (value) assigned.set(source.code,value);
            else assigned.delete(source.code);
          },'Без группы');
          return namedField(source.label,control.element);
        }));
        submit.disabled=sources.length===0;
        if (submit.disabled) fields.textContent='Нет доступных начислений для настройки.';
        templateGroups.showModal();
        templateGroups.querySelector('h2').focus();
      });
      on(cancel,'click',() => templateGroups.close());
      on(templateGroups,'close',() => opener.focus());
      on(templateGroups,'cancel',event => {
        if (cancel.disabled) event.preventDefault();
      });
      on(templateGroups.querySelector('form'),'submit',async event => {
        event.preventDefault();
        if (submit.disabled) return;
        const billingGroups=Object.entries(labels).map(([id,label]) => ({
          id,label,services:[...assigned].filter(([,group]) => group === id).map(([code]) => code)
        })).filter(group => group.services.length > 0);
        submit.disabled=cancel.disabled=true;
        fields.inert=true;
        try {
          await saveBase({action:'saveBillingGroups',revision,billingGroups},() => {
            templateGroups.close();
            notice('Группы услуг сохранены.','success');
          },() => {});
        } finally {
          fields.inert=false;
          submit.disabled=cancel.disabled=false;
          if (templateGroups.open) submit.focus();
        }
      });
    }

    function saveDetails(change,restore,failure) {
      const snapshot=base();
      const details=gridDetails(snapshot);
      change(details);
      return saveBase({action:'template',revision:snapshot.revision,details},restore,failure);
    }

    function stageProduct(ref,product,restore,failure) {
      const snapshot=base();
      if (!product || gridDetails(snapshot).lines.some(line=>line.product===ref)) {
        notice('Услуга уже есть в шаблоне.','info');
        return;
      }
      const inherited=templateClient ? snapshot.invoiceLines.find(line=>line.product===ref) : null;
      void saveDetails(details=>details.lines.push(inherited??{product:ref,text:product.name,quantity:'1',
        unit:'',price:'',vat:product.vat??'',included:false}),restore,failure);
    }

    function openProductEditor(trigger) {
      if (activeEditor || list.dataset.invoiceBaseBusy==='1') return;
      const cell=trigger.closest('td');
      const panel=document.createElement('section');
      panel.className='vitrine-editor';
      panel.setAttribute('role','dialog');
      panel.setAttribute('aria-label','Добавить услугу из 1С');
      const form=document.createElement('form');
      let products={};
      let selectedProduct;
      let timeout;
      let version=0;
      const control=window.VitrineSelect.create([],'',{searchable:true,showLabels:true,floating:true,showEmpty:true,
        onSelect:ref=>{
          clearTimeout(timeout);
          version++;
          selectedProduct={ref,product:products[ref]};
          saveButton.disabled=!selectedProduct.product;
        }});
      control.field.classList.add('vitrine-editor-field');
      control.field.placeholder='Название или код услуги';
      control.field.setAttribute('aria-label','Услуга 1С');
      openSelectOnEnter(control);
      form.append(control.element);
      panel.append(form);
      const saveButton=wireCellEditor(form,control.field,()=>{
        if (!selectedProduct?.product) return;
        const {ref,product}=selectedProduct;
        stageProduct(ref,product,()=>{
          const row=list.querySelector('tr[data-invoice-base-row="'+CSS.escape(ref)+'"]');
          (row?.querySelector('[data-invoice-base-cell="text"]') ?? list.querySelector('[data-invoice-product-open]'))?.focus();
        },()=>control.field.focus());
      },cancelCellEdit);
      saveButton.disabled=true;

      async function loadProducts(text) {
        const id=++version;
        try {
          const result=await request({client:templateClient,search:text,browse:'1'});
          if (id!==version || !panel.isConnected) return;
          const keepOpen=control.field.getAttribute('aria-expanded')==='true';
          const selected=new Set(gridDetails(base()).lines.map(line=>line.product));
          products=Object.fromEntries(Object.entries(result.products).filter(([ref])=>!selected.has(ref)));
          control.replaceOptions(Object.entries(products).map(
            ([value,product])=>({value,label:product.name+' · '+product.code})));
          control.field.placeholder='Название или код услуги';
          if (keepOpen && document.activeElement===control.field) control.open();
        } catch (error) {
          if (id===version && panel.isConnected) errorNotice(error);
        }
      }

      control.field.addEventListener('input',()=>{
        clearTimeout(timeout);
        version++;
        selectedProduct=null;
        saveButton.disabled=true;
        timeout=setTimeout(()=>void loadProducts(control.field.value.trim()),180);
      });
      activeEditor={cell,panel,focusTarget:trigger,cleanup:()=>{ clearTimeout(timeout); version++; }};
      list.dataset.invoiceBaseEditing='1';
      cell.classList.add('is-editing');
      document.body.append(panel);
      positionBaseEditor();
      control.field.focus({preventScroll:true});
      control.open();
      void loadProducts('');
    }

    if (templateRequisites) {
      const opener=document.querySelector('[data-invoice-requisites-open]');
      const fields=templateRequisites.querySelector('[data-invoice-requisites-fields]');
      const form=templateRequisites.querySelector('form');
      const closeButton=templateRequisites.querySelector('[data-invoice-requisites-close]');
      const saveButton=form.querySelector('button[type="submit"]');
      let snapshot,details,updating=false,ready=false,opening=0;

      function render() {
        if (saveButton) saveButton.disabled=!ready;
        fields.replaceChildren();
        renderPartyFields(fields,snapshot,details,(label,options,value,onSelect,empty)=>{
          const control=picker(label,options,value,onSelect,empty);
          control.field.disabled=!ready;
          return control;
        },changeBuyer);
      }

      async function changeBuyer(buyer) {
        if (updating || list.dataset.invoiceBaseBusy==='1') return;
        updating=true;
        form.inert=true;
        try {
          const next=await request({client:templateClient,buyer});
          snapshot={...snapshot,references:next.references};
          applyBuyer(details,buyer,next.defaults);
        } catch (error) {
          errorNotice(error);
        } finally {
          render();
          form.inert=false;
          updating=false;
          fields.querySelector('[role="combobox"]').focus();
        }
      }

      on(opener,'click',()=>{
        if (activeEditor || list.dataset.invoiceBaseBusy==='1') return;
        const view=++opening;
        snapshot=base();
        details=gridDetails(snapshot);
        ready=false;
        render();
        templateRequisites.showModal();
        closeButton.focus();
        if (!snapshot.client.canEdit || snapshot.archived) return;
        fields.setAttribute('aria-busy','true');
        void request({client:templateClient}).then(loaded=>{
          if (view!==opening || !templateRequisites.open) return;
          if (loaded.revision!==snapshot.revision) {
            throw new Error('Шаблон уже изменён. Обновите страницу.');
          }
          const restoreFocus=document.activeElement===closeButton;
          snapshot=loaded;
          ready=loaded.client.canEdit && !loaded.archived;
          render();
          if (restoreFocus && ready) fields.querySelector('[role="combobox"]')?.focus();
        }).catch(error=>{
          if (view===opening && templateRequisites.open) errorNotice(error);
        }).finally(()=>{
          if (view===opening) fields.removeAttribute('aria-busy');
        });
      });
      on(templateRequisites,'cancel',event=>{
        if (updating || list.dataset.invoiceBaseBusy==='1') event.preventDefault();
      });
      on(templateRequisites,'close',()=>{
        opening++;
        fields.removeAttribute('aria-busy');
        opener.focus({preventScroll:true});
      });
      on(closeButton,'click',()=>{
        if (!updating && list.dataset.invoiceBaseBusy!=='1') templateRequisites.close();
      });
      on(form,'submit',event=>{
        event.preventDefault();
        if (!ready || updating || list.dataset.invoiceBaseBusy==='1') return;
        void saveBase({action:'template',revision:snapshot.revision,details},
          ()=>templateRequisites.close(),()=>fields.querySelector('[role="combobox"]')?.focus());
      });
    }

    function closeBaseEditor(restoreFocus=false) {
      if (!activeEditor) return;
      const {cell,panel,focusTarget=cell,cleanup}=activeEditor;
      cleanup?.();
      panel.remove();
      cell.classList.remove('is-editing');
      activeEditor=null;
      delete list.dataset.invoiceBaseEditing;
      if (restoreFocus) focusTarget.focus({preventScroll:true});
    }

    function positionBaseEditor() {
      if (activeEditor) window.VitrineGrid.positionPanel(activeEditor.panel,activeEditor.cell);
    }
    on(document,'pointerdown',event=>{
      if (!activeEditor?.cleanup || list.dataset.invoiceBaseBusy==='1'
          || activeEditor.panel.contains(event.target) || activeEditor.cell.contains(event.target)) return;
      closeBaseEditor();
      list.dispatchEvent(new Event('invoice-base-edit-end'));
    });
    on(list.closest('.vitrine-table-scroll'),'scroll',positionBaseEditor,{passive:true});
    on(window,'resize',positionBaseEditor);
    scope?.cleanup?.(()=>closeBaseEditor());

    function editBaseCell(cell) {
      if (list.dataset.invoiceBaseBusy==='1' || activeEditor || removeDialog.open || list.hasAttribute('data-trip-dragging')) return;
      const row=cell.closest('[data-invoice-base-row]');
      const field=cell.dataset.invoiceBaseCell;
      const column=cell.dataset.column;
      const index=baseLine(row);
      const snapshot=base();
      const line=gridDetails(snapshot).lines[index];
      const restore=()=>focusCell(row,'td[data-column="'+column+'"]');
      const panel=document.createElement('section');
      panel.className='vitrine-editor';
      panel.setAttribute('role','dialog');
      const label=list.closest('table').querySelector('thead th[data-column="'+column+'"] .vitrine-column-label').textContent;
      panel.setAttribute('aria-label',field==='source' ? label : column+row.dataset.rowNumber+' · '+label);
      const form=document.createElement('form');
      panel.append(form);
      activeEditor={cell,panel};
      cell.classList.add('is-editing');
      list.dataset.invoiceBaseEditing='1';

      let firstInput, submit;
      const failure=()=>firstInput.focus();
      const commit=value=>{
        if (value===(line[field]??'')) { cancelCellEdit(); return; }
        void saveDetails(details=>{ details.lines[index][field]=value; },restore,failure);
      };

      if (field==='source') {
        const fields=JSON.parse(row.dataset.invoiceBaseFields);
        const options=JSON.parse(list.dataset.invoiceBaseOptions);
        let next=fields.length<=1 ? (fields[0]??'') : null;
        const control=picker(label,options,next??'',value=>{ next=value; },'Вручную');
        if (next===null) control.field.value=row.querySelector('[data-column="E"]').textContent.trim();
        form.append(control.element);
        firstInput=control.field;
        submit=()=>{
          if (next===null) { cancelCellEdit(); return; }
          void saveBase({action:'tripSource',product:row.dataset.invoiceBaseRow,expected:fields,
            fields:next ? [next] : [],...(templateClient ? {revision:snapshot.revision,details:gridDetails(snapshot)} : {})},restore,failure);
        };
      } else if (field==='vat') {
        let value=line.vat ?? '';
        const control=picker(label,snapshot.vatOptions,value,selected=>{ value=selected; },'—');
        form.append(control.element);
        firstInput=control.field;
        submit=()=>commit(value);
      } else if (field==='unit') {
        const fieldInput=document.createElement('input');
        fieldInput.type='text';
        fieldInput.className='field-input vitrine-editor-field';
        fieldInput.value=line.unit??'';
        if (!fieldInput.value.trim() && cell.textContent.trim()!=='—') fieldInput.placeholder=cell.textContent.trim();
        fieldInput.maxLength=30;
        fieldInput.setAttribute('aria-label',label);
        form.append(fieldInput);
        firstInput=fieldInput;
        submit=()=>commit(fieldInput.value.trim());
      } else {
        const fieldInput=document.createElement('textarea');
        fieldInput.className='field-input vitrine-editor-field';
        fieldInput.value=line.text;
        fieldInput.maxLength=1000;
        fieldInput.setAttribute('aria-label',label);
        const hint=document.createElement('p');
        hint.id='client-invoice-base-text-hint';
        hint.className='vitrine-editor-help';
        showInvoiceText(hint,'Данные рейса для подстановки: '+[...invoiceTextTokens].join(', ')+' (фамилия и инициалы, например Иванов И.И.).');
        fieldInput.setAttribute('aria-describedby',hint.id);
        form.append(invoiceTextField(fieldInput),hint);
        firstInput=fieldInput;
        submit=()=>commit(fieldInput.value);
      }
      wireCellEditor(form,firstInput,submit,cancelCellEdit,'Сохранить',field==='text' || field==='unit');
      document.body.append(panel);
      positionBaseEditor();
      firstInput.focus({preventScroll:true});
      firstInput.select?.();
    }

    function cancelCellEdit() {
      if (list.dataset.invoiceBaseBusy==='1') return;
      closeBaseEditor(true);
      list.dispatchEvent(new Event('invoice-base-edit-end'));
    }

    on(list,'invoice-row-move',event=>{
      const {row,target,after}=event.detail;
      if (!target || target===row || activeEditor || !row.isConnected || !target.isConnected) return;
      const from=Number(row.dataset.invoiceGridIndex);
      const to=Number(target.dataset.invoiceGridIndex);
      event.detail.settlement=saveDetails(details=>{
        const order=templateClient ? base().invoiceLines.map(line=>line.product) : details.lines;
        const [item]=order.splice(from,1);
        order.splice(to+Number(after)-Number(from<to),0,item);
        if (templateClient) details.lineOrder=order;
      },()=>focusCell(row,'[data-quick-row-drag]'));
    });

    on(list,'dblclick',event=>{
      const cell=event.target.closest('[data-invoice-base-cell]');
      if (cell) editBaseCell(cell);
    });
    on(list,'keydown',event=>{
      const cell=event.target.closest('[data-invoice-base-cell]');
      if (cell===event.target && ['Enter','F2'].includes(event.key)) {
        event.preventDefault();
        event.stopPropagation();
        editBaseCell(cell);
      }
    });
    on(list,'click',event=>{
      const add=event.target.closest('[data-invoice-product-open]');
      if (add) { openProductEditor(add); return; }
      const row=event.target.closest('[data-invoice-base-row]');
      if (!row) return;
      if (event.target.closest('[data-invoice-base-add-row]')) {
        stageProduct(row.dataset.invoiceBaseRow,{name:row.querySelector('[data-column="B"]').textContent.trim()},
          ()=>focusCell(row,'[data-invoice-base-cell="text"]'));
      }
      if (event.target.closest('[data-invoice-base-remove]') && !activeEditor && !removeDialog.open) {
        pendingRemoval=row;
        removeDialog.querySelector('[data-invoice-base-remove-name]').textContent=row.querySelector('[data-column="B"]').textContent.trim();
        removeDialog.returnValue='cancel';
        removeDialog.showModal();
      }
    });
    on(removeDialog,'close',()=>{
      const row=pendingRemoval;
      pendingRemoval=null;
      if (!row?.isConnected) return;
      if (removeDialog.returnValue==='confirm') {
        void saveDetails(details=>details.lines.splice(baseLine(row),1),()=>searchForm.elements.q.focus());
      } else focusCell(row,'[data-directory-row-menu]');
    });
  }

  function renderPartyFields(container,snapshot,details,makePicker,chooseBuyer,onChange=()=>{},baseTemplate=false) {
    if (!baseTemplate) {
      const buyers=Object.fromEntries(Object.entries(snapshot.buyers).map(([key,value])=>
        [key,[value.kpp ? 'КПП '+value.kpp : '',value.name].filter(Boolean).join(' · ')]));
      const buyer=makePicker('Покупатель 1С',buyers,details.buyer,chooseBuyer,
        Object.keys(buyers).length ? 'Выберите покупателя' : 'Покупатель 1С с таким ИНН не найден');
      if (snapshot.canChooseContract===false && details.contract) {
        buyer.field.disabled=true;
        buyer.field.title='Нет доступа к справочнику «Договоры».';
      }
      const buyerField=namedField('Покупатель 1С',buyer.element);
      const buyerDetails=snapshot.buyers[details.buyer];
      if (buyerDetails) {
        const identification=document.createElement('span');
        identification.className='field-label';
        identification.textContent='ИНН '+buyerDetails.inn+(buyerDetails.kpp ? ' · КПП '+buyerDetails.kpp : '');
        buyerField.append(identification);
      }
      container.append(buyerField);
    }
    const header=baseTemplate ? [] : [['contract','Договор','contracts']];
    header.push(['seller','Поставщик','organizations'],['currency','Валюта','currencies']);
    const refs=snapshot.references;
    const info=refs.contractInfo ?? {};
    const pickers={};
    const itemsFor=resource=>{
      if (resource!=='contracts' || !refs.contractInfo) return refs[resource];
      return Object.fromEntries(Object.entries(refs.contracts).filter(([id])=>
        !details.seller || info[id]?.seller===details.seller).map(([id,label])=>{
          const {seller,currency}=info[id];
          return [id,[label,!details.seller && refs.organizations[seller],refs.currencies[currency]].filter(Boolean).join(' · ')];
        }));
    };
    const refresh=field=>{
      const resource=header.find(([key])=>key===field)[2];
      const options=Object.entries(itemsFor(resource)).map(([value,label])=>({value,label}));
      pickers[field].replaceOptions([{value:'',label:'Не выбрано'},...options],details[field] || '');
    };
    const applyPreference=()=>{
      if (!details.seller || details.contract) return;
      const match=Object.entries(info).find(([,option])=>option.preferred && option.seller===details.seller
        && (!option.currency || !details.currency || option.currency===details.currency));
      if (!match) return;
      details.contract=match[0];
      if (match[1].currency) details.currency=match[1].currency;
    };
    if (!baseTemplate && refs.contractInfo) {
      if (!info[details.contract] || (details.seller && info[details.contract].seller!==details.seller)) details.contract='';
      applyPreference();
    }
    for (const [field,label,resource] of header) {
      const picker=makePicker(label,itemsFor(resource),details[field] || '',value=>{
        details[field]=value;
        if (!baseTemplate && refs.contractInfo) {
          const contract=info[details.contract];
          if (field==='contract') {
            details.contractChosen=Boolean(contract);
            if (contract) {
              details.seller=contract.seller;
              if (contract.currency) details.currency=contract.currency;
              refresh('seller');
              refresh('currency');
            }
          } else {
            if (contract && (contract.seller!==details.seller || (contract.currency && contract.currency!==details.currency))) {
              details.contract='';
              details.contractChosen=false;
            }
            applyPreference();
            refresh('contract');
            refresh('currency');
          }
        }
        onChange();
      });
      if (snapshot.canChooseContract===false && !baseTemplate && (field==='contract' || details.contract)) {
        picker.field.disabled=true;
        picker.field.title='Нет доступа к справочнику «Договоры».';
      }
      pickers[field]=picker;
      container.append(namedField(label,picker.element));
    }
  }

  function applyBuyer(details,buyer,defaults) {
    details.buyer=buyer;
    details.contractChosen=false;
    details.contract=buyer ? defaults.contract || '' : '';
    details.seller=defaults.seller || details.seller;
    details.currency=defaults.currency || details.currency;
  }
});
