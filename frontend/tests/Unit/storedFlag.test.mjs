import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readStoredFlag, writeStoredFlag } from '../../src/utils/storedFlag.js';

// Klíče voleb skrytého náhledu přílohy (#202 D167, U14) — detail a formulář
// se nesmějí ovlivňovat.
const DETAIL_KEY = 'shpd_att_preview_hidden';
const FORM_KEY = 'shpd_att_form_preview_hidden';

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

test('bez uložené hodnoty je příznak vypnutý', () => {
  assert.equal(readStoredFlag(DETAIL_KEY), false);
});

test('zapnutý příznak se uloží jako 1 a přečte zpět', () => {
  writeStoredFlag(DETAIL_KEY, true);
  assert.equal(data.get(DETAIL_KEY), '1');
  assert.equal(readStoredFlag(DETAIL_KEY), true);
});

test('vypnutí klíč odstraní', () => {
  writeStoredFlag(DETAIL_KEY, true);
  writeStoredFlag(DETAIL_KEY, false);
  assert.equal(data.has(DETAIL_KEY), false);
  assert.equal(readStoredFlag(DETAIL_KEY), false);
});

test('jiná hodnota než 1 je vypnuto', () => {
  data.set(DETAIL_KEY, 'true');
  assert.equal(readStoredFlag(DETAIL_KEY), false);
});

test('volba formuláře a detailu jsou nezávislé (U14)', () => {
  writeStoredFlag(FORM_KEY, true);
  assert.equal(readStoredFlag(FORM_KEY), true);
  assert.equal(readStoredFlag(DETAIL_KEY), false);

  writeStoredFlag(DETAIL_KEY, true);
  writeStoredFlag(FORM_KEY, false);
  assert.equal(readStoredFlag(DETAIL_KEY), true);
  assert.equal(readStoredFlag(FORM_KEY), false);
});

test('nedostupné úložiště nepadá — čtení vypnuto, zápis se zahodí', () => {
  globalThis.localStorage = {
    getItem: () => { throw new Error('denied'); },
    setItem: () => { throw new Error('denied'); },
    removeItem: () => { throw new Error('denied'); },
  };
  assert.equal(readStoredFlag(FORM_KEY), false);
  assert.doesNotThrow(() => writeStoredFlag(FORM_KEY, true));
  assert.doesNotThrow(() => writeStoredFlag(FORM_KEY, false));
});
