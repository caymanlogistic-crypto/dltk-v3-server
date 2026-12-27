'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = path.join(__dirname, '../app/local-admin/public/assets');
const sdk = fs.readFileSync(path.join(assets, 'vendor/cadesplugin_api.js'), 'utf8');
const form = fs.readFileSync(path.join(assets, 'vitrine-trip-etrn.js'), 'utf8');
const start = form.indexOf('  function keyProblem(');
const end = form.indexOf('  function reviewLine(', start);
assert.ok(start >= 0 && end > start);

const thumbprint = 'A1'.repeat(20);
const certificate = {
  ValidFromDate: new Date(2000, 0, 1),
  ValidToDate: new Date(2100, 0, 1),
  HasPrivateKey: async () => true,
};

// Run the shipped SDK offline. Only the extension and the native objects are simulated.
function fixture() {
  const calls = [];
  let ready;
  let message;
  const browser = {
    navigator: {userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'},
    document: {
      createElement: () => ({getElementsByTagName: () => [], setAttribute() {}}),
      getElementsByTagName: () => [{appendChild(script) { script.onload(); }}],
    },
    btoa, TextEncoder, setTimeout() {}, postMessage() {},
    addEventListener(type, fn) { if (type === 'message') message = fn; },
    cpcsp_chrome_nmcades: {check_chrome_plugin(resolve) { ready = resolve; }},
  };
  browser.window = browser;
  const context = vm.createContext(browser);
  vm.runInContext(sdk, context);
  const api = browser.cadesplugin;
  const store = {
    async Open(location, name, mode) {
      assert.deepEqual([location, name, mode], [2, 'My', 0]);
      calls.push('open');
    },
    Certificates: {
      async Find(type, hash) {
        assert.equal(type, 0);
        assert.equal(hash, thumbprint);
        return {Count: 1, Item: async () => certificate};
      },
    },
    async Close() { calls.push('close'); },
  };
  const signer = {async propset_Certificate(cert) { assert.equal(cert, certificate); }};
  const native = {
    async CreateObjectAsync(name) {
      if (name === 'CAdESCOM.Store') return store;
      if (name === 'CAdESCOM.CPSigner') return signer;
      assert.equal(name, 'CAdESCOM.CadesSignedData');
      return {
        async propset_ContentEncoding(value) { assert.equal(value, 1); },
        async propset_Content(content) { this.content = content; },
        async SignCades(actualSigner, type, detached) {
          assert.equal(actualSigner, signer);
          assert.equal(type, 1);
          assert.equal(detached, true);
          calls.push('sign:' + this.content);
          return ' AQID\r\n';
        },
        async VerifyCades(signature, type, detached) {
          assert.deepEqual([signature, type, detached], ['AQID', 1, true]);
          calls.push('verify:' + this.content);
        },
      };
    },
  };
  api.set(native);
  message({data: 'cadesplugin_loaded'});
  vm.runInContext('let signingPlugin;\n' + form.slice(start, end), context);
  return {api, browser, ready, calls, store, native};
}

async function check() {
  const {api, browser, ready, calls, store, native} = fixture();
  const probe = browser.withCertificate(thumbprint, (plugin, cert) => browser.checkSample(plugin, cert, () => {}));
  await Promise.resolve();
  assert.deepEqual(calls, []);
  ready();
  assert.equal(await api, undefined);
  await probe;
  assert.match(calls[1], /^sign:/);
  const sample = calls[1].slice('sign:'.length);
  assert.match(Buffer.from(sample, 'base64').toString('utf8'), /Проверка электронной подписи/);
  assert.deepEqual(calls, ['open', 'sign:' + sample, 'verify:' + sample, 'close']);

  const prepared = {thumbprint, content: 'VDE='};
  assert.equal(await browser.signT1(prepared), 'AQID');
  assert.deepEqual(calls.splice(4), ['open', 'sign:VDE=', 'close']);

  browser.cadesplugin = {...api};
  assert.equal(await browser.signT1(prepared), 'AQID');
  calls.length = 0;
  const find = store.Certificates.Find;
  store.Certificates.Find = async () => ({Count: 0});
  await assert.rejects(browser.signT1(prepared), /Сертификат подписанта не найден/);
  assert.deepEqual(calls.splice(0), ['open', 'close']);
  store.Certificates.Find = find;
  await assert.rejects(browser.withCertificate(thumbprint, (plugin, cert) =>
    browser.checkSample(plugin, cert, () => { throw new Error('dialog closed'); })), /dialog closed/);
  assert.deepEqual(calls.splice(0), ['open', 'close']);
  const create = native.CreateObjectAsync;
  native.CreateObjectAsync = async name => {
    if (name === 'CAdESCOM.CPSigner') throw new Error('0x8010006B');
    return create(name);
  };
  await assert.rejects(browser.signT1(prepared), /8010006B/);
  assert.deepEqual(calls.splice(0), ['open', 'close']);
  browser.cadesplugin = Promise.reject(new Error('offline'));
  await assert.rejects(browser.signT1(prepared), /КриптоПро не отвечает/);
  browser.cadesplugin = Promise.resolve();
  await assert.rejects(browser.signT1(prepared), /Браузер не видит КриптоПро/);
  assert.deepEqual(calls, []);
  console.log('T1 CAdES: SDK readiness, store, sample, detached T1, certificate and plugin failures OK');
}

check().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
