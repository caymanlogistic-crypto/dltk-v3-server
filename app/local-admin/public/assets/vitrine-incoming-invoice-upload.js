'use strict';

(() => {
  const dialog = document.querySelector('[data-incoming-invoice-upload]');
  const open = document.querySelector('[data-incoming-invoice-upload-open]');
  if (!dialog || !open) return;
  const form = dialog.querySelector('form');
  const files = form.elements.namedItem('files[]');
  const submit = form.querySelector('[type=submit]');
  const cancel = form.querySelector('[data-incoming-invoice-upload-cancel]');
  const result = form.querySelector('[data-incoming-invoice-upload-result]');
  const csrf = document.querySelector('meta[name=csrf-token]')?.content;
  const cancelLabel = cancel.textContent;
  const uncertain = 'ЛК мог принять комплект. Перед повторной загрузкой попросите администратора проверить счёт.';
  let pending = null;

  function setResult(message) {
    result.textContent = message;
    result.hidden = !message;
  }

  function syncControls() {
    files.disabled = Boolean(pending);
    submit.disabled = Boolean(pending) || !files.files.length;
    cancel.textContent = pending ? 'Прекратить ожидание' : cancelLabel;
  }

  function release(request) {
    window.clearTimeout(request.timer);
    pending = null;
    syncControls();
  }

  function reset() {
    if (pending) {
      const current = pending;
      release(current);
      current.controller.abort();
      window.PlanexNotifications.show({tone: 'info', message: uncertain});
    }
    form.reset();
    setResult('');
    syncControls();
  }

  function dismiss() {
    reset();
    dialog.close();
  }

  open.addEventListener('click', () => dialog.showModal());
  cancel.addEventListener('click', dismiss);
  dialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    dismiss();
  });
  dialog.addEventListener('close', () => {
    if (dialog.open) return;
    reset();
    open.focus();
  });
  files.addEventListener('change', () => {
    syncControls();
    setResult('');
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (pending || !files.files.length) return;
    const body = new FormData(form);
    const request = {controller: new AbortController()};
    pending = request;
    request.timer = window.setTimeout(() => {
      if (pending !== request) return;
      release(request);
      request.controller.abort();
      const message = 'Время ожидания истекло. ' + uncertain;
      setResult(message);
      window.PlanexNotifications.show({tone: 'info', message});
      if (dialog.open) files.focus();
    }, 85000);
    syncControls();
    cancel.focus({preventScroll: true});
    setResult('Распознаём документы комплекта…');
    try {
      const response = await fetch(dialog.dataset.incomingInvoiceUpload, {
        method: 'POST',
        headers: {'X-CSRF-Token': csrf ?? ''},
        body,
        signal: request.controller.signal,
      });
      const reply = await response.json().catch(() => null);
      if (pending !== request) return;
      if (!response.ok || !reply?.invoice) {
        const reported = reply?.error?.message || 'Не удалось загрузить документы.';
        throw new Error(response.status >= 500 || !reply ? reported + ' ' + uncertain : reported);
      }
      release(request);
      dismiss();
      window.PlanexNotifications.show({tone: 'success', message: reply.message});
    } catch (error) {
      if (pending !== request) return;
      const message = error instanceof TypeError ? 'Связь прервалась. ' + uncertain : error.message;
      setResult(message);
      window.PlanexNotifications.show({tone: 'danger', message});
    } finally {
      if (pending === request) {
        release(request);
        if (dialog.open) files.focus();
      }
    }
  });
})();
