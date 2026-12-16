import { test } from 'node:test';
import assert from 'node:assert/strict';
import { contentModalSize, CONTENT_MODAL_EDGE } from '../../src/components/ui/contentModalSize.js';

// Meze jako ve stores/layout.svelte.js (CONTENT_MODAL_LIMITS).
const LIMITS = { minWidth: '70rem', maxWidth: '120rem', maxHeight: '80rem' };

const NORMAL = {
  big: false,
  width: 'clamp(75rem, 80vw, 106.25rem)',
  height: 'clamp(45rem, 88vh, 68.75rem)',
  maxHeight: undefined,
};
const BIG = {
  big: true,
  width: 'min(100vw - var(--shpd-space-lg) * 2, 120rem)',
  height: 'min(100dvh - var(--shpd-space-lg) * 2, 80rem)',
  maxHeight: '100dvh - var(--shpd-space-lg) * 2',
};

test('contentModalSize: okraj velkého modalu je 3rem', () => {
  assert.equal(CONTENT_MODAL_EDGE, '3rem');
});

test('contentModalSize: široké okno → velký modal se stropy', () => {
  assert.deepEqual(contentModalSize(1440, 16, LIMITS), BIG);
  assert.deepEqual(contentModalSize(2560, 16, LIMITS), BIG);
});

test('contentModalSize: hrana okna při písmu 16 px je 1168 px', () => {
  // 70rem + 3rem = 73rem = 1168 px
  assert.deepEqual(contentModalSize(1168, 16, LIMITS), BIG, 'přesně na hraně je velký');
  assert.deepEqual(contentModalSize(1167, 16, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(1100, 16, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(390, 16, LIMITS), NORMAL, 'telefon — fullscreen řeší Modal');
});

test('contentModalSize: větší písmo prohlížeče posouvá hranu', () => {
  // písmo 20 px: 73rem = 1460 px
  assert.deepEqual(contentModalSize(1440, 20, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(1459, 20, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(1460, 20, LIMITS), BIG);
});

test('contentModalSize: velikost nezávisí na ničem jiném než na okně a písmu', () => {
  // Stejný vstup = stejný výsledek: modal se po načtení formuláře nemění.
  assert.deepEqual(contentModalSize(1440, 16, LIMITS), contentModalSize(1440, 16, LIMITS));
});

test('contentModalSize: stropy jdou z mezí', () => {
  const size = contentModalSize(1440, 16, { minWidth: '70rem', maxWidth: '100rem', maxHeight: '60rem' });
  assert.equal(size.width, 'min(100vw - var(--shpd-space-lg) * 2, 100rem)');
  assert.equal(size.height, 'min(100dvh - var(--shpd-space-lg) * 2, 60rem)');
});

test('contentModalSize: nespočitatelný vstup → běžná velikost', () => {
  assert.deepEqual(contentModalSize(0, 16, LIMITS), NORMAL, 'okno ještě nezměřené');
  assert.deepEqual(contentModalSize(NaN, 16, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(undefined, 16, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(1440, 0, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(1440, NaN, LIMITS), NORMAL);
  assert.deepEqual(contentModalSize(1440, 16, undefined), NORMAL);
  assert.deepEqual(contentModalSize(1440, 16, { minWidth: '1120px', maxWidth: '120rem', maxHeight: '80rem' }), NORMAL);
});
