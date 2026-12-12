'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const marker=document.querySelector('meta[name=carrier-invoice-notice-endpoint]');
  if (!marker) return;
  const request=scope?.request ?? window.fetch.bind(window);
  const seen=new Set();
  let busy=false;

  async function check() {
    if (busy || document.hidden || !navigator.onLine || document.querySelector('dialog[open]')) return;
    busy=true;
    try {
      const endpoint=new URL(marker.content,location.href);
      endpoint.searchParams.set('action','diadoc-notices');
      const response=await request(endpoint);
      if (!response.ok) return;
      const {notices}=await response.json();
      for (const item of notices) {
        if (seen.has(item.id)) continue;
        const url=new URL(marker.dataset.page,location.href);
        url.searchParams.set('tab','invoices');
        url.searchParams.set('diadoc',item.id);
        seen.add(item.id);
        window.PlanexNotifications.show({tone:'info',title:'Входящий документ Диадока',
          message:item.label ?? (item.number ? 'Получен документ №'+item.number+'.' : 'Получен документ перевозчика.'),
          link:{href:url.href,label:'Открыть сверку'}});
      }
    } catch (error) {
      if (error.name!=='AbortError') return;
    } finally {busy=false;}
  }

  check();
  const timer=window.setInterval(check,60000);
  document.addEventListener('visibilitychange',check);
  scope?.cleanup(()=>{
    window.clearInterval(timer);
    document.removeEventListener('visibilitychange',check);
  });
});
