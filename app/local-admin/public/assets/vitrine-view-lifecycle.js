'use strict';
(() => {
  const starts = [], carry = Object.create(null);
  let active = createScope();

  function createScope(url = null, historyIndex = null) {
    const controller = new AbortController();
    const {signal} = controller;
    const timeouts = new Map(), intervals = new Set(), frames = new Map();
    const observers = new Set(), cleanups = [], beforeLeave = [];
    let taskId = 0, writes = 0, paused = false, reads = new AbortController();

    function on(target, type, listener, options) {
      if (!target || signal.aborted) return;
      target.addEventListener(type, function(event) {
        if (!paused) listener.call(this,event);
      }, {
        ...(typeof options === 'boolean' ? {capture: options} : options),
        signal,
      });
    }

    function queue(tasks, schedule, callback) {
      if (signal.aborted) return 0;
      const id = ++taskId;
      const task = {handle:null, arm() {
        task.handle = schedule(time => {
          task.handle = null;
          if (paused || signal.aborted) return;
          tasks.delete(id);
          callback(time);
        });
      }};
      tasks.set(id,task);
      task.arm();
      return id;
    }

    function cancel(tasks, id, clear) {
      const task = tasks.get(id);
      if (task?.handle != null) clear(task.handle);
      tasks.delete(id);
    }

    function delay(callback, duration) {
      return queue(timeouts, run => window.setTimeout(run,duration), callback);
    }

    function clearDelay(timer) {
      cancel(timeouts,timer,id => window.clearTimeout(id));
    }

    function repeat(callback, duration) {
      if (signal.aborted) return 0;
      const timer = window.setInterval(() => { if (!paused) callback(); }, duration);
      intervals.add(timer);
      return timer;
    }

    function frame(callback) {
      return queue(frames, run => window.requestAnimationFrame(run), callback);
    }

    function cancelFrame(id) {
      cancel(frames,id,handle => window.cancelAnimationFrame(handle));
    }

    function observe(observer) {
      observers.add(observer);
      return observer;
    }

    async function perform(operation) {
      signal.throwIfAborted();
      if (paused) throw new DOMException('Вид больше не активен.', 'AbortError');
      writes++;
      try {
        return await operation();
      } finally {
        writes--;
      }
    }

    async function request(url, options = {}) {
      const isRead = !options.method || /^(GET|HEAD)$/i.test(options.method);
      signal.throwIfAborted();
      if (paused) throw new DOMException('Вид больше не активен.', 'AbortError');
      if (isRead) {
        const readSignal = options.signal ? AbortSignal.any([reads.signal, options.signal]) : reads.signal;
        return window.fetch(url, {...options, signal: readSignal});
      }
      return perform(() => window.fetch(url, options));
    }

    const scope = {
      url, carry, signal, on, delay, clearDelay, repeat, frame, cancelFrame, observe, request, perform,
      get inactive() { return paused || signal.aborted; },
      ownsHistory() {
        const ownsEntry = historyIndex === null || history.state?.vitrineViewIndex === historyIndex;
        return !paused && !signal.aborted && ownsEntry;
      },
      cleanup: callback => cleanups.push(callback),
      beforeLeave: callback => beforeLeave.push(callback),
    };

    return {
      scope,
      get busy() { return writes > 0; },
      bindHistory(index) { historyIndex = index; },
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
        for (const task of [...frames.values(),...timeouts.values()]) {
          if (task.handle === null) task.arm();
        }
      },
      dispose() {
        if (signal.aborted) return;
        controller.abort();
        reads.abort();
        timeouts.forEach((task,id) => clearDelay(id));
        intervals.forEach(timer => window.clearInterval(timer));
        frames.forEach((task,id) => cancelFrame(id));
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
    bindHistory: index => active.bindHistory(index),
    get busy() { return active.busy; },
    stage(url, replace, restore, historyIndex = null) {
      const previous = active;
      const keys = new Set(starts.flatMap(({globals}) => globals));
      const saved = new Map([...keys].filter(key=>Object.hasOwn(window,key)).map(key=>[key,window[key]]));
      previous.pause();
      for (const key of keys) delete window[key];
      active = createScope(new URL(url), historyIndex);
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
      return {commit: () => previous.dispose(), rollback, discard() {
        provisional.dispose();
        previous.dispose();
      }};
    },
  });
})();
