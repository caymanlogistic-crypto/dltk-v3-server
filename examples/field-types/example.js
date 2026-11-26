'use strict';

const confirmDate = document.querySelector('[data-confirm-date]');
const confirmation = document.querySelector('[data-confirmation]');
const dateState = document.querySelector('[data-example="date"] [data-state]');
for (const row of document.querySelectorAll('[data-example]')) {
  const form = row.querySelector('form');
  const input = form.elements.value;
  const store = row.querySelector('[data-storage]');
  const display = row.querySelector('[data-display]');
  const submit = form.querySelector('button[type="submit"]');
  const isDate = row.dataset.example === 'date';
  const clear = () => {
    store.value = display.value = '—';
    if (isDate) {
      dateState.textContent = 'На согласовании';
      confirmation.value = '';
      confirmDate.disabled = true;
    }
  };
  input.addEventListener('input', clear);
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    clear();
    const value = input.value;
    submit.disabled = true;
    try {
      const response = await fetch('/', {method:'POST',body:new FormData(form)});
      const result = await response.json();
      if (input.value !== value) return;
      if (!response.ok) throw new Error(result.error);
      store.value = result.storage || '—';
      display.value = result.display || '—';
      if (isDate) confirmDate.disabled = !result.storage;
    } catch (error) {
      window.PlanexNotifications.show({tone:'danger',message:error.message});
      input.focus();
    } finally {
      submit.disabled = false;
    }
  });
}
confirmDate.addEventListener('click', () => {
  dateState.textContent = 'Подтверждено в этой вкладке';
  confirmation.value = 'Дата подтверждена. Передайте решение в чат.';
  confirmDate.disabled = true;
});
