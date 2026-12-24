import { test } from 'node:test';
import assert from 'node:assert/strict';
import { afterRowSaved } from '../../src/components/form/subtableDialog.js';

const NEW = { hasDocStates: false, wasNew: true, hasSubtables: false };
const EXISTING = { hasDocStates: false, wasNew: false, hasSubtables: false };

test('afterRowSaved: nový řádek se po Přidat zavírá, se stavy i bez nich', () => {
  assert.equal(afterRowSaved({ id: 5 }, NEW), 'close');
  assert.equal(afterRowSaved({ id: 5 }, { ...NEW, hasDocStates: true }), 'close');
});

test('afterRowSaved: existující řádek bez stavů se po Uložit zavírá, se stavy zůstává', () => {
  assert.equal(afterRowSaved({ id: 5 }, EXISTING), 'close');
  assert.equal(afterRowSaved({ id: 5 }, { ...EXISTING, hasDocStates: true }), 'keep');
});

test('afterRowSaved: nový řádek se sub-tabulkou zůstává otevřený na uloženém záznamu', () => {
  assert.equal(afterRowSaved({ id: 5 }, { ...NEW, hasSubtables: true }), 'stayOnSaved');
  assert.equal(afterRowSaved({ id: 5 }, { ...NEW, hasDocStates: true, hasSubtables: true }), 'stayOnSaved');
});

test('afterRowSaved: existující řádek se sub-tabulkou se po Uložit zavírá jako každý jiný', () => {
  assert.equal(afterRowSaved({ id: 5 }, { ...EXISTING, hasSubtables: true }), 'close');
});

test('afterRowSaved: varování dialog nezavře — nový řádek zůstane na uloženém záznamu', () => {
  const warned = { id: 5, warnings: [{ field: 'zip', message: 'x' }] };
  assert.equal(afterRowSaved(warned, NEW), 'stayOnSaved');
  assert.equal(afterRowSaved(warned, EXISTING), 'keep');
  assert.equal(afterRowSaved({ id: 5, warnings: [] }, NEW), 'close');
});

test('afterRowSaved: bez id uloženého záznamu není na čem zůstat', () => {
  assert.equal(afterRowSaved({}, { ...NEW, hasSubtables: true }), 'close');
  assert.equal(afterRowSaved({ warnings: [{ message: 'x' }] }, NEW), 'keep');
});

test('afterRowSaved: chybějící info se chová jako formulář bez stavů', () => {
  assert.equal(afterRowSaved({ id: 5 }, undefined), 'close');
  assert.equal(afterRowSaved(null, null), 'close');
});
