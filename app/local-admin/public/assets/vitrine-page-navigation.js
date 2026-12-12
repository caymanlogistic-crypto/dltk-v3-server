'use strict';
(() => {
  const root = document.documentElement;
  const script = document.currentScript;
  const base = document.querySelector('meta[name="app-base-path"]')?.content ?? '';
  const terminal = document.querySelector('meta[name="vitrine-terminal-navigation"]');
  const terminalHandoff = 'dltk-vitrine-terminal-transition:' + base;
  const views = ['', 'ezz', 'etrn', 'terminal-expenses', 'counterparty-settlements'];
  const viewportViews = [...views, 'international'];
  const waiting = [];
  const pending = 'data-vitrine-document-pending';
  const gated = script.hasAttribute('data-await-tab');
  const awaitPage = gated || script.hasAttribute('data-await-page');

  function reveal() {
    if (!awaiting()) return;
    root.removeAttribute(pending);
    window.dispatchEvent(new Event('vitrine-document-revealed'));
  }

  function awaiting() {
    return root.hasAttribute(pending);
  }

  function waitFor(work) {
    if (work) waiting.push(Promise.resolve(work));
  }

  function ready() {
    if (waiting.length) void Promise.allSettled(waiting.splice(0)).then(reveal);
    else reveal();
  }

  if (awaitPage) {
    root.setAttribute(pending, '');
    window.addEventListener('error', event => {
      if (event.target?.hasAttribute?.('data-vitrine-gate-script')) reveal();
    }, true);
    if (!gated) document.addEventListener('DOMContentLoaded', ready, {once:true});
  }

  function terminalView(url) {
    if (url.origin!==location.origin || ![base+'/vitrine',base+'/vitrine/'].includes(url.pathname)) return null;
    const params = url.searchParams;
    if (params.has('quickCatalog') || params.has('tabIssue') ||
        ['catalog','id','tariffs'].some(key => params.getAll(key).length>1)) return null;
    const id = params.get('id');
    if (!/^[1-9]\d*$/.test(id ?? '')) return null;
    const tariff = params.get('tariffs');
    switch (params.get('catalog')) {
      case 'entries': return tariff===null ? {id,view:'main'} : tariff==='1' ? {id,view:'tariffs'} : null;
      case 'terminal-discounts': return tariff===null ? {id,view:'discounts'} : null;
      default: return null;
    }
  }

  function terminalPair(activation) {
    const {from,entry,navigationType} = activation ?? {};
    if (!from?.id || !from.url || !entry?.url) return null;
    if (navigationType==='traverse' && !entry.id) return null;
    const previous = terminalView(new URL(from.url));
    const next = terminalView(new URL(entry.url));
    if (!previous || !next || previous.id!==next.id || previous.view===next.view) return null;
    // On a new navigation the destination entry ID can be allocated again on commit.
    const destination = navigationType==='traverse' ? entry.id : entry.url;
    return {source:from.id,destination,navigationType,previous,next};
  }

  function isCurrentTerminal(view) {
    return terminal?.content===view.id && terminal.dataset.view===view.view && Boolean(terminal.dataset.session);
  }

  function prepareTerminalTransition(activation) {
    const pair = terminalPair(activation);
    if (!pair || !isCurrentTerminal(pair.previous) || awaiting() || !window.VitrineTabGate?.active()) return false;
    try {
      window.sessionStorage.setItem(terminalHandoff,
        JSON.stringify([pair.source,pair.destination,pair.navigationType,terminal.dataset.session,Date.now()]));
      return true;
    } catch { return false; }
  }

  let restored = false;
  if (terminal) window.addEventListener('pageshow', event => { restored = event.persisted; });
  window.addEventListener('pagereveal', event => {
    if (!event.viewTransition) return;
    const pair = terminalPair(window.navigation?.activation);
    if (!pair) return;
    // The tab gate reloads a restored document before allowing its controls or live connection to resume.
    if (!restored && isCurrentTerminal(pair.next)) {
      try {
        const saved = window.sessionStorage.getItem(terminalHandoff);
        window.sessionStorage.removeItem(terminalHandoff);
        const [from,to,type,session,time] = JSON.parse(saved ?? '[]');
        const age = Date.now()-time;
        if (from===pair.source && to===pair.destination && type===pair.navigationType &&
            session===terminal.dataset.session && age>=0 && age<4000) return;
      } catch { /* Continue with the normal tab check when the transition cannot be verified. */ }
    }
    event.viewTransition.skipTransition();
  });

  function tripPreference(name, account, ...scope) {
    try { return JSON.parse(localStorage.getItem(JSON.stringify([name,base,String(account),...scope]))); }
    catch { return null; }
  }

  function viewport(cookie, account) {
    try {
      const entry = document.cookie.split('; ').find(item => item.startsWith(cookie+'='));
      const saved = JSON.parse(decodeURIComponent(entry?.slice(cookie.length+1) ?? 'null'));
      if (saved?.account===account && saved.views) return saved.views;
    } catch { /* An unusable browser cookie supplies no viewport hint. */ }
    return {};
  }

  function rememberTripViewport(cookie, account, view, position, units) {
    if (!cookie || !Number.isSafeInteger(account) || !viewportViews.includes(view) || !Number.isFinite(position?.top)) return false;
    const saved = viewport(cookie,account);
    const entries = {};
    for (const id of viewportViews) if (saved[id]) entries[id] = saved[id];
    const next = {top:position.top,left:position.left,offset:position.offset,dayOffset:position.dayOffset,units};
    if (Number.isSafeInteger(Number(position.row)) && Number(position.row)>0) next.row=String(position.row);
    if (typeof position.day==='string' && /^(?:20\d\d-\d\d-\d\d|undated|ambiguous|transit)$/.test(position.day)) next.day=position.day;
    if (JSON.stringify(entries[view])===JSON.stringify(next)) return true;
    const value = encodeURIComponent(JSON.stringify({account,views:{...entries,[view]:next}}));
    document.cookie = cookie+'='+value+'; Path='+base+'/; SameSite=Strict; Max-Age=15552000'+
      (location.protocol==='https:' ? '; Secure' : '');
    return viewport(cookie,account)[view]?.top===position.top;
  }

  function prepareTrip(target, account, cookie) {
    if (!Number.isSafeInteger(account) || account<1 || target.origin!==location.origin ||
        ![base+'/vitrine',base+'/vitrine/'].includes(target.pathname)) return false;
    const params = target.searchParams;
    const table = params.get('table') ?? 'vyvoz';
    if (!['vyvoz','international'].includes(table) || params.has('catalog') ||
        params.has('quickCatalog') || params.get('archive')==='1' || params.has('tabIssue')) return false;
    let view = table==='international' ? 'international' : (params.get('tripView') ?? '');
    if (view==='main') view='';
    if (table==='vyvoz' && !views.includes(view)) return false;
    if (table==='vyvoz' && [...params.keys()].every(name => ['table','from','viewport'].includes(name))) {
      const preferred = tripPreference('vitrine.last-trip-view',account);
      if (views.includes(preferred) && preferred!==view) {
        view = preferred;
        params.set('tripView', view || 'main');
      }
    }
    if (!cookie || viewport(cookie,account)[view]) return false;
    const saved = tripPreference('vitrine.position.v2',account,view,false);
    return rememberTripViewport(cookie,account,view,saved,Math.max(1,Math.ceil(window.innerHeight/32)));
  }

  const context = document.querySelector('meta[name="vitrine-navigation-account"]');
  let importedTripViewport=false;
  if (context?.hasAttribute('data-initialize-trip')) {
    const target = new URL(location.href);
    importedTripViewport=prepareTrip(target,Number(context.content),context.dataset.viewportCookie);
    if (target.href!==location.href) location.replace(target.href);
  }

  document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button!==0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
    const link = event.target.closest?.('a[href]');
    if (!link || link.target || link.hasAttribute('download')) return;
    if (!context) return;
    const target = new URL(link.href);
    const original = target.href;
    prepareTrip(target,Number(context.content),context.dataset.viewportCookie);
    if (target.href!==original) link.href=target.href;
  });

  window.VitrinePageNavigation = Object.freeze({
    prepareTrip,rememberTripViewport,tripPreference,prepareTerminalTransition,awaiting,waitFor,ready,reveal,importedTripViewport
  });
})();
