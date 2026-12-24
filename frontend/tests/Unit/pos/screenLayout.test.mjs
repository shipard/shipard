import { test } from 'node:test';
import assert from 'node:assert/strict';
import { hasTwoColumns } from '../../../src/miniApps/pos/screenLayout.js';

// Rozložení prodejní obrazovky (#222 U27).

test('na šířku dva sloupce, na výšku a na telefonu jeden', () => {
  assert.equal(hasTwoColumns(1280, 700, 16), true, 'počítač');
  assert.equal(hasTwoColumns(1024, 700, 16), true, 'tablet na šířku');
  assert.equal(hasTwoColumns(768, 950, 16), false, 'tablet na výšku');
  assert.equal(hasTwoColumns(390, 760, 16), false, 'telefon');
  assert.equal(hasTwoColumns(740, 340, 16), false, 'telefon na šířku je na dva sloupce úzký');
});

test('hrana: šířka přesně na prahu dva sloupce má, čtverec ne', () => {
  assert.equal(hasTwoColumns(768, 600, 16), true);
  assert.equal(hasTwoColumns(767, 600, 16), false);
  assert.equal(hasTwoColumns(800, 800, 16), false);
});

test('práh roste s písmem prohlížeče', () => {
  assert.equal(hasTwoColumns(900, 600, 16), true);
  assert.equal(hasTwoColumns(900, 600, 20), false, '48rem je při 20 px 960 px');
});

test('nezměřená plocha = jeden sloupec', () => {
  assert.equal(hasTwoColumns(undefined, 600, 16), false);
  assert.equal(hasTwoColumns(1000, NaN, 16), false);
  assert.equal(hasTwoColumns(1000, 600, 0), false);
});
