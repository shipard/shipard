// Záložky vieweru nad seznamem s počty (#225 D10) — čisté funkce
// `utils/viewerTabs.js` a stav seznamu v adrese dotazu.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  TABS_BOTTOM,
  TABS_TOP,
  tabsPlacement,
  findTab,
  initialTab,
  activeTabAfter,
  countsById,
  tabCount,
  shownTabs,
} from '../../src/utils/viewerTabs.js';
import { listStateQuery } from '../../src/utils/viewerFilters.js';

const TABS = [
  { id: 'conflicts', label: 'Konflikty', hideEmpty: true },
  { id: 'proposed', label: 'S návrhem' },
  { id: 'toChoose', label: 'K výběru' },
  { id: 'other', label: 'Ostatní' },
];

test('umístění: nahoře jen na výslovné přání, jinak pod seznamem', () => {
  assert.equal(tabsPlacement({ placement: 'top' }), TABS_TOP);
  assert.equal(tabsPlacement({ placement: 'bottom' }), TABS_BOTTOM);
  assert.equal(tabsPlacement({}), TABS_BOTTOM, 'meta staršího serveru');
  assert.equal(tabsPlacement({ placement: 'left' }), TABS_BOTTOM);
  assert.equal(tabsPlacement(null), TABS_BOTTOM);
});

test('záložka se hledá podle id jako textu', () => {
  const series = [{ id: 3, label: 'A' }, { id: 4, label: 'B' }];
  assert.equal(findTab(series, '4').label, 'B', 'id z odkazu je text, id řady číslo');
  assert.equal(findTab(series, 4).label, 'B');
  assert.equal(findTab(series, 9), null);
  assert.equal(findTab(series, null), null);
  assert.equal(findTab(null, 3), null);
});

test('výchozí záložka: default z meta, jinak první — jako dosud', () => {
  const series = [{ id: 3, label: 'A' }, { id: 4, label: 'B' }];
  assert.equal(initialTab({ tabs: series, default: 4 }), 4);
  assert.equal(initialTab({ tabs: series, default: 9 }), 3, 'default mimo seznam');
  assert.equal(initialTab({ tabs: series, default: null }), 3);
  assert.equal(initialTab({ tabs: [] }), null, 'viewer bez záložek');
  assert.equal(initialTab(undefined), null);
});

test('výchozí záložka: první neprázdnou vybere server, odkaz ji smí určit', () => {
  const meta = { tabs: TABS, default: null, open: 'firstNonEmpty' };
  assert.equal(initialTab(meta), null, 'první dotaz jde bez záložky');
  assert.equal(initialTab(meta, 'toChoose'), 'toChoose', 'odkaz open_viewer s target.tab');
  assert.equal(initialTab(meta, 'ghost'), null, 'záložku, kterou viewer nemá, odkaz neurčí');

  const series = { tabs: [{ id: 3, label: 'A' }, { id: 4, label: 'B' }], default: 3 };
  assert.equal(initialTab(series, '4'), 4, 'odkaz vítězí nad defaultem a vrací id záložky, ne text z odkazu');
});

test('aktivní záložka po odpovědi: co vybral server, jinak beze změny', () => {
  assert.equal(activeTabAfter(TABS, null, { active: 'toChoose', counts: [] }), 'toChoose');
  assert.equal(activeTabAfter(TABS, 'proposed', { counts: [] }), 'proposed', 'odpověď záložku neurčila');
  assert.equal(activeTabAfter(TABS, 'proposed', { active: 'ghost' }), 'proposed');
  assert.equal(activeTabAfter(TABS, 'proposed', undefined), 'proposed', 'viewer bez počtů');
});

test('počty: seznam z odpovědi jako mapa podle textu id', () => {
  const counts = countsById([{ id: 'proposed', count: 2991 }, { id: 4, count: 0 }, { id: 'bad', count: 'x' }, null]);
  assert.equal(tabCount(counts, 'proposed'), 2991);
  assert.equal(tabCount(counts, 4), 0);
  assert.equal(tabCount(counts, '4'), 0);
  assert.equal(tabCount(counts, 'bad'), null);
  assert.equal(tabCount(counts, 'toChoose'), null, 'záložka bez počtu');

  assert.equal(countsById(undefined), null, 'viewer počty nedává');
  assert.equal(tabCount(null, 'proposed'), null);
});

test('záložka s hideEmpty je vidět, jen když má záznamy nebo je aktivní', () => {
  const ids = (counts, active) => shownTabs(TABS, countsById(counts), active).map(tab => tab.id);

  assert.deepEqual(ids([{ id: 'conflicts', count: 2 }], 'proposed'), ['conflicts', 'proposed', 'toChoose', 'other']);
  assert.deepEqual(ids([{ id: 'conflicts', count: 0 }], 'proposed'), ['proposed', 'toChoose', 'other']);
  assert.deepEqual(
    ids([{ id: 'conflicts', count: 0 }], 'conflicts'),
    ['conflicts', 'proposed', 'toChoose', 'other'],
    'po vyřešení posledního konfliktu záložka pod rukama nezmizí',
  );
  assert.deepEqual(ids(null, null), ['proposed', 'toChoose', 'other'], 'před první odpovědí se neukazuje');
  assert.deepEqual(shownTabs(null, null, null), []);
});

test('stav seznamu v adrese: hledání, skupina, záložka a neprázdné filtry', () => {
  assert.equal(
    listStateQuery({ search: 'a b', viewGroup: 'all', bottomTab: 'toChoose', filters: { map: '7', state: '', note: null } }),
    '&search=a%20b&filter[viewGroup]=all&filter[bottomTab]=toChoose&filter[map]=7',
  );
  assert.equal(listStateQuery({ bottomTab: 0 }), '&filter[bottomTab]=0', 'číselné id 0 je záložka');
  assert.equal(listStateQuery({ search: '', viewGroup: null, bottomTab: null, filters: {} }), '');
  assert.equal(listStateQuery(), '');
});
