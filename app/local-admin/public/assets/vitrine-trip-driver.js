'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const dialog = document.querySelector('.vitrine-trip-driver-dialog');
  if (!dialog) return;
  const content = dialog.querySelector('[data-trip-driver-content]');
  const copyButton = dialog.querySelector('[data-trip-driver-copy]');
  const editButton = dialog.querySelector('[data-trip-driver-edit]');
  let clipboardText = '';
  let request;
  let origin;
  let previewSelection;
  let shownSections;
  let resumeEditor;
  let editRequested = false;

  editButton.addEventListener('click',()=>{
    editRequested = true;
    dialog.close();
  });

  copyButton.addEventListener('click', async () => {
    if (!clipboardText) return;
    const copiedCard = origin;
    try {
      await navigator.clipboard.writeText(clipboardText);
    } catch {
      window.PlanexNotifications.show({tone:'danger',message:'Не удалось скопировать данные в буфер обмена.'});
      return;
    }
    if (dialog.open && origin===copiedCard) dialog.close();
    window.PlanexNotifications.show({tone:'success',message:'Скопировано в буфер обмена.'});
  });

  function open(cell, {onClose=null, preview=null}={}) {
    if (!cell || origin || window.VitrineGrid?.editing()) return;
    origin = cell;
    previewSelection = preview;
    resumeEditor = onClose;
    editButton.hidden=!origin.hasAttribute('data-trip-transport-editor');
    if (!resumeEditor) window.VitrineGrid?.select(origin);
    content.textContent = 'Загрузка…';
    content.setAttribute('aria-busy','true');
    dialog.showModal();
    load();
  }

  async function load() {
    if (!origin || !dialog.open) return;
    const cell = origin;
    const preview = previewSelection;
    request?.abort();
    request = new AbortController();
    const {signal} = request;
    try {
      const row = Number(cell.dataset.row);
      const options = {signal,cache:'no-store'};
      let url;
      if (preview) {
        url = window.VitrineGridScope.url('/api/vitrine/cell');
        Object.assign(options,{
          method:'POST',
          headers:{'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content},
          body:JSON.stringify({action:'previewTripTransport',row,...preview}),
        });
      } else {
        url = window.VitrineGridScope.url('/api/vitrine/rows',{ids:[row],rowFilters:true,tripDriver:true});
        if (document.body.dataset.workspaceUser==='preview') {
          url += '&vehicle='+encodeURIComponent(cell.closest('tr')?.querySelector('[data-trip-vehicle-value]')?.textContent ?? '');
        }
      }
      const response = await fetch(url,options);
      const result = await response.json();
      if (!response.ok || result.error) {
        throw Object.assign(new Error(result.error?.message || 'Не удалось открыть данные рейса.'),{status:response.status});
      }
      if (signal.aborted) return;
      const nextSections = JSON.stringify(result.sections);
      if (nextSections===shownSections) return;
      shownSections = nextSections;
      content.replaceChildren();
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
          if (label !== 'Перевозчик' && value?.trim()) clipboardLines.push(`${label}: ${value}`);
        }
        content.append(title,list);
        if (clipboardLines.length) clipboardSections.push([heading,...clipboardLines].join('\n'));
      }
      clipboardText = clipboardSections.join('\n\n');
      copyButton.disabled = !clipboardText;
    } catch (error) {
      if (signal.aborted) return;
      if (shownSections && ![401,403,404].includes(error.status)) return;
      shownSections = null;
      clipboardText = '';
      copyButton.disabled = true;
      content.replaceChildren();
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      if (!signal.aborted) content.removeAttribute('aria-busy');
    }
  }

  on(document,'click', event => {
    const button = event.target.closest('[data-trip-driver-button]');
    if (button) open(button.closest('td'));
  });
  on(window,'workspace:scoped-read',load);
  on(window,'workspace:event',({detail})=>{
    if (!origin || !dialog.open) return;
    const patch=detail?.data;
    if (!patch) return;
    const driverId=detail.event==='fleet.driver_documents.changed' ? patch.driverId
      : detail.event==='catalog.changed' && (patch.driverPhonesChanged || patch.kind==='fleet-drivers') ? patch.id : null;
    if (driverId) {
      const selected=previewSelection?.driverId ??
        Number(currentCell()?.closest('tr')?.querySelector('[data-column="P"]')?.dataset.referenceId);
      if (!selected || selected===Number(driverId)) load();
    } else if (detail.event==='workspace.undo' && patch.viewChange?.driverIds?.length) {
      load();
    } else if (!previewSelection && patch.tableSlug==='vyvoz' && Number(patch.row)===Number(origin.dataset.row) &&
      (detail.event==='fleet.trip_vehicle_brands.changed' ||
        detail.event==='cell.changed' && ['O','P','Q','S'].includes(patch.column))) load();
  });
  window.VitrineTripDetails=Object.freeze({open});

  function currentCell() {
    return origin && (window.VitrineRows?.resolveCell(origin) ?? origin);
  }

  dialog.addEventListener('close', () => {
    request?.abort();
    clipboardText = '';
    copyButton.disabled = true;
    content.replaceChildren();
    const cell = currentCell();
    const resume = resumeEditor;
    const edit = editRequested;
    origin = null;
    previewSelection = null;
    shownSections = null;
    resumeEditor = null;
    editRequested = false;
    if (resume) resume();
    else if (edit) window.VitrineTripTransport?.open(cell);
    else cell?.focus({preventScroll:true});
  });
}, ['VitrineTripDetails']);
