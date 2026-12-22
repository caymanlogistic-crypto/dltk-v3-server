'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,type,listener) => target.addEventListener(type,listener));
  const catalog = document.body.dataset.vitrineCatalog;
  const tableSlug = document.body.dataset.workspaceTable || 'vyvoz';
  const pageFilters = new URLSearchParams(scope?.url?.search ?? location.search);
  const searchEnabled=Boolean(document.querySelector('.vitrine-catalog-search input[name="q"]'));
  const tripFilters = ['tripStatus','tripClient'];
  const currentTripView = document.querySelector('[data-trip-view-link][aria-current="page"]')?.dataset.tripViewLink
    ?? (document.querySelector('[data-trip-billing]') ? 'client-billing' : '');
  function url(path, {rowFilters = false, ids, search = pageFilters.get('q'), fleetDocuments = false, tripDriver = false,
    tripClientCopy = false, tripTransportRow, tripStorage = false, expenseVat = false, tripView = currentTripView, column} = {}) {
    const params = new URLSearchParams(catalog ? {catalog} : {table:tableSlug});
    if (catalog==='database-dumps') params.set('group',pageFilters.get('group')==='daily' ? 'daily' : 'hourly');
    if (catalog==='onec-data') {
      params.set('tab',pageFilters.get('tab')||'clients');
    }
    if (catalog==='kontur-data' || catalog==='diadoc-data') {
      params.set('tab',pageFilters.get('tab')||(catalog==='kontur-data' ? 'etrn' : 'all'));
      if (pageFilters.has('id')) params.set('id',pageFilters.get('id'));
    }
    const tripLayoutEndpoint = !catalog && tableSlug==='vyvoz'
        && ['/api/workspace/manifest','/api/vitrine/cell'].includes(path);
    if (!catalog && tableSlug==='vyvoz' && tripView
        && (tripLayoutEndpoint || ['/api/workspace/preferences','/api/vitrine/rows'].includes(path)
          || (tripView==='ezz' && path==='/api/workspace/column-filters'))) {
      params.set('tripView',tripView);
      if (tripView==='terminal-expenses' && !tripLayoutEndpoint) params.set('tripExpensesAllColumns','1');
      if (tripView==='etrn' && !tripLayoutEndpoint) {
        params.set('tripEtrnAllColumns','1');
        params.set('tripEtrnEzzColumn','1');
      }
      if (tripView==='counterparty-settlements' && !tripLayoutEndpoint) params.set('tripInvoiceColumns','6');
    }
    if (!catalog && tableSlug==='vyvoz' && ['/api/workspace/preferences','/api/vitrine/rows'].includes(path)) {
      params.set('tripServiceColumns','1');
      params.set('tripOperationColumns','1');
      params.set('tripServiceSubtotals','1');
      params.set('tripManualServiceColumns','1');
      params.set('tripObserverEdo','1');
      params.set('tripEzzColumn','1');
    }
    if (['entries','terminal-discounts'].includes(catalog) && pageFilters.has('id')) params.set('id',pageFilters.get('id'));
    if (catalog === 'entries' && pageFilters.get('columns') === '1') params.set('columns','1');
    if (path === '/api/vitrine/rows' && catalog === 'entries' && pageFilters.get('quickCatalog') === 'E') {
      params.set('table','vyvoz');
      params.set('quickCatalog','E');
    }
    if (path === '/api/workspace/preferences' && catalog === 'invoice-templates') {
      params.set('tab',document.querySelector('[data-invoice-layout]')?.dataset.invoiceLayout ?? 'base');
    }
    if (path === '/api/workspace/preferences' && catalog === 'entries' && pageFilters.get('tariffs') === '1') params.set('tariffs','1');
    if ((path === '/api/workspace/preferences' || tripLayoutEndpoint) && pageFilters.get('layoutScope') === 'system') {
      params.set('layoutScope','system');
    }
    if ((catalog === 'entries' || catalog === 'clients') && pageFilters.has('client')) params.set('client',pageFilters.get('client'));
    if (catalog === 'flight-statuses') params.set('table',pageFilters.get('table') || 'vyvoz');
    if (rowFilters) {
      if (catalog === 'entries' && pageFilters.has('partyRole')) params.set('partyRole',pageFilters.get('partyRole'));
      if (pageFilters.has('archive')) params.set('archive',pageFilters.get('archive'));
      if ((catalog || tableSlug==='vyvoz' || searchEnabled) && search) params.set('q',search);
      if (!catalog && tableSlug==='vyvoz') {
        for (const key of tripFilters) {
          const value=pageFilters.get(key);
          if (value) params.set(key,value);
        }
      }
    }
    if (ids) params.set('ids', ids.join(','));
    if (path === '/api/vitrine/rows' && document.querySelector('.vitrine-table[data-client-requisites]')) {
      params.set('clientRequisites','3');
    }
    if (path === '/api/vitrine/rows' && document.querySelector('.vitrine-table[data-terminal-requisites]')) {
      params.set('terminalRequisites','1');
    }
    if (path === '/api/vitrine/rows' && document.querySelector('.vitrine-table[data-carrier-fleet-columns]')) {
      params.set('carrierFleetColumns','1');
    }
    if (column) params.set('column',column);
    if (fleetDocuments) params.set('fleetDocuments','1');
    if (tripDriver) params.set('tripDriver','1');
    if (tripClientCopy) params.set('tripClientCopy','1');
    if (Number.isInteger(tripTransportRow)) params.set('tripTransportRow',String(tripTransportRow));
    if (tripStorage) params.set('tripStorage','1');
    if (expenseVat) params.set('expenseVat','1');
    const endpoint = path + '?' + params;
    return window.DltkPaths?.path(endpoint) ?? endpoint;
  }
  function viewUrl(href, from = location.href) {
    const current=new URL(from,location.href);
    const target=new URL(href,location.href);
    for (const key of ['archive','q','layoutScope',...tripFilters]) {
      const value=current.searchParams.get(key);
      if (value) target.searchParams.set(key,value);
      else target.searchParams.delete(key);
    }
    return target;
  }
  const layoutSwitch = document.querySelector('[data-grid-layout-switch]');
  if (layoutSwitch) {
    function updateLayoutLink() {
      const target = new URL(location.href);
      for (const key of ['layoutScope','from','viewport','columnSettings']) target.searchParams.delete(key);
      if (layoutSwitch.dataset.gridLayoutSwitch === 'system') target.searchParams.set('layoutScope','system');
      layoutSwitch.href = target.href;
    }
    on(window,'vitrine:view-mounted',updateLayoutLink);
    for (const type of ['pointerdown','contextmenu','click']) on(layoutSwitch,type,updateLayoutLink);
  }
  function baseHash(cell) {
    return cell.dataset.base ?? cell.closest('tr[data-row-base]')?.dataset.rowBase;
  }
  window.VitrineGridScope = Object.freeze({tableSlug,url,currentTripView,viewUrl,baseHash});
}, ['VitrineGridScope']);
