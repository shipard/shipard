import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import {
  panelWidthKey,
  normalizePanelWidth,
  readStoredPanelWidth,
  writeStoredPanelWidth,
} from '../../src/utils/storedPanelWidth.js';

// Šířka seznamu vieweru (#212 U3): klíč a nejmenší šířka v rem.
const BASE_KEY = 'shpd_viewer_list_width';
const MIN = 20;

let data;

function installStorage() {
  data = new Map();
  globalThis.localStorage = {
    getItem: (key) => (data.has(key) ? data.get(key) : null),
    setItem: (key, value) => data.set(key, String(value)),
    removeItem: (key) => data.delete(key),
  };
}

beforeEach(installStorage);

test('klíč: na dev serveru s příponou zdroje dat, v produkci bez', () => {
  assert.equal(panelWidthKey(BASE_KEY, 'abcd-efgh-ijkl-mnop'), 'shpd_viewer_list_width:abcd-efgh-ijkl-mnop');
  assert.equal(panelWidthKey(BASE_KEY, null), BASE_KEY);
  assert.equal(panelWidthKey(BASE_KEY, ''), BASE_KEY);
});

test('bez klíče není nic uloženo (výchozí šířka)', () => {
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), null);
});

test('zápis uloží rem na dvě desetinná místa a čtení je vrátí', () => {
  assert.equal(writeStoredPanelWidth(BASE_KEY, 31.4159, MIN), 31.42);
  assert.equal(data.get(BASE_KEY), '31.42');
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), 31.42);

  assert.equal(writeStoredPanelWidth(BASE_KEY, 40, MIN), 40);
  assert.equal(data.get(BASE_KEY), '40');
});

test('null klíč smaže', () => {
  writeStoredPanelWidth(BASE_KEY, 40, MIN);
  assert.equal(writeStoredPanelWidth(BASE_KEY, null, MIN), null);
  assert.equal(data.has(BASE_KEY), false);
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), null);
});

test('neplatná hodnota v úložišti je jako žádný klíč', () => {
  for (const raw of ['', 'abc', '25rem', 'NaN', 'Infinity', '0', '-12', 'null', '{}']) {
    data.set(BASE_KEY, raw);
    assert.equal(readStoredPanelWidth(BASE_KEY, MIN), null, raw);
  }
});

test('hodnota pod minimem se zvedne na minimum, nad stropem se neořezává', () => {
  data.set(BASE_KEY, '12');
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), 20);
  data.set(BASE_KEY, '19.99');
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), 20);
  data.set(BASE_KEY, '500');
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), 500);
  assert.equal(writeStoredPanelWidth(BASE_KEY, 5, MIN), 20);
  assert.equal(data.get(BASE_KEY), '20');
});

test('zápis neplatné šířky klíč smaže', () => {
  writeStoredPanelWidth(BASE_KEY, 40, MIN);
  assert.equal(writeStoredPanelWidth(BASE_KEY, NaN, MIN), null);
  assert.equal(data.has(BASE_KEY), false);
});

test('šířky různých zdrojů dat se nemíchají', () => {
  const first = panelWidthKey(BASE_KEY, 'aaaa-aaaa-aaaa-aaaa');
  const second = panelWidthKey(BASE_KEY, 'bbbb-bbbb-bbbb-bbbb');
  writeStoredPanelWidth(first, 40, MIN);
  assert.equal(readStoredPanelWidth(first, MIN), 40);
  assert.equal(readStoredPanelWidth(second, MIN), null);
});

test('normalizePanelWidth: čísla i text', () => {
  assert.equal(normalizePanelWidth(25, MIN), 25);
  assert.equal(normalizePanelWidth('25.5', MIN), 25.5);
  assert.equal(normalizePanelWidth(undefined, MIN), null);
  assert.equal(normalizePanelWidth(null, MIN), null);
});

test('nedostupné úložiště nehází: čtení nic, zápis vrátí platnou šířku', () => {
  const broken = () => { throw new Error('SecurityError'); };
  globalThis.localStorage = { getItem: broken, setItem: broken, removeItem: broken };
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), null);
  assert.equal(writeStoredPanelWidth(BASE_KEY, 33, MIN), 33, 'šířka platí pro sezení');
  assert.equal(writeStoredPanelWidth(BASE_KEY, null, MIN), null);

  delete globalThis.localStorage;
  assert.equal(readStoredPanelWidth(BASE_KEY, MIN), null);
  assert.equal(writeStoredPanelWidth(BASE_KEY, 33, MIN), 33);
});
