'use strict';
(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const table=document.querySelector(':is([data-vitrine-catalog="crone"],[data-vitrine-catalog="integrations"]) .vitrine-table');
  if (!table) return;

  const on=scope?.on ?? ((target,type,listener)=>target.addEventListener(type,listener));
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const rows=new WeakMap();
  const drafts=new Map();
  const controls='[data-crone-control]';

  function controller(form) {
    if (rows.has(form)) return rows.get(form);

    const row=form.closest('tr');
    const job=form.dataset.croneJob;
    const input=form.elements.minutes;
    const title=form.dataset.title;
    const targets=row.querySelectorAll('[data-crone-state]');
    const toggle=row.querySelector('[data-crone-toggle]');
    const run=row.querySelector('[data-crone-run]');
    const save=form.querySelector('button[type="submit"]');
    const cancel=form.querySelector('button[type="reset"]');
    let current={minutes:Number(form.dataset.minutes),version:Number(form.dataset.version),
      enabled:toggle.getAttribute('aria-pressed')==='true'};
    let waiting=form.dataset.running==='true';
    let busy=false;
    let polling=false;
    let generation=0;

    function updateControls() {
      const dirty=drafts.has(job);
      save.disabled=cancel.disabled=busy||!dirty;
      input.readOnly=toggle.disabled=busy;
      run.disabled=waiting||busy;
    }

    async function request(body) {
      const response=await fetch(form.dataset.endpoint,body ? {
        method:'POST',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify(body),
      } : {cache:'no-store'});
      const result=await response.json();
      if (!response.ok || result.job!==job || !Number.isInteger(result.version)) {
        throw new Error(result.error?.message||'Не удалось получить состояние задания.');
      }
      return result;
    }

    function display(result) {
      current=result;
      waiting=result.queued||result.running;
      for (const target of targets) {
        const field=target.dataset.croneState;
        target.textContent=field==='outcome' && result.queued ? 'В очереди' : result[field];
      }
      toggle.dataset.employeeAccessIndicator=result.enabled ? 'active' : 'paused';
      toggle.setAttribute('aria-pressed',String(result.enabled));
      toggle.setAttribute('aria-label',(result.enabled ? 'Отключить' : 'Включить')+' автообновление · '+title);
      input.value=drafts.get(job)?.value??String(result.minutes);
      updateControls();
    }

    async function change(body,message) {
      if (busy) return;
      busy=true;
      generation++;
      updateControls();
      form.setAttribute('aria-busy','true');
      try {
        const result=await request(body);
        const draft=drafts.get(job);
        if (body.action==='schedule') drafts.delete(job);
        if (body.action==='toggle' && draft?.version===body.version) draft.version=result.version;
        display(result);
        window.PlanexNotifications.show({message,tone:'success'});
      } catch (error) {
        window.PlanexNotifications.show({message:error.message||'Не удалось выполнить действие.',tone:'danger'});
      } finally {
        busy=false;
        form.removeAttribute('aria-busy');
        updateControls();
      }
    }

    input.value=drafts.get(job)?.value??String(current.minutes);
    input.addEventListener('input',()=>{
      if (input.value===String(current.minutes)) drafts.delete(job);
      else drafts.set(job,{value:input.value,version:drafts.get(job)?.version??current.version});
      updateControls();
    });
    form.addEventListener('reset',event=>{
      event.preventDefault();
      if (busy) return;
      drafts.delete(job);
      input.value=String(current.minutes);
      updateControls();
    });
    form.addEventListener('submit',event=>{
      event.preventDefault();
      const draft=drafts.get(job);
      if (draft) change({action:'schedule',version:draft.version,minutes:input.valueAsNumber},'Расписание сохранено.');
    });
    toggle.addEventListener('click',()=>{
      const enabled=!current.enabled;
      change({action:'toggle',enabled,version:current.version},
        enabled ? 'Автообновление включено.' : 'Автообновление приостановлено.');
    });
    run.addEventListener('click',()=>change({action:'run'},'Загрузка поставлена в очередь.'));
    updateControls();

    async function refresh() {
      if (busy || polling || document.hidden) return;
      polling=true;
      const started=generation;
      try {
        const result=await request();
        if (generation===started && form.isConnected) display(result);
      } catch {
        // Explicit actions report failures through the shared notifications.
      } finally {
        polling=false;
      }
    }
    const mounted={refresh};
    rows.set(form,mounted);
    return mounted;
  }

  function mountRows() {
    return Array.from(table.querySelectorAll('form[data-crone-job]'),controller);
  }

  on(window,'vitrine-rows-updated',mountRows);
  on(table,'keydown',event=>{
    if (!event.altKey && ['Enter',' ','Tab'].includes(event.key) && event.target.closest(controls)) {
      event.stopPropagation();
      return;
    }
    if (!event.altKey || event.key!=='Enter') return;
    const control=event.target.closest('td[data-edit-cell]')?.querySelector(controls);
    if (!control || control.disabled) return;
    event.preventDefault();
    event.stopPropagation();
    if (control.matches('input')) control.focus();
    else control.click();
  });
  const timer=window.setInterval(()=>mountRows().forEach(row=>row.refresh()),10000);
  scope?.cleanup(()=>window.clearInterval(timer));
  mountRows();
},[]);
