import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  AFTER_PAY_KEEP,
  PRINT_PATH_BROWSER,
  PRINT_PATH_JOB,
  PRINT_PATH_NONE,
  afterPayPlan,
  claim,
  createAfterPayMarks,
  drawerRequest,
  markStarted,
  parseMarks,
  receiptPrintPath,
  receiptPrintRequest,
} from '../../../src/miniApps/pos/afterPay.js';

// Co se stane samo po zaplacení (#222 U40, U41, U47, U48) — a že se to nestane dvakrát.

const UUID = '11111111-2222-4333-8444-555555555555';
const OTHER = '99999999-2222-4333-8444-555555555555';
const CASH = { docId: 501, method: 'cash' };
const CARD = { docId: 502, method: 'card' };

function memory(initial = {}) {
  const data = { ...initial };
  return {
    data,
    getItem: (key) => (key in data ? data[key] : null),
    setItem: (key, value) => {
      data[key] = String(value);
    },
  };
}

// --- co spustit ---

test('cesta tisku: tiskárna úlohou, prohlížeč dialogem, aplikace bez tiskárny nijak (U47)', () => {
  assert.equal(receiptPrintPath({ bridge: true, posPrint: true }), 'job');
  assert.equal(receiptPrintPath({ bridge: false, posPrint: false }), 'browser');
  assert.equal(receiptPrintPath({ bridge: true, posPrint: false }), 'none', 'systémový dialog v aplikaci nefunguje');
  // Stránka, která tisknout smí, most má — kdyby to někdo spletl, platí tiskárna.
  assert.equal(receiptPrintPath({ bridge: false, posPrint: true }), 'job');
  assert.deepEqual([PRINT_PATH_JOB, PRINT_PATH_BROWSER, PRINT_PATH_NONE], ['job', 'browser', 'none']);
});

test('tisk Vždy tiskne sám, Na požádání ne (U40)', () => {
  assert.deepEqual(afterPayPlan({ register: { receiptPrint: 'always', openDrawer: false }, result: CASH, printPath: 'job' }), { print: 'job', drawer: false });
  assert.deepEqual(afterPayPlan({ register: { receiptPrint: 'onRequest', openDrawer: false }, result: CASH, printPath: 'job' }), { print: null, drawer: false });
  assert.deepEqual(afterPayPlan({ register: { receiptPrint: 'always', openDrawer: false }, result: CARD, printPath: 'job' }), { print: 'job', drawer: false });
});

test('zásuvka se otevírá jen po hotovosti a jen když to kasa chce (U41)', () => {
  const register = { receiptPrint: 'onRequest', openDrawer: true };

  assert.deepEqual(afterPayPlan({ register, result: CASH, printPath: 'job' }), { print: null, drawer: true });
  assert.deepEqual(afterPayPlan({ register, result: CARD, printPath: 'job' }), { print: null, drawer: false });
  assert.deepEqual(afterPayPlan({ register: { ...register, openDrawer: false }, result: CASH, printPath: 'job' }), { print: null, drawer: false });
  assert.deepEqual(afterPayPlan({ register: { receiptPrint: 'always', openDrawer: true }, result: CASH, printPath: 'job' }), { print: 'job', drawer: true });
});

test('v prohlížeči tiskne Vždy dialogem a zásuvku neotevírá (U48, U51)', () => {
  const register = { receiptPrint: 'always', openDrawer: true };

  assert.deepEqual(afterPayPlan({ register, result: CASH, printPath: 'browser' }), { print: 'browser', drawer: false });
  assert.deepEqual(afterPayPlan({ register, result: CARD, printPath: 'browser' }), { print: 'browser', drawer: false });
  assert.deepEqual(afterPayPlan({ register: { ...register, receiptPrint: 'onRequest' }, result: CASH, printPath: 'browser' }), { print: null, drawer: false });
});

test('aplikace bez tiskárny nespustí nic, ani u Vždy', () => {
  const register = { receiptPrint: 'always', openDrawer: true };

  assert.deepEqual(afterPayPlan({ register, result: CASH, printPath: 'none' }), { print: null, drawer: false });
  assert.deepEqual(afterPayPlan({ register, result: CASH, printPath: undefined }), { print: null, drawer: false });
  for (const printPath of ['job', 'browser']) {
    assert.deepEqual(afterPayPlan({ register: null, result: CASH, printPath }), { print: null, drawer: false });
    assert.deepEqual(afterPayPlan({ register, result: null, printPath }), { print: null, drawer: false });
    assert.deepEqual(afterPayPlan({ register, result: { docId: null, method: 'cash' }, printPath }), { print: null, drawer: false }, 'bez prodejky není co tisknout');
  }
});

test('tiskové úlohy: účtenka prodejky na tiskárnu účtenek, zásuvka', () => {
  assert.deepEqual(receiptPrintRequest(501), { kind: 'print', printId: 'docs.cashRegister.receiptPos', recordId: 501, role: 'receipt' });
  assert.deepEqual(drawerRequest(), { kind: 'drawer', role: 'receipt' });
});

// --- jednou za prodej ---

test('okno, které platilo, spustí automatiku právě jednou', () => {
  const started = markStarted([], UUID);
  assert.deepEqual(started, [{ uuid: UUID, state: 'started' }]);

  const first = claim(started, UUID);
  assert.equal(first.claimed, true);
  assert.deepEqual(first.marks, [{ uuid: UUID, state: 'claimed' }]);

  assert.equal(claim(first.marks, UUID).claimed, false, 'podruhé už ne');
  assert.equal(claim(first.marks, UUID, { own: true }).claimed, false, 'ani když úhradu dokončilo samo');
});

test('okno, které se o zaplacení jen dozvědělo, netiskne', () => {
  assert.deepEqual(claim([], UUID), { claimed: false, marks: [] });
  assert.equal(claim(markStarted([], OTHER), UUID).claimed, false, 'značka jiného prodeje nestačí');
  // Bez značky jen s jistotou, že úhradu dokončilo tohle okno.
  assert.equal(claim([], UUID, { own: true }).claimed, true);
});

test('opakovaná úhrada téhož prodeje značku vyřízeného nevrací', () => {
  const claimed = claim(markStarted([], UUID), UUID).marks;

  assert.equal(markStarted(claimed, UUID), claimed);
  assert.equal(claim(markStarted(claimed, UUID), UUID).claimed, false);
  assert.deepEqual(markStarted([], 'neplatné'), []);
});

test('značky drží jen poslední prodeje a nečitelný obsah je prázdný', () => {
  let marks = [];
  for (let index = 0; index < AFTER_PAY_KEEP + 5; index += 1) {
    marks = markStarted(marks, `${String(index).padStart(8, '0')}-2222-4333-8444-555555555555`);
  }
  assert.equal(marks.length, AFTER_PAY_KEEP);
  assert.equal(marks[0].uuid.startsWith('00000005'), true, 'nejstarší vypadly');

  assert.deepEqual(parseMarks(JSON.stringify(marks)), marks);
  for (const text of ['', 'x', '{}', 'null', '[1, "a", {"uuid": "x", "state": "started"}, {"uuid": "' + UUID + '", "state": "jiný"}]', null, undefined]) {
    assert.deepEqual(parseMarks(text), [], String(text));
  }
});

test('obnovená stránka po ztracené odpovědi vytiskne jednou, po zaplacení už ne', () => {
  const storage = memory();

  // Okno odeslalo úhradu a odpověď se ztratila; stránka se obnovila.
  createAfterPayMarks(storage, 'k').started(UUID);
  const reloaded = createAfterPayMarks(storage, 'k');
  assert.equal(reloaded.claim(UUID), true, 'první výsledek po obnovení tiskne');

  // Další obnovení stránky: prodej je vyřízený.
  assert.equal(createAfterPayMarks(storage, 'k').claim(UUID), false);
  assert.equal(reloaded.claim(UUID), false);

  // Jiné okno téhož prohlížeče na jiném zdroji dat má vlastní klíč.
  assert.equal(createAfterPayMarks(storage, 'jiný').claim(UUID), false);
});

test('prohlížeč bez paměti: okno tiskne jednou, obnovená stránka už ne', () => {
  const broken = {
    getItem: () => {
      throw new Error('denied');
    },
    setItem: () => {
      throw new Error('denied');
    },
  };
  const marks = createAfterPayMarks(broken, 'k');
  marks.started(UUID);

  assert.equal(marks.claim(UUID, { own: true }), true);
  assert.equal(marks.claim(UUID, { own: true }), false, 'totéž okno podruhé ne');
  assert.equal(createAfterPayMarks(broken, 'k').claim(UUID), false, 'obnovená stránka nic neví — raději netiskne');
  assert.equal(createAfterPayMarks(null, 'k').claim(UUID), false);
});
