import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import {
  SIDEBAR_WIDTH_KEY,
  SIDEBAR_HIDDEN_KEY,
  STRIP_DRAG_THRESHOLD,
  sidebarLimits,
  sidebarLayout,
  stripDragState,
  readSidebarPanel,
  writeSidebarHidden,
  writeSidebarWidth,
} from '../../src/utils/sidebarPanel.js';
import { dragCollapsed, dragPanelWidth } from '../../src/utils/panelWidth.js';

// Meze sidebaru (#218 D219) — tytéž řetězce jako konstanty layout storu.
const LIMITS = sidebarLimits({ defaultWidth: '16.25rem', min: '12.5rem', max: '25rem' });
const DS = 'abcd-efgh-ijkl-mnop';

let data;

function installStorage() {
  data = new Map();
  globalThis.localStorage = {
    getItem: (key) => (data.has(key) ? data.get(key) : null),
    setItem: (key, value) => data.set(key, String(value)),
    removeItem: (key) => data.delete(key),
  };
}

beforeEach(installStorage);

test('meze: čísla v rem, práh skrytí je polovina minima', () => {
  assert.deepEqual({ ...LIMITS }, { defaultWidth: 16.25, min: 12.5, max: 25, collapseBelow: 6.25 });
});

// --- kreslená šířka (U5) ---

test('bez uložené šířky platí výchozí, strop táhla je největší šířka', () => {
  assert.deepEqual(sidebarLayout(null, 120, LIMITS), { width: 16.25, max: 25 });
  assert.deepEqual(sidebarLayout(NaN, 120, LIMITS), { width: 16.25, max: 25 });
  assert.deepEqual(sidebarLayout(0, 120, LIMITS), { width: 16.25, max: 25 });
});

test('uložená šířka se kreslí, mimo meze se sevře', () => {
  assert.equal(sidebarLayout(20, 120, LIMITS).width, 20);
  assert.equal(sidebarLayout(8, 120, LIMITS).width, 12.5);
  assert.equal(sidebarLayout(40, 120, LIMITS).width, 25);
});

test('úzké okno: strop je polovina okna a uložená širší šířka se jen kreslí užší', () => {
  // Okno těsně nad breakpointem shellu (48rem): polovina je 24rem.
  assert.deepEqual(sidebarLayout(25, 48, LIMITS), { width: 24, max: 24 });
  assert.deepEqual(sidebarLayout(25, 40, LIMITS), { width: 20, max: 20 });
  // Užší než polovina okna se neořezává.
  assert.deepEqual(sidebarLayout(14, 40, LIMITS), { width: 14, max: 20 });
  // Po rozšíření okna se uložená šířka vrátí — ořez nic nepřepsal.
  assert.equal(sidebarLayout(25, 120, LIMITS).width, 25);
});

test('strop nikdy neklesne pod minimum', () => {
  assert.deepEqual(sidebarLayout(20, 20, LIMITS), { width: 12.5, max: 12.5 });
});

test('nezměřené okno: šířka bez ořezu oknem', () => {
  for (const windowWidth of [0, NaN, -1, undefined]) {
    assert.deepEqual(sidebarLayout(25, windowWidth, LIMITS), { width: 25, max: 25 });
    assert.deepEqual(sidebarLayout(null, windowWidth, LIMITS), { width: 16.25, max: 25 });
  }
});

// --- skrytí tažením hrany (U5) ---

test('tažení hrany: pod polovinou minima skryto, mezi polovinou a minimem na minimu', () => {
  const bounds = { min: LIMITS.min, max: 25 };
  const start = 16.25;
  // Ukazatel na 10rem (posun −6.25rem = −100 px): pod minimem, nad polovinou.
  assert.equal(dragCollapsed(start, -100, 16, LIMITS.collapseBelow), false);
  assert.equal(dragPanelWidth(start, -100, 16, bounds), 12.5);
  // Ukazatel na 5rem (posun −180 px): pod polovinou minima.
  assert.equal(dragCollapsed(start, -180, 16, LIMITS.collapseBelow), true);
  // Přesně na prahu skrytý není.
  assert.equal(dragCollapsed(start, -160, 16, LIMITS.collapseBelow), false);
});

test('tažení hrany: návrat nad polovinu minima sidebar v témže tažení zase ukáže', () => {
  const start = 16.25;
  const steps = [-40, -180, -240, -150, 0].map((delta) => dragCollapsed(start, delta, 16, LIMITS.collapseBelow));
  assert.deepEqual(steps, [false, true, true, false, false]);
});

test('tažení hrany: větší písmo kořene posouvá práh s ním', () => {
  // 5rem při písmu 20 px = 100 px od hrany okna; start 16.25rem = 325 px.
  assert.equal(dragCollapsed(16.25, -225, 20, LIMITS.collapseBelow), true);
  assert.equal(dragCollapsed(16.25, -180, 20, LIMITS.collapseBelow), false);
});

test('tažení hrany bez prahu neskrývá (seznam vieweru)', () => {
  assert.equal(dragCollapsed(25, -4000, 16, null), false);
  assert.equal(dragCollapsed(25, -4000, 16, undefined), false);
  assert.equal(dragCollapsed(25, -4000, 0, 6.25), false, 'neplatné písmo kořene');
});

// --- tažení z proužku (U5) ---

test('proužek: stisk bez pohybu a pohyb do prahu sidebar neukáže (klik)', () => {
  const bounds = { min: LIMITS.min, max: 25 };
  assert.equal(STRIP_DRAG_THRESHOLD, 0.25);
  assert.equal(stripDragState(0, 4, 16, bounds).shown, false);
  assert.equal(stripDragState(4, 8, 16, bounds).shown, false, 'přesně 0.25rem ještě ne');
  assert.equal(stripDragState(-30, 0, 16, bounds).shown, false, 'pohyb doleva');
});

test('proužek: pohyb doprava ukáže sidebar v šířce podle ukazatele, nejméně na minimu', () => {
  const bounds = { min: LIMITS.min, max: 25 };
  assert.deepEqual(stripDragState(5, 9, 16, bounds), { shown: true, width: 12.5 });
  assert.deepEqual(stripDragState(316, 320, 16, bounds), { shown: true, width: 20 });
  assert.deepEqual(stripDragState(796, 800, 16, bounds), { shown: true, width: 25 });
  // Strop podle okna dává volající v `max`.
  assert.deepEqual(stripDragState(796, 800, 16, { min: LIMITS.min, max: 20 }), { shown: true, width: 20 });
});

test('proužek: návrat ukazatele zpět sidebar zase schová', () => {
  const bounds = { min: LIMITS.min, max: 25 };
  const shown = [0, 100, 320, 3, 0].map((delta) => stripDragState(delta, delta + 4, 16, bounds).shown);
  assert.deepEqual(shown, [false, true, true, false, false]);
});

test('proužek: neplatné písmo kořene nic neukáže', () => {
  assert.equal(stripDragState(300, 304, 0, { min: 12.5, max: 25 }).shown, false);
});

// --- uložení (D221, U6) ---

test('bez klíčů je sidebar připnutý ve výchozí šířce', () => {
  assert.deepEqual(readSidebarPanel(DS, LIMITS), { hidden: false, width: null });
});

test('skrytí se uloží jako 1 a připnutí klíč smaže', () => {
  assert.equal(writeSidebarHidden(DS, true), true);
  assert.equal(data.get(`${SIDEBAR_HIDDEN_KEY}:${DS}`), '1');
  assert.equal(readSidebarPanel(DS, LIMITS).hidden, true);

  assert.equal(writeSidebarHidden(DS, false), false);
  assert.equal(data.has(`${SIDEBAR_HIDDEN_KEY}:${DS}`), false);
  assert.equal(readSidebarPanel(DS, LIMITS).hidden, false);
});

test('šířka se uloží v rem a výchozí šířka klíč smaže', () => {
  assert.equal(writeSidebarWidth(DS, 20.126, LIMITS), 20.13);
  assert.equal(data.get(`${SIDEBAR_WIDTH_KEY}:${DS}`), '20.13');
  assert.equal(readSidebarPanel(DS, LIMITS).width, 20.13);

  assert.equal(writeSidebarWidth(DS, null, LIMITS), null);
  assert.equal(data.has(`${SIDEBAR_WIDTH_KEY}:${DS}`), false);
});

test('šířka mimo meze se uloží sevřená', () => {
  assert.equal(writeSidebarWidth(DS, 5, LIMITS), 12.5);
  assert.equal(writeSidebarWidth(DS, 60, LIMITS), 25);
});

test('skrytí šířku nemění — po znovuzobrazení má sidebar poslední šířku', () => {
  writeSidebarWidth(DS, 21, LIMITS);
  writeSidebarHidden(DS, true);
  assert.deepEqual(readSidebarPanel(DS, LIMITS), { hidden: true, width: 21 });
  writeSidebarHidden(DS, false);
  assert.deepEqual(readSidebarPanel(DS, LIMITS), { hidden: false, width: 21 });
  assert.equal(sidebarLayout(readSidebarPanel(DS, LIMITS).width, 120, LIMITS).width, 21);
});

test('jiný zdroj dat má výchozí stav; produkce klíče bez přípony', () => {
  writeSidebarHidden(DS, true);
  writeSidebarWidth(DS, 22, LIMITS);
  assert.deepEqual(readSidebarPanel('zzzz-zzzz-zzzz-zzzz', LIMITS), { hidden: false, width: null });
  assert.deepEqual(readSidebarPanel(null, LIMITS), { hidden: false, width: null });

  writeSidebarHidden(null, true);
  writeSidebarWidth(null, 18, LIMITS);
  assert.equal(data.get(SIDEBAR_HIDDEN_KEY), '1');
  assert.equal(data.get(SIDEBAR_WIDTH_KEY), '18');
});

test('nedostupné úložiště: nic neshodí, volba platí pro sezení', () => {
  globalThis.localStorage = {
    getItem: () => { throw new Error('denied'); },
    setItem: () => { throw new Error('denied'); },
    removeItem: () => { throw new Error('denied'); },
  };
  assert.deepEqual(readSidebarPanel(DS, LIMITS), { hidden: false, width: null });
  assert.equal(writeSidebarHidden(DS, true), true);
  assert.equal(writeSidebarWidth(DS, 20, LIMITS), 20);
});
