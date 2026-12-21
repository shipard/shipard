import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  remValue,
  pxToRem,
  roundRem,
  panelLimits,
  panelLayout,
  clampPanelWidth,
  dragPanelWidth,
  dragCollapsed,
  keyPanelWidth,
} from '../../src/utils/panelWidth.js';

// Meze seznamu vieweru (#212 U2) — tytéž hodnoty jako konstanty layout
// storu; store s runami v unit testu načíst nejde.
const LIMITS = panelLimits({ defaultWidth: '25rem', min: '20rem', restMin: '30rem' });

// Šířka těla vieweru v px → rozvržení, jak ho počítá Viewer.svelte.
function layoutPx(stored, widthPx, rootFontSize = 16) {
  return panelLayout(stored, pxToRem(widthPx, rootFontSize), LIMITS);
}

test('remValue a pxToRem: převody podle písma kořene', () => {
  assert.equal(remValue('25rem'), 25);
  assert.equal(remValue('68.75rem'), 68.75);
  assert.ok(Number.isNaN(remValue('400px')));
  assert.equal(pxToRem(880, 16), 55);
  assert.equal(pxToRem(1100, 20), 55);
  assert.ok(Number.isNaN(pxToRem(880, 0)));
  assert.ok(Number.isNaN(pxToRem(NaN, 16)));
});

test('roundRem: dvě desetinná místa', () => {
  assert.equal(roundRem(25.004), 25);
  assert.equal(roundRem(25.005), 25.01);
  assert.equal(roundRem(31.4159), 31.42);
});

test('panelLimits: čísla v rem z konstant', () => {
  assert.deepEqual({ ...LIMITS }, { defaultWidth: 25, min: 20, restMin: 30 });
});

test('bez uložené šířky je práh přesně 55rem a seznam 25rem', () => {
  assert.deepEqual(layoutPx(null, 880), { width: 25, narrow: false, max: 25 });
  assert.equal(layoutPx(null, 879).narrow, true, 'o pixel užší je úzký');
  assert.equal(layoutPx(null, 879.5).narrow, true);
  assert.equal(layoutPx(null, 880.5).narrow, false);
  // široký viewer: seznam drží výchozí šířku, strop je polovina
  assert.deepEqual(layoutPx(null, 1632), { width: 25, narrow: false, max: 51 });
});

test('bez uložené šířky: sidebar shell jako před #212', () => {
  // okno − sidebar 260 px, písmo 16 px
  assert.equal(layoutPx(null, 1280 - 260).narrow, false);
  assert.equal(layoutPx(null, 1024 - 260).narrow, true);
  assert.equal(layoutPx(null, 800 - 260).narrow, true);
  // písmo 20 px: sidebar 325 px, práh 1100 px
  assert.equal(layoutPx(null, 1280 - 325, 20).narrow, true);
  assert.equal(layoutPx(null, 1280 - 325, 16).narrow, false);
});

test('uložená 20rem: drawer až pod 50rem', () => {
  assert.deepEqual(panelLayout(20, 50, LIMITS), { width: 20, narrow: false, max: 20 });
  assert.equal(panelLayout(20, 49.9, LIMITS).narrow, true);
  assert.equal(panelLayout(20, 54, LIMITS).narrow, false, 'výchozí šířka by tu už byla úzká');
  assert.deepEqual(panelLayout(20, 52, LIMITS), { width: 20, narrow: false, max: 22 });
});

test('uložená 40rem: celá od 80rem, pak se zužuje až na 25rem, pod 55rem drawer', () => {
  assert.deepEqual(panelLayout(40, 100, LIMITS), { width: 40, narrow: false, max: 50 });
  assert.deepEqual(panelLayout(40, 80, LIMITS), { width: 40, narrow: false, max: 40 });
  assert.deepEqual(panelLayout(40, 70, LIMITS), { width: 35, narrow: false, max: 35 }, 'polovina');
  assert.deepEqual(panelLayout(40, 58, LIMITS), { width: 28, narrow: false, max: 28 }, 'detail 30rem');
  assert.deepEqual(panelLayout(40, 55, LIMITS), { width: 25, narrow: false, max: 25 });
  assert.equal(panelLayout(40, 54, LIMITS).narrow, true);
});

test('strop nedá detailu méně než 30rem, dokud viewer není úzký', () => {
  for (const stored of [null, 20, 22.5, 25, 30, 40, 60, 200]) {
    for (let container = 40; container <= 140; container += 0.5) {
      const { width, narrow, max } = panelLayout(stored, container, LIMITS);
      if (narrow) continue;
      assert.ok(container - width >= 30, `detail ${container - width} (uložená ${stored}, viewer ${container})`);
      assert.ok(container - max >= 30, `strop ${max} (uložená ${stored}, viewer ${container})`);
      assert.ok(width <= container / 2, `nejvýš polovina (uložená ${stored}, viewer ${container})`);
      assert.ok(width >= 20 && width <= max);
    }
  }
});

test('šířka nastavená až po strop viewer neudělá úzkým', () => {
  // puštění táhla na stropě nesmí přepnout detail do draweru
  for (let container = 50; container <= 140; container += 0.5) {
    const { max, narrow } = panelLayout(20, container, LIMITS);
    assert.equal(narrow, false);
    assert.equal(panelLayout(max, container, LIMITS).narrow, false, `viewer ${container}, strop ${max}`);
    assert.equal(panelLayout(max, container, LIMITS).width, max);
  }
});

test('jiná velikost písma kořene dává stejné výsledky v rem', () => {
  for (const [stored, rem] of [[null, 55], [null, 54.9], [40, 70], [40, 58], [20, 50], [20, 49.9]]) {
    assert.deepEqual(layoutPx(stored, rem * 20, 20), layoutPx(stored, rem * 16, 16), `uložená ${stored}, viewer ${rem}rem`);
  }
  assert.deepEqual(layoutPx(40, 1400, 20), { width: 35, narrow: false, max: 35 });
});

test('neplatná uložená šířka = výchozí, pod minimem = minimum', () => {
  for (const stored of [null, undefined, NaN, 0, -5, Infinity]) {
    assert.deepEqual(panelLayout(stored, 100, LIMITS), { width: 25, narrow: false, max: 50 });
  }
  assert.deepEqual(panelLayout(12, 100, LIMITS), { width: 20, narrow: false, max: 50 });
});

test('nezměřený kontejner: šířka bez ořezu, ne úzký', () => {
  for (const container of [0, NaN, -1, undefined]) {
    assert.deepEqual(panelLayout(null, container, LIMITS), { width: 25, narrow: false, max: 25 });
    assert.deepEqual(panelLayout(40, container, LIMITS), { width: 40, narrow: false, max: 40 });
  }
});

test('clampPanelWidth: meze, i když je strop pod minimem', () => {
  assert.equal(clampPanelWidth(10, 20, 50), 20);
  assert.equal(clampPanelWidth(60, 20, 50), 50);
  assert.equal(clampPanelWidth(33.3, 20, 50), 33.3);
  assert.equal(clampPanelWidth(30, 20, 15), 20);
});

test('dragPanelWidth: posun ukazatele v px na rem, v mezích', () => {
  const bounds = { min: 20, max: 50 };
  assert.equal(dragPanelWidth(25, 160, 16, bounds), 35);
  assert.equal(dragPanelWidth(25, -48, 16, bounds), 22);
  assert.equal(dragPanelWidth(25, 160, 20, bounds), 33, 'větší písmo = menší posun v rem');
  assert.equal(dragPanelWidth(25, -400, 16, bounds), 20);
  assert.equal(dragPanelWidth(25, 4000, 16, bounds), 50);
  assert.equal(dragPanelWidth(25, 0, 16, bounds), 25);
  assert.equal(dragPanelWidth(25, 160, 0, bounds), 25, 'neplatné písmo → šířka ze začátku');
});

test('dragCollapsed: poloha ukazatele pod prahem skrytí, bez prahu nikdy (#218 U5)', () => {
  assert.equal(dragCollapsed(25, -320, 16, 10), true, 'ukazatel na 5rem');
  assert.equal(dragCollapsed(25, -240, 16, 10), false, 'přesně na prahu');
  assert.equal(dragCollapsed(25, -100, 16, 10), false);
  assert.equal(dragCollapsed(25, -4000, 16, null), false, 'táhlo bez skrývání');
  assert.equal(dragCollapsed(25, -4000, 16, undefined), false);
  assert.equal(dragCollapsed(25, -4000, 0, 10), false, 'neplatné písmo → neskrývat');
});

test('keyPanelWidth: šipky, Shift, Home, End', () => {
  const bounds = { min: 20, max: 50 };
  assert.equal(keyPanelWidth(25, 'ArrowRight', false, bounds), 26);
  assert.equal(keyPanelWidth(25, 'ArrowLeft', false, bounds), 24);
  assert.equal(keyPanelWidth(25, 'ArrowRight', true, bounds), 30);
  assert.equal(keyPanelWidth(25, 'ArrowLeft', true, bounds), 20);
  assert.equal(keyPanelWidth(20, 'ArrowLeft', false, bounds), 20);
  assert.equal(keyPanelWidth(49.5, 'ArrowRight', false, bounds), 50);
  assert.equal(keyPanelWidth(25, 'Home', false, bounds), 20);
  assert.equal(keyPanelWidth(25, 'End', false, bounds), 50);
  assert.equal(keyPanelWidth(25, 'Enter', false, bounds), null);
  assert.equal(keyPanelWidth(25, 'Tab', false, bounds), null);
});
