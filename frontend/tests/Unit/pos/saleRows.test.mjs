import { test } from 'node:test';
import assert from 'node:assert/strict';
import { MAX_QUANTITY_MILLI } from '../../../src/miniApps/pos/money.js';
import {
  MAX_ROWS,
  addEntry,
  buttonAsks,
  editRow,
  entryFromButton,
  fromServerRows,
  mayChangePrice,
  reconcileRows,
  removeRow,
  rowAmount,
  sameRows,
  stepRow,
  toSaveRows,
  totalMinor,
} from '../../../src/miniApps/pos/saleRows.js';

// Řádky prodeje na obrazovce (#222 U19, U20).

const COFFEE = { id: 1, item: 10, text: 'Espresso', unit: 'ks', ask: 'none', price: 45 };
const WEIGHED = { id: 2, item: 11, text: 'Sýr', unit: 'kg', ask: 'quantity', price: 299 };
const OPEN_PRICE = { id: 3, item: 12, text: 'Různé', unit: 'ks', ask: 'price', price: null };
const ASK_PRICE = { id: 4, item: 10, text: 'Espresso', unit: 'ks', ask: 'price', price: 45 };

function sale(...entries) {
  let rows = [];
  entries.forEach((entry, index) => {
    rows = addEntry(rows, entry, `k${index + 1}`).rows;
  });
  return rows;
}

test('tlačítko: na co se ptá', () => {
  assert.equal(buttonAsks(COFFEE), null);
  assert.equal(buttonAsks(WEIGHED), 'quantity');
  assert.equal(buttonAsks(OPEN_PRICE), 'price');
  assert.equal(buttonAsks(ASK_PRICE), 'price');
  // Tlačítko bez ceny se na cenu ptá, ať je nastavené jakkoli.
  assert.equal(buttonAsks({ ...COFFEE, price: null }), 'price');
  assert.equal(buttonAsks({ ...WEIGHED, price: null }), 'price');
});

test('stisk tlačítka přidá jednu jednotku za cenu položky', () => {
  assert.deepEqual(entryFromButton(COFFEE), {
    item: 10, button: 1, text: 'Espresso', unit: 'ks', quantity: 1000, price: 4500, priceSource: 'item',
  });
});

test('cena od obsluhy shodná s cenou položky není cena od obsluhy', () => {
  assert.equal(entryFromButton(ASK_PRICE, { price: 4500 }).priceSource, 'item');
  const cheaper = entryFromButton(ASK_PRICE, { price: 3000 });
  assert.equal(cheaper.price, 3000);
  assert.equal(cheaper.priceSource, 'operator');
  const open = entryFromButton(OPEN_PRICE, { price: 12000 });
  assert.deepEqual([open.price, open.priceSource], [12000, 'operator']);
});

test('opakovaný stisk zvýší množství, jiná položka založí řádek', () => {
  const first = addEntry([], entryFromButton(COFFEE), 'k1');
  assert.deepEqual([first.key, first.merged, first.rows.length], ['k1', false, 1]);

  const second = addEntry(first.rows, entryFromButton(COFFEE), 'k2');
  assert.deepEqual([second.key, second.merged], ['k1', true], 'týká se původního řádku, nový klíč se nepoužil');
  assert.equal(second.rows.length, 1);
  assert.equal(second.rows[0].quantity, 2000);
  assert.notEqual(second.rows, first.rows, 'řádky se nemění na místě');
  assert.equal(first.rows[0].quantity, 1000);

  const third = addEntry(second.rows, entryFromButton(WEIGHED, { quantity: 350 }), 'k3');
  assert.deepEqual(third.rows.map((row) => [row.key, row.quantity]), [['k1', 2000], ['k3', 350]]);
});

test('dotaz na množství přičte zadané množství', () => {
  const rows = sale(entryFromButton(WEIGHED, { quantity: 350 }), entryFromButton(WEIGHED, { quantity: 1250 }));
  assert.equal(rows.length, 1);
  assert.equal(rows[0].quantity, 1600);
});

test('jiný text nebo jiná cena téže položky je nový řádek', () => {
  const rows = sale(
    entryFromButton(COFFEE),
    entryFromButton({ ...COFFEE, id: 9, text: 'Káva s sebou' }),
    entryFromButton(ASK_PRICE, { price: 3000 }),
    entryFromButton(ASK_PRICE, { price: 3000 }),
    entryFromButton(ASK_PRICE, { price: 4500 }),
  );
  assert.deepEqual(
    rows.map((row) => [row.text, row.price, row.quantity]),
    [['Espresso', 4500, 2000], ['Káva s sebou', 4500, 1000], ['Espresso', 3000, 2000]],
  );
});

test('řádek nepřeroste největší množství — vznikne další', () => {
  const full = [{ key: 'k1', ...entryFromButton(COFFEE, { quantity: MAX_QUANTITY_MILLI }) }];
  const added = addEntry(full, entryFromButton(COFFEE), 'k2');
  assert.equal(added.merged, false);
  assert.deepEqual(added.rows.map((row) => row.quantity), [MAX_QUANTITY_MILLI, 1000]);
});

test('plný prodej další řádek nepřijme, zvýšit množství ale jde', () => {
  let rows = [];
  for (let index = 0; index < MAX_ROWS; index++) {
    rows = addEntry(rows, entryFromButton({ ...COFFEE, item: 100 + index }), `k${index}`).rows;
  }
  const refused = addEntry(rows, entryFromButton({ ...COFFEE, item: 999 }), 'kx');
  assert.deepEqual([refused.key, refused.merged, refused.rows.length], [null, false, MAX_ROWS]);
  assert.equal(refused.rows, rows);

  const merged = addEntry(rows, entryFromButton({ ...COFFEE, item: 100 }), 'kx');
  assert.equal(merged.merged, true);
});

test('tlačítka − a +: o jednu jednotku, − u množství 1 řádek odebere', () => {
  const rows = sale(entryFromButton(COFFEE), entryFromButton(WEIGHED, { quantity: 1500 }));

  assert.equal(stepRow(rows, 'k1', 1)[0].quantity, 2000);
  assert.deepEqual(stepRow(rows, 'k1', -1).map((row) => row.key), ['k2']);
  assert.equal(stepRow(rows, 'k2', -1)[1].quantity, 500);
  // 0,5 − 1 by bylo záporné — řádek zmizí.
  assert.deepEqual(stepRow(stepRow(rows, 'k2', -1), 'k2', -1).map((row) => row.key), ['k1']);
  assert.equal(stepRow(rows, 'nic', 1), rows);

  const full = [{ key: 'k1', ...entryFromButton(COFFEE, { quantity: MAX_QUANTITY_MILLI }) }];
  assert.equal(stepRow(full, 'k1', 1), full, '+ se zastaví na největším množství');
});

test('úprava řádku: množství a cena; změněná cena je cena od obsluhy', () => {
  const rows = sale(entryFromButton(COFFEE));

  const more = editRow(rows, 'k1', { quantity: 3500 });
  assert.deepEqual([more[0].quantity, more[0].price, more[0].priceSource], [3500, 4500, 'item']);

  const cheaper = editRow(rows, 'k1', { price: 4000 });
  assert.deepEqual([cheaper[0].price, cheaper[0].priceSource], [4000, 'operator']);

  const same = editRow(rows, 'k1', { price: 4500 });
  assert.equal(same[0].priceSource, 'item', 'stejná cena není změna');

  assert.deepEqual(removeRow(rows, 'k1'), []);
});

test('cenu smí měnit obsluha kasy, která to dovoluje, a u řádku se svou cenou', () => {
  const [item] = sale(entryFromButton(COFFEE));
  const [operator] = sale(entryFromButton(OPEN_PRICE, { price: 12000 }));

  assert.equal(mayChangePrice(item, false), false);
  assert.equal(mayChangePrice(item, true), true);
  assert.equal(mayChangePrice(operator, false), true);
});

test('celkem je součet částek řádků v haléřích', () => {
  const rows = sale(
    entryFromButton(COFFEE),
    entryFromButton(COFFEE),
    entryFromButton(WEIGHED, { quantity: 333 }),
  );
  assert.equal(rowAmount(rows[0]), 9000);
  assert.equal(rowAmount(rows[1]), 9957, '0,333 × 299 = 99,567 → 99,57');
  assert.equal(totalMinor(rows), 18957);
  assert.equal(totalMinor([]), 0);
});

test('tělo uložení: cena jen u řádku s cenou od obsluhy', () => {
  const rows = sale(entryFromButton(COFFEE), entryFromButton(OPEN_PRICE, { price: 9990, quantity: 500 }));
  const searched = { key: 'k3', item: 13, button: null, text: 'Čaj', unit: 'ks', quantity: 1000, price: 3000, priceSource: 'item' };

  assert.deepEqual(toSaveRows([...rows, searched]), [
    { key: 'k1', item: 10, quantity: 1, button: 1 },
    { key: 'k2', item: 12, quantity: 0.5, button: 3, price: 99.9 },
    { key: 'k3', item: 13, quantity: 1 },
  ]);
});

test('řádky ze serveru: haléře, tisíciny, zdroj ceny', () => {
  const rows = fromServerRows([
    { key: 'a', item: 10, button: 1, text: 'Espresso', unit: 'ks', quantity: 2, unitPrice: 45, amount: 90, priceSource: 'item' },
    { key: 'b', item: 12, button: null, text: 'Různé', unit: '', quantity: 0.5, unitPrice: 99.9, amount: 49.95, priceSource: 'operator' },
  ]);
  assert.deepEqual(rows, [
    { key: 'a', item: 10, button: 1, text: 'Espresso', unit: 'ks', quantity: 2000, price: 4500, priceSource: 'item' },
    { key: 'b', item: 12, button: null, text: 'Různé', unit: '', quantity: 500, price: 9990, priceSource: 'operator' },
  ]);
  // Místní částka sedí s částkou ze serveru.
  assert.deepEqual(rows.map(rowAmount), [9000, 4995]);
  assert.deepEqual(fromServerRows(null), []);
});

test('stejné řádky: pořadí, klíč, položka, množství a cena', () => {
  const rows = sale(entryFromButton(COFFEE), entryFromButton(WEIGHED, { quantity: 350 }));

  assert.equal(sameRows(rows, rows.map((row) => ({ ...row, text: 'jiný text' }))), true, 'text potvrzuje server');
  assert.equal(sameRows(rows, [...rows].reverse()), false);
  assert.equal(sameRows(rows, [rows[0]]), false);
  assert.equal(sameRows(rows, stepRow(rows, 'k1', 1)), false);
  assert.equal(sameRows(rows, editRow(rows, 'k1', { price: 4000 })), false);
  assert.equal(sameRows([], []), true);
});

test('po uložení platí text, jednotka a cena ze serveru', () => {
  const sent = sale(entryFromButton(COFFEE));
  // Položka mezitím zdražila a tlačítko se přejmenovalo — server to ví.
  const server = [{ ...sent[0], text: 'Espresso velké', price: 5000 }];

  assert.deepEqual(reconcileRows(sent, sent, server), server);
});

test('co obsluha změnila až po odeslání, potvrzení nepřepíše', () => {
  const sent = sale(entryFromButton(COFFEE), entryFromButton(OPEN_PRICE, { price: 12000 }));
  const server = sent.map((row) => ({ ...row }));
  // Mezitím: + na prvním řádku, nová cena druhého a třetí řádek navíc.
  let local = stepRow(sent, 'k1', 1);
  local = editRow(local, 'k2', { price: 11000 });
  local = addEntry(local, entryFromButton(WEIGHED, { quantity: 200 }), 'k3').rows;

  const after = reconcileRows(local, sent, server);

  assert.equal(after[0].quantity, 2000);
  assert.deepEqual([after[1].price, after[1].priceSource], [11000, 'operator']);
  assert.equal(after[2].key, 'k3', 'řádek, který server ještě nezná, zůstává');
  assert.equal(sameRows(after, server), false, 'je co ukládat dál');
});
