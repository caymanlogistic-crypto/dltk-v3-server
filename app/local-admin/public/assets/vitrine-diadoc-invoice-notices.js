'use strict';
window.VitrineViewLifecycle.register(scope=>{
  if (window.self!==window.top) return;
  const badge=document.querySelector('[data-diadoc-inbox-count]');
  const known=badge?.querySelector('[data-diadoc-inbox-known]');
  const unread=badge?.querySelector('[data-diadoc-inbox-new]');
  const csrf=document.querySelector('meta[name=csrf-token]').content;
  const endpoint=window.DltkPaths.path('/api/workspace/diadoc-invoice-notices');
  const bucket=badge?.dataset.bucket || null;
  const filters=new URL(location.href).searchParams;
  let viewed=filters.get('q') || filters.get('before') ? null : bucket;
  let refreshing=false;
  let inboxVersion=null;

  function showAnnouncements(items,dedupeKey) {
    const lines=items.map(item=>{
      const supplier=`${item.supplier} · ИНН ${item.inn}`;
      return items.length===1 ? supplier : `${supplier} · ${item.document}`;
    });
    lines.push('Требуется проверка.');
    window.PlanexNotifications.show({tone:'info',large:true,dedupeKey,title:'Входящие счета',
      message:lines.join('\n')});
  }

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
      const version=state.versions?.[bucket];
      if (version && version!==inboxVersion && !document.querySelector('dialog[open]') && !scope.inactive) {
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
});
