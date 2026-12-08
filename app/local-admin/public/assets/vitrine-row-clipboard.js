'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const range=window.VitrineRange, rows=window.VitrineRows, grid=window.VitrineGrid;
  if (!range || !rows || !grid) return;
  const ready=()=>!grid.editing() && !grid.rangeBusy();

  function rowActions(header,anchor) {
    const rowActions=window.VitrineDirectoryActions;
    const choices=[
      {label:'Копировать',enabled:true,run:()=>range.copyHeader(header)},
      {label:'Вставить',enabled:Boolean(anchor),run:()=>paste(anchor)},
    ];
    if (rowActions?.canDeleteTripRows && header.parentElement.dataset.rowToken) {
      const keys=range.deletionRows(header);
      choices.push({label:keys.length>1 ? rowActions.deleteLabel(keys.length) : 'Удалить',
        enabled:true,run:()=>rowActions.deleteRows(keys)});
    }
    return choices;
  }

  function pasteOptions(text,clipboard) {
    const columns=range.copiedRowColumns(text,clipboard);
    return columns ? {columns,wholeRows:true} : null;
  }

  async function readClipboard() {
    try {
      const items=await navigator.clipboard.read();
      const item=items.find(item=>item.types.includes('text/plain'));
      if (item) {
        const [text,html]=await Promise.all([
          item.getType('text/plain').then(blob=>blob.text()),
          item.types.includes('text/html') ? item.getType('text/html').then(blob=>blob.text()).catch(()=>'') : ''
        ]);
        return {text,html};
      }
    } catch {}
    try { return {text:await navigator.clipboard.readText()}; }
    catch {
      const text=range.clipboardText();
      if (text!==undefined) return {text,html:range.clipboardHtml(),fromGrid:true};
      throw new Error('Не удалось прочитать буфер обмена. Для вставки нажмите Ctrl+V.');
    }
  }

  async function paste(anchor) {
    const pending=range.pendingRowCopy?.();
    if (pending) await pending;
    if (scope?.inactive) return;
    const {text,html,fromGrid}=await readClipboard();
    if (scope?.inactive) return;
    if (!ready()) return;
    const target=rows.resolveCell(anchor);
    await grid.pasteText(target,text,{...grid.clipboardCellOptions?.(target,html),html,fromGrid});
  }

  window.VitrineRowClipboard=Object.freeze({rowActions,pasteOptions,paste,readClipboard});
}, ['VitrineRowClipboard']);
