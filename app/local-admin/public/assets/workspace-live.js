(() => {
  'use strict';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  if (!csrf) return;
  const gate = window.VitrineTabGate;
  const allowed = () => !gate || gate.active();
  if (!allowed()) return;
  const pollOnly = ['history','reports','connections'].includes(document.body?.dataset.workspaceSection);
  const scopeOnly = document.querySelector('meta[name="workspace-scoped-live"]')?.content === '1';
  const initialCursor = document.querySelector('meta[name="workspace-event-cursor"]')?.content;
  let socket = null, stopped = false, cursor = initialCursor != null && /^\d+$/.test(initialCursor) ? Number(initialCursor) : null, retry = 0, timer = null, fallbackTimer = null, polling = false;
  let scopedPolling = false, scopedTimer = null, scopedRead = false;
  const listeners = new Set();
  const subscribe = fn => { listeners.add(fn); return () => listeners.delete(fn); };
  function change(detail) {
    for (const fn of listeners) fn(detail);
    window.dispatchEvent(new CustomEvent('workspace:event', {detail}));
  }
  if (!scopeOnly && gate?.usesParentLive()) {
    const parentLive = window.parent.WorkspaceLive;
    if (!parentLive) return;
    const unsubscribe = parentLive.subscribe(detail => { if (allowed()) change(detail); });
    window.WorkspaceLive = {subscribe, stop:unsubscribe, get cursor(){return parentLive.cursor;}};
    window.addEventListener('pagehide', unsubscribe, {once:true});
    return;
  }
  let editing = null, authenticated = false, connecting = false;
  function sendEditing() {
    if(authenticated && socket?.readyState === WebSocket.OPEN) socket.send(JSON.stringify({type:'editing',cell:editing}));
  }
  const status = value => {
    document.documentElement.dataset.liveState = value;
    for (const el of document.querySelectorAll('[data-live-status]')) el.textContent = value === 'online' ? 'Онлайн' : value === 'polling' ? 'Обновление по запросам' : 'Подключение…';
    window.dispatchEvent(new CustomEvent('workspace:connection', {detail: {state: value}}));
  };
  function receive(item) {
    if (scopedPolling) return;
    if (item.type === 'cursor') { cursor = Math.max(cursor || 0, Number(item.cursor)); return; }
    if (item.type !== 'event' || !Number.isSafeInteger(Number(item.id))) return;
    if (cursor !== null && Number(item.id) <= cursor) return;
    cursor = Number(item.id);
    const measure = window.DltkPerformance;
    const started = measure ? performance.now() : null;
    change({id: cursor, event: item.event, data: item.data});
    measure?.visible('live_apply', started, item.performanceId);
  }
  function scheduleScopedRead() {
    if (!scopedPolling || stopped || !allowed() || document.hidden || scopedTimer!==null || scopedRead) return;
    scopedTimer = setTimeout(async () => {
      scopedTimer = null;
      if (stopped || !allowed() || document.hidden) return;
      scopedRead = true;
      try {
        const refreshed = await window.VitrineRows?.refreshScopedWindow();
        if (refreshed && !stopped && allowed() && !document.hidden) {
          window.dispatchEvent(new Event('workspace:scoped-read'));
        }
      }
      finally {
        scopedRead = false;
        scheduleScopedRead();
      }
    }, 6000 + Math.floor(Math.random()*4000));
  }
  function enterScopedPolling() {
    if (pollOnly || stopped || !window.VitrineRows?.refreshScopedWindow) return false;
    if (scopedPolling) return true;
    scopedPolling = true;
    authenticated = false;
    cursor = null;
    clearTimeout(timer);
    clearInterval(fallbackTimer);
    fallbackTimer = null;
    if (socket) {
      socket.onclose = null;
      socket.close();
      socket = null;
    }
    status('polling');
    scheduleScopedRead();
    return true;
  }
  async function restrictedResponse(response) {
    if (response.status!==403) return false;
    const result = await response.json().catch(() => null);
    return result?.error?.code==='restricted_events_pending';
  }
  async function fallback() {
    if (scopeOnly || !allowed() || polling || stopped || scopedPolling || (pollOnly && document.hidden)
      || cursor === null || authenticated) return;
    polling = true;
    try {
      const response = await fetch(window.DltkPaths.path('/api/workspace/events?after=' + cursor), {credentials:'same-origin',cache:'no-store',headers:{'X-CSRF-Token':csrf}});
      if (response.status === 401) { stop(); return; }
      if (await restrictedResponse(response)) { enterScopedPolling(); return; }
      if (!response.ok) return;
      const result = await response.json();
      if (stopped || scopedPolling || !allowed()) return;
      for (const item of result.events || []) receive({...item, type:'event'});
      if (Number.isSafeInteger(Number(result.cursor))) cursor = Math.max(cursor, Number(result.cursor));
      if (!authenticated) status('polling');
    } catch (_) {} finally { polling = false; }
  }
  function schedule() {
    if (stopped || scopedPolling || !allowed()) return;
    clearTimeout(timer);
    timer = setTimeout(connect, Math.min(10000, 500 * 2 ** Math.min(retry++, 5)));
    if (!fallbackTimer) fallbackTimer = setInterval(fallback, 2500);
  }
  async function connect() {
    if (scopeOnly || pollOnly || stopped || scopedPolling || !allowed() || connecting || socket?.readyState === WebSocket.OPEN || socket?.readyState === WebSocket.CONNECTING) return;
    connecting = true;
    try {
      const response = await fetch(window.DltkPaths.path('/api/workspace/ws-ticket'), {method:'POST',headers:{'X-CSRF-Token':csrf,'Content-Type':'application/json'},credentials:'same-origin',body:'{}'});
      if (response.status === 401) { stop(); return; }
      if (await restrictedResponse(response) && enterScopedPolling()) return;
      if (!response.ok) throw Error('ticket');
      const ticket = await response.json();
      if (stopped || scopedPolling || !allowed()) return;
      if (cursor === null) cursor = Number(ticket.cursor || 0);
      const connection = new WebSocket(ticket.url);
      socket = connection;
      connection.onopen = () => {
        if (socket===connection && !stopped && allowed()) connection.send(JSON.stringify({type:'auth',ticket:ticket.ticket,cursor}));
      };
      connection.onmessage = event => {
        if (socket!==connection || stopped || scopedPolling || !allowed()) return;
        try {
          const item = JSON.parse(event.data);
          if (item.type === 'ready') { authenticated=true;retry = 0; clearInterval(fallbackTimer);fallbackTimer=null;status('online');sendEditing(); }
          else if(item.type==='presence')window.dispatchEvent(new CustomEvent('workspace:presence',{detail:{editors:item.editors||[]}}));
          else if(item.type==='presence_error')window.PlanexNotifications?.show({tone:'warning',message:item.message||'Не удалось показать редактирование ячейки.'});
          else receive(item);
        } catch (_) {}
      };
      connection.onclose = event => {
        if (socket!==connection) return;
        authenticated=false;socket=null;
        if (!allowed() || stopped || scopedPolling) return;
        if (event.code===1008 && event.reason==='Scoped polling required' && enterScopedPolling()) return;
        status('connecting');schedule();
      };
      connection.onerror = () => connection.close();
    } catch (_) {if(allowed() && !stopped && !scopedPolling){status('connecting');schedule();}}
    finally { connecting = false; }
  }
  function stop() {
    if (stopped) return;
    stopped = true;
    clearTimeout(timer);
    clearTimeout(scopedTimer);
    clearInterval(fallbackTimer);
    scopedTimer = fallbackTimer = null;
    if (socket) {
      if (authenticated && socket.readyState===WebSocket.OPEN) socket.send(JSON.stringify({type:'editing',cell:null}));
      socket.onclose = null;
      socket.close();
      socket = null;
    }
    authenticated = false;
    window.dispatchEvent(new CustomEvent('workspace:presence',{detail:{editors:[]}}));
  }
  window.WorkspaceLive = {subscribe,setEditing(cell){editing=cell;sendEditing();},stop,get cursor(){return cursor;},get scoped(){return scopedPolling;}};
  if (!pollOnly) setInterval(()=>{if(editing)sendEditing();},5000);
  function startLive() {
    if (scopedPolling) { scheduleScopedRead(); return; }
    if (scopeOnly) { enterScopedPolling(); return; }
    if (pollOnly) {
      status('polling');
      fallbackTimer = setInterval(fallback, 2500);
      fallback();
    } else {
      status('connecting');
      connect();
    }
  }
  document.addEventListener('visibilitychange',()=>{
    if (scopedPolling) {
      if (document.hidden) { clearTimeout(scopedTimer); scopedTimer = null; }
      else scheduleScopedRead();
    } else if(!document.hidden&&!stopped){fallback();connect();sendEditing();}
  });
  window.addEventListener('online',()=>{if(!stopped)(scopedPolling ? scheduleScopedRead : pollOnly ? fallback : connect)();});
  window.addEventListener('pagehide',stop);
  window.addEventListener('pageshow',event=>{if(event.persisted&&!gate){stopped=false;startLive();}});
  startLive();
})();
