"use strict";
(() => {
  const slug=document.body.dataset.workspaceTable;
  if(!slug)return;
  const csrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
  const delayed=new Map();
  const orderedPartyRows=new Set();
  let orderedPartyCatalogChanged=false;
  const error=message=>window.PlanexNotifications.show({tone:'danger',message});
  const selected=()=>document.querySelector('.vitrine-table td.is-current-cell')||document.querySelector('.vitrine-table td[tabindex="0"]');
  const historyUrl=row=>window.DltkPaths.path('/workspace?section=history&table='+encodeURIComponent(slug)+(row?'&row='+encodeURIComponent(row):''));
  document.getElementById('workspace-row-history')?.addEventListener('click',event=>{
    event.preventDefault();location.href=window.DltkPaths.path(historyUrl(selected()?.dataset.row));
  });
  async function post(path,body){
    const response=await fetch(window.DltkPaths.path(path),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});
    const result=await response.json();if(!response.ok||result.error)throw new Error(result.error?.message||'Не удалось выполнить действие.');return result;
  }
  document.getElementById('workspace-new-row')?.addEventListener('click',async event=>{
    if(window.VitrineGrid?.editing()){error('Сначала сохраните правку или нажмите «Отмена».');return;}
    const button=event.currentTarget;button.disabled=true;
    try{const result=await post('/api/workspace/row?table='+encodeURIComponent(slug),{action:'create',requestId:crypto.randomUUID()});await window.VitrineRows?.refreshManifest();const row=typeof result.row==='object'?result.row.rowNumber:result.row;const column=document.querySelector('.vitrine-table th[data-column]:not([hidden])')?.dataset.column;if(row&&column)await window.VitrineRows?.activate({dataset:{row:String(row),column}});button.disabled=false;}
    catch(e){error(e.message);button.disabled=false;}
  });
  document.getElementById('workspace-logout')?.addEventListener('click',async()=>{
    if(window.VitrineGrid?.editing()){error('Сначала сохраните правку или нажмите «Отмена».');return;}
    try {
      await post('/logout',{});
      window.VitrineTabGate?.announceSessionChange();
      for (let i=localStorage.length-1;i>=0;i--) {
        const key=localStorage.key(i);
        if (key?.startsWith('dltk-v3.vitrine.display.v2.'+document.body.dataset.workspaceUser+'.')) localStorage.removeItem(key);
      }
      location.href=window.DltkPaths.path('/login');
    } catch (e) { error(e.message); }
  });
  if (document.body.dataset.vitrineCatalog) return;
  function refreshOrderedPartyRows() {
    if (window.VitrineGrid?.editing() || (!orderedPartyRows.size && !orderedPartyCatalogChanged)) return;
    const rowIds=[...orderedPartyRows];
    const reloadRows=orderedPartyCatalogChanged;
    orderedPartyRows.clear();
    orderedPartyCatalogChanged=false;
    window.VitrineRows?.refreshManifest({keepViewport:true,keepVisible:true,rowIds,reloadRows}).catch(e=>error(e.message));
  }
  window.addEventListener('workspace:event',event=>{
    const envelope=event.detail,patch=envelope?.data;
    if(!patch)return;
    if(envelope.event==='cell.changed'&&patch.tableSlug===slug){
      const active=window.VitrineGrid?.editingCell();
      if(active&&Number(active.dataset.row)===Number(patch.row)&&active.dataset.column===patch.column){
        const key=patch.row+':'+patch.column,old=delayed.get(key);
        if(!old||Number(old.revision)<Number(patch.revision))delayed.set(key,patch);
      }else window.VitrineRows?.patch(patch);
      window.VitrineRows?.refreshTripStorage(patch.row,patch.column);
      if (patch.tripObserversChanged || patch.tripConsigneesChanged) {
        orderedPartyRows.add(patch.row);
        refreshOrderedPartyRows();
      }
      // The following trip.row.reordered event refreshes the filtered manifest.
      const moveRefreshesManifest=patch.tripMove===true && document.querySelector('[data-trip-row-order]');
      if (!moveRefreshesManifest && Number(patch.actorId)!==Number(document.body.dataset.workspaceUser)) {
        const orderDate=slug==='international' && patch.column===document.getElementById('vitrine-trip-date-groups')?.dataset.dateColumn;
        if (orderDate) window.VitrineRows?.refreshTripDates({dataset:{row:patch.row}});
        else if (!window.VitrineRows?.refreshMonthSummary(patch.column)) {
          window.VitrineRows?.refreshActiveColumnFilters({keepVisible:true,pickupChanged:patch.column==='E'});
        }
      }
    }
    if(envelope.event==='fleet.trip_documents.changed'&&patch.tableSlug===slug)window.VitrineRows?.refreshFleetDocuments(patch.row,patch.action==='clear').catch(e=>error(e.message));
    if(envelope.event==='fleet.driver_documents.changed'&&slug==='vyvoz')window.VitrineRows?.refreshDriverProfiles([patch.driverId]);
    if(envelope.event==='workspace.undo'&&patch.viewChange?.driverIds?.length)window.VitrineRows?.refreshDriverProfiles(patch.viewChange.driverIds,{undone:true});
    if(envelope.event==='terminal-tariffs.changed'&&slug==='vyvoz')window.VitrineRows?.refreshTripStorageTariffs(Number(patch.catalogId));
    if(envelope.event==='trip.services.changed'&&patch.tableSlug===slug)window.VitrineRows?.refreshTripStorage(patch.row,'BL');
    if (envelope.event==='row.changed' && patch.tableSlug===slug) {
      if (patch.action==='moveTripRange') {
        const rows=window.VitrineRows;
        const rowIds=Array.isArray(patch.rowIds) ? patch.rowIds : [];
        const ranges=rows?.readRowIdRanges?.(patch.rowIdRanges);
        rows?.refreshAfterRowChange(patch,{
          keepViewport:true,rowIds,rowRangeSets:ranges ? [ranges] : [],reloadRows:!rowIds.length && !ranges,
        }).catch(e=>error(e.message));
        return;
      }
      if (patch.action==='saveTripInvoices') {
        if (document.querySelector('.vitrine-table thead th[data-no-row-copy]')) {
          window.VitrineRows?.refreshAfterRowChange(patch,{keepViewport:true,rowIds:[patch.row]}).catch(e=>error(e.message));
        }
        return;
      }
      const options=patch.action==='delete' ? {keepViewport:true,deletedRows:patch.deletedRows??[patch.row]}
        : patch.action==='setRowGrey' && !patch.insertedRows?.length ? {keepViewport:true,rowIds:[patch.row]} : undefined;
      if (slug==='vyvoz' && Number.isSafeInteger(patch.actorId) && patch.actorId!==Number(document.body.dataset.workspaceUser)
          && Array.isArray(patch.insertedRows)) {
        window.VitrineRows?.flashInsertedTrips(patch.insertedRows);
      }
      window.VitrineRows?.refreshAfterRowChange(patch,options).catch(e=>error(e.message));
    }
    if(envelope.event==='catalog.changed'){
      window.VitrineRows?.catalogPatch(patch);
      const orderedPartyCell=slug==='vyvoz' && document.querySelector('td[data-trip-observers],td[data-trip-consignees]');
      if (orderedPartyCell && (['edo-counterparties','edo-operators'].includes(patch.kind)
          || (patch.bulk && Number(orderedPartyCell.dataset.catalogId)===Number(patch.catalogId)))) {
        orderedPartyCatalogChanged=true;
        refreshOrderedPartyRows();
        return;
      }
      if (slug==='vyvoz' && patch.kind==='margin-rules' && document.querySelector('td[data-trip-margin-color]')) {
        window.VitrineRows?.refreshManifest({keepViewport:true,reloadRows:true}).catch(e=>error(e.message));
        return;
      }
      const refreshed=patch.bindings?.some(binding=>binding.tableSlug===slug &&
        window.VitrineRows?.refreshMonthSummary(binding.fieldKey));
      if (slug==='vyvoz' && patch.bindings?.some(binding=>binding.tableSlug===slug && binding.fieldKey==='A')
          && document.getElementById('vitrine-trip-date-groups')) {
        window.VitrineRows?.refreshManifest({keepViewport:true,keepVisible:true}).catch(e=>error(e.message));
      }
      if (!refreshed) window.VitrineRows?.refreshActiveColumnFilters({
        pickupChanged:patch.kind==='terminals-main' || patch.bindings?.some(binding=>binding.tableSlug===slug && binding.fieldKey==='E')
      });
      if(patch.tableSlug&&patch.tableSlug!==slug)return;
      if (typeof patch.kind==='string' && patch.kind!=='' && patch.kind!=='status') return;
      fetch(window.DltkPaths.path('/api/vitrine/statuses?table='+encodeURIComponent(slug)),{credentials:'same-origin'}).then(r=>r.ok?r.json():null).then(data=>{if(data?.statuses){window.vitrineStatusCatalog=data;window.dispatchEvent(new CustomEvent('vitrine-statuses-updated',{detail:data}));}}).catch(()=>{});
    }
  });
  window.addEventListener('vitrine-editor-closed',()=>{
    for(const patch of delayed.values())window.VitrineRows?.patch(patch);delayed.clear();
    refreshOrderedPartyRows();
  });
})();
