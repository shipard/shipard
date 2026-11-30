// Čisté funkce stavového řádku (#128 D5, D7, D9): sloučení položek serveru
// a klienta, řazení, nejhorší tón, rozdíl pro ohlášení, rozložení podle šířky.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  normalizeItem, mergeItems, sortItems, zoneOf, worstTone, diffItems,
  pickLayout, splitOverflow, progressText,
} from '../../src/utils/statusItems.js';

const item = (id, group = 'module', tone = 'info', extra = {}) =>
  ({ id, group, tone, icon: 'info', label: id, text: `${id} text`, ...extra });

const ids = (items) => items.map((i) => i.id);

// ── normalizeItem ─────────────────────────────────────────────────────────

test('normalizeItem: doplní výchozí hodnoty', () => {
  assert.deepEqual(normalizeItem({ id: 'a.b', group: 'module', label: ' A ' }), {
    id: 'a.b', group: 'module', tone: 'info', icon: '', label: 'A', text: '',
    order: 1000, actions: [], progress: null,
  });
});

test('normalizeItem: neznámý tón je info, průběh jen s čísly', () => {
  const out = normalizeItem(item('a.b', 'jobs', 'success', { progress: { done: 3, total: 7, x: 1 } }));
  assert.equal(out.tone, 'info');
  assert.deepEqual(out.progress, { done: 3, total: 7 });
  assert.equal(normalizeItem(item('a.b', 'jobs', 'info', { progress: { done: '3' } })).progress, null);
});

test('normalizeItem: bez id, štítku nebo se špatnou skupinou není položka', () => {
  assert.equal(normalizeItem(null), null);
  assert.equal(normalizeItem('x'), null);
  assert.equal(normalizeItem({ group: 'module', label: 'A' }), null);
  assert.equal(normalizeItem({ id: 'a.b', group: 'module', label: '  ' }), null);
  assert.equal(normalizeItem({ id: 'a.b', group: 'other', label: 'A' }), null);
  assert.equal(normalizeItem({ id: 'a.b', label: 'A' }), null);
});

test('normalizeItem: položka klienta bez skupiny je device', () => {
  assert.equal(normalizeItem({ id: 'client.offline', label: 'Offline' }, 'device').group, 'device');
});

test('normalizeItem: akce, které nejsou objekt, vypadnou', () => {
  const action = { id: 'open', label: 'Open', kind: 'open_panel', target: { panelId: 'x' } };
  assert.deepEqual(normalizeItem(item('a.b', 'module', 'info', { actions: [action, null, 'x'] })).actions, [action]);
});

// ── mergeItems ────────────────────────────────────────────────────────────

test('mergeItems: server + klient v jednom seřazeném seznamu', () => {
  const out = mergeItems(
    [item('core.cronOff', 'dataSource'), item('core.realCopy', 'environment', 'warning')],
    [{ id: 'client.offline', tone: 'warning', label: 'Offline', text: 'x' }],
  );
  assert.deepEqual(ids(out), ['core.realCopy', 'core.cronOff', 'client.offline']);
  assert.equal(out[2].group, 'device');
});

test('mergeItems: skupinu device ze serveru nebere', () => {
  assert.deepEqual(ids(mergeItems([item('srv.printer', 'device'), item('a.b')], [])), ['a.b']);
});

test('mergeItems: shodné id — vyhrává první, server před klientem', () => {
  const out = mergeItems(
    [item('x.y', 'module', 'info', { label: 'server' }), item('x.y', 'module', 'danger', { label: 'dup' })],
    [item('x.y', 'device', 'warning', { label: 'client' })],
  );
  assert.equal(out.length, 1);
  assert.equal(out[0].label, 'server');
});

test('mergeItems: prázdné a chybějící vstupy', () => {
  assert.deepEqual(mergeItems([], []), []);
  assert.deepEqual(mergeItems(null, undefined), []);
  assert.deepEqual(mergeItems([null, 'x', {}], [null]), []);
});

// ── sortItems / zoneOf ────────────────────────────────────────────────────

test('sortItems: skupina → tón → order → id', () => {
  const out = sortItems([
    item('z.device', 'device', 'danger'),
    item('m.b', 'module', 'info', { order: 10 }),
    item('m.a', 'module', 'info', { order: 10 }),
    item('m.late', 'module', 'info', { order: 20 }),
    item('m.danger', 'module', 'danger', { order: 999 }),
    item('m.warning', 'module', 'warning', { order: 999 }),
    item('j.run', 'jobs', 'info', { order: 1 }),
    item('d.ro', 'dataSource', 'warning', { order: 10 }),
    item('e.copy', 'environment', 'info', { order: 10 }),
  ].map((i) => normalizeItem(i)));

  assert.deepEqual(ids(out), [
    'e.copy', 'd.ro', 'm.danger', 'm.warning', 'm.a', 'm.b', 'm.late', 'j.run', 'z.device',
  ]);
});

test('sortItems: nemění vstupní pole', () => {
  const input = [normalizeItem(item('b.b')), normalizeItem(item('a.a'))];
  sortItems(input);
  assert.deepEqual(ids(input), ['b.b', 'a.a']);
});

test('zoneOf: tři zóny řádku', () => {
  assert.equal(zoneOf({ group: 'environment' }), 'left');
  assert.equal(zoneOf({ group: 'dataSource' }), 'left');
  assert.equal(zoneOf({ group: 'module' }), 'left');
  assert.equal(zoneOf({ group: 'jobs' }), 'center');
  assert.equal(zoneOf({ group: 'device' }), 'right');
});

// ── worstTone ─────────────────────────────────────────────────────────────

test('worstTone: danger > warning > info, prázdný seznam null', () => {
  assert.equal(worstTone([]), null);
  assert.equal(worstTone(null), null);
  assert.equal(worstTone([item('a.a')]), 'info');
  assert.equal(worstTone([item('a.a'), item('b.b', 'module', 'warning')]), 'warning');
  assert.equal(worstTone([item('b.b', 'module', 'warning'), item('c.c', 'module', 'danger'), item('a.a')]), 'danger');
});

// ── diffItems ─────────────────────────────────────────────────────────────

test('diffItems: nová položka a zhoršený tón', () => {
  const before = [item('a.a', 'module', 'info'), item('b.b', 'module', 'warning'), item('c.c', 'module', 'danger')];
  const after = [
    item('a.a', 'module', 'warning'), // zhoršení
    item('b.b', 'module', 'info'),    // zlepšení — neohlašuje se
    item('c.c', 'module', 'danger', { text: 'jiný text' }), // beze změny tónu
    item('d.d', 'module', 'info'),    // nová
  ];
  assert.deepEqual(ids(diffItems(before, after)), ['a.a', 'd.d']);
});

test('diffItems: stejný stav a zmizelá položka nic neohlásí', () => {
  const before = [item('a.a'), item('b.b', 'module', 'warning')];
  assert.deepEqual(diffItems(before, before), []);
  assert.deepEqual(diffItems(before, [item('a.a')]), []);
  assert.deepEqual(diffItems(before, []), []);
});

test('diffItems: bez předchozího stavu je nové všechno', () => {
  assert.deepEqual(ids(diffItems(null, [item('a.a'), item('b.b')])), ['a.a', 'b.b']);
});

// ── pickLayout ────────────────────────────────────────────────────────────

const layout = (available, fullWidths) =>
  pickLayout({ available, fullWidths, iconWidth: 24, moreWidth: 32, gap: 8 });

test('pickLayout: bez položek a bez změřené šířky plné štítky', () => {
  assert.deepEqual(layout(500, []), { mode: 'full', visible: 0 });
  assert.deepEqual(layout(NaN, [100, 100]), { mode: 'full', visible: 2 });
  assert.deepEqual(layout(undefined, [100]), { mode: 'full', visible: 1 });
});

test('pickLayout: plné štítky, dokud se vejdou i s mezerami', () => {
  // 100 + 120 + 80 + 2 mezery po 8 = 316
  assert.deepEqual(layout(316, [100, 120, 80]), { mode: 'full', visible: 3 });
  assert.deepEqual(layout(315, [100, 120, 80]), { mode: 'icons', visible: 3 });
});

test('pickLayout: jen ikony, dokud se vejdou všechny', () => {
  // 3 ikony po 24 + 2 mezery = 88
  assert.deepEqual(layout(88, [100, 120, 80]), { mode: 'icons', visible: 3 });
  // „+N“ je širší než ikona: 2 ikony + „+N“ = 96, vejde se jen jedna (64).
  assert.deepEqual(layout(87, [100, 120, 80]), { mode: 'more', visible: 1 });
});

test('pickLayout: „+N“ ubírá ikony po jedné', () => {
  const widths = [100, 100, 100, 100, 100];
  // Všech pět ikon: 5·24 + 4·8 = 152. Pod tím k ikon + „+N“: k·24 + k·8 + 32.
  assert.deepEqual(layout(152, widths), { mode: 'icons', visible: 5 });
  assert.deepEqual(layout(151, widths), { mode: 'more', visible: 3 }); // 4 ikony + „+N“ = 160
  assert.deepEqual(layout(128, widths), { mode: 'more', visible: 3 });
  assert.deepEqual(layout(127, widths), { mode: 'more', visible: 2 });
  assert.deepEqual(layout(64, widths), { mode: 'more', visible: 1 });
  assert.deepEqual(layout(63, widths), { mode: 'more', visible: 0 });
  assert.deepEqual(layout(0, widths), { mode: 'more', visible: 0 });
});

test('pickLayout: jedna položka nikdy nekončí pod „+N“ s ikonou vedle', () => {
  assert.deepEqual(layout(200, [150]), { mode: 'full', visible: 1 });
  assert.deepEqual(layout(100, [150]), { mode: 'icons', visible: 1 });
  assert.deepEqual(layout(10, [150]), { mode: 'more', visible: 0 });
});

// ── splitOverflow ─────────────────────────────────────────────────────────

test('splitOverflow: všechno se vejde', () => {
  const items = [item('a.a'), item('b.b')];
  assert.deepEqual(splitOverflow(items, 2), { shown: items, hidden: [] });
  assert.deepEqual(splitOverflow(items, 5), { shown: items, hidden: [] });
});

test('splitOverflow: pod „+N“ mizí nejdřív klidné stavy, pořadí řádku zůstává', () => {
  const items = [
    item('e.info', 'environment', 'info'),
    item('d.warning', 'dataSource', 'warning'),
    item('m.info', 'module', 'info'),
    item('m.danger', 'module', 'danger'),
    item('x.offline', 'device', 'warning'),
  ];
  const two = splitOverflow(items, 2);
  assert.deepEqual(ids(two.shown), ['d.warning', 'm.danger']);
  assert.deepEqual(ids(two.hidden), ['e.info', 'm.info', 'x.offline']);

  const four = splitOverflow(items, 4);
  assert.deepEqual(ids(four.shown), ['e.info', 'd.warning', 'm.danger', 'x.offline']);
  assert.deepEqual(ids(four.hidden), ['m.info']);
});

test('splitOverflow: nula viditelných — všechno pod „+N“', () => {
  const items = [item('a.a'), item('b.b', 'module', 'danger')];
  assert.deepEqual(ids(splitOverflow(items, 0).hidden), ['a.a', 'b.b']);
  assert.deepEqual(splitOverflow(items, -1).shown, []);
});

// ── progressText ──────────────────────────────────────────────────────────

test('progressText: „3/7“, bez průběhu prázdný řetězec', () => {
  assert.equal(progressText({ progress: { done: 3, total: 7 } }), '3/7');
  assert.equal(progressText({ progress: null }), '');
  assert.equal(progressText(undefined), '');
});
