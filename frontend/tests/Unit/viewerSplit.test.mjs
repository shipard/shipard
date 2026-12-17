import { test } from 'node:test';
import assert from 'node:assert/strict';
import { remToPx, isNarrowViewer, isWideDetail, fitsWideModal } from '../../src/utils/viewerSplit.js';

test('remToPx: rem podle písma kořene', () => {
  assert.equal(remToPx('55rem', 16), 880);
  assert.equal(remToPx('55rem', 20), 1100);
  assert.equal(remToPx('68.75rem', 16), 1100);
  assert.equal(remToPx(' 25rem ', 16), 400);
});

test('remToPx: jiná jednotka, nečíslo a neplatné písmo → NaN', () => {
  assert.ok(Number.isNaN(remToPx('880px', 16)));
  assert.ok(Number.isNaN(remToPx('55', 16)));
  assert.ok(Number.isNaN(remToPx('rem', 16)));
  assert.ok(Number.isNaN(remToPx(null, 16)));
  assert.ok(Number.isNaN(remToPx('55rem', 0)));
  assert.ok(Number.isNaN(remToPx('55rem', NaN)));
});

// Obecné porovnání šířky s prahem (sub-tabulka formuláře). Práh úzkého
// vieweru počítá panelLayout() — panelWidth.test.mjs (#212).
test('isNarrowViewer: hrana prahu — rovná se prahu není úzký', () => {
  assert.equal(isNarrowViewer(879.5, '55rem', 16), true);
  assert.equal(isNarrowViewer(880, '55rem', 16), false);
  assert.equal(isNarrowViewer(880.5, '55rem', 16), false);
});

test('isNarrowViewer: šířky pod a nad prahem při písmu 16 px', () => {
  assert.equal(isNarrowViewer(1280 - 260, '55rem', 16), false);
  assert.equal(isNarrowViewer(1024 - 260, '55rem', 16), true);
  assert.equal(isNarrowViewer(800 - 260, '55rem', 16), true);
});

test('isNarrowViewer: větší písmo posouvá práh', () => {
  // písmo 20 px: práh 55rem je 1100 px
  assert.equal(isNarrowViewer(1280 - 325, '55rem', 20), true);
  assert.equal(isNarrowViewer(1280 - 325, '55rem', 16), false);
});

test('isNarrowViewer: nespočitatelný vstup → ne úzký', () => {
  assert.equal(isNarrowViewer(500, '880px', 16), false);
  assert.equal(isNarrowViewer(500, '55rem', 0), false);
  assert.equal(isNarrowViewer(NaN, '55rem', 16), false);
});

test('isWideDetail: hrana prahu — rovná se prahu je široký', () => {
  assert.equal(isWideDetail(1119.5, '70rem', 16), false);
  assert.equal(isWideDetail(1120, '70rem', 16), true);
  assert.equal(isWideDetail(1120.5, '70rem', 16), true);
});

test('isWideDetail: detail vedle seznamu při písmu 16 px', () => {
  // okno − sidebar 260 px − seznam 400 px (+ čáry)
  assert.equal(isWideDetail(1920 - 693, '70rem', 16), true);
  assert.equal(isWideDetail(2560 - 693, '70rem', 16), true);
  assert.equal(isWideDetail(1440 - 693, '70rem', 16), false);
  // drawer tabulkového seznamu 35rem
  assert.equal(isWideDetail(560, '70rem', 16), false);
});

test('isWideDetail: větší písmo posouvá práh', () => {
  // písmo 20 px: práh 1400 px
  assert.equal(isWideDetail(1227, '70rem', 20), false);
  assert.equal(isWideDetail(1227, '70rem', 16), true);
  assert.equal(isWideDetail(1400, '70rem', 20), true);
});

test('isWideDetail: nespočitatelný vstup → ne široký', () => {
  assert.equal(isWideDetail(2000, '1120px', 16), false);
  assert.equal(isWideDetail(2000, '70rem', 0), false);
  assert.equal(isWideDetail(NaN, '70rem', 16), false);
});

test('fitsWideModal: okno aspoň o okraj širší než nejmenší karta', () => {
  // písmo 16 px: karta 1120 px + okraj 48 px = 1168 px
  assert.equal(fitsWideModal(1440, '70rem', '3rem', 16), true);
  assert.equal(fitsWideModal(1168, '70rem', '3rem', 16), true, 'přesně na hraně se vejde');
  assert.equal(fitsWideModal(1167.5, '70rem', '3rem', 16), false);
  assert.equal(fitsWideModal(1100, '70rem', '3rem', 16), false);
  assert.equal(fitsWideModal(375, '70rem', '3rem', 16), false, 'telefon');
});

test('fitsWideModal: větší písmo posouvá práh i okraj', () => {
  // písmo 20 px: 1400 + 60 = 1460 px
  assert.equal(fitsWideModal(1440, '70rem', '3rem', 20), false);
  assert.equal(fitsWideModal(1460, '70rem', '3rem', 20), true);
});

test('fitsWideModal: nespočitatelný vstup → nevejde se', () => {
  assert.equal(fitsWideModal(2000, '1120px', '3rem', 16), false);
  assert.equal(fitsWideModal(2000, '70rem', '48px', 16), false);
  assert.equal(fitsWideModal(2000, '70rem', '3rem', 0), false);
  assert.equal(fitsWideModal(NaN, '70rem', '3rem', 16), false);
  assert.equal(fitsWideModal(undefined, '70rem', '3rem', 16), false);
});
