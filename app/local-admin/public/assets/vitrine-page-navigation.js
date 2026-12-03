'use strict';
(() => {
  const root = document.documentElement;
  const script = document.currentScript;
  const base = document.querySelector('meta[name="app-base-path"]')?.content ?? '';
  const views = ['', 'terminal-expenses', 'counterparty-settlements'];
  const waiting = [];
  const pending = 'data-vitrine-document-pending';
  const gated = script.hasAttribute('data-await-tab');
  const awaitPage = gated || script.hasAttribute('data-await-page');

  function reveal() {
    root.removeAttribute(pending);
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
    if (!cookie || !Number.isSafeInteger(account) || !views.includes(view) || !Number.isFinite(position?.top)) return false;
    const saved = viewport(cookie,account);
    const entries = {};
    for (const id of views) if (saved[id]) entries[id] = saved[id];
    const next = {top:position.top,left:position.left,offset:position.offset,dayOffset:position.dayOffset,units};
    if (Number.isSafeInteger(Number(position.row)) && Number(position.row)>0) next.row=String(position.row);
    if (typeof position.day==='string' && /^(?:20\d\d-\d\d-\d\d|undated|ambiguous)$/.test(position.day)) next.day=position.day;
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
    if ((params.has('table') && params.get('table')!=='vyvoz') || params.has('catalog') ||
        params.has('quickCatalog') || params.get('archive')==='1' || params.has('tabIssue')) return false;
    let view = params.get('tripView') ?? '';
    if (view==='main') view='';
    if (!views.includes(view)) return false;
    if ([...params.keys()].every(name => ['table','from','viewport'].includes(name))) {
      const preferred = tripPreference('vitrine.last-trip-view',account);
      if (views.includes(preferred) && preferred!==view) {
        view = preferred;
        params.set('tripView', view || 'main');
      }
    }
    if (!cookie || viewport(cookie,account)[view]) return false;
    const legacy = tripPreference('vitrine.position',account,view,false);
    return rememberTripViewport(cookie,account,view,legacy,Math.max(1,Math.ceil(window.innerHeight/32)));
  }

  const context = document.querySelector('meta[name="vitrine-navigation-account"]');
  if (context?.hasAttribute('data-initialize-trip')) {
    const target = new URL(location.href);
    const imported = prepareTrip(target,Number(context.content),context.dataset.viewportCookie);
    if (imported || target.href!==location.href) {
      location.replace(target.href);
    }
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

  window.VitrinePageNavigation = Object.freeze({prepareTrip,rememberTripViewport,tripPreference,awaiting,waitFor,ready,reveal});
})();
