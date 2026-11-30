import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  mergeWarnings,
  closesAfterTransition,
  withWarnings,
} from '../../src/utils/formWarnings.js';

const overlap = { field: 'places', code: 'place_overlap', message: 'Kancelář 101 je i ve smlouvě 2026-004.' };
const bank = { field: 'partner_bank', code: 'partner_bank_recommended', message: 'Chybí bankovní spojení.' };

test('mergeWarnings: seznamy jdou za sebou v pořadí, v jakém přišly', () => {
  assert.deepEqual(mergeWarnings([bank], [overlap]), [bank, overlap]);
  assert.deepEqual(mergeWarnings([overlap], [bank]), [overlap, bank]);
});

test('mergeWarnings: totéž varování z uložení dat i z přechodu zůstane jednou', () => {
  const fromSave = [overlap, bank];
  const fromTransition = [{ ...overlap }];
  assert.deepEqual(mergeWarnings(fromSave, fromTransition), [overlap, bank]);
});

test('mergeWarnings: duplicita uvnitř jednoho seznamu se také vyřadí', () => {
  assert.deepEqual(mergeWarnings([bank, { ...bank }]), [bank]);
});

test('mergeWarnings: jiný kód se stejným textem zůstane', () => {
  const other = { ...overlap, code: 'place_overlap_draft' };
  assert.deepEqual(mergeWarnings([overlap], [other]), [overlap, other]);
});

test('mergeWarnings: jiné pole se stejným kódem a textem zůstane', () => {
  const other = { ...overlap, field: '_form' };
  assert.deepEqual(mergeWarnings([overlap], [other]), [overlap, other]);
});

test('mergeWarnings: chybějící pole a kód se rovnají null', () => {
  const bare = { message: 'Zkontroluj datum.' };
  const explicit = { field: null, code: null, message: 'Zkontroluj datum.' };
  assert.deepEqual(mergeWarnings([bare], [explicit]), [bare]);
});

test('mergeWarnings: prázdné vstupy dají prázdný seznam', () => {
  assert.deepEqual(mergeWarnings(), []);
  assert.deepEqual(mergeWarnings([]), []);
  assert.deepEqual(mergeWarnings([], []), []);
});

test('mergeWarnings: null, undefined a ne-pole se přeskočí', () => {
  assert.deepEqual(mergeWarnings(null, [bank], undefined), [bank]);
  assert.deepEqual(mergeWarnings('varování', { 0: bank }, 42), []);
});

test('mergeWarnings: položka bez textu se přeskočí', () => {
  const list = [null, 'text', { field: 'x', code: 'y' }, { field: 'x', code: 'y', message: '' }, bank];
  assert.deepEqual(mergeWarnings(list), [bank]);
});

test('mergeWarnings: vstupní seznamy nemění a vrací nové pole', () => {
  const first = [overlap];
  const second = [overlap, bank];
  const merged = mergeWarnings(first, second);
  assert.notEqual(merged, first);
  assert.deepEqual(first, [overlap]);
  assert.deepEqual(second, [overlap, bank]);
  assert.deepEqual(merged, [overlap, bank]);
});

test('closesAfterTransition: přechod bez closeForm formulář nezavírá', () => {
  assert.equal(closesAfterTransition(false, []), false);
  assert.equal(closesAfterTransition(false, [bank]), false);
  assert.equal(closesAfterTransition(undefined, []), false);
  assert.equal(closesAfterTransition(0, []), false);
});

test('closesAfterTransition: closeForm bez varování zavírá', () => {
  assert.equal(closesAfterTransition(true, []), true);
  assert.equal(closesAfterTransition(1, []), true);
  assert.equal(closesAfterTransition(true, null), true);
  assert.equal(closesAfterTransition(true, undefined), true);
});

test('closesAfterTransition: closeForm s varováním nechá formulář otevřený', () => {
  assert.equal(closesAfterTransition(true, [bank]), false);
  assert.equal(closesAfterTransition(1, [overlap, bank]), false);
});

test('withWarnings: sloučená varování nahradí varování odpovědi', () => {
  const record = { id: 7, data: { id: 7 }, warnings: [overlap] };
  assert.deepEqual(withWarnings(record, [bank, overlap]), { id: 7, data: { id: 7 }, warnings: [bank, overlap] });
});

test('withWarnings: prázdná varování = klíč chybí', () => {
  const record = { id: 7, warnings: [] };
  assert.deepEqual(withWarnings(record, []), { id: 7 });
  assert.equal('warnings' in withWarnings({ id: 7 }, []), false);
  assert.equal('warnings' in withWarnings({ id: 7 }, null), false);
});

test('withWarnings: záznam nemění v místě a snese chybějící záznam', () => {
  const record = { id: 7 };
  const result = withWarnings(record, [bank]);
  assert.notEqual(result, record);
  assert.deepEqual(record, { id: 7 });
  assert.deepEqual(withWarnings(null, [bank]), { warnings: [bank] });
  assert.deepEqual(withWarnings(undefined, []), {});
});
