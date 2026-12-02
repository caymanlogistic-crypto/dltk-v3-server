'use strict';

(() => {
  const base=document.querySelector('meta[name="app-base-path"]').content;
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const date=new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',dateStyle:'short',timeStyle:'short'});
  const gate=()=>!window.VitrineTabGate || window.VitrineTabGate.active();
  const notice=(message,tone)=>window.PlanexNotifications.show({message,tone});

  for (const form of document.querySelectorAll('[data-integration-provider]')) {
    const enabled=form.elements.enabled;
    const keys=Array.from(form.querySelectorAll('[data-integration-key]'));
    const save=form.querySelector('[data-integration-save]');
    const check=form.querySelector('[data-integration-check]');
    const cancel=form.querySelector('[data-integration-cancel]');
    const status=form.querySelector('[data-integration-status]');
    let hasKey=!check.disabled;
    let busy=false;

    function update() {
      const dirty=enabled.checked!==enabled.defaultChecked || keys.some(field=>field.value.trim()!=='');
      save.disabled=cancel.disabled=busy || !dirty;
      check.disabled=busy || dirty || !hasKey;
    }

    function render(settings) {
      form.dataset.integrationVersion=String(settings.version);
      enabled.checked=enabled.defaultChecked=settings.enabled;
      for (const field of keys) {
        field.value='';
        field.placeholder=settings.saved[field.name] ? 'Сохранён' : 'Не задан';
      }
      hasKey=settings.saved[keys[0].name];
      const result=settings.lastCheck;
      status.textContent=result ? result.message+' '+date.format(new Date(result.checkedAt))+' МСК' : 'Проверка ещё не проводилась.';
    }

    async function send(action,changes={}) {
      if (busy || !gate()) return;
      busy=true;
      update();
      enabled.disabled=true;
      // Keep password fields focusable while preserving the submitted draft.
      for (const field of keys) field.readOnly=true;
      form.setAttribute('aria-busy','true');
      try {
        const response=await fetch(base+'/api/system/integrations',{
          method:'POST',credentials:'same-origin',cache:'no-store',
          headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
          body:JSON.stringify({provider:form.dataset.integrationProvider,version:Number(form.dataset.integrationVersion),action,...changes}),
        });
        const result=await response.json();
        if (!gate()) return;
        if (!response.ok || !result.settings) {
          notice(result.error?.message || 'Не удалось выполнить действие.','danger');
          return;
        }
        render(result.settings);
        const last=result.settings.lastCheck;
        if (action==='save') notice('Настройки сохранены.','success');
        else notice(last.message,last.outcome==='ok' ? 'success' : 'danger');
      } catch {
        if (gate()) notice('Не удалось выполнить действие. Повторите попытку.','danger');
      } finally {
        busy=false;
        enabled.disabled=false;
        for (const field of keys) field.readOnly=false;
        form.removeAttribute('aria-busy');
        update();
      }
    }

    form.addEventListener('input',update);
    form.addEventListener('reset',()=>queueMicrotask(update));
    form.addEventListener('submit',event=>{
      event.preventDefault();
      if (save.disabled) return;
      void send('save',{enabled:enabled.checked,keys:Object.fromEntries(keys.map(field=>[field.name,field.value]))});
    });
    check.addEventListener('click',()=>{if (!check.disabled) void send('check');});
  }
})();
