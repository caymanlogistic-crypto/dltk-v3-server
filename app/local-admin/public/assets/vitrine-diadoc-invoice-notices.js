'use strict';
window.VitrineViewLifecycle.register(scope=>{
  if (window.self!==window.top) return;
  const badge=document.querySelector('[data-diadoc-inbox-count]');
  const known=badge?.querySelector('[data-diadoc-inbox-known]');
  const unread=badge?.querySelector('[data-diadoc-inbox-new]');
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const endpoint=window.DltkPaths.path('/api/workspace/diadoc-invoice-notices');
  let viewed=badge?.dataset.bucket || null;
  let refreshing=false;

  function showAnnouncements(items,dedupeKey) {
    const suppliers=[...new Set(items.map(item=>item.supplier))];
    if (!suppliers.length) return;
    const names=suppliers.slice(0,3).map(name=>`«${name}»`);
    const supplierList=new Intl.ListFormat('ru').format(names);
    const more=suppliers.length>3 ? ' и от других поставщиков' : '';
    const arrived=items.length===1 ? 'Поступил счёт' : 'Поступили счета';
    window.PlanexNotifications.show({tone:'info',large:true,dedupeKey,title:'Входящие счета',
      message:`${arrived} от ${supplierList}${more}. Необходимо проверить.`});
  }

  async function fetchNotices(options) {
    const response=await scope.request(endpoint,{cache:'no-store',...options,
      headers:{'X-CSRF-Token':csrf,...options?.headers}});
    if (!response.ok) throw new Error('Входящие счета недоступны');
    return response.json();
  }

  function updateNotices(body) {
    return fetchNotices({method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify(body)});
  }

  async function refresh() {
    if (refreshing || document.hidden) return;
    refreshing=true;
    try {
      let state=viewed ? await updateNotices({viewed}) : await fetchNotices();
      if (viewed) {
        viewed=null;
      } else if (state.pending) {
        state=await updateNotices({});
      }
      if (scope.inactive) return;
      if (badge) {
        const knownCount=String(state.total-state.unread);
        const newCount=` +${state.unread}`;
        if (known.textContent!==knownCount) known.textContent=knownCount;
        if (unread.textContent!==newCount) unread.textContent=newCount;
        if (unread.hidden!==(state.unread===0)) unread.hidden=state.unread===0;
        if (badge.hidden) badge.hidden=false;
      }
      if (!document.hidden && state.claim && state.announcements.length) {
        showAnnouncements(state.announcements,state.announcementKey);
        await updateNotices({displayed:state.claim});
      }
    } catch { /* Retry without interrupting the current screen. */ }
    finally { refreshing=false; }
  }

  scope.on(document,'visibilitychange',refresh);
  scope.on(window,'focus',refresh);
  scope.repeat(refresh,4000);
  void refresh();
});
