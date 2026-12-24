import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  PAD_BACKSPACE,
  PAD_CLEAR,
  PAD_DECIMAL,
  PAD_ENTER,
  padDisplay,
  padKeyFromEvent,
  padPress,
} from '../../src/utils/numberPad.js';

// Číselná klávesnice na obrazovce (#222 U27).

/** Postupné stisky nad prázdným číslem. */
function typed(keys, options) {
  return keys.reduce((value, key) => padPress(value, key, options), '');
}

test('číslice se připisují, nula na začátku se neopakuje', () => {
  assert.equal(typed(['1', '2', '5']), '125');
  assert.equal(typed(['0', '0']), '0');
  assert.equal(typed(['0', '7']), '7');
});

test('desetinná čárka jen jednou a prázdné číslo doplní nulou', () => {
  assert.equal(typed([PAD_DECIMAL, '5']), '0.5');
  assert.equal(typed(['1', PAD_DECIMAL, PAD_DECIMAL, '5']), '1.5');
  assert.equal(typed(['1', PAD_DECIMAL]), '1.');
});

test('počet desetinných míst má strop', () => {
  assert.equal(typed(['1', PAD_DECIMAL, '2', '3', '4'], { decimals: 2 }), '1.23');
  assert.equal(typed(['0', PAD_DECIMAL, '1', '2', '5', '9'], { decimals: 3 }), '0.125');
});

test('celé číslo desetinnou čárku nepřijme', () => {
  assert.equal(typed(['4', PAD_DECIMAL, '2'], { decimals: 0 }), '42');
});

test('počet číslic před čárkou má strop, za čárkou se píše dál', () => {
  const options = { maxIntegerDigits: 3, decimals: 2 };
  assert.equal(typed(['1', '2', '3', '4'], options), '123');
  assert.equal(typed(['1', '2', '3', '4', PAD_DECIMAL, '5'], options), '123.5');
});

test('mazání po znaku a celé', () => {
  assert.equal(padPress('1.5', PAD_BACKSPACE), '1.');
  assert.equal(padPress('1.', PAD_BACKSPACE), '1');
  assert.equal(padPress('', PAD_BACKSPACE), '');
  assert.equal(padPress('123.45', PAD_CLEAR), '');
});

test('první stisk nad předvyplněnou hodnotou ji nahradí, mazání ne', () => {
  assert.equal(padPress('2', '5', { replace: true }), '5');
  assert.equal(padPress('2', PAD_DECIMAL, { replace: true }), '0.');
  assert.equal(padPress('12', PAD_BACKSPACE, { replace: true }), '1');
});

test('neznámá klávesa číslo nemění', () => {
  assert.equal(padPress('12', 'a'), '12');
  assert.equal(padPress('12', '10'), '12');
  assert.equal(padPress(null, '3'), '3');
});

test('hardwarová klávesnice: číslice, čárka i tečka, mazání, Enter', () => {
  assert.equal(padKeyFromEvent({ key: '7' }), '7');
  assert.equal(padKeyFromEvent({ key: ',' }), PAD_DECIMAL);
  assert.equal(padKeyFromEvent({ key: '.' }), PAD_DECIMAL);
  assert.equal(padKeyFromEvent({ key: 'Backspace' }), PAD_BACKSPACE);
  assert.equal(padKeyFromEvent({ key: 'Delete' }), PAD_CLEAR);
  assert.equal(padKeyFromEvent({ key: 'Enter' }), PAD_ENTER);
});

test('hardwarová klávesnice: ostatní klávesy a zkratky klávesnici nepatří', () => {
  for (const key of ['a', 'Tab', 'ArrowLeft', 'Escape', ' ', 'F5', '-']) {
    assert.equal(padKeyFromEvent({ key }), null, key);
  }
  assert.equal(padKeyFromEvent({ key: '1', ctrlKey: true }), null);
  assert.equal(padKeyFromEvent({ key: 'v', metaKey: true }), null);
  assert.equal(padKeyFromEvent({ key: '5', altKey: true }), null);
});

test('zobrazení dosazuje oddělovač jazyka', () => {
  assert.equal(padDisplay('1.5', ','), '1,5');
  assert.equal(padDisplay('0.', ','), '0,');
  assert.equal(padDisplay('12', ','), '12');
  assert.equal(padDisplay('1.5', '.'), '1.5');
  assert.equal(padDisplay('', ','), '');
});
