'use strict';

(() => {
  const orderStatuses = JSON.parse(document.getElementById('vitrine-preview-order-statuses').content);
  const {editorTypes,derived} = JSON.parse(document.getElementById('vitrine-preview-presentation').content);
  const cellFor = row => document.querySelector('tr[data-row-number="' + row + '"] td[data-column="A"]');
  for (const [row, code] of Object.entries(orderStatuses)) {
    const cell = cellFor(row);
    if (cell) cell.dataset.orderStatus = code;
  }
  for (const [row, source] of Object.entries(derived)) {
    const cell = cellFor(row);
    if (cell) cell.dataset.derivedSource = source;
  }

  window.addEventListener('vitrine-editor-opened', event => {
    const panel = document.querySelector('.vitrine-editor');
    panel.querySelectorAll(':scope > .vitrine-editor-note, :scope > .vitrine-editor-help').forEach(node => node.remove());
    const title = panel.querySelector(':scope > .vitrine-editor-title');
    if (title) {
      panel.setAttribute('aria-label',title.textContent);
      panel.removeAttribute('aria-labelledby');
      title.remove();
    }
    if (editorTypes[event.detail.row]==='vehicle-brand') {
      const field = panel.querySelector('#vitrine-editor-field');
      field.addEventListener('input', () => {
        if (field.value === field.value.toUpperCase()) return;
        const {selectionStart,selectionEnd} = field;
        const start = field.value.slice(0,selectionStart).toUpperCase().length;
        const end = field.value.slice(0,selectionEnd).toUpperCase().length;
        field.value = field.value.toUpperCase();
        field.setSelectionRange(start,end);
      });
    }
  });

  const select = window.VitrineSelect;
  window.VitrineSelect = Object.freeze({
    ...select,
    create(options, initialValue, settings = {}) {
      return select.create(options, initialValue, {
        ...settings,
        searchable: settings.searchable || options.some(option => option.previewSearch),
        showLabels: settings.showLabels || options.some(option => option.previewLabels),
        showColorSwatches: settings.showColorSwatches || options.some(option => option.color),
      });
    },
  });

  const dropoff = window.VitrineDropoff;
  window.VitrineDropoff = Object.freeze({
    ...dropoff,
    supports: cell => cell.dataset.column === 'A'
      && cell.parentElement.hasAttribute('data-dropoff-details'),
  });
})();
