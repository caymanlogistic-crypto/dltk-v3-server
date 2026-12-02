'use strict';
(() => {
  const root = document.documentElement;
  const key = 'dltk-v3.vitrine.last-color-preset';

  function apply(preset) {
    root.dataset.colorPreset = preset === 'night' ? 'night' : 'light';
    try { localStorage.setItem(key, root.dataset.colorPreset); } catch {}
  }

  if (root.dataset.colorPreset) {
    apply(root.dataset.colorPreset);
  } else {
    try { root.dataset.colorPreset = localStorage.getItem(key) === 'night' ? 'night' : 'light'; } catch {}
  }
  window.addEventListener('pageswap', event => {
    if (!event.viewTransition || !event.activation) return;
    const next = new URL(event.activation.entry.url);
    const current = new URL(location.href);
    const login = (window.DltkPaths?.path('/login') ?? '/login');
    const vitrine = (window.DltkPaths?.path('/vitrine') ?? '/vitrine');
    if (current.pathname!==login || next.pathname!==vitrine || next.searchParams.get('from')!=='login') {
      event.viewTransition.skipTransition();
    }
  });
  window.VitrineTheme = Object.freeze({apply});
})();

(() => {
  const controllers = new WeakMap();
  const initial = new WeakMap();
  const interactive = new WeakSet();
  const cellSelector = ':is(th,td)[data-column]';
  const columnSelector = '[data-column]';
  const widthProperty = '--vitrine-cell-width';

  function setWidth(node, width) {
    if (width===undefined) node.style.removeProperty(widthProperty);
    else node.style.setProperty(widthProperty, width+'px');
  }

  function forTable(table) {
    if (controllers.has(table)) return controllers.get(table);
    const scroll = table.parentElement;
    const rowNumber = table.querySelector('thead .vitrine-row-number');
    let headers = [];
    let offsets = new Map();
    let last = null;

    function mark(cells) {
      for (const cell of cells) {
        const letter = cell.dataset.column;
        const frozen = offsets.get(letter);
        if (frozen) {
          cell.dataset.frozenColumn = String(frozen.index);
          cell.style.setProperty('--vitrine-frozen-offset', frozen.left+'px');
        } else delete cell.dataset.frozenColumn;
        cell.toggleAttribute('data-frozen-edge', letter===last);
      }
    }

    function measure() {
      const next = new Map();
      let left = rowNumber.getBoundingClientRect().width;
      const limit = scroll.clientWidth - 64;
      for (const header of headers) {
        const width = header.getBoundingClientRect().width;
        if (left + width > limit) break;
        next.set(header.dataset.column, {index:next.size+1,left});
        left += width;
      }
      if (next.size===offsets.size && [...next].every(([letter, value])=>
        offsets.get(letter)?.left===value.left && offsets.get(letter)?.index===value.index)) {
        table.dataset.frozenCount ??= '0';
        return;
      }
      offsets = next;
      last = [...next.keys()].at(-1) ?? null;
      table.dataset.frozenCount = String(next.size);
      mark(table.querySelectorAll(cellSelector));
    }

    const size = new ResizeObserver(measure);
    const controller = {
      setHeaders(next, measureNow = true) {
        if (next.length!==headers.length || next.some((header,index)=>header!==headers[index])) {
          headers = next;
          size.disconnect();
          size.observe(scroll);
          size.observe(rowNumber,{box:'border-box'});
          headers.forEach(header=>size.observe(header,{box:'border-box'}));
        }
        if (measureNow) measure();
      },
      mark,
      disconnect: () => size.disconnect(),
    };
    controllers.set(table,controller);
    return controller;
  }

  function prepareInitial(table) {
    const widths = JSON.parse(table.dataset.initialWidths || '{}');
    const pinned = new Set((table.dataset.initialPinned || '').split(',').filter(Boolean));
    let frozen = null;
    function decorate(nodes) {
      for (const node of nodes) {
        const width = widths[node.dataset.column];
        if (width!==undefined && node.style.getPropertyValue(widthProperty)!==width+'px') setWidth(node,width);
        if (frozen && node.matches(cellSelector)) frozen.mark([node]);
      }
    }
    function preparePins() {
      if (frozen || !pinned.size || !table.tHead) return;
      const headers = Array.from(table.tHead.querySelectorAll('th[data-column]')).filter(header=>pinned.has(header.dataset.column));
      if (headers.length!==pinned.size) return;
      frozen = forTable(table);
      // ResizeObserver measures the CSS layout before paint, including the responsive pin limit.
      frozen.setHeaders(headers,false);
    }
    function handle(records) {
      for (const record of records) for (const node of record.addedNodes) {
        if (!(node instanceof Element)) continue;
        if (node.matches(columnSelector)) decorate([node]);
        else decorate(node.querySelectorAll(columnSelector));
      }
      preparePins();
    }
    const parser = new MutationObserver(handle);
    parser.observe(table,{childList:true,subtree:true});
    decorate(table.querySelectorAll(columnSelector));
    preparePins();
    initial.set(table,()=>{ handle(parser.takeRecords()); parser.disconnect(); });
  }

  function finishInitial(table) {
    interactive.add(table);
    const finish = initial.get(table);
    finish?.();
    initial.delete(table);
    return Boolean(finish) || !table.dataset.initialWidths;
  }

  // The head asset is already loaded for the color preset. Apply the server's widths as the table is parsed.
  if (document.currentScript.hasAttribute('data-prepare-grid-layout')) {
    const parser = new MutationObserver(()=> {
      const table = document.querySelector('.vitrine-table[data-original-columns]');
      if (!table) return;
      parser.disconnect();
      if (!interactive.has(table)) prepareInitial(table);
    });
    parser.observe(document.documentElement,{childList:true,subtree:true});
    document.addEventListener('DOMContentLoaded',()=>parser.disconnect(),{once:true});
  }
  function release(table) {
    controllers.get(table)?.disconnect();
    controllers.delete(table);
  }

  window.VitrineGridLayout = Object.freeze({forTable,finishInitial,setWidth,release});
})();

(() => {
  const meta = document.getElementById('vitrine-trip-startup');
  if (!meta) return;
  const account = meta.dataset.account;
  const view = meta.dataset.view;
  const base = document.querySelector('meta[name="app-base-path"]')?.content ?? '';
  const key = name => JSON.stringify([name,base,account,view,false]);
  const views = ['', 'terminal-expenses', 'counterparty-settlements'];
  function local(name) {
    try { return JSON.parse(localStorage.getItem(name)); } catch { return null; }
  }
  function viewportCookie() {
    try {
      const entry = document.cookie.split('; ').find(item=>item.startsWith(meta.content+'='));
      const saved = JSON.parse(decodeURIComponent(entry?.slice(meta.content.length+1) ?? 'null'));
      if (saved?.account===Number(account) && saved.views) return saved;
    } catch {}
    return {account:Number(account),views:{}};
  }
  function remember(position, units) {
    if (!Number.isFinite(position?.top)) return false;
    const activeView = document.getElementById('vitrine-trip-startup')?.dataset.view ?? view;
    const saved = viewportCookie();
    const entries = {};
    for (const id of views) if (saved.views[id]) entries[id]=saved.views[id];
    const next = {top:position.top,left:position.left,offset:position.offset,dayOffset:position.dayOffset,units};
    if (Number.isSafeInteger(Number(position.row)) && Number(position.row)>0) next.row=String(position.row);
    if (typeof position.day==='string' && /^(?:20\d\d-\d\d-\d\d|undated|ambiguous)$/.test(position.day)) next.day=position.day;
    if (JSON.stringify(entries[activeView])===JSON.stringify(next)) return true;
    const value = encodeURIComponent(JSON.stringify({account:Number(account),views:{...entries,[activeView]:next}}));
    document.cookie = meta.content+'='+value+'; Path='+base+'/; SameSite=Strict; Max-Age=15552000'+
      (location.protocol==='https:' ? '; Secure' : '');
    return viewportCookie().views[activeView]?.top===position.top;
  }

  const url = new URL(location.href);
  const previousView = local(JSON.stringify(['vitrine.last-trip-view',base,account]));
  if ([...url.searchParams.keys()].every(name=>['table','from','viewport'].includes(name))
      && views.includes(previousView) && previousView!==view) {
    url.searchParams.set('tripView',previousView || 'main');
    location.replace(url.href);
    return;
  }
  const previousPosition = local(key('vitrine.position'));
  if (Number.isFinite(previousPosition?.top) && !viewportCookie().views[view]
      && remember(previousPosition,Math.max(1,Math.ceil(window.innerHeight/32)))) {
    // Persist an existing browser-only position before the first document using it is rendered.
    location.replace(url.href);
    return;
  }
  const windows = new WeakMap();
  const attached = new WeakSet();
  const rowHeight = 32;
  const parser = new MutationObserver(()=> {
    const table = document.querySelector('table[data-initial-window]');
    if (!table || !document.querySelector('[data-initial-bottom-spacer]')) return;
    parser.disconnect();
    if (!attached.has(table)) prepare(table);
  });
  parser.observe(document.documentElement,{childList:true,subtree:true});
  document.addEventListener('DOMContentLoaded',()=>parser.disconnect(),{once:true});

  function prepare(table) {
    const activeView = document.getElementById('vitrine-trip-startup')?.dataset.view ?? view;
    const address = local(JSON.stringify(['vitrine.selection',base,account,activeView,false]));
    const initial = JSON.parse(table.dataset.initialWindow);
    const top = table.querySelector('[data-initial-top-spacer]');
    const bottom = table.querySelector('[data-initial-bottom-spacer]');
    const scroll = table.parentElement;
    function stamp(row,units) {
      row.firstElementChild.style.setProperty('--spacer-height',units*rowHeight+'px');
      row.hidden = units===0;
    }
    stamp(top,initial.start);
    stamp(bottom,initial.length-initial.end);
    const position = ()=> {
      if (scroll.scrollTop!==initial.top) scroll.scrollTop=initial.top;
      if (scroll.scrollLeft!==initial.left) scroll.scrollLeft=initial.left;
    };
    const size = new ResizeObserver(position);
    size.observe(scroll);
    size.observe(table);
    position();
    if (typeof address?.row==='string' && typeof address.column==='string') {
      const cell = [...table.querySelectorAll('td[data-edit-cell]:not([hidden])')].find(cell=>
        cell.dataset.row===address.row && cell.dataset.column===address.column);
      if (cell) {
        cell.classList.add('is-current-cell');
        cell.setAttribute('aria-selected','true');
        cell.parentElement.classList.add('is-current-row');
      }
    }
    windows.set(table,()=>{ size.disconnect(); position(); return initial; });
  }

  function attach(table) {
    if (!table.dataset.initialWindow) return null;
    if (!windows.has(table)) prepare(table);
    attached.add(table);
    const consume = windows.get(table);
    windows.delete(table);
    return consume();
  }
  window.VitrineTripStartup = Object.freeze({remember,attach});
})();
