'use strict';

(() => {
  const orderStatuses = JSON.parse(document.getElementById('vitrine-preview-order-statuses').content);
  const {compactEditors,derived} = JSON.parse(document.getElementById('vitrine-preview-presentation').content);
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
    panel.querySelector(':scope > .vitrine-editor-note')?.remove();
    const title = panel.querySelector(':scope > .vitrine-editor-title');
    if (title && compactEditors.includes(event.detail.row)) {
      panel.setAttribute('aria-label',title.textContent);
      panel.removeAttribute('aria-labelledby');
      title.remove();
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
