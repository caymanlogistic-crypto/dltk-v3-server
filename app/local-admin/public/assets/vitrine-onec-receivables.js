'use strict';
(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const form=document.querySelector('[data-onec-receivable-form]');
  if (!form) return;
  const on=scope?.on ?? ((target,type,listener)=>target.addEventListener(type,listener));
  const date=form.elements.date;
  const submit=form.querySelector('button[type="submit"]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const request=scope?.request ?? ((url,options)=>fetch(url,options));
  let busy=false;

  async function report(url,options) {
    const response=await request(url,options);
    const result=await response.json();
    if (!response.ok || !result.reportUrl) {
      throw new Error(result.error?.message||'Не удалось запросить отчёт из 1С.');
    }
    return result;
  }

  on(form,'submit',async event=>{
    event.preventDefault();
    if (busy) return;
    busy=submit.disabled=date.readOnly=true;
    form.setAttribute('aria-busy','true');
    try {
      const result=await report(form.action,{
        method:'POST',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({date:date.value}),
      });
      const url=new URL(result.reportUrl,location.href);
      if (new URL(location.href).searchParams.get('layoutScope')==='system') {
        url.searchParams.set('layoutScope','system');
      }
      location.assign(url.href);
    } catch (error) {
      window.PlanexNotifications.show({message:error.message||'Не удалось запросить отчёт из 1С.',tone:'danger'});
    } finally {
      busy=submit.disabled=date.readOnly=false;
      form.removeAttribute('aria-busy');
    }
  });

  const reportDate=form.dataset.reportDate;
  if (!reportDate || form.dataset.pending!=='1') return;
  const statusUrl=new URL(form.action);
  statusUrl.searchParams.set('date',reportDate);
  let reading=false;
  const repeat=scope?.repeat ?? ((action,interval)=>window.setInterval(action,interval));
  const timer=repeat(async ()=>{
    if (busy || reading || document.hidden || !form.isConnected) return;
    reading=true;
    try {
      const status=await report(statusUrl.href,{cache:'no-store'});
      if (status.queued || status.running || date.value!==reportDate || scope?.inactive) return;
      window.clearInterval(timer);
      location.reload();
    } catch {
      // The report remains visible during a transient read failure.
    } finally {
      reading=false;
    }
  },5000);
  scope?.cleanup?.(()=>window.clearInterval(timer));
});
