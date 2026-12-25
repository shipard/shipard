import { test } from 'node:test';
import assert from 'node:assert/strict';
import { canOpenSale, hasReceipt, receiptBadge, saleTime, salesFromResponse } from '../../../src/miniApps/pos/todaySales.js';

// Dnešní prodeje kasy (#222 U42).

const SALE = { uuid: 'u1', completedAt: '2026-12-24 18:30:05', docId: 501, docNumber: 'PR-2600001', amount: 46, method: 'cash', receipt: 'ok' };
const ok = (sales, more = false) => ({ success: true, data: { date: '2026-12-24', sales, more } });

test('odpověď sales: čas, číslo, částka v haléřích, úhrada a stav prodejky', () => {
  const state = salesFromResponse(ok([SALE, { ...SALE, uuid: 'u2', method: 'card', amount: 45.5, receipt: 'cancelled' }], true));

  assert.equal(state.status, 'ready');
  assert.equal(state.more, true);
  assert.deepEqual(state.sales[0], { uuid: 'u1', time: '18:30', docId: 501, docNumber: 'PR-2600001', amountMinor: 4600, method: 'cash', receipt: 'ok' });
  assert.deepEqual([state.sales[1].method, state.sales[1].amountMinor, state.sales[1].receipt], ['card', 4550, 'cancelled']);
});

test('odpověď sales: chyba, vypršelé přihlášení a tvar mimo kontrakt', () => {
  assert.deepEqual(salesFromResponse({ success: false, error: { code: 'NETWORK_ERROR' } }), { status: 'failed', sales: [], more: false });
  assert.deepEqual(salesFromResponse({ success: true, data: {} }), { status: 'failed', sales: [], more: false });
  assert.equal(salesFromResponse(null).status, 'expired');
  assert.deepEqual(salesFromResponse(ok([])), { status: 'ready', sales: [], more: false });
  assert.deepEqual(salesFromResponse(ok([null, { docId: 1 }, SALE])).sales.map((sale) => sale.uuid), ['u1'], 'řádek bez UUID se zahodí');
});

test('prodej bez prodejky a se stavem, kterému okno nerozumí', () => {
  const [missing, unknown] = salesFromResponse(ok([
    { ...SALE, docId: null, docNumber: null, receipt: 'missing' },
    { ...SALE, uuid: 'u3', receipt: 'něco nového', docNumber: '' },
  ])).sales;

  assert.deepEqual([missing.docId, missing.docNumber, missing.receipt], [null, null, 'missing']);
  assert.deepEqual([hasReceipt(missing), canOpenSale(missing)], [false, false]);
  assert.deepEqual([unknown.receipt, unknown.docNumber], ['edited', null]);
  assert.equal(hasReceipt(unknown), false, 'neznámý stav účtenku nemá');
});

test('účtenku má prodejka V pořádku a stornovaná (U52), otevřít jde každou, která existuje', () => {
  const of = (receipt) => salesFromResponse(ok([{ ...SALE, receipt }])).sales[0];

  assert.deepEqual(['ok', 'cancelled', 'deleted', 'edited'].map((receipt) => hasReceipt(of(receipt))), [true, true, false, false]);
  assert.deepEqual(['ok', 'cancelled', 'deleted', 'edited'].map((receipt) => canOpenSale(of(receipt))), [true, true, true, true]);
  assert.deepEqual(['ok', 'cancelled', 'deleted', 'edited', 'missing'].map((receipt) => receiptBadge({ receipt })), [null, 'cancelled', 'trash', 'edit', 'warning']);
});

test('čas prodeje je místní čas zdroje dat, jak ho poslal server', () => {
  assert.equal(saleTime('2026-12-24 08:05:09'), '08:05');
  assert.equal(saleTime('2026-12-24T23:59:59'), '23:59');
  for (const value of ['', null, undefined, '18:30', 'včera']) assert.equal(saleTime(value), '', String(value));
});
