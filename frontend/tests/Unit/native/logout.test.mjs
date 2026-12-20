// Odhlášení pošle nativní aplikaci prázdný seznam zdrojů dat (#177 U61):
// z každého zdroje dat, souběžně s odhlášením na serveru a bez čekání na
// most. `window`, `localStorage` a `fetch` jsou v Node makety.

import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = Object.assign(new EventTarget(), { location: { pathname: '/abcd-efgh-ijkl-mnop/app/' } });
Object.defineProperty(globalThis, 'localStorage', { value: { getItem: () => 'shpd_st_token' }, configurable: true });

const { resetNativeInfo } = await import('../../../src/native/bridge.js');
const { logout } = await import('../../../src/api/auth.js');

let requests;
let bridgeCalls;

function serverAnswers(answer) {
  globalThis.fetch = async (url, init) => {
    requests.push({ url, method: init.method, authorization: init.headers.Authorization });
    return answer();
  };
}

function installBridge({ capabilities = ['hosting'], hosting = async () => ({}) } = {}) {
  window.shipardNative = {
    async call(method, params) {
      bridgeCalls.push({ method, params });
      return method === 'info' ? { apiVersion: 1, capabilities } : hosting(params);
    },
  };
}

const lists = () => bridgeCalls.filter((c) => c.method === 'hosting.dataSources').map((c) => c.params);

beforeEach(() => {
  delete window.shipardNative;
  resetNativeInfo();
  requests = [];
  bridgeCalls = [];
  serverAnswers(() => ({ status: 204 }));
});

test('odhlášení v aplikaci pošle prázdný seznam a odhlásí na serveru', async () => {
  installBridge();
  assert.deepEqual(await logout(), { success: true, data: null });
  assert.deepEqual(lists(), [{ items: [] }]);
  assert.deepEqual(requests, [{ url: '/abcd-efgh-ijkl-mnop/api/v1/_auth/logout', method: 'DELETE', authorization: 'Bearer shpd_st_token' }]);
});

test('bez mostu a bez capability hosting se odhlášení nemění', async () => {
  assert.deepEqual(await logout(), { success: true, data: null });
  assert.equal(requests.length, 1);

  installBridge({ capabilities: ['device'] });
  assert.deepEqual(await logout(), { success: true, data: null });
  assert.deepEqual(lists(), []);
});

test('chyba mostu odhlášení nezastaví', async () => {
  installBridge({ hosting: async () => { throw { code: 'NOT_SUPPORTED', message: 'not a hosting portal' }; } });
  assert.deepEqual(await logout(), { success: true, data: null });
  assert.equal(lists().length, 1, 'ze zdroje dat mimo hosting aplikace volání odmítne — web to nezajímá');
});

test('selhání serveru: seznam se zahodí i tak a chyba jde volajícímu', async () => {
  installBridge();
  serverAnswers(() => { throw new TypeError('fetch failed'); });
  await assert.rejects(logout(), TypeError);
  assert.deepEqual(lists(), [{ items: [] }]);

  serverAnswers(() => ({ status: 401, json: async () => ({ success: false, error: { code: 'UNAUTHORIZED' } }) }));
  assert.deepEqual(await logout(), { success: false, error: { code: 'UNAUTHORIZED' } });
});

test('na most, který neodpovídá, čeká odhlášení nejvýš sekundu', async () => {
  installBridge({ hosting: () => new Promise(() => {}) });
  const started = Date.now();
  assert.deepEqual(await logout(), { success: true, data: null });
  const elapsed = Date.now() - started;
  assert.ok(elapsed >= 900 && elapsed < 2000, `čekalo se ${elapsed} ms`);
});
