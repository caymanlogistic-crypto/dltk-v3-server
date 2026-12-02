'use strict';
(() => {
  const toolbar=document.querySelector('[data-trip-paste]');
  const table=document.querySelector('.vitrine-table');
  const range=window.VitrineRange, rows=window.VitrineRows, grid=window.VitrineGrid;
  if (!table || !range || !rows || !grid) return;
  const report=error=>window.PlanexNotifications.show({tone:'danger',message:error.message});
  const ready=()=>!grid.editing() && !grid.rangeBusy();

  function rowActions(header) {
    range.selectHeader(header,false,true);
    return [
      {label:'Копировать',enabled:true,run:()=>range.copy(null,null,true)},
      {label:'Удалить',enabled:Boolean(window.VitrineDirectoryActions && header.parentElement.dataset.rowToken),async run(){
        const keys=range.rowSelection();
        if (!keys.length || keys.length>100) throw new Error('Выберите до 100 сохранённых строк.');
        const records=await rows.freshRangeRows(keys);
        if (records.length!==keys.length || records.some(row=>!row.dataset.rowToken)) {
          throw new Error('Выбранные строки изменились. Выберите их снова.');
        }
        window.VitrineDirectoryActions.confirmRows(records.map(row=>({
          row:Number(row.dataset.rowNumber),rowToken:row.dataset.rowToken
        })));
      }},
    ];
  }

  function pasteOptions(text,shift) {
    const columns=range.copiedRowColumns(text);
    const selected=range.rowSelection();
    return {shift,columns,selected,wholeRows:Boolean(columns)};
  }

  async function pasteFromToolbar(anchor,shift) {
    let text;
    try { text=await navigator.clipboard.readText(); }
    catch {
      text=range.clipboardText();
      if (text===undefined) throw new Error('Не удалось прочитать буфер обмена. Для вставки нажмите Ctrl+V.');
    }
    if (text==='') throw new Error('В буфере обмена нет текста.');
    let current=rows.resolveCell(anchor);
    if (!current.isConnected) current=await rows.activate(current);
    if (!current) throw new Error('Строка вставки больше недоступна.');
    const data=range.parse(text);
    const options=pasteOptions(text,shift);
    if (shift || options.columns || options.selected.length) {
      await window.VitrineRangePaste.paste(current,data,options);
    } else {
      const transfer=new DataTransfer();
      transfer.setData('text/plain',text);
      current.dispatchEvent(new ClipboardEvent('paste',{clipboardData:transfer,bubbles:true,cancelable:true}));
    }
  }

  toolbar?.addEventListener('click',()=>{
    if (!ready()) return;
    const anchor=table.querySelector('td.is-current-cell');
    if (!anchor) { report(new Error('Выберите ячейку или номер строки.'));return; }
    if (anchor.closest('[data-trip-draft]')) {
      pasteFromToolbar(anchor,false).catch(report);
      return;
    }
    window.VitrineClipboardMenu.openChoices(toolbar,[
      {label:'С замещением',enabled:true,run:()=>pasteFromToolbar(anchor,false)},
      {label:'Со сдвигом строк',enabled:true,run:()=>pasteFromToolbar(anchor,true)},
    ],'Вставить');
  });
  window.VitrineRowClipboard=Object.freeze({rowActions,pasteOptions});
})();
