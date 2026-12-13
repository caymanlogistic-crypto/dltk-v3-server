const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('app/local-admin/public/assets/vitrine-grid-scope.js', 'utf8');

function grid(catalog, search, invoiceLayout) {
  const window = {};
  vm.runInNewContext(source, {
    window,
    document: {
      body: {dataset: {vitrineCatalog: catalog}},
      querySelector: selector => selector === '[data-invoice-layout]' && invoiceLayout ? {dataset: {invoiceLayout}} : null,
    },
    location: {search, href: 'http://localhost/diadoc-data' + search},
    URL,
    URLSearchParams,
  });
  return window.VitrineGridScope;
}

const selected = grid('diadoc-data', '?tab=LogisticsForwardingOrder&id=18&q=123&layoutScope=system');
const rows = new URL(selected.url('/api/vitrine/rows', {rowFilters: true, ids: [18]}), 'http://localhost');
assert.equal(rows.searchParams.get('tab'), 'LogisticsForwardingOrder');
assert.equal(rows.searchParams.get('id'), '18');
assert.equal(rows.searchParams.get('q'), '123');
const preferences = new URL(selected.url('/api/workspace/preferences'), 'http://localhost');
assert.equal(preferences.searchParams.get('tab'), 'LogisticsForwardingOrder');
assert.equal(preferences.searchParams.get('layoutScope'), 'system');
const all = new URL(grid('diadoc-data', '').url('/api/vitrine/rows'), 'http://localhost');
assert.equal(all.searchParams.get('tab'), 'all');
const logistics = new URL(grid('kontur-data', '').url('/api/vitrine/rows'), 'http://localhost');
assert.equal(logistics.searchParams.get('tab'), 'etrn');
const historical = grid('onec-data', '?tab=receivables&date=2026-12-09&layoutScope=system');
const historicalRows = new URL(historical.url('/api/vitrine/rows', {ids: [18]}), 'http://localhost');
assert.equal(historicalRows.searchParams.get('tab'), 'receivables');
assert.equal(historicalRows.searchParams.get('date'), '2026-12-09');
const products = new URL(grid('onec-data', '?tab=products&date=2026-12-09').url('/api/vitrine/rows'), 'http://localhost');
assert.equal(products.searchParams.has('date'), false);
const invoiceList = new URL(grid('invoice-templates', '?tab=individual&layoutScope=system', 'individual')
  .url('/api/workspace/preferences'), 'http://localhost');
assert.equal(invoiceList.searchParams.get('tab'), 'individual');
assert.equal(invoiceList.searchParams.get('layoutScope'), 'system');
const invoiceEditor = new URL(grid('invoice-templates', '?tab=individual&client=38', 'base')
  .url('/api/workspace/preferences'), 'http://localhost');
assert.equal(invoiceEditor.searchParams.get('tab'), 'base');
assert.equal(invoiceEditor.searchParams.has('client'), false);
const tripGrid = grid(undefined, '');
for (const path of ['/api/vitrine/rows', '/api/workspace/preferences']) {
  const etrn = new URL(tripGrid.url(path, {tripView: 'etrn'}), 'http://localhost');
  assert.equal(etrn.searchParams.get('tripView'), 'etrn');
  assert.equal(etrn.searchParams.get('tripEtrnAllColumns'), '1');
  const main = new URL(tripGrid.url(path), 'http://localhost');
  assert.equal(main.searchParams.has('tripEtrnAllColumns'), false);
}
console.log('Connection and invoice template grids retain their display scope.');
