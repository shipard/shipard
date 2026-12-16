import { test } from 'node:test';
import assert from 'node:assert/strict';
import { stackColumns, cellHasText, hasBottomLine } from '../../src/components/form/subtableStack.js';

const col = (id) => ({ id, label: id });
const ITEM = ['order_pos', 'description', 'quantity', 'unit', 'unit_price', 'vat_total'].map(col);
const CONTATION = ['order_pos', 'operation', 'account', 'description', 'acc_side', 'total_price'].map(col);

test('stackColumns: položková sada — pořadí, popis, čísla v původním pořadí', () => {
  const stack = stackColumns(ITEM, 'description');
  assert.equal(stack.first.id, 'order_pos');
  assert.equal(stack.title.id, 'description');
  assert.deepEqual(stack.rest.map(c => c.id), ['quantity', 'unit', 'unit_price', 'vat_total']);
});

test('stackColumns: název uprostřed (kontace) — sloupce před ním jdou na dolní linku', () => {
  const stack = stackColumns(CONTATION, 'description');
  assert.equal(stack.first.id, 'order_pos');
  assert.deepEqual(stack.rest.map(c => c.id), ['operation', 'account', 'acc_side', 'total_price']);
});

test('stackColumns: vrací tytéž objekty sloupců a vstup nemění', () => {
  const columns = ITEM.slice();
  const stack = stackColumns(columns, 'description');
  assert.equal(stack.title, columns[1]);
  assert.equal(stack.rest[0], columns[2]);
  assert.equal(columns.length, 6);
});

test('stackColumns: bez názvu řádku zůstává jedna linka', () => {
  assert.equal(stackColumns(ITEM, null), null);
  assert.equal(stackColumns(ITEM, undefined), null);
  assert.equal(stackColumns(ITEM, ''), null);
  assert.equal(stackColumns(ITEM, 42), null);
});

test('stackColumns: sloupec, který mezi sloupci není', () => {
  assert.equal(stackColumns(ITEM, 'nope'), null);
  assert.equal(stackColumns([], 'description'), null);
  assert.equal(stackColumns(null, 'description'), null);
});

test('stackColumns: název jako první sloupec — není co dát před něj', () => {
  assert.equal(stackColumns(['description', 'quantity', 'unit'].map(col), 'description'), null);
});

test('stackColumns: na dolní linku nic nezbývá', () => {
  assert.equal(stackColumns(['order_pos', 'description'].map(col), 'description'), null);
});

test('cellHasText: řetězec, span a seznam spanů', () => {
  assert.equal(cellHasText('12,00'), true);
  assert.equal(cellHasText({ text: 'ks', class: 'muted' }), true);
  assert.equal(cellHasText([{ text: '' }, { text: 'A', badge: 'info' }]), true);
  assert.equal(cellHasText(0), true);
});

test('cellHasText: prázdná buňka', () => {
  assert.equal(cellHasText(undefined), false);
  assert.equal(cellHasText(null), false);
  assert.equal(cellHasText(''), false);
  assert.equal(cellHasText('  '), false);
  assert.equal(cellHasText({ text: '' }), false);
  assert.equal(cellHasText([]), false);
  assert.equal(cellHasText([{ text: null }]), false);
});

test('hasBottomLine: běžný řádek dolní linku má', () => {
  const { rest } = stackColumns(ITEM, 'description');
  assert.equal(hasBottomLine({ cells: { order_pos: '1', description: 'Služba', quantity: '2' } }, rest), true);
});

test('hasBottomLine: textový řádek (jen pořadí a popis) má jen horní linku', () => {
  const { rest } = stackColumns(ITEM, 'description');
  assert.equal(hasBottomLine({ cells: { order_pos: '3', description: { text: 'Poznámka', class: 'muted' } } }, rest), false);
  assert.equal(hasBottomLine({ cells: {} }, rest), false);
  assert.equal(hasBottomLine({}, rest), false);
  assert.equal(hasBottomLine(null, rest), false);
});
