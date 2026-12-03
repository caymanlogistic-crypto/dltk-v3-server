'use strict';
(() => {
  const form=document.querySelector('[data-role-access]');
  if (!form) return;
  const checks=[...form.querySelectorAll('[data-permission]')];
  const tabs=[...form.querySelectorAll('[data-role-access-tab]')];
  const panels=[...form.querySelectorAll('[data-role-access-panel]')];
  const submit=form.querySelector('button[type="submit"]');
  const reset=form.querySelector('button[type="reset"]');
  const csrf=document.querySelector('meta[name="csrf-token"]').content;
  const originals=new Map(checks.map(check=>[check,check.getAttribute('aria-checked')]));
  let busy=false;

  function updateButtons() {
    const changed=checks.some(check=>check.getAttribute('aria-checked')!==originals.get(check));
    submit.disabled=reset.disabled=busy || !changed;
  }
  function selectTab(selected) {
    for (const tab of tabs) {
      tab.tabIndex=tab===selected?0:-1;
      tab.setAttribute('aria-selected',String(tab===selected));
    }
    for (const panel of panels) panel.hidden=panel.dataset.roleAccessPanel!==selected.dataset.roleAccessTab;
  }
  form.addEventListener('click',event=>{
    const tab=event.target.closest('[data-role-access-tab]');
    if (tab) selectTab(tab);
    const check=event.target.closest('[data-permission]:not(:disabled)');
    if (!check || busy) return;
    check.setAttribute('aria-checked',String(check.getAttribute('aria-checked')!=='true'));
    updateButtons();
  });
  form.addEventListener('keydown',event=>{
    const tab=event.target.closest('[data-role-access-tab]');
    if (tab && (event.key==='ArrowRight' || event.key==='ArrowLeft')) {
      event.preventDefault();
      const next=tabs[(tabs.indexOf(tab)+1)%tabs.length];
      selectTab(next);
      next.focus();
    }
  });
  form.addEventListener('reset',event=>{
    event.preventDefault();
    if (busy) return;
    for (const [check,value] of originals) check.setAttribute('aria-checked',value);
    updateButtons();
  });
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if (busy || submit.disabled) return;
    const changes={};
    for (const check of checks) {
      const value=check.getAttribute('aria-checked');
      if (value===originals.get(check)) continue;
      (changes[check.dataset.permission]??={})[check.dataset.role]=value==='true';
    }
    busy=true;
    updateButtons();
    form.setAttribute('aria-busy','true');
    try {
      const response=await fetch(form.dataset.endpoint,{
        method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        body:JSON.stringify({version:Number(form.dataset.version),changes}),
      });
      const result=await response.json();
      if (!response.ok || !Number.isInteger(result.version)) {
        throw new Error(result.error?.message||'Не удалось сохранить права.');
      }
      form.dataset.version=String(result.version);
      for (const check of checks) originals.set(check,check.getAttribute('aria-checked'));
      window.PlanexNotifications.show({message:'Права сохранены.',tone:'success'});
    } catch (error) {
      window.PlanexNotifications.show({message:error.message||'Не удалось сохранить права.',tone:'danger'});
    } finally {
      busy=false;
      form.removeAttribute('aria-busy');
      updateButtons();
    }
  });
})();
