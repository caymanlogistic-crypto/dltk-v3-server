'use strict';
(() => {
  const dialog = document.querySelector('.vitrine-trip-driver-dialog');
  if (!dialog) return;
  const content = dialog.querySelector('[data-trip-driver-content]');
  const copyButton = dialog.querySelector('[data-trip-driver-copy]');
  const editButton = dialog.querySelector('[data-trip-driver-edit]');
  let clipboardText = '';
  let request;
  let origin;
  let resumeEditor;
  let editRequested = false;

  editButton.addEventListener('click',()=>{
    editRequested = true;
    dialog.close();
  });

  copyButton.addEventListener('click', async () => {
    if (!clipboardText) return;
    const copiedCard = request;
    try {
      await navigator.clipboard.writeText(clipboardText);
    } catch {
      window.PlanexNotifications.show({tone:'danger',message:'Не удалось скопировать данные в буфер обмена.'});
      return;
    }
    if (dialog.open && request===copiedCard) dialog.close();
    window.PlanexNotifications.show({tone:'success',message:'Скопировано в буфер обмена.'});
  });

  async function open(cell, {onClose=null, savedNotice=false}={}) {
    if (!cell || origin || window.VitrineGrid?.editing()) return;
    origin = cell;
    resumeEditor = onClose;
    editButton.hidden=!origin.hasAttribute('data-trip-transport-editor');
    if (!resumeEditor) window.VitrineGrid?.select(origin);
    request = new AbortController();
    const {signal} = request;
    content.textContent = 'Загрузка…';
    content.setAttribute('aria-busy','true');
    dialog.showModal();
    try {
      let url = window.VitrineGridScope.url('/api/vitrine/rows',{ids:[Number(cell.dataset.row)],rowFilters:true,tripDriver:true});
      if (document.body.dataset.workspaceUser==='preview') {
        url += '&vehicle='+encodeURIComponent(cell.closest('tr')?.querySelector('[data-trip-vehicle-value]')?.textContent ?? '');
      }
      const response = await fetch(url,{signal,cache:'no-store'});
      const result = await response.json();
      if (!response.ok || result.error) throw new Error(result.error?.message || 'Не удалось открыть данные рейса.');
      if (signal.aborted) return;
      content.replaceChildren();
      if (savedNotice) {
        const notice = document.createElement('p');
        notice.textContent = 'Показаны сохранённые данные рейса.';
        content.append(notice);
      }
      const clipboardSections = [];
      for (const [heading,fields] of Object.entries(result.sections)) {
        const title = document.createElement('h3');
        title.textContent = heading;
        const list = document.createElement('dl');
        const clipboardLines = [];
        for (const [label,value] of Object.entries(fields)) {
          const term = document.createElement('dt');
          term.textContent = label;
          const description = document.createElement('dd');
          description.textContent = value || '—';
          list.append(term,description);
          if (value?.trim()) clipboardLines.push(`${label}: ${value}`);
        }
        content.append(title,list);
        if (clipboardLines.length) clipboardSections.push([heading,...clipboardLines].join('\n'));
      }
      clipboardText = clipboardSections.join('\n\n');
      copyButton.disabled = !clipboardText;
    } catch (error) {
      if (signal.aborted) return;
      content.replaceChildren();
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      if (!signal.aborted) content.removeAttribute('aria-busy');
    }
  }

  document.addEventListener('click', event => {
    const button = event.target.closest('[data-trip-driver-button]');
    if (button) open(button.closest('td'));
  });
  window.VitrineTripDetails=Object.freeze({open});

  dialog.addEventListener('close', () => {
    request?.abort();
    clipboardText = '';
    copyButton.disabled = true;
    content.replaceChildren();
    const cell = origin;
    const resume = resumeEditor;
    const edit = editRequested;
    origin = null;
    resumeEditor = null;
    editRequested = false;
    if (resume) resume();
    else if (edit) window.VitrineTripTransport?.open(cell);
    else cell?.focus({preventScroll:true});
  });
})();
