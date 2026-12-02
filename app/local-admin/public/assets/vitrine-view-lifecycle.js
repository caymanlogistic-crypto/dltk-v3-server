'use strict';
(() => {
  const starts = [], carry = Object.create(null);
  let active = createScope();

  function createScope(url = null) {
    const controller = new AbortController();
    const {signal} = controller;
    const timeouts = new Set(), intervals = new Set(), frames = new Set();
    const observers = new Set(), cleanups = [], beforeLeave = [];
    let writes = 0, paused = false, reads = new AbortController();

    function on(target, type, listener, options) {
      if (!target || signal.aborted) return;
      target.addEventListener(type, function(event) {
        if (!paused) listener.call(this,event);
      }, {
        ...(typeof options === 'boolean' ? {capture: options} : options),
        signal,
      });
    }

    function delay(callback, duration) {
      if (signal.aborted) return 0;
      const timer = window.setTimeout(() => {
        timeouts.delete(timer);
        if (!signal.aborted && !paused) callback();
      }, duration);
      timeouts.add(timer);
      return timer;
    }

    function clearDelay(timer) {
      timeouts.delete(timer);
      window.clearTimeout(timer);
    }

    function repeat(callback, duration) {
      if (signal.aborted) return 0;
      const timer = window.setInterval(() => { if (!paused) callback(); }, duration);
      intervals.add(timer);
      return timer;
    }

    function frame(callback) {
      if (signal.aborted) return 0;
      const id = window.requestAnimationFrame(time => {
        frames.delete(id);
        if (!signal.aborted && !paused) callback(time);
      });
      frames.add(id);
      return id;
    }

    function cancelFrame(id) {
      frames.delete(id);
      window.cancelAnimationFrame(id);
    }

    function observe(observer) {
      observers.add(observer);
      return observer;
    }

    async function request(url, options = {}) {
      const isRead = !options.method || /^(GET|HEAD)$/i.test(options.method);
      signal.throwIfAborted();
      if (paused) throw new DOMException('Вид больше не активен.', 'AbortError');
      if (isRead) {
        const readSignal = options.signal ? AbortSignal.any([reads.signal, options.signal]) : reads.signal;
        return window.fetch(url, {...options, signal: readSignal});
      }
      writes++;
      try {
        return await window.fetch(url, options);
      } finally {
        writes--;
      }
    }

    const scope = {
      url, carry, signal, on, delay, clearDelay, repeat, frame, cancelFrame, observe, request,
      get inactive() { return paused || signal.aborted; },
      cleanup: callback => cleanups.push(callback),
      beforeLeave: callback => beforeLeave.push(callback),
    };

    return {
      scope,
      get busy() { return writes > 0; },
      async prepareLeave() {
        for (const callback of beforeLeave) {
          if (await callback() === false) return false;
        }
        return !signal.aborted;
      },
      pause() {
        paused = true;
        reads.abort();
      },
      resume() {
        reads = new AbortController();
        paused = false;
      },
      dispose() {
        if (signal.aborted) return;
        controller.abort();
        reads.abort();
        timeouts.forEach(timer => window.clearTimeout(timer));
        intervals.forEach(timer => window.clearInterval(timer));
        frames.forEach(id => window.cancelAnimationFrame(id));
        observers.forEach(observer => observer.disconnect());
        for (const cleanup of cleanups.reverse()) cleanup();
      },
    };
  }

  window.VitrineViewLifecycle = Object.freeze({
    register(start, globals = []) {
      starts.push({start, globals});
      start(active.scope);
    },
    prepareLeave: () => active.prepareLeave(),
    get busy() { return active.busy; },
    stage(url, replace, restore) {
      const previous = active;
      const keys = new Set(starts.flatMap(({globals}) => globals));
      const saved = new Map([...keys].filter(key=>Object.hasOwn(window,key)).map(key=>[key,window[key]]));
      previous.pause();
      for (const key of keys) delete window[key];
      active = createScope(new URL(url));
      const provisional = active;
      function rollback() {
        provisional.dispose();
        for (const key of keys) delete window[key];
        for (const [key,value] of saved) window[key]=value;
        restore();
        active = previous;
        previous.resume();
      }
      try {
        replace();
        for (const {start} of starts) start(active.scope);
      } catch (error) {
        rollback();
        throw error;
      }
      return {commit: () => previous.dispose(), rollback};
    },
  });
})();
