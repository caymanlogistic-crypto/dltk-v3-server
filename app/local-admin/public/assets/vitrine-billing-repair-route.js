'use strict';
(window.VitrineViewLifecycle?.register ?? (start=>start()))(scope=>{
  const target=location.hash.match(/^#billing-trip-([1-9][0-9]*)-([A-Z]{1,2})$/);
  if (!target || document.body.dataset.workspaceTable!=='vyvoz') return;
  const [,row,column]=target;
  const workspace=document.querySelector('[data-vitrine-tab-workspace]');
  function openRequestedCell() {
    if (workspace?.inert || workspace?.hidden) return;
    const table=document.querySelector('.vitrine-table');
    const cell=table?.querySelector(`td[data-edit-cell][data-row="${row}"][data-column="${column}"]`);
    if (!cell || !window.VitrineGrid) return;
    window.removeEventListener('vitrine-tab-ready',openRequestedCell);
    window.removeEventListener('vitrine-rows-updated',openRequestedCell);
    for (const element of table.querySelectorAll(`[data-column="${column}"]`)) element.hidden=false;
    window.VitrineGrid.select(cell);
    window.VitrineGrid.reveal(cell);
    cell.focus({preventScroll:true});
    window.VitrineGrid.openDeliveredField(cell);
  }
  window.addEventListener('vitrine-tab-ready',openRequestedCell,{once:true});
  window.addEventListener('vitrine-rows-updated',openRequestedCell);
  scope?.cleanup(()=>{
    window.removeEventListener('vitrine-tab-ready',openRequestedCell);
    window.removeEventListener('vitrine-rows-updated',openRequestedCell);
  });
  openRequestedCell();
});
