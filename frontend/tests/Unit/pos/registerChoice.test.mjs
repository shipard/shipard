import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import {
  REGISTER_KEY,
  SALE_KEY,
  canSwitchRegister,
  chooseRegister,
  posStorageKey,
  readRememberedRegister,
  readRememberedSale,
  saleUuidFor,
  writeRememberedRegister,
  writeRememberedSale,
} from '../../../src/miniApps/pos/registerChoice.js';

// Výběr kasy a paměť prohlížeče (#222 D4, U17, U24).

const DS = 'abcd-efgh-ijkl-mnop';
const UUID = '11111111-2222-4333-8444-555555555555';
const BAR = { id: 1, name: 'Bar', cashDesk: 'Pokladna' };
const TERRACE = { id: 2, name: 'Terasa', cashDesk: 'Pokladna' };
const SHOP = { id: 3, name: 'Obchod', cashDesk: 'Pokladna 2' };

let data;

beforeEach(() => {
  data = new Map();
  globalThis.localStorage = {
    getItem: (key) => (data.has(key) ? data.get(key) : null),
    setItem: (key, value) => data.set(key, String(value)),
    removeItem: (key) => data.delete(key),
  };
});

// --- pořadí výběru (U24) ---

test('kasa zařízení má přednost a jinou vybrat nejde', () => {
  const offer = { registers: [BAR, TERRACE, SHOP], fixed: 2 };
  assert.deepEqual(chooseRegister(offer, 3), { kind: 'open', id: 2, locked: true });
  assert.equal(canSwitchRegister(offer, true, []), false);
});

test('bez kasy zařízení se otevře naposledy použitá v prohlížeči', () => {
  const offer = { registers: [BAR, TERRACE, SHOP], fixed: null };
  assert.deepEqual(chooseRegister(offer, 3), { kind: 'open', id: 3, locked: false });
});

test('zapamatovaná kasa, která už v nabídce není, se nepoužije', () => {
  assert.deepEqual(chooseRegister({ registers: [BAR, TERRACE], fixed: null }, 3), { kind: 'choose' });
  assert.deepEqual(chooseRegister({ registers: [BAR], fixed: null }, 3), { kind: 'open', id: 1, locked: false });
});

test('jediná kasa se otevře rovnou', () => {
  assert.deepEqual(chooseRegister({ registers: [TERRACE], fixed: null }, null), { kind: 'open', id: 2, locked: false });
});

test('víc kas bez nápovědy = obrazovka s výběrem', () => {
  assert.deepEqual(chooseRegister({ registers: [BAR, TERRACE], fixed: null }, null), { kind: 'choose' });
});

test('bez použitelné kasy obrazovka řekne, kde ji založit', () => {
  assert.deepEqual(chooseRegister({ registers: [], fixed: null }, 1), { kind: 'none' });
  assert.deepEqual(chooseRegister({ registers: [], fixed: 1 }, null), { kind: 'none' });
  assert.deepEqual(chooseRegister(null, null), { kind: 'none' });
});

test('kasa zařízení, kterou nabídka nenese, výběr nezamyká', () => {
  assert.deepEqual(chooseRegister({ registers: [BAR, TERRACE], fixed: 9 }, 1), { kind: 'open', id: 1, locked: false });
});

test('kasu jde přepnout jen s prázdným prodejem a když je z čeho vybírat', () => {
  const offer = { registers: [BAR, TERRACE], fixed: null };
  assert.equal(canSwitchRegister(offer, false, []), true);
  assert.equal(canSwitchRegister(offer, false, [{ key: 'a' }]), false);
  assert.equal(canSwitchRegister({ registers: [BAR], fixed: null }, false, []), false);
  assert.equal(canSwitchRegister(null, false, []), false);
});

// --- prodej prohlížeče (U17) ---

test('prodej, který si prohlížeč pamatuje, patří své kase', () => {
  const fresh = () => 'nové';
  assert.equal(saleUuidFor({ register: 1, uuid: UUID }, 1, fresh), UUID);
  assert.equal(saleUuidFor({ register: 1, uuid: UUID }, 2, fresh), 'nové');
  assert.equal(saleUuidFor(null, 1, fresh), 'nové');
});

// --- paměť prohlížeče ---

test('klíče jsou na dev serveru se zdrojem dat, v produkci bez něj', () => {
  assert.equal(posStorageKey(REGISTER_KEY, DS), `shpd_pos_register:${DS}`);
  assert.equal(posStorageKey(SALE_KEY, null), 'shpd_pos_sale');
});

test('kasa a prodej se pamatují pro zdroj dat zvlášť', () => {
  writeRememberedRegister(DS, 3);
  writeRememberedSale(DS, { register: 3, uuid: UUID, navíc: 'nic' });

  assert.equal(readRememberedRegister(DS), 3);
  assert.deepEqual(readRememberedSale(DS), { register: 3, uuid: UUID });
  assert.equal(data.get(`shpd_pos_sale:${DS}`), JSON.stringify({ register: 3, uuid: UUID }));

  assert.equal(readRememberedRegister('zzzz-zzzz-zzzz-zzzz'), null);
  assert.equal(readRememberedSale(null), null);

  writeRememberedRegister(DS, null);
  writeRememberedSale(DS, null);
  assert.equal(data.size, 0);
});

test('poškozený záznam v úložišti je jako žádný', () => {
  for (const raw of ['', 'abc', '0', '-1', '1.5', '1e3']) {
    data.set(`shpd_pos_register:${DS}`, raw);
    assert.equal(readRememberedRegister(DS), null, raw);
  }
  for (const raw of ['', '{', 'null', '[]', '{"register":1}', '{"register":"1","uuid":"' + UUID + '"}', '{"register":1,"uuid":"abc"}', '{"register":0,"uuid":"' + UUID + '"}']) {
    data.set(`shpd_pos_sale:${DS}`, raw);
    assert.equal(readRememberedSale(DS), null, raw);
  }
});

test('nedostupné úložiště kasu neshodí', () => {
  const broken = () => {
    throw new Error('SecurityError');
  };
  globalThis.localStorage = { getItem: broken, setItem: broken, removeItem: broken };

  assert.equal(readRememberedRegister(DS), null);
  assert.equal(readRememberedSale(DS), null);
  assert.doesNotThrow(() => writeRememberedRegister(DS, 1));
  assert.doesNotThrow(() => writeRememberedSale(DS, { register: 1, uuid: UUID }));
  assert.doesNotThrow(() => writeRememberedSale(DS, null));

  delete globalThis.localStorage;
  assert.equal(readRememberedRegister(DS), null);
  assert.doesNotThrow(() => writeRememberedRegister(DS, 1));
});
