'use strict';
(()=>{
  if (window.self!==window.top) return;
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const endpoint=window.DltkPaths.path('/api/workspace/diadoc-invoice-notices')+'?persistent=1';
  const inboxUrl=window.DltkPaths.path('/incoming-invoices');
  const inboxPath=new URL(inboxUrl,location.href).pathname;
  const fetchPage=window.fetch.bind(window);

  function noticeFocusTarget() {
    const dialogs=Array.from(document.querySelectorAll('dialog[open]'));
    const dialog=dialogs.at(-1);
    return dialog?.querySelector('[autofocus]:not(:disabled),.modal-close:not(:disabled)')
      ?? dialog?.querySelector('button:not([data-planex-close]):not(:disabled)')
      ?? document.querySelector('[data-diadoc-inbox-count]')?.closest('a')
      ?? document.querySelector('.vitrine-skip,.ws-brand');
  }

  function inboxTarget(bucket,documentId=null) {
    if (!['carriers','terminals'].includes(bucket)) return inboxUrl;
    const target=new URL(inboxUrl,location.href);
    target.searchParams.set('tab',bucket);
    if (Number.isSafeInteger(documentId) && documentId>0) target.searchParams.set(bucket==='terminals' ? 'id' : 'document',documentId);
    return target.href;
  }

  function openInbox(destination) {
    const targetParams=new URL(destination,location.href).searchParams;
    const currentParams=new URL(location.href).searchParams;
    const targetBucket=targetParams.get('tab');
    const currentBucket=currentParams.get('tab')
      ?? document.querySelector('[data-diadoc-inbox-count]')?.dataset.bucket;
    const detailKey=targetBucket==='terminals' ? 'id' : 'document';
    const opensAnotherDocument=targetParams.has(detailKey) && targetParams.get(detailKey)!==currentParams.get(detailKey);
    if (location.pathname!==inboxPath || targetBucket && targetBucket!==currentBucket || opensAnotherDocument) {
      location.assign(destination);
    }
  }

  function announcements({title,countLabel,actionLabel,dismissField,workItem=false,tone=workItem ? 'danger' : 'info',openDocument=false}) {
    let popup=null, popupSignature='', visibleKeys=[], closing=false, destination=inboxUrl;
    const dismissed=new Set();

    function clear() {
      popup?.close();
      popup=null;
    }

    async function dismiss() {
      closing=true;
      const keys=visibleKeys.filter(key=>!dismissed.has(key));
      try {
        for (let offset=0;offset<keys.length;offset+=500) {
          const batch=keys.slice(offset,offset+500);
          await updateNotices({[dismissField]:batch},fetchPage);
          for (const key of batch) dismissed.add(key);
        }
        popup=null;
      } catch (error) {
        window.PlanexNotifications.show({tone:'danger',message:'Не удалось закрыть уведомление. Повторите попытку.'});
        throw error;
      } finally {
        closing=false;
      }
    }

    function show(items,reviewTotal) {
      if (closing) return;
      const active=items.filter(item=>!dismissed.has(item.key));
      if (!active.length) {
        clear();
        return;
      }
      const signature=JSON.stringify([active,reviewTotal]);
      if (popup && signature===popupSignature) return;
      destination=openDocument ? inboxTarget(active[0].bucket,active[0].documentId)
        : (workItem ? inboxTarget(active[0].bucket) : inboxUrl);
      const content=document.createDocumentFragment();
      const rows=document.createElement('ul');
      rows.className='toast-invoice-list';
      for (const item of active) {
        const row=document.createElement('li');
        const supplier=document.createElement('strong');
        supplier.textContent=`${item.supplier} ·`;
        if (openDocument) {
          const detail=document.createElement('a');
          detail.href=inboxTarget(item.bucket,item.documentId);
          detail.textContent=item.document;
          row.append(supplier,' ',detail);
          const hasUpd=item.closingKinds?.includes('upd');
          const hasAct=item.closingKinds?.includes('act');
          if (hasUpd && hasAct) row.append(' · Получены УПД и акт');
          else if (hasUpd) row.append(' · Получен УПД');
          else if (hasAct) row.append(' · Получен акт');
          if (item.tripNumbers?.length) row.append(` · Рейсы ${item.tripNumbers.join(', ')}`);
        } else {
          row.append(supplier,` ${item.document}`);
        }
        rows.append(row);
      }
      const count=document.createElement('div');
      const total=document.createElement('strong');
      total.textContent=String(reviewTotal);
      count.append(countLabel,total);
      content.append(rows,count);
      if (popup) {
        popup.setContent(content,destination);
      } else {
        popup=window.PlanexNotifications.show({tone,workItem,large:true,persistent:true,
          title,message:count.textContent,content,closeLabel:'Закрыть',
          action:{label:actionLabel,href:destination,dismissThen:()=>openInbox(destination)},onDismiss:dismiss,
          focusFallback:noticeFocusTarget});
      }
      popupSignature=signature;
      visibleKeys=active.map(item=>item.key);
    }

    return {show,clear};
  }

  const incoming=announcements({title:'Входящие счета',countLabel:'Всего счетов на проверке: ',
    actionLabel:'Перейти к проверке',dismissField:'dismissed'});
  const senior=announcements({title:'Счета на согласование',countLabel:'Всего счетов на согласовании: ',
    actionLabel:'Перейти к согласованию',dismissField:'dismissedSeniorReview',workItem:true});
  const completed=announcements({title:'Счета переданы в бухгалтерию на оплату',countLabel:'Всего счетов передано: ',
    actionLabel:'Открыть счёт',dismissField:'dismissedCompletion',tone:'success',openDocument:true});

  async function fetchNotices(request,options) {
    const response=await request(endpoint,{cache:'no-store',...options,
      headers:{'X-CSRF-Token':csrf,...options?.headers}});
    if (!response.ok) {
      if (response.status===401 || response.status===403) {
        incoming.clear();
        senior.clear();
        completed.clear();
      }
      throw new Error('Входящие счета недоступны');
    }
    return response.json();
  }

  function updateNotices(body,request) {
    return fetchNotices(request,{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify(body)});
  }

  function mount(scope) {
    const badge=document.querySelector('[data-diadoc-inbox-count]');
    const known=badge?.querySelector('[data-diadoc-inbox-known]');
    const unread=badge?.querySelector('[data-diadoc-inbox-new]');
    const bucket=badge?.dataset.bucket || null;
    const filters=new URL(location.href).searchParams;
    let viewed=filters.get('q') || filters.get('before') ? null : bucket;
    let refreshing=false;
    let inboxVersion=null;
    let workflowVersion=null;

    function renderInbox(render) {
      if (scope.inactive || document.hidden || document.querySelector('dialog[open]')) return false;
      const focused=document.activeElement?.closest('[data-vitrine-row] [data-diadoc-invoice-document]');
      render();
      if (focused && !focused.isConnected && document.activeElement===document.body) {
        const links=document.querySelectorAll(`[data-diadoc-invoice-document="${CSS.escape(focused.dataset.diadocInvoiceDocument)}"]`);
        const replacement=[...links].find(link=>link.href===focused.href
          && link.dataset.diadocInvoiceTrips===focused.dataset.diadocInvoiceTrips);
        (replacement ?? badge.closest('a')).focus({preventScroll:true});
      }
      return true;
    }

    async function refresh() {
      if (refreshing || document.hidden) return;
      refreshing=true;
      try {
        let state=viewed ? await updateNotices({viewed},scope.request) : await fetchNotices(scope.request);
        viewed=null;
        if (state.pending) state=await updateNotices({},scope.request);
        if (scope.inactive) return;
        if (badge) {
          const knownCount=String(state.total-state.unread);
          const newCount=` +${state.unread}`;
          if (known.textContent!==knownCount) known.textContent=knownCount;
          if (unread.textContent!==newCount) unread.textContent=newCount;
          if (unread.hidden!==(state.unread===0)) unread.hidden=state.unread===0;
          if (badge.hidden) badge.hidden=false;
        }
        if (!document.hidden) {
          incoming.show(state.announcements,state.reviewTotal);
          senior.show(state.seniorReview?.announcements??[],state.seniorReview?.total??0);
          const ready=state.completion?.announcements??[];
          completed.show(ready,ready.length);
        }
        const version=state.versions?.[bucket];
        if (version && version!==workflowVersion) {
          const detail={result:null};
          document.dispatchEvent(new CustomEvent('diadoc-workflow-refresh',{detail}));
          if (await detail.result!==false) workflowVersion=version;
        }
        if (version && version!==inboxVersion && !document.querySelector('dialog[open]')) {
          const detail={render:renderInbox,result:null};
          document.dispatchEvent(new CustomEvent('diadoc-inbox-refresh',{detail}));
          if (await detail.result) {
            inboxVersion=version;
            const visibleRows=badge.closest('[data-endpoint]')?.querySelectorAll('tbody [data-vitrine-row]:not([hidden])').length;
            if (state.unread && visibleRows===state.counts?.[bucket]) viewed=bucket;
          }
        }
      } catch { /* Retry without interrupting the current screen. */ }
      finally { refreshing=false; }
    }

    scope.on(document,'visibilitychange',refresh);
    scope.on(window,'focus',refresh);
    scope.repeat(refresh,4000);
    void refresh();
  }

  if (window.VitrineViewLifecycle) {
    window.VitrineViewLifecycle.register(mount);
  } else {
    mount({
      on:(target,type,listener)=>target.addEventListener(type,listener),
      repeat:(listener,ms)=>window.setInterval(listener,ms),
      request:fetchPage,
    });
  }
})();
