'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const range=window.VitrineRange, rows=window.VitrineRows, grid=window.VitrineGrid;
  if (!range || !rows || !grid) return;
  const ready=()=>!grid.editing() && !grid.rangeBusy();

  function rowActions(header,modes) {
    range.selectHeader(header,false,true);
    return [
      {label:'Копировать',enabled:true,run:()=>range.copy(null,null,true)},
      ...modes,
      {label:'Удалить',enabled:Boolean(window.VitrineDirectoryActions && header.parentElement.dataset.rowToken),async run(){
        const keys=range.rowSelection();
        if (!keys.length || keys.length>100) throw new Error('Выберите до 100 сохранённых строк.');
        const records=await rows.freshRangeRows(keys);
        if (scope?.inactive) return;
        if (records.length!==keys.length || records.some(row=>!row.dataset.rowToken)) {
          throw new Error('Выбранные строки изменились. Выберите их снова.');
        }
        const delivered=records.find(row=>row.hasAttribute('data-trip-delivered'));
        if (delivered) throw new Error(grid.tripDeliveryMessage(delivered));
        window.VitrineDirectoryActions.confirmRows(records.map(row=>({
          row:Number(row.dataset.rowNumber),rowToken:row.dataset.rowToken
        })));
      }},
    ];
  }

  function pasteOptions(text,shift,contextCell) {
    const columns=range.copiedRowColumns(text);
    const selectedRows=range.rowSelection();
    const selected=contextCell && !selectedRows.length ? range.rowsForPaste(contextCell) : selectedRows;
    return {shift,columns,selected,wholeRows:Boolean(columns),contextStart:Boolean(contextCell)};
  }

  async function paste(anchor,shift) {
    let text;
    try { text=await navigator.clipboard.readText(); }
    catch {
      if (scope?.inactive) return;
      text=range.clipboardText();
      if (text===undefined) throw new Error('Не удалось прочитать буфер обмена. Для вставки нажмите Ctrl+V.');
    }
    if (scope?.inactive) return;
    if (text==='') throw new Error('В буфере обмена нет текста.');
    if (!ready()) return;
    await grid.pasteText(rows.resolveCell(anchor),text,{shift,contextStart:true});
  }

  window.VitrineRowClipboard=Object.freeze({rowActions,pasteOptions,paste});
}, ['VitrineRowClipboard']);
