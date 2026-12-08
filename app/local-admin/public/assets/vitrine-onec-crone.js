'use strict';
(() => {
  const form=document.querySelector('[data-onec-crone]');
  if (!form) return;

  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const targets=document.querySelectorAll('[data-onec-state]');
  const submit=form.querySelector('button[type="submit"]');
  const run=form.querySelector('[data-onec-run]');
  let busy=false;
  let waiting=run.disabled;

  async function status(body) {
    const response=await fetch(form.dataset.endpoint,body ? {
      method:'POST',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify(body),
    } : undefined);
    const result=await response.json();
    if (!response.ok || !Number.isInteger(result.version)) {
      throw new Error(result.error?.message||'Не удалось получить состояние задания.');
    }
    return result;
  }

  function display(result) {
    waiting=result.queued||result.running;
    for (const target of targets) {
      const field=target.dataset.onecState;
      target.textContent=field==='outcome' && result.queued ? 'В очереди' : result[field];
    }
    run.disabled=waiting||busy;
  }

  async function change(body, message) {
    if (busy) return;
    busy=true;
    submit.disabled=run.disabled=true;
    form.setAttribute('aria-busy','true');
    try {
      const result=await status(body);
      if (body.action==='schedule') form.dataset.version=String(result.version);
      display(result);
      window.PlanexNotifications.show({message,tone:'success'});
    } catch (error) {
      window.PlanexNotifications.show({message:error.message||'Не удалось выполнить действие.',tone:'danger'});
    } finally {
      busy=false;
      submit.disabled=false;
      run.disabled=waiting;
      form.removeAttribute('aria-busy');
    }
  }

  form.addEventListener('submit',event=>{
    event.preventDefault();
    change({action:'schedule',version:Number(form.dataset.version),enabled:form.elements.enabled.checked,
      minutes:form.elements.minutes.valueAsNumber},'Расписание сохранено.');
  });
  run.addEventListener('click',()=>change({action:'run'},'Загрузка поставлена в очередь.'));
  window.setInterval(async ()=>{
    if (busy || document.hidden) return;
    try {
      const result=await status();
      if (!busy) display(result);
    } catch {
      // Saving and requesting a run surface errors through the shared notifications.
    }
  },10000);
})();
