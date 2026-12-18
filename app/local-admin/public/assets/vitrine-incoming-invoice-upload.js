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
  let busy = false;

  function setResult(message) {
    result.textContent = message;
    result.hidden = !message;
  }

  function setBusy(value) {
    busy = value;
    files.disabled = value;
    cancel.disabled = value;
    submit.disabled = value || !files.files.length;
  }

  open.addEventListener('click', () => {
    dialog.showModal();
  });
  cancel.addEventListener('click', () => dialog.close());
  dialog.addEventListener('cancel', (event) => {
    if (busy) event.preventDefault();
  });
  dialog.addEventListener('close', () => open.focus());
  files.addEventListener('change', () => {
    submit.disabled = !files.files.length;
    setResult('');
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy || !files.files.length) return;
    const body = new FormData(form);
    setBusy(true);
    setResult('Распознаём документы комплекта…');
    try {
      const response = await fetch(dialog.dataset.incomingInvoiceUpload, {
        method: 'POST',
        headers: {'X-CSRF-Token': csrf ?? ''},
        body,
      });
      const reply = await response.json().catch(() => null);
      if (!response.ok || !reply?.invoice) {
        throw new Error(reply?.error?.message || 'Не удалось загрузить документы. Повторите попытку.');
      }
      form.reset();
      setResult('');
      dialog.close();
      window.PlanexNotifications.show({tone: 'success', message: reply.message});
    } catch (error) {
      const message = error instanceof TypeError ? 'Связь прервалась. Повторите загрузку.' : error.message;
      setResult(message);
      window.PlanexNotifications.show({tone: 'danger', message});
    } finally {
      setBusy(false);
      if (dialog.open) files.focus();
    }
  });
})();
