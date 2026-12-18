'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Target {
  listeners = new Map();
  focusCount = 0;
  addEventListener(event, callback) {
    this.listeners.set(event, callback);
  }
  emit(event) {
    return this.listeners.get(event)?.({preventDefault() {}});
  }
  focus(options) {
    this.focusCount++;
    this.focusOptions = options;
  }
}

const open = new Target();
const dialog = new Target();
const files = Object.assign(new Target(), {files: []});
const submit = {disabled: true};
const cancel = Object.assign(new Target(), {textContent: 'Отмена'});
const result = {textContent: '', hidden: true};
const form = Object.assign(new Target(), {
  elements: {namedItem: () => files},
  reset() { files.files = []; },
  querySelector(selector) {
    return ({
      '[type=submit]': submit,
      '[data-incoming-invoice-upload-cancel]': cancel,
      '[data-incoming-invoice-upload-result]': result,
    })[selector];
  },
});
dialog.dataset = {incomingInvoiceUpload: '/api/incoming-invoice-files'};
dialog.querySelector = () => form;
dialog.showModal = () => { dialog.open = true; };
dialog.close = () => { dialog.open = false; dialog.emit('close'); };

const notifications = [];
const requests = [];
const timers = new Map();
let timerId = 0;
const window = {
  PlanexNotifications: {show: item => notifications.push(item)},
  setTimeout(callback, delay) {
    const id = ++timerId;
    timers.set(id, {callback, delay});
    return id;
  },
  clearTimeout(id) { timers.delete(id); },
};
const document = {
  querySelector(selector) {
    if (selector === '[data-incoming-invoice-upload]') return dialog;
    if (selector === '[data-incoming-invoice-upload-open]') return open;
    return {content: 'token'};
  },
};
function fetch(url, {signal}) {
  assert.equal(url, '/api/incoming-invoice-files');
  return new Promise((resolve, reject) => {
    requests.push({signal, resolve});
    signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')), {once: true});
  });
}
function chooseFiles() {
  files.files = ['invoice.pdf'];
  files.emit('change');
}
const script = fs.readFileSync(path.join(__dirname, '../app/local-admin/public/assets/vitrine-incoming-invoice-upload.js'), 'utf8');
vm.runInNewContext(script, {window, document, fetch, AbortController, FormData: class FormData {}});

async function check() {
  open.emit('click');
  chooseFiles();
  const attempt = form.emit('submit');
  assert.equal(submit.disabled, true);
  assert.equal(cancel.focusCount, 1, 'Starting upload moves keyboard focus to the available cancel action');
  assert.equal(cancel.focusOptions.preventScroll, true);
  requests[0].resolve({ok: false, status: 422, json: async () => ({error: {message: 'Добавьте акт'}})});
  await attempt;
  assert.equal(result.textContent, 'Добавьте акт');
  assert.equal(files.files.length, 1, 'An open form retains the file after validation failure');
  dialog.emit('cancel');
  assert.equal(open.focusCount, 1);
  open.emit('click');
  assert.equal(files.files.length, 0, 'Reopening after Escape starts with empty selection');
  assert.equal(result.hidden, true);
  assert.equal(submit.disabled, true);

  chooseFiles();
  const stopped = form.emit('submit');
  cancel.emit('click');
  await stopped;
  assert.equal(dialog.open, false, 'An unresponsive request can be dismissed');
  assert.equal(requests[1].signal.aborted, true);
  assert.match(notifications.at(-1).message, /мог принять/);
  assert.equal(timers.size, 0);

  open.emit('click');
  chooseFiles();
  const delayed = form.emit('submit');
  const timeout = [...timers.values()][0];
  assert.ok(Number.isFinite(timeout.delay) && timeout.delay > 0);
  timeout.callback();
  await delayed;
  assert.equal(requests[2].signal.aborted, true);
  assert.equal(dialog.open, true);
  assert.equal(submit.disabled, false);
  assert.match(result.textContent, /Перед повторной загрузкой/);

  const gatewayFailure = form.emit('submit');
  requests[3].resolve({ok: false, status: 504, json: async () => ({error: {message: 'Ответ сервера не получен.'}})});
  await gatewayFailure;
  assert.match(result.textContent, /^Ответ сервера не получен\. ЛК мог принять комплект\./);
  assert.equal(dialog.open, true);
  assert.equal(files.files.length, 1);

  const resubmitted = form.emit('submit');
  requests[4].resolve({ok: true, status: 201, json: async () => ({invoice: {id: 42}, message: 'Комплект загружен'})});
  await resubmitted;
  assert.equal(dialog.open, false);
  assert.equal(files.files.length, 0);
  assert.equal(notifications.at(-1).tone, 'success');
}
check().catch(error => { console.error(error); process.exitCode = 1; });
