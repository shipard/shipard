// Seznam zdrojů dat z hostingu pro nativní aplikaci (#177 D53, U59–U61):
// převod položek `my-datasources`, volání jen s capability `hosting`
// a polykání chyb mostu. `window` je v Node holý EventTarget.

import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = new EventTarget();

const { resetNativeInfo } = await import('../../../src/native/bridge.js');
const { validateHostingDataSourcesParams } = await import('../../../src/native/contract.js');
const { HOSTING_CLEAR_TIMEOUT_MS, clearHostingList, publishHostingList, toBridgeItems } = await import('../../../src/native/hostingList.js');

/** Položka, jak ji vrací `GET /_hosting/portal/my-datasources`. */
function portalItem(overrides = {}) {
  return {
    id: 7,
    ds_id: 'abcd-efgh-ijkl-mnop',
    name: 'Firma, s.r.o.',
    url_app: 'https://firma.example.com/app/',
    role: 'admin',
    stats: { alerts: 2, mail: 5, collected_at: '2026-12-20T09:30:00+01:00' },
    state: 'active',
    leaving: false,
    leave_error: null,
    ...overrides,
  };
}

/** Most, který si pamatuje volání; `hosting` = co udělá s `hosting.dataSources`. */
function installBridge({ capabilities = ['hosting'], hosting = async () => ({}), info = null } = {}) {
  const calls = [];
  window.shipardNative = {
    async call(method, params) {
      calls.push({ method, params });
      if (method === 'info') return info ? info() : { apiVersion: 1, capabilities };
      return hosting(params);
    },
  };
  return calls;
}

const sent = (calls) => calls.filter((c) => c.method === 'hosting.dataSources').map((c) => c.params);

beforeEach(() => {
  delete window.shipardNative;
  resetNativeInfo();
});

test('toBridgeItems: přejmenuje pole a nechá stats beze změny', () => {
  const stats = { alerts: 2, mail: 5, collected_at: '2026-12-20T09:30:00+01:00' };
  assert.deepEqual(toBridgeItems([portalItem({ stats })]), [
    { dsId: 'abcd-efgh-ijkl-mnop', name: 'Firma, s.r.o.', url: 'https://firma.example.com/app/', role: 'admin', stats },
  ]);
  assert.deepEqual(toBridgeItems([portalItem({ stats: null })])[0].stats, null);
  assert.deepEqual(toBridgeItems([portalItem({ stats: undefined })])[0].stats, null);
  assert.deepEqual(validateHostingDataSourcesParams({ items: toBridgeItems([portalItem(), portalItem({ stats: null, role: 'member' })]) }), []);
});

test('toBridgeItems: vyřadí rozpracované, selhané a odpojované zdroje dat', () => {
  const items = [
    portalItem({ ds_id: 'aaaa-aaaa-aaaa-aaaa', state: 'creating', role: 'admin', stats: null }),
    portalItem({ ds_id: 'bbbb-bbbb-bbbb-bbbb', state: 'failed' }),
    portalItem({ ds_id: 'cccc-cccc-cccc-cccc', leaving: true }),
    portalItem({ ds_id: 'dddd-dddd-dddd-dddd' }),
    portalItem({ ds_id: 'eeee-eeee-eeee-eeee', leave_error: 'lastAdmin' }),
  ];
  assert.deepEqual(toBridgeItems(items).map((item) => item.dsId), ['dddd-dddd-dddd-dddd', 'eeee-eeee-eeee-eeee']);
});

test('toBridgeItems: položka bez adresy https se vyřadí, ostatní zůstanou', () => {
  const items = [
    portalItem({ ds_id: 'aaaa-aaaa-aaaa-aaaa', url_app: 'http://10.0.0.5/aaaa-aaaa-aaaa-aaaa/app/' }),
    portalItem({ ds_id: 'bbbb-bbbb-bbbb-bbbb', url_app: '' }),
    portalItem({ ds_id: 'cccc-cccc-cccc-cccc' }),
  ];
  assert.deepEqual(toBridgeItems(items).map((item) => item.dsId), ['cccc-cccc-cccc-cccc']);
});

test('toBridgeItems: co seznam není, dá prázdný seznam', () => {
  assert.deepEqual(toBridgeItems(null), []);
  assert.deepEqual(toBridgeItems({}), []);
  assert.deepEqual(toBridgeItems([null, 'x', 5]), []);
});

test('bez mostu se nic nevolá', async () => {
  assert.equal(await publishHostingList([portalItem()]), false);
  assert.equal(await clearHostingList(), false);
});

test('bez capability hosting se metoda nevolá', async () => {
  const calls = installBridge({ capabilities: ['device', 'peripherals'] });
  assert.equal(await publishHostingList([portalItem()]), false);
  assert.equal(await clearHostingList(), false);
  assert.deepEqual(calls.map((c) => c.method), ['info'], 'info má paměť — ptá se jednou');
});

test('publishHostingList pošle převedený seznam, i prázdný a opakovaně stejný', async () => {
  const calls = installBridge();
  assert.equal(await publishHostingList([portalItem(), portalItem({ state: 'creating' })]), true);
  assert.equal(await publishHostingList([portalItem(), portalItem({ state: 'creating' })]), true);
  assert.equal(await publishHostingList([]), true);
  const lists = sent(calls);
  assert.equal(lists.length, 3, 'stejné seznamy odfiltrovává aplikace, ne web');
  assert.deepEqual(lists[0].items.map((item) => item.dsId), ['abcd-efgh-ijkl-mnop']);
  assert.deepEqual(lists[2], { items: [] });
});

test('chyba mostu se nepropaguje', async () => {
  for (const code of ['NOT_SUPPORTED', 'INVALID_PARAMS', 'UNKNOWN_METHOD', 'INTERNAL_ERROR']) {
    resetNativeInfo();
    installBridge({ hosting: async () => { throw { code, message: 'x' }; } });
    assert.equal(await publishHostingList([portalItem()]), false, code);
    assert.equal(await clearHostingList(), false, code);
  }

  // Most odpoví mimo kontrakt, nebo selže už info.
  resetNativeInfo();
  installBridge({ hosting: async () => 'ok' });
  assert.equal(await publishHostingList([portalItem()]), false);

  resetNativeInfo();
  installBridge({ info: () => { throw new Error('boom'); } });
  assert.equal(await publishHostingList([portalItem()]), false);
  assert.equal(await clearHostingList(), false);
});

test('clearHostingList pošle prázdný seznam', async () => {
  const calls = installBridge();
  assert.equal(await clearHostingList(), true);
  assert.deepEqual(sent(calls), [{ items: [] }]);
});

test('clearHostingList nečeká na most déle než limit', async () => {
  assert.equal(HOSTING_CLEAR_TIMEOUT_MS, 1000, 'odhlášení na mostu nestojí déle než sekundu (U61)');

  let release;
  const calls = installBridge({ hosting: () => new Promise((resolve) => { release = () => resolve({}); }) });
  const started = Date.now();
  assert.equal(await clearHostingList({ timeoutMs: 30 }), false);
  assert.ok(Date.now() - started < 500, 'vrátí se po limitu, ne až po odpovědi mostu');
  assert.deepEqual(sent(calls), [{ items: [] }], 'volání odešlo, jen se na ně nečeká');
  release();
});
