'use strict';
(window.VitrineViewLifecycle?.register ?? (start => start()))(scope => {
  const on = scope?.on ?? ((target,...event) => target.addEventListener(...event));
  const fetch = scope?.request ?? window.fetch.bind(window);
  const setTimeout = scope?.delay ?? window.setTimeout.bind(window);
  const clearTimeout = scope?.clearDelay ?? window.clearTimeout.bind(window);
  const setInterval = scope?.repeat ?? window.setInterval.bind(window);
  const requestAnimationFrame = scope?.frame ?? window.requestAnimationFrame.bind(window);
  const cancelAnimationFrame = scope?.cancelFrame ?? window.cancelAnimationFrame.bind(window);
  const {tableSlug,url,currentTripView}=window.VitrineGridScope;
  const userId=document.body.dataset.workspaceUser||'anonymous';
  let serverPreferences={};try{serverPreferences=JSON.parse(document.getElementById('workspace-preferences')?.content||'{}');}catch{}
  let personalPreset=serverPreferences.colorPreset;
  let defaultPreset=serverPreferences.defaultColorPreset;
  let tripVatDisplay=serverPreferences.tripVatDisplay;
  let tripVatDisplayChanged=false;
  const activePreset=()=>personalPreset?.value||defaultPreset?.value||'base';
  let layoutDefaults=serverPreferences.layoutDefaults;
  let defaultsChanged=false;
  let layoutOverrides=serverPreferences.layoutOverrides||{};
  const editsDefaults=serverPreferences.editsLayoutDefaults===true;
  let preferenceVersion=Number(serverPreferences.version||0),saveTimer=0,inFlight=false,pendingChanges={},lastLocalSnapshot=null,bufferedRemote=null;
  let preferenceRead=0,preferenceEpoch=0;
  const csrf=document.querySelector('meta[name=csrf-token]')?.content||'';
  const copy=value=>JSON.parse(JSON.stringify(value));
  function mergeChanges(target,changes){
    for(const [key,value] of Object.entries(changes))if(key==='widths')target.widths={...(target.widths||{}),...value};else target[key]=value;
    return target;
  }
  function preferenceChanges(before,settings,savePreset=false){
    const changes={};
    for(const key of ['order','hidden','pinned','preset','lines','layoutWidth'])if(JSON.stringify(before[key])!==JSON.stringify(settings[key]))changes[key]=copy(settings[key]);
    if(savePreset)changes.preset=settings.preset;
    for(const letter of new Set([...Object.keys(before.widths||{}),...Object.keys(settings.widths||{})]))if(before.widths?.[letter]!==settings.widths?.[letter]){changes.widths||={};changes.widths[letter]=settings.widths?.[letter]??null;}
    return changes;
  }
  function persist(settings,savePreset=false){
    const changes=preferenceChanges(lastLocalSnapshot||settings,settings,savePreset);
    lastLocalSnapshot=copy(settings);mergeChanges(pendingChanges,changes);
    clearTimeout(saveTimer);saveTimer=setTimeout(()=>flushPreferences(),250);
  }
  async function postPreferences(endpoint,changes,columnOrderVersion,columnVisibilityVersion,keepalive=false){
    const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',keepalive,headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({changes,columnOrderVersion,columnVisibilityVersion})});
    const result=await response.json();
    if(!response.ok||result.error)throw new Error(result.error?.message||'Не удалось сохранить личные настройки.');
    return result;
  }
  async function writePreferences(changes,keepalive=false){
    const result=await postPreferences(url('/api/workspace/preferences'),changes,serverPreferences.columnOrderVersion,serverPreferences.columnVisibilityVersion,keepalive);
    queueRemote(result);
    receiveColorPreset(result.colorPreset,result.defaultColorPreset);
  }
  async function flushPreferences(keepalive=false){
    clearTimeout(saveTimer);saveTimer=0;
    if(inFlight||!Object.keys(pendingChanges).length)return;
    const changes=pendingChanges;pendingChanges={};inFlight=true;
    try{
      await writePreferences(changes,keepalive);
    }catch(error){
      pendingChanges=mergeChanges(mergeChanges({},changes),pendingChanges);
      window.PlanexNotifications.show({tone:'danger',message:error.message});
      return;
    }finally{inFlight=false;}
    if(Object.keys(pendingChanges).length)flushPreferences(keepalive);else applyBuffered();
  }
  function queueRemote(result){
    receiveTripVatDisplay(result.tripVatDisplay);
    if(!result.settings||Number(result.version)<preferenceVersion)return;
    preferenceEpoch++;
    if(!bufferedRemote||Number(result.version)>=Number(bufferedRemote.version))bufferedRemote=result;
    receiveLayoutDefaults(result.layoutDefaults);
    applyBuffered();
  }
  function receiveTripVatDisplay(incoming){
    if (!tripVatDisplay || !incoming || Number(incoming.version)<=Number(tripVatDisplay.version)) return;
    tripVatDisplay=incoming;
    tripVatDisplayChanged=true;
    preferenceEpoch++;
    applyBuffered();
  }
  function receiveColorPreset(personal,incomingDefault) {
    if (personal && validPreset(personal.value) && Number(personal.version)>=Number(personalPreset?.version??-1)) {
      personalPreset=personal;
      preferenceEpoch++;
    }
    if (incomingDefault && validPreset(incomingDefault.value) && Number(incomingDefault.version)>=Number(defaultPreset?.version??-1)) {
      defaultPreset=incomingDefault;
      preferenceEpoch++;
    }
    applyBuffered();
  }
  function receiveLayoutDefaults(incoming) {
    if(!incoming || Number(incoming.version)<=Number(layoutDefaults?.version??-1))return;
    preferenceEpoch++;
    layoutDefaults=incoming;
    defaultsChanged=true;
    applyBuffered();
  }
  async function refreshPreferences() {
    const read=++preferenceRead;
    while (read===preferenceRead && !scope?.inactive) {
      const epoch=preferenceEpoch;
      const response=await fetch(url('/api/workspace/preferences'),{credentials:'same-origin',cache:'no-store'});
      const result=await response.json();
      if (read!==preferenceRead || scope?.inactive) return;
      if (!response.ok || !result.settings) throw new Error(result.error?.message||'Не удалось обновить настройки отображения.');
      if (epoch!==preferenceEpoch) continue;
      // Replaying history can restore a lower version or remove a saved preset entirely.
      bufferedRemote={...result,fromStorage:true};
      applyBuffered();
      return;
    }
  }
  function hasOpenEditor() {
    return document.querySelector('.vitrine-editor:not(dialog):not([hidden]), dialog.vitrine-editor[open], .vitrine-time-inline:not([hidden])')!==null;
  }
  function applyBuffered(){
    if(!bufferedRemote && !defaultsChanged && !tripVatDisplayChanged && activePreset()===state.preset)return;
    if(inFlight||Object.keys(pendingChanges).length||document.querySelector('.vitrine-display-dialog[open], [data-column-hide-dialog][open], [data-ezz-dialog][open]')||hasOpenEditor()||
        (bufferedRemote?.fromStorage && document.querySelector('dialog[open]'))||
        document.body.matches('.is-column-resizing,.display-column-dragging'))return;
    const incoming=bufferedRemote;bufferedRemote=null;
    if (incoming?.fromStorage) {
      personalPreset=incoming.colorPreset;
      defaultPreset=incoming.defaultColorPreset;
      layoutDefaults=incoming.layoutDefaults;
      defaultsChanged=true;
      tripVatDisplay=incoming.tripVatDisplay;
      tripVatDisplayChanged=true;
    }
    if(incoming && (incoming.fromStorage || Number(incoming.version)>=preferenceVersion)){
      preferenceVersion=Number(incoming.version);
      layoutOverrides=incoming.layoutOverrides||{};
    }
    const next=resolveLayout(activePreset());
    if(currentTripView==='ezz' && state.hidden.some(letter=>!next.hidden.includes(letter))){
      location.reload();
      return;
    }
    const groupingChanged=state.groupTripsByDate!==next.groupTripsByDate;
    if(JSON.stringify(state)!==JSON.stringify(next)||defaultsChanged){
      state=next;applyWidths(state.widths);applyLines();applyLayoutWidth();applyColumns();paintAll();
    }
    if(tripVatDisplayChanged)applyTripVatDisplay();
    defaultsChanged=false;
    lastLocalSnapshot=copy(state);
    if (incoming?.fromStorage) window.dispatchEvent(new CustomEvent('vitrine:preferences-replayed',{detail:incoming}));
    if(groupingChanged && document.getElementById('vitrine-trip-date-groups')){
      window.VitrineRows?.refreshManifest().catch(error=>{
        window.PlanexNotifications.show({tone:'danger',message:error.message||'Не удалось обновить список строк.'});
      });
    }
  }
  const matrix = document.querySelector('.vitrine-tariff-matrix, [data-tariff-empty-grid]');
  const table = document.querySelector('.vitrine-table[data-original-columns]') ?? matrix;
  let catalog = {};
  try { catalog = JSON.parse(document.getElementById('vitrine-status-data')?.content || '{}'); } catch {}
  const palette = catalog.palette || [];
  const base = palette.map(item => item.fill.toUpperCase());
  const presets = window.VitrineTheme.palettePresets(base);
  const palettePreset = () => table ? state.preset : activePreset();
  function paintGroup(node,name) {
    const fill=palette.find(item=>item.name===name)?.fill;
    if (fill) paint(node,fill);
  }
  if (!table) {
    window.VitrineDisplay = Object.freeze({paint:(node,fill)=>{node.dataset.displayColor=fill;node.style.setProperty('--vitrine-swatch-fill',fill);},
      paintGroup,paintCell:()=>{}});
    return;
  }
  on(window,'workspace:event',event=>{
    const item=event.detail,data=item?.data;
    if(item?.event==='grid.layout.changed' && data?.layoutDefaultsKey===serverPreferences.layoutDefaultsKey){
      receiveLayoutDefaults(data.layoutDefaults);return;
    }
    if(item?.event==='grid.color_default.changed'){
      receiveColorPreset(null,data?.defaultColorPreset);return;
    }
    if(item?.event!=='preferences.changed'||!data||(data.userId&&String(data.userId)!==userId))return;
    receiveColorPreset(data.colorPreset,data.defaultColorPreset);
    receiveTripVatDisplay(data.tripVatDisplay);
    if(data.tableSlug===tableSlug && data.layoutDefaultsKey===serverPreferences.layoutDefaultsKey)queueRemote(data);
  });
  scope?.beforeLeave(async () => {
    await flushPreferences();
    return !inFlight && Object.keys(pendingChanges).length===0;
  });
  on(window,'pagehide',()=>flushPreferences(true));
  on(document,'visibilitychange',()=>{if(document.hidden)flushPreferences(true);else applyBuffered();});
  on(window,'vitrine-editor-closed',applyBuffered);
  setInterval(applyBuffered,500);
  const region = table.closest('.vitrine-grid-region');
  const defaultWidth = region.dataset.gridDefaultWidth;
  const headersByColumn = new Map([...table.querySelectorAll('thead th[data-column]')].map(header=>[header.dataset.column,header]));
  const initialColumns = table.hasAttribute('data-original-columns');
  const originalOrder = initialColumns ? table.dataset.originalColumns.split(',').filter(letter=>headersByColumn.has(letter)) : [...headersByColumn.keys()];
  const fixedColumns = originalOrder.filter(letter=>headersByColumn.get(letter).hasAttribute('data-column-settings-fixed'));
  const configurableOrder = originalOrder.filter(letter=>!fixedColumns.includes(letter));
  function displayLetterForHeader(header) {
    const displayed=header.dataset.displayLetter ?? (currentTripView==='ezz' || ['international','international-requests'].includes(tableSlug)
      ? header.querySelector('.vitrine-column-letter')?.textContent.trim() : '');
    return displayed || header.dataset.column;
  }
  const columns = configurableOrder.map(letter=>{
    const header=headersByColumn.get(letter);
    return {letter,displayLetter:displayLetterForHeader(header),
      label:header.dataset.columnSettingsLabel??header.querySelector('.vitrine-column-label').textContent};
  });
  const freezeColumns = table.hasAttribute('data-freeze-columns');
  const layout = window.VitrineGridLayout;
  const initialWidths = initialColumns && layout.finishInitial(table);
  const frozen = freezeColumns ? layout.forTable(table) : null;
  if (frozen) scope?.cleanup(() => layout.release(table));
  const scrollContainer = table.parentElement;
  if (scrollContainer.hasAttribute('data-trip-copy-controls')) {
    const widthProperty='--vitrine-row-number-width';
    const labelRange=document.createRange();
    let fitFrame=0;
    function fitTripRowNumbers() {
      fitFrame=0;
      let width=0;
      for (const header of table.querySelectorAll('th.vitrine-row-number')) {
        const label=header.firstChild;
        if (label?.nodeType!==Node.TEXT_NODE || !header.getClientRects().length) continue;
        labelRange.selectNodeContents(label);
        const style=getComputedStyle(header);
        const edges=parseFloat(style.paddingInlineStart)+parseFloat(style.paddingInlineEnd)
          +parseFloat(style.borderInlineStartWidth)+parseFloat(style.borderInlineEndWidth);
        width=Math.max(width,labelRange.getBoundingClientRect().width+edges+4);
      }
      if (!width) return;
      const fitted=Math.ceil(width)+'px';
      if (scrollContainer.style.getPropertyValue(widthProperty)!==fitted) {
        scrollContainer.style.setProperty(widthProperty,fitted);
      }
    }
    function queueTripRowNumberFit() {
      if (!fitFrame) fitFrame=requestAnimationFrame(fitTripRowNumbers);
    }
    on(window,'vitrine-rows-updated',queueTripRowNumberFit);
    on(window,'resize',queueTripRowNumberFit);
    if (document.fonts) on(document.fonts,'loadingdone',queueTripRowNumberFit);
    queueTripRowNumberFit();
  }
  const red = palette.find(item=>item.name==='Красный')?.fill;
  const green = palette.find(item=>item.name==='Зелёный')?.fill;
  const yellow = palette.find(item=>item.name==='Жёлтый')?.fill;
  const blue = palette.find(item=>item.name==='Синий')?.fill;
  const internationalColumnFills = {green,yellow};
  const internationalAlertStatus = !document.body.hasAttribute('data-vitrine-catalog') && {
    international:/^жд[её]м место$/iu,
    'international-requests':/^не прошли$/iu
  }[tableSlug];
  const gray = palette.find(item=>item.name==='Серый')?.fill;
  const validPreset = value => presets.some(p=>p.id===value);
  const linePresets=[{id:'base',name:'Текущие',color:null},{id:'dark',name:'Потемнее',color:'#A0988C'},{id:'black',name:'Чёрные',color:'#000000'}];
  const widthModes = [
    {id:'full',name:'По ширине области'},
    {id:'compact',name:'Компактно, до 960 пикселей'},
  ];
  function validWidthMode(value) {
    return widthModes.some(item=>item.id===value) ? value : defaultWidth;
  }
  function applyLayoutWidth() {
    region.dataset.gridWidth=state.layoutWidth;
  }
  function validOrder(value,knownOrder=originalOrder) {
    const known = new Set(knownOrder);
    const result = Array.isArray(value) ? [...new Set(value.filter(letter => known.has(letter)))] : [];
    return result.concat(knownOrder.filter(letter => !result.includes(letter)));
  }
  function validHidden(value,knownOrder=configurableOrder) {
    const hidden = Array.isArray(value) ? [...new Set(value.filter(letter=>knownOrder.includes(letter)))] : [];
    return hidden.length === knownOrder.length ? hidden.slice(1) : hidden;
  }
  function validPinned(value) {
    return freezeColumns && Array.isArray(value) ? [...new Set(value.filter(letter=>configurableOrder.includes(letter)))] : [];
  }
  function validWidths(value,knownOrder=originalOrder) {
    const widths={};
    if(value && typeof value==='object') for(const letter of knownOrder) if(Number.isFinite(value[letter])) widths[letter]=Math.max(44,Math.min(1200,Math.round(value[letter])));
    return widths;
  }
  function resolveLayout(preset) {
    const defaults=layoutDefaults?.settings||{};
    const saved={...defaults,...layoutOverrides};
    return {order:validOrder(saved.order),hidden:validHidden(saved.hidden),pinned:validPinned(saved.pinned),
      widths:validWidths(editsDefaults ? defaults.widths : layoutOverrides.widths),
      preset,lines:linePresets.some(p=>p.id===saved.lines)?saved.lines:'base',layoutWidth:validWidthMode(saved.layoutWidth),
      groupTripsByDate:saved.groupTripsByDate!==false};
  }
  let state=resolveLayout(activePreset());
  lastLocalSnapshot=copy(state);
  function color(fill) {
    const index = base.indexOf(String(fill).toUpperCase());
    const preset = presets.find(p => p.id === palettePreset()) ?? presets[0];
    return index < 0 ? '' : preset.colors[index];
  }
  function ink(fill) {
    return window.VitrineTheme.paletteInk(palettePreset(),fill);
  }
  function tripVatText(cell) {
    if (!cell.hasAttribute('data-trip-vat-amount')) return null;
    const gross=cell.querySelector('[data-trip-vat-gross]').textContent;
    const net=cell.querySelector('[data-trip-vat-net]').dataset.tripVatNet;
    if (cell.hasAttribute('data-expense-vat-needs-review')) return gross ? `${gross} · уточните НДС` : '';
    if (!net || !tripVatDisplay) return gross;
    const mode=tripVatDisplay.settings[cell.dataset.column==='X' ? 'income' : 'expense'];
    return mode==='net' ? `${net} без НДС` : `${gross} с НДС`;
  }
  function describeTripVat(cell) {
    const text=tripVatText(cell);
    if (text===null) return;
    if (text) {
      cell.title=text;
      cell.setAttribute('aria-label',`${cell.dataset.label} ${text}`);
    } else {
      cell.removeAttribute('title');
      cell.removeAttribute('aria-label');
    }
  }
  function applyTripVatDisplay() {
    tripVatDisplayChanged=false;
    if (!tripVatDisplay) return;
    table.dataset.tripVatIncome=tripVatDisplay.settings.income;
    table.dataset.tripVatExpense=tripVatDisplay.settings.expense;
    table.querySelectorAll('td[data-trip-vat-amount]').forEach(describeTripVat);
  }
  function paintCell(cell) {
    describeTripVat(cell);
    if (internationalAlertStatus && cell.dataset.column==='A') {
      cell.toggleAttribute('data-international-alert-status',internationalAlertStatus.test(cell.textContent.trim()));
    }
    const globalRuleLabel = document.body.dataset.marginGlobalLabel;
    if (globalRuleLabel && cell.dataset.column==='D') {
      cell.toggleAttribute('data-global-margin-rule',cell.textContent===globalRuleLabel);
    }
    const style = cell.style;
    const namedFill = style.getPropertyValue('--catalog-fill').trim() || style.getPropertyValue('--order-status-fill').trim() ||
      style.getPropertyValue('--multiple-consignees-fill').trim() || internationalColumnFills[cell.dataset.internationalFill];
    const shown = color(namedFill);
    if (cell.dataset.kind==='slot') cell.toggleAttribute('data-slot-request',!shown && cell.textContent==='Слот?');
    if (shown) {
      style.setProperty('--preset-cell-fill',shown);
      style.setProperty('--preset-cell-text',ink(shown));
    } else {
      style.removeProperty('--preset-cell-fill');
      style.removeProperty('--preset-cell-text');
    }
    const status = cell.classList.contains('has-status-color')
      ? color(cell.dataset.statusColor || style.getPropertyValue('--status-fill').trim()) : '';
    style.setProperty('--status-display-fill',status);
    style.setProperty('--status-display-text',status ? ink(status) : '');
  }
  function paint(node,fill) {
    const shown = color(fill);
    node.dataset.displayColor = fill;
    node.style.setProperty('--vitrine-swatch-fill',shown);
    node.style.setProperty('--vitrine-swatch-ink',shown ? ink(shown) : '');
  }
  function paintAll() {
    window.VitrineTheme.apply(state.preset);
    if (red) {
      const shown=color(red);
      document.body.style.setProperty('--vitrine-preset-red',shown);
      document.body.style.setProperty('--vitrine-preset-red-ink',ink(shown));
    }
    if (green) {
      const shown=color(green);
      table.style.setProperty('--vitrine-preset-green',shown);
      table.style.setProperty('--vitrine-preset-green-ink',ink(shown));
      document.body.style.setProperty('--vitrine-preset-green',shown);
      document.body.style.setProperty('--vitrine-preset-green-ink',ink(shown));
    }
    if (yellow) {
      const shown=color(yellow);
      document.body.style.setProperty('--vitrine-preset-yellow',shown);
      document.body.style.setProperty('--vitrine-preset-yellow-ink',ink(shown));
    }
    const etrnDialog = document.getElementById('trip-etrn-dialog');
    if (blue && etrnDialog) {
      const shown=color(blue);
      etrnDialog.style.setProperty('--vitrine-preset-blue',shown);
      etrnDialog.style.setProperty('--vitrine-preset-blue-ink',ink(shown));
    }
    if (gray) table.style.setProperty('--vitrine-preset-gray',color(gray));
    const paletteScope=table.closest('[data-carrier-registers]')??table;
    paletteScope.querySelectorAll('td.has-status-color,td[data-international-fill],td[style*="--catalog-fill"],td[style*="--order-status-fill"],td[style*="--multiple-consignees-fill"]').forEach(paintCell);
    if (internationalAlertStatus) paletteScope.querySelectorAll('td[data-column="A"]:not(.has-status-color)').forEach(paintCell);
    document.querySelectorAll('[data-display-color]').forEach(node => paint(node,node.dataset.displayColor));
  }
  function applyOrder(order) {
    if (Array.from(table.querySelectorAll('thead th[data-column]')).map(node=>node.dataset.column).join(',') === order.join(',')) return;
    const containers = [table.querySelector('colgroup'),table.querySelector('thead tr'),...table.querySelectorAll('[data-vitrine-row]')];
    for (const container of containers) {
      const nodes = new Map(Array.from(container.children).filter(node => node.dataset.column).map(node => [node.dataset.column,node]));
      const fragment = document.createDocumentFragment();
      for (const letter of order) if (nodes.has(letter)) fragment.append(nodes.get(letter));
      container.insertBefore(fragment,container.querySelector(':scope > .vitrine-draft-note'));
    }
  }
  function displayOrder() {
    return [...state.pinned,...state.order.filter(letter=>!state.pinned.includes(letter) && !fixedColumns.includes(letter)),...fixedColumns];
  }
  function applyColumns(alreadyRendered = false) {
    if (matrix) return;
    const hiddenColumns = new Set(state.hidden);
    if (!alreadyRendered) {
      applyOrder(displayOrder());
      table.querySelectorAll('[data-column]').forEach(node=>{
        const hidden=hiddenColumns.has(node.dataset.column);
        if (node.hidden!==hidden) node.hidden=hidden;
      });
      if (freezeColumns) {
        for (const [letter,header] of headersByColumn) {
          header.querySelector('[data-column-pin]')?.setAttribute('aria-pressed',String(state.pinned.includes(letter)));
        }
      }
    }
    frozen?.setHeaders(state.pinned.filter(letter=>!hiddenColumns.has(letter)).map(letter=>headersByColumn.get(letter)));
    window.dispatchEvent(new CustomEvent('vitrine-columns-updated'));
  }
  let columnWidths={};
  function applyCellWidth(node) {
    layout.setWidth(node,columnWidths[node.dataset.column]);
  }
  function applyWidths(widths, alreadyRendered = false) {
    if (matrix) return;
    const defaults=editsDefaults ? {} : validWidths(layoutDefaults?.settings?.widths);
    columnWidths={...defaults,...widths};
    if (!alreadyRendered) table.querySelectorAll('[data-column]').forEach(applyCellWidth);
  }
  function lineColor(preset, colorPreset) {
    if (colorPreset!=='night') return preset.color;
    return {base:'#434954',dark:'#5B6472',black:'#778294'}[preset.id];
  }
  function applyLines() {
    table.dataset.linePreset=state.lines;
    const preset=linePresets.find(item=>item.id===state.lines);
    const scroll=table.parentElement;
    const color=lineColor(preset,state.preset);
    if(color)scroll.style.setProperty('--vitrine-grid-line',color);
    else scroll.style.removeProperty('--vitrine-grid-line');
  }
  function commitWidth(letter,width) {
    const next={...state,widths:{...state.widths}};
    if(width===null)delete next.widths[letter];else next.widths[letter]=width;
    state=next;applyWidths(state.widths);persist(state);
  }
  function canMoveColumns() {
    if (hasOpenEditor()) {
      window.PlanexNotifications.show({tone:'warning',message:'Сначала сохраните правку ячейки или нажмите «Отмена».'});
      return false;
    }
    return true;
  }
  let columnAnimations=[];
  function animateColumnChange(letters,apply,button,preview) {
    columnAnimations.forEach(cell=>cell.classList.remove('vitrine-column-moving'));
    columnAnimations=[];
    const previousPositions = new Map();
    if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
      const bounds=scrollContainer.getBoundingClientRect();
      const selector=letters.map(letter=>':is(th,td)[data-column="'+letter+'"]:not([hidden])').join(',');
      const cells=preview ? letters.flatMap(letter=>preview.visibleCells.get(letter)??[]) : table.querySelectorAll(selector);
      for (const cell of cells) {
        const rect=cell.getBoundingClientRect();
        const left=cell.dataset.column===preview?.letter ? preview.left : rect.left;
        if (rect.bottom>bounds.top && rect.top<bounds.bottom && left+rect.width>bounds.left && left<bounds.right) {
          previousPositions.set(cell,left);
        }
      }
    }
    preview?.clear();
    apply();
    applyColumns();
    button.focus({preventScroll:true});
    for (const [cell,left] of previousPositions) {
      const shift=left-cell.getBoundingClientRect().left;
      if (Math.abs(shift)>1) {
        cell.style.setProperty('--vitrine-column-shift',shift+'px');
        cell.classList.add('vitrine-column-moving');
        columnAnimations.push(cell);
      }
    }
    persist(state);
  }
  table.addEventListener('animationend',event=>{
    if (event.animationName==='vitrine-column-move') event.target.classList.remove('vitrine-column-moving');
  });
  function togglePin(letter,button) {
    if (!canMoveColumns()) return;
    animateColumnChange([letter],()=>{
      state.pinned=state.pinned.includes(letter) ? state.pinned.filter(item=>item!==letter) : [...state.pinned,letter];
    },button);
  }
  table.addEventListener('click',event=>{
    const button=event.target.closest('[data-column-pin]');
    if (!button) return;
    togglePin(button.closest('th').dataset.column,button);
  });
  function moveColumn(button,target,side,preview) {
    const letter=button.closest('th').dataset.column;
    const pinned=state.pinned.includes(letter);
    if (target===letter || fixedColumns.includes(target) || state.pinned.includes(target)!==pinned) return;
    const key=pinned ? 'pinned' : 'order';
    const order=state[key].filter(item=>item!==letter);
    order.splice(order.indexOf(target)+(side==='after' ? 1 : 0),0,letter);
    if (order.every((item,index)=>item===state[key][index])) return;
    const displayed=displayOrder();
    const indexes=[displayed.indexOf(letter),displayed.indexOf(target)];
    const affected=displayed.slice(Math.min(...indexes),Math.max(...indexes)+1);
    animateColumnChange(affected,()=>{state[key]=order;},button,preview);
    return true;
  }
  if (freezeColumns) {
    const hideDialog=document.querySelector('[data-column-hide-dialog]');
    let hideButton=null;
    table.addEventListener('click',event=>{
      const button=event.target.closest('[data-column-hide]');
      if (!button || !canMoveColumns()) return;
      if (state.hidden.length>=configurableOrder.length-1) {
        window.PlanexNotifications.show({tone:'warning',message:'Оставьте хотя бы один столбец видимым.'});
        return;
      }
      const header=button.closest('th');
      hideButton=button;
      hideDialog.querySelector('[data-column-hide-label]').textContent=
        displayLetterForHeader(header)+' «'+header.querySelector('.vitrine-column-label').textContent+'»';
      hideDialog.showModal();
    });
    hideDialog.addEventListener('close',()=>{
      if (hideButton && hideDialog.returnValue==='hide') {
        const letter=hideButton.closest('th').dataset.column;
        const visible=displayOrder().filter(item=>!state.hidden.includes(item));
        const index=visible.indexOf(letter);
        const neighbor=visible[index+1] ?? visible[index-1];
        state.hidden=[...state.hidden,letter];
        applyColumns();
        persist(state);
        headersByColumn.get(neighbor)?.querySelector('[data-column-hide]')?.focus({preventScroll:true});
      } else {
        hideButton?.focus({preventScroll:true});
      }
      hideButton=null;
      hideDialog.returnValue='';
      applyBuffered();
    });
    let drag=null,frame=0;
    const rowNumberHeader=table.tHead.querySelector('.vitrine-row-number');
    const px=(value)=>value+'px';
    const previewProperty=(node,name,value)=>node.style.setProperty('--vitrine-column-drag-'+name,value);
    const columnGroup=pinned=>displayOrder().filter(letter=>!fixedColumns.includes(letter) && state.pinned.includes(letter)===pinned && !state.hidden.includes(letter));
    function queueColumnPreview() {
      if (drag?.preview && !frame) frame=requestAnimationFrame(paintColumnPreview);
    }
    function beginColumnPreview(gesture) {
      for (const cell of columnAnimations) cell.classList.remove('vitrine-column-moving');
      columnAnimations=[];
      const {header,startX,pinned}=gesture;
      const edge=scrollContainer.getBoundingClientRect().left;
      // These positions never include preview transforms, so moving a neighbor cannot change its own drop threshold.
      const headers=displayOrder().filter(letter=>!state.hidden.includes(letter)).map(letter=>{
        const node=headersByColumn.get(letter);
        const rect=node.getBoundingClientRect();
        return {letter,left:rect.left-edge,right:rect.right-edge,frozen:node.hasAttribute('data-frozen-column')};
      });
      const movable=columnGroup(pinned);
      const group=headers.filter(item=>movable.includes(item.letter));
      const origin=group.findIndex(item=>item.letter===header.dataset.column);
      const source=group[origin];
      if (!source || group.length<2) return null;
      const layer=document.createElement('div'), gap=document.createElement('div'), copy=document.createElement('div');
      layer.className='vitrine-column-drag-preview';
      gap.className='vitrine-column-drag-gap';
      copy.className='vitrine-column-drag-copy';
      layer.setAttribute('aria-hidden','true');
      layer.inert=true;
      layer.append(gap,copy);
      previewProperty(layer,'size',px(source.right-source.left));
      document.body.append(layer);
      table.dataset.columnDragging='';
      document.body.classList.add('display-column-dragging');
      return {layer,gap,copy,group,origin,width:source.right-source.left,grab:startX-edge-source.left,
        startScroll:scrollContainer.scrollLeft,visibleCells:new Map(),affected:new Set(),
        frozenEnd:headers.findLast(item=>item.frozen)?.right??(rowNumberHeader.getBoundingClientRect().right-edge),
        destination:origin,visibleTop:null};
    }
    function copyColumnCell(cell,top,height) {
      const sample=document.createElement('div');
      const style=getComputedStyle(cell);
      previewProperty(sample,'top',px(top));
      previewProperty(sample,'height',px(height));
      previewProperty(sample,'background',style.background);
      previewProperty(sample,'color',style.color);
      previewProperty(sample,'font',style.font);
      previewProperty(sample,'align',style.textAlign);
      previewProperty(sample,'padding',style.paddingInline);
      if (cell.tagName==='TH') {
        sample.className='vitrine-column-drag-heading';
        for (const part of cell.querySelectorAll('.vitrine-column-letter,.vitrine-column-label')) {
          const text=document.createElement('span');
          text.className=part.className;
          text.textContent=part.textContent;
          sample.append(text);
        }
      } else {
        const text=document.createElement('span');
        if (cell.dataset.kind!=='password' && !cell.hasAttribute('data-no-copy')) {
          const carrier = cell.querySelector('[data-trip-carrier-placeholder]');
          text.textContent = carrier && cell.closest('[data-trip-row-manual-grey]')
            ? carrier.dataset.tripCarrierPlaceholder : (tripVatText(cell) ?? cell.innerText.trim());
        }
        sample.append(text);
      }
      return sample;
    }
    function updateColumnPreviewCells(gesture,top,bottom) {
      const {header,preview}=gesture;
      const source=header.dataset.column;
      const visibleCells=new Map(preview.group.map(({letter})=>[letter,[headersByColumn.get(letter)]]));
      const head=header.getBoundingClientRect();
      const samples=[copyColumnCell(header,head.top-top,head.height)];
      const bodyTop=Math.max(top,head.bottom);
      for (const body of table.tBodies) {
        for (const row of body.rows) {
          const rect=row.getBoundingClientRect();
          if (rect.top>=bottom) break;
          if (rect.bottom<=bodyTop || !row.hasAttribute('data-vitrine-row')) continue;
          for (const cell of row.cells) {
            const letter=cell.dataset.column;
            visibleCells.get(letter)?.push(cell);
            if (letter===source) samples.push(copyColumnCell(cell,rect.top-top,rect.height));
          }
        }
      }
      preview.visibleCells=visibleCells;
      preview.copy.replaceChildren(...samples);
      preview.visibleTop=top;
      preview.visibleBottom=bottom;
      preview.visibleScrollTop=scrollContainer.scrollTop;
      preview.dirty=true;
    }
    function shiftColumnPreview(preview,destination,inside) {
      if (!preview.dirty && destination===preview.destination && inside===preview.inside) return;
      const affected=new Set();
      const {origin,width,group}=preview;
      if (inside) {
        const step=Math.sign(destination-origin);
        const previousStep=Math.sign(preview.destination-origin);
        const start=Math.min(origin,destination), end=Math.max(origin,destination);
        for (let index=start; index<=end; index++) {
          for (const cell of preview.visibleCells.get(group[index].letter)) {
            if (!preview.affected.has(cell) || step!==previousStep) {
              if (index===origin) cell.dataset.columnDragOrigin='';
              else cell.style.setProperty('--vitrine-column-drag-offset',px(-step*width));
            }
            affected.add(cell);
          }
        }
      }
      for (const cell of preview.affected) {
        if (affected.has(cell)) continue;
        cell.style.removeProperty('--vitrine-column-drag-offset');
        delete cell.dataset.columnDragOrigin;
      }
      Object.assign(preview,{affected,destination,inside,dirty:false});
    }
    function paintColumnPreview(time,allowScroll=true) {
      frame=0;
      const {preview,pinned,x,y}=drag;
      const {layer,gap,copy,group,origin,width}=preview;
      const rect=scrollContainer.getBoundingClientRect();
      const viewport=window.visualViewport;
      const rowEnd=rowNumberHeader.getBoundingClientRect().right;
      const left=Math.max(viewport?.offsetLeft??0,pinned ? rowEnd : rect.left+preview.frozenEnd);
      const right=Math.min(rect.left+scrollContainer.clientLeft+scrollContainer.clientWidth,(viewport?.offsetLeft??0)+(viewport?.width??innerWidth));
      const top=Math.max(rect.top+scrollContainer.clientTop,viewport?.offsetTop??0);
      const bottom=Math.min(rect.top+scrollContainer.clientTop+scrollContainer.clientHeight,(viewport?.offsetTop??0)+(viewport?.height??innerHeight));
      const insideGrid=x>=left && x<right && y>=top && y<bottom;
      const previous=scrollContainer.scrollLeft;
      if (allowScroll && insideGrid && !pinned) {
        const elapsed=Math.min(32,time-(preview.lastTime??time-16));
        const edge=Math.min(36,(right-left)/3);
        const depth=x<left+edge ? x-left-edge : Math.max(0,x-right+edge);
        if (depth) scrollContainer.scrollLeft+=depth*elapsed/22;
      }
      preview.lastTime=time;
      const scroll=scrollContainer.scrollLeft-preview.startScroll;
      const positions=group.map(item=>{
        const shift=rect.left-(item.frozen ? 0 : scroll);
        return {left:item.left+shift,right:item.right+shift};
      });
      const inside=insideGrid && (!pinned || x<Math.max(...positions.map(part=>part.right)));
      // Compare against the original column midpoints, with a small dead band for mouse jitter.
      let destination=origin;
      if (inside) {
        const crosses=(index,step)=>{
          const part=positions[index];
          const threshold=(part.left+part.right)/2;
          const jitter=Math.min(3,(part.right-part.left)/6);
          const passed=(preview.destination-index)*step>=0;
          return (x-threshold)*step>(passed ? -jitter : jitter);
        };
        while (destination<group.length-1 && crosses(destination+1,1)) destination++;
        if (destination===origin) while (destination>0 && crosses(destination-1,-1)) destination--;
      }
      if (preview.visibleTop!==top || preview.visibleBottom!==bottom || preview.visibleScrollTop!==scrollContainer.scrollTop) {
        updateColumnPreviewCells(drag,top,bottom);
      }
      shiftColumnPreview(preview,inside ? destination : origin,inside);
      const slot=positions[preview.destination];
      const gapLeft=preview.destination>origin ? slot.right-width : slot.left;
      const copyLeft=x-preview.grab;
      layer.hidden=!inside;
      if (inside) {
        previewProperty(layer,'left',px(left));
        previewProperty(layer,'top',px(top));
        previewProperty(layer,'width',px(right-left));
        previewProperty(layer,'height',px(bottom-top));
        previewProperty(gap,'x',px(gapLeft-left));
        previewProperty(copy,'x',px(copyLeft-left));
      }
      preview.copyLeft=copyLeft;
      if (previous!==scrollContainer.scrollLeft) queueColumnPreview();
    }
    function finishDrag(apply,refresh=true) {
      if (!drag) return;
      if (frame) cancelAnimationFrame(frame);
      frame=0;
      const {button,header,pointerId,preview}=drag;
      drag=null;
      function clear() {
        if (!preview) return;
        shiftColumnPreview(preview,preview.origin,false);
        delete table.dataset.columnDragging;
        document.body.classList.remove('display-column-dragging');
        preview.layer.remove();
      }
      if (button.hasPointerCapture(pointerId)) button.releasePointerCapture(pointerId);
      if (!apply || !preview?.inside || preview.destination===preview.origin ||
          !moveColumn(button,preview.group[preview.destination].letter,preview.destination<preview.origin ? 'before' : 'after',
            {letter:header.dataset.column,left:preview.copyLeft,visibleCells:preview.visibleCells,clear})) clear();
      if (refresh) applyBuffered();
    }
    scope?.cleanup(()=>finishDrag(false,false));
    on(window,'blur',()=>finishDrag(false));
    on(window,'resize',()=>finishDrag(false));
    on(window,'pagehide',()=>finishDrag(false));
    on(window,'keydown',event=>{
      if (event.key!=='Escape' || !drag) return;
      event.preventDefault();
      event.stopPropagation();
      finishDrag(false);
    },{capture:true});
    on(scrollContainer,'scroll',queueColumnPreview,{passive:true});
    on(window,'vitrine-rows-updated',()=>{
      if (!drag?.preview) return;
      drag.preview.visibleTop=null;
      queueColumnPreview();
    });
    table.addEventListener('pointerdown',event=>{
      const button=event.target.closest('[data-column-drag]');
      if (!button || event.button!==0 || !event.isPrimary || drag) return;
      event.preventDefault();
      if (!canMoveColumns()) return;
      const header=button.closest('th');
      button.focus({preventScroll:true});
      button.setPointerCapture(event.pointerId);
      drag={button,header,pointerId:event.pointerId,pinned:state.pinned.includes(header.dataset.column),
        startX:event.clientX,x:event.clientX,y:event.clientY,preview:null};
    });
    table.addEventListener('pointermove',event=>{
      if (event.pointerId!==drag?.pointerId) return;
      drag.x=event.clientX;drag.y=event.clientY;
      if (!drag.preview) {
        if (Math.abs(drag.x-drag.startX)<4) return;
        drag.preview=beginColumnPreview(drag);
        if (!drag.preview) finishDrag(false);
      }
      queueColumnPreview();
    });
    table.addEventListener('pointerup',event=>{
      if (event.pointerId!==drag?.pointerId) return;
      if (drag.preview) {
        if (frame) cancelAnimationFrame(frame);
        drag.x=event.clientX;drag.y=event.clientY;
        paintColumnPreview(performance.now(),false);
      }
      finishDrag(true);
    });
    for (const type of ['pointercancel','lostpointercapture']) table.addEventListener(type,event=>{
      if (event.pointerId===drag?.pointerId) finishDrag(false);
    });
    table.addEventListener('keydown',event=>{
      const button=event.target.closest('[data-column-drag]');
      if (!button) return;
      if (!['ArrowLeft','ArrowRight'].includes(event.key)) return;
      event.preventDefault();
      if (drag || !canMoveColumns()) return;
      const letter=button.closest('th').dataset.column, pinned=state.pinned.includes(letter);
      const group=columnGroup(pinned);
      const step=event.key==='ArrowLeft' ? -1 : 1;
      const target=group[group.indexOf(letter)+step];
      if (target) moveColumn(button,target,step<0 ? 'before' : 'after');
    });
  }
  for (const header of table.querySelectorAll('thead th[data-column]')) {
    const letter=header.dataset.column;
    window.VitrineColumnResize.attach(header,{
      label:displayLetterForHeader(header),
      read:()=>header.getBoundingClientRect().width,
      tabIndex:document.body.dataset.vitrineCatalog || tableSlug==='carrier-registers' || table.hasAttribute('data-column-resize-keyboard') ? 0 : -1,
      canDrag:()=> {
        if (!hasOpenEditor()) return true;
        window.PlanexNotifications.show({tone:'warning',message:'Сначала сохраните правку ячейки или нажмите «Отмена».'});
        return false;
      },
      preview:width=>{
        if (width===null) applyWidths(state.widths);
        else {
          columnWidths[letter]=width;
          table.querySelectorAll('[data-column="'+letter+'"]').forEach(applyCellWidth);
        }
      },
      commit:width=>commitWidth(letter,width)
    });
  }
  function prepareRows(rows) {
    const order=displayOrder();
    for(const row of rows){
      const nodes=new Map(Array.from(row.querySelectorAll('td[data-column]')).map(node=>[node.dataset.column,node]));
      const fragment=document.createDocumentFragment();
      for(const letter of order){const cell=nodes.get(letter);if(!cell)continue;cell.hidden=state.hidden.includes(letter);applyCellWidth(cell);paintCell(cell);fragment.append(cell);}
      frozen?.mark(nodes.values());
      row.append(fragment);
    }
  }
  window.VitrineDisplay = Object.freeze({color,paint,paintGroup,paintCell,prepareRows,refreshPreferences,tripVatText,
    layoutDefaultsKey:serverPreferences.layoutDefaultsKey});
  const billingGrid = region.hasAttribute('data-trip-billing');
  applyWidths(state.widths,initialWidths && !billingGrid);applyLines();applyLayoutWidth();applyColumns(initialColumns && !billingGrid);paintAll();applyTripVatDisplay();
  let dialog,body,foot,title,opener,draft,mode,dragged,columnContext;
  scope?.cleanup(() => dialog?.remove());
  let savingDialog=false;
  const el = (tag,cls,text) => { const node=document.createElement(tag); if(cls) node.className=cls; if(text!==undefined) node.textContent=text; return node; };
  function button(text,action,primary=false) { const node=el('button','btn '+(primary?'btn-primary':'btn-secondary'),text); node.type='button'; node.addEventListener('click',action); return node; }
  function close() {
    if(savingDialog)return;
    dialog.close();
    dialog.removeAttribute('aria-busy');
    columnContext=null;
    const focusTarget=['additional','trip-vat'].includes(mode) ? opener.closest('details')?.querySelector('summary') : opener;
    focusTarget?.focus({preventScroll:true});
  }
  function createDialog() {
    if (dialog) return;
    dialog=el('dialog','vitrine-status-dialog vitrine-display-dialog'); dialog.setAttribute('aria-labelledby','display-dialog-title');
    const head=el('header','modal-head'); title=el('h2','modal-title'); title.id='display-dialog-title';
    const x=el('button','modal-close','×'); x.type='button'; x.setAttribute('aria-label','Закрыть'); x.addEventListener('click',close);
    head.append(title,x); body=el('div','modal-body vitrine-status-body'); foot=el('footer','modal-foot'); dialog.append(head,body,foot); document.body.append(dialog);
    dialog.addEventListener('cancel',event=>{event.preventDefault();close();});
  }
  function renderOrder(focusLetter=null,focusDirection=null) {
    const editWidths=opener.hasAttribute('data-display-column-widths');
    const description='Порядок меняйте ручкой или кнопками ↑ и ↓. Снимите галочку, чтобы скрыть столбец.';
    const widthHint=editWidths ? ' Ширина указывается в пикселях. Пустое поле берёт ширину по умолчанию.' : '';
    body.replaceChildren(el('p','display-description',description+widthHint));
    const list=el('div','display-order-list'); list.setAttribute('role','list');
    let search=null;
    let noMatches=null;
    const normalizeSearch=value=>value.trim().toLocaleLowerCase('ru').replaceAll('ё','е');
    const matches=label=>!search || normalizeSearch(label).includes(normalizeSearch(search.value));
    const filter=()=>{
      let visible=0;
      for (const row of list.children) {
        row.hidden=!matches(row.querySelector('.display-column-name').textContent);
        if (!row.hidden) visible++;
      }
      if (noMatches) noMatches.hidden=visible!==0;
    };
    if ((opener.dataset.displayTripSettings??currentTripView)==='ezz') {
      search=el('input','field-input');
      search.type='search';
      search.autofocus=true;
      search.placeholder='Поиск по названию столбцов';
      search.setAttribute('aria-label',search.placeholder);
      search.value=columnContext.search??'';
      noMatches=el('p','display-description','Столбцы не найдены');
      noMatches.setAttribute('role','status');
      search.addEventListener('input',()=>{
        columnContext.search=search.value;
        filter();
      });
      body.append(search);
    }
    function move(from,to,focusDirection) {
      if (to<0 || to>=draft.order.length || from===to) return;
      const letter=draft.order.splice(from,1)[0]; draft.order.splice(to,0,letter); renderOrder(letter,focusDirection);
    }
    draft.order.forEach((letter,index)=>{
      const column=columnContext.columns.find(item=>item.letter===letter);
      const displayLetter=column.displayLetter??letter;
      const row=el('div','display-order-row'); row.dataset.letter=letter; row.setAttribute('role','listitem');
      const handle=el('span','display-drag-handle','⠿'); handle.setAttribute('aria-hidden','true');
      handle.addEventListener('pointerdown',event=>{
        if(event.button!==0)return;event.preventDefault();dragged=letter;handle.setPointerCapture(event.pointerId);row.classList.add('is-dragging');
      });
      handle.addEventListener('pointermove',event=>{
        if(dragged!==letter)return;
        list.querySelectorAll('.is-drop-target').forEach(node=>node.classList.remove('is-drop-target'));
        const target=document.elementFromPoint(event.clientX,event.clientY)?.closest('.display-order-row');
        if(target&&target!==row)target.classList.add('is-drop-target');
        const bounds=body.getBoundingClientRect();if(event.clientY>bounds.bottom-30)body.scrollTop+=20;else if(event.clientY<bounds.top+30)body.scrollTop-=20;
      });
      handle.addEventListener('pointerup',event=>{
        if(dragged!==letter)return;
        const target=document.elementFromPoint(event.clientX,event.clientY)?.closest('.display-order-row');
        const from=draft.order.indexOf(letter),to=target?draft.order.indexOf(target.dataset.letter):-1;
        dragged=null;list.querySelectorAll('.is-dragging,.is-drop-target').forEach(node=>node.classList.remove('is-dragging','is-drop-target'));
        if(from>=0&&to>=0)move(from,to);
      });
      handle.addEventListener('pointercancel',()=>{dragged=null;list.querySelectorAll('.is-dragging,.is-drop-target').forEach(node=>node.classList.remove('is-dragging','is-drop-target'));});
      const label=el('span','display-column-name',displayLetter+' · '+(column.label||'Без названия'));
      const visible=el('input','display-column-visible');visible.type='checkbox';visible.checked=!draft.hidden.includes(letter);visible.setAttribute('aria-label','Показывать столбец '+displayLetter);
      row.classList.toggle('is-column-hidden',!visible.checked);
      visible.addEventListener('change',()=>{draft.hidden=visible.checked?draft.hidden.filter(item=>item!==letter):[...draft.hidden,letter];row.classList.toggle('is-column-hidden',!visible.checked);});
      const up=button('↑',()=>move(index,index-1,'up')); up.dataset.direction='up'; up.disabled=index===0; up.setAttribute('aria-label','Переместить '+displayLetter+' вверх');
      const down=button('↓',()=>move(index,index+1,'down')); down.dataset.direction='down'; down.disabled=index===draft.order.length-1; down.setAttribute('aria-label','Переместить '+displayLetter+' вниз');
      row.append(handle,visible,label);
      if (editWidths) {
        const wrapper=el('span');
        const width=el('input','field-input');
        width.type='text';
        width.inputMode='numeric';
        width.size=4;
        width.maxLength=4;
        width.value=draft.widths[letter]??'';
        width.placeholder='пкс';
        width.dataset.columnWidth=letter;
        width.setAttribute('aria-label','Ширина '+displayLetter+', пиксели');
        width.addEventListener('input',()=>{
          if (width.value==='') delete draft.widths[letter];
          else draft.widths[letter]=/^[0-9]{1,4}$/.test(width.value) ? Number(width.value) : width.value;
        });
        wrapper.append(width);
        row.append(wrapper);
      }
      row.append(up,down);list.append(row);
    });
    body.append(list);
    if (noMatches) {
      body.append(noMatches);
      filter();
    }
    if(focusLetter){const row=list.querySelector('[data-letter="'+focusLetter+'"]');(row.querySelector('[data-direction="'+(focusDirection||'up')+'"]:not(:disabled)')||row.querySelector('button:not(:disabled)'))?.focus({preventScroll:true});row.scrollIntoView({block:'nearest'});}
  }
  function renderColors() {
    body.replaceChildren(el('p','display-description','Пресет меняет девять системных цветов. Ночной также затемняет весь интерфейс.'));
    const list=el('div','display-preset-list');
    for(const preset of presets){
      const card=el('label','display-preset radio-item'); const name=el('span','display-preset-title'); const radio=el('input');radio.type='radio';radio.name='display-preset';radio.value=preset.id;radio.setAttribute('aria-label',preset.name);radio.checked=draft.preset===preset.id;radio.addEventListener('change',()=>draft.preset=preset.id);const mark=el('span','radio-mark');mark.setAttribute('aria-hidden','true');name.append(radio,mark,el('span','radio-label',preset.name));
      const swatches=el('span','display-swatches');preset.colors.forEach((fill,i)=>{const swatch=el('span','display-swatch');swatch.style.setProperty('--vitrine-swatch-fill',fill);swatch.setAttribute('role','img');swatch.setAttribute('aria-label',catalog.palette[i]?.name||'');swatches.append(swatch);});
      card.append(name,swatches,el('span','display-preset-note',preset.note));list.append(card);
    }
    body.append(list);
  }
  function renderLines() {
    body.replaceChildren(el('p','display-description','Выберите контраст горизонтальных и вертикальных линий. Толщина линий и заливки ячеек сохраняются.'));
    const list=el('div','display-preset-list');
    for(const preset of linePresets){
      const nameLabel=draft.preset==='night' ? {base:'Текущие',dark:'Контрастнее',black:'Максимальный контраст'}[preset.id] : preset.name;
      const card=el('label','display-preset radio-item');const name=el('span','display-preset-title');const radio=el('input');radio.type='radio';radio.name='display-lines';radio.value=preset.id;radio.setAttribute('aria-label',nameLabel);radio.checked=draft.lines===preset.id;radio.addEventListener('change',()=>draft.lines=preset.id);const mark=el('span','radio-mark');mark.setAttribute('aria-hidden','true');name.append(radio,mark,el('span','radio-label',nameLabel));
      const sample=el('span','display-line-sample');sample.setAttribute('aria-hidden','true');const color=lineColor(preset,draft.preset);if(color)sample.style.setProperty('--preview-line',color);
      ['А','Б','В','08:00','В пути','Данные'].forEach((text,index)=>sample.append(el('span',index<3?'display-line-heading':'',text)));
      card.append(name,sample);list.append(card);
    }
    body.append(list);
  }
  function renderWidth() {
    const list=el('div','display-preset-list');
    for (const option of widthModes) {
      const card=el('label','display-preset radio-item');
      const name=el('span','display-preset-title');
      const radio=el('input');
      radio.type='radio';
      radio.name='display-width';
      radio.value=option.id;
      radio.checked=draft.layoutWidth===option.id;
      radio.addEventListener('change',()=>draft.layoutWidth=option.id);
      const mark=el('span','radio-mark');
      mark.setAttribute('aria-hidden','true');
      name.append(radio,mark,el('span','radio-label',option.name));
      card.append(name);
      list.append(card);
    }
    body.replaceChildren(list);
  }
  function renderAdditional() {
    const label=el('label','display-preset-title');
    const checkbox=el('input','ui-checkbox field-input');
    checkbox.type='checkbox';
    checkbox.autofocus=true;
    checkbox.checked=draft.groupTripsByDate;
    checkbox.addEventListener('change',()=>draft.groupTripsByDate=checkbox.checked);
    label.append(checkbox,el('span','checkbox-label','Распределить рейсы по датам'));
    body.replaceChildren(label);
  }
  function renderTripVat() {
    const options=[{value:'gross',label:'С НДС'},{value:'net',label:'Без НДС'}];
    const fields=[['income','Показывать доход'],['expense','Показывать расход']];
    const groups=fields.map(([key,title])=>{
      const select=window.VitrineSelect.create(options,draft.tripVatDisplay[key],{showLabels:true,floating:true});
      select.field.id='vitrine-trip-vat-'+key;
      select.field.autofocus=key==='income';
      select.field.addEventListener('change',()=>draft.tripVatDisplay[key]=select.resolveValue());
      const group=el('div','vitrine-display-vat-field');
      const label=el('label','field-label',title);
      label.htmlFor=select.field.id;
      group.append(label,select.element);
      return group;
    });
    body.replaceChildren(...groups);
  }
  async function saveDisplayPatch(button,changes) {
    if (!Object.keys(changes).length){close();return;}
    if(inFlight){
      window.PlanexNotifications.show({tone:'warning',message:'Настройки отображения ещё сохраняются. Повторите попытку.'});
      return;
    }
    savingDialog=inFlight=true;
    body.inert=foot.inert=true;
    dialog.setAttribute('aria-busy','true');
    let saved=false;
    try{
      await writePreferences(changes);
      saved=true;
    }catch(error){
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    }finally{
      savingDialog=inFlight=false;
      body.inert=foot.inert=false;
      dialog.removeAttribute('aria-busy');
      if(saved)close();else button.focus({preventScroll:true});
      if(Object.keys(pendingChanges).length)flushPreferences();else applyBuffered();
    }
  }
  async function saveTripColumns(saveButton) {
    const {initial,endpoint,columnOrderVersion,columnVisibilityVersion}=columnContext;
    const comparable=value=>({...value,hidden:[...value.hidden].sort()});
    const changes=preferenceChanges(comparable(initial),comparable(draft));
    if(!Object.keys(changes).length){close();return;}
    if(!endpoint && (inFlight || Object.keys(pendingChanges).length)){
      window.PlanexNotifications.show({tone:'warning',message:'Настройки отображения ещё сохраняются. Повторите попытку.'});
      return;
    }
    savingDialog=body.inert=foot.inert=true;
    if(!endpoint)inFlight=true;
    dialog.setAttribute('aria-busy','true');
    let saved=false;
    try {
      if(endpoint)await postPreferences(endpoint,changes,columnOrderVersion,columnVisibilityVersion);
      else await writePreferences(changes);
      saved=true;
    } catch(error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    } finally {
      savingDialog=body.inert=foot.inert=false;
      dialog.removeAttribute('aria-busy');
      if(!endpoint)inFlight=false;
      if(saved)close();else saveButton.focus({preventScroll:true});
      if(!endpoint)applyBuffered();
    }
  }
  function save(event) {
    if(mode==='additional'){
      saveDisplayPatch(event.currentTarget,draft.groupTripsByDate===state.groupTripsByDate ? {} : {groupTripsByDate:draft.groupTripsByDate});
      return;
    }
    if(mode==='trip-vat'){
      const changes=Object.fromEntries(Object.entries(draft.tripVatDisplay)
        .filter(([key,value])=>value!==tripVatDisplay.settings[key]));
      saveDisplayPatch(event.currentTarget,Object.keys(changes).length ? {tripVatDisplay:changes} : {});
      return;
    }
    const selectableColumns=(columnContext?.originalOrder||configurableOrder).length;
    if(!matrix && selectableColumns && draft.hidden.length>=selectableColumns){window.PlanexNotifications.show({tone:'danger',message:'Оставьте видимым хотя бы один столбец.'});return;}
    const invalidWidth=Object.entries(draft.widths).find(([,width])=>!Number.isInteger(width) || width<44 || width>1200);
    if (invalidWidth) {
      window.PlanexNotifications.show({tone:'danger',message:'Укажите ширину от 44 до 1200 пикселей.'});
      body.querySelector('[data-column-width="'+invalidWidth[0]+'"]')?.focus();
      return;
    }
    if(opener.hasAttribute('data-display-trip-settings')){saveTripColumns(event.currentTarget);return;}
    state=draft;
    applyWidths(state.widths);
    applyLines();applyLayoutWidth();
    applyColumns();
    paintAll();persist(state,mode==='colors');close();
  }
  const dialogModes={
    columns:{title:'Столбцы: порядок и видимость',render:renderOrder,resetLabel:'Исходный порядок',reset:()=>{draft.order=[...columnContext.originalOrder];}},
    lines:{title:'Линии таблицы',render:renderLines,resetLabel:'Текущие линии',reset:()=>{draft.lines='base';}},
    colors:{title:'Цветовые пресеты',render:renderColors,resetLabel:'Базовый пресет',reset:()=>{draft.preset='base';}},
    width:{title:'Ширина блока',render:renderWidth,resetLabel:'По умолчанию',reset:()=>{draft.layoutWidth=defaultWidth;}},
    additional:{title:'Дополнительные настройки',render:renderAdditional},
    'trip-vat':{title:'Автовыв. НДС',render:renderTripVat},
  };
  function renderDisplay(options) {
    foot.replaceChildren();
    const actions=el('div','modal-foot-actions display-actions');actions.append(button('Сохранить',save,true),button('Отмена',close));
    if(options.reset)foot.append(button(options.resetLabel,()=>{options.reset();options.render();}));
    if(mode==='columns')foot.append(button('Показать все',()=>{draft.hidden=[];renderOrder();}));
    if(mode==='columns')foot.append(button('Сбросить ширину',()=>{draft.widths={};renderOrder();}));
    foot.append(actions);
    options.render();
  }
  async function openDisplay(trigger) {
    if(dialog?.open)return;
    if(hasOpenEditor()){window.PlanexNotifications.show({tone:'warning',message:'Сначала сохраните правку ячейки или нажмите «Отмена».'});return;}
    document.querySelectorAll('.vitrine-folder[open]').forEach(folder=>folder.open=false);
    createDialog();opener=trigger;mode=trigger.dataset.displayOpen;draft=copy(state);
    dialog.dataset.displayMode=mode;
    if(mode==='trip-vat')draft.tripVatDisplay=copy(tripVatDisplay.settings);
    const options=dialogModes[mode];
    title.textContent=trigger.dataset.displayTitle||options.title;
    const tripView=trigger.dataset.displayTripSettings;
    const endpoint=tripView!==undefined && tripView!==currentTripView ? url('/api/workspace/preferences',{tripView}) : null;
    columnContext=mode==='columns' ? {columns,originalOrder:configurableOrder,initial:copy(draft),endpoint} : null;
    if(columnContext && fixedColumns.length) draft.order=draft.order.filter(letter=>!fixedColumns.includes(letter));
    if(!endpoint){renderDisplay(options);dialog.showModal();return;}
    const context=columnContext;
    dialog.setAttribute('aria-busy','true');
    body.replaceChildren(el('p','display-description','Загружаем настройки…'));
    foot.replaceChildren(button('Отмена',close));
    dialog.showModal();
    try {
      const response=await fetch(endpoint,{credentials:'same-origin'});
      const result=await response.json();
      if(!response.ok||result.error||!Array.isArray(result.columns)||!result.columns.length){
        throw new Error(result.error?.message||'Не удалось загрузить настройки столбцов.');
      }
      if(columnContext!==context)return;
      context.columns=result.columns;
      context.originalOrder=result.columns.map(column=>column.letter);
      context.columnOrderVersion=result.columnOrderVersion;
      context.columnVisibilityVersion=result.columnVisibilityVersion;
      const {order,hidden,widths}=result.settings;
      context.initial={
        order:validOrder(order,context.originalOrder),
        hidden:validHidden(hidden,context.originalOrder),
        widths:validWidths(result.editsLayoutDefaults ? result.layoutDefaults.settings.widths : widths,context.originalOrder),
      };
      draft=copy(context.initial);
      dialog.removeAttribute('aria-busy');
      renderDisplay(options);
      body.querySelector('input[type="search"], .display-column-visible')?.focus({preventScroll:true});
    } catch(error) {
      if(columnContext!==context)return;
      close();
      window.PlanexNotifications.show({tone:'danger',message:error.message});
    }
  }
  document.querySelectorAll('[data-display-open]').forEach(trigger=>on(trigger,'click',event=>{
    event.preventDefault();
    openDisplay(trigger);
  }));
  const tripSettingsTrigger=[...document.querySelectorAll('[data-display-trip-settings]')]
    .find(trigger=>trigger.dataset.displayTripSettings===currentTripView);
  const currentUrl=new URL(location.href);
  if (!scope?.url && tripSettingsTrigger && currentUrl.searchParams.get('columnSettings')==='1') {
    currentUrl.searchParams.delete('columnSettings');
    history.replaceState(history.state,'',currentUrl);
    openDisplay(tripSettingsTrigger);
  }
}, ['VitrineDisplay']);
