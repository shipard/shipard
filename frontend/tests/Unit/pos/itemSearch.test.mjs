import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  SEARCH_MAX_LENGTH,
  canSearch,
  createItemSearch,
  itemAsButton,
  scanGate,
  scanOutcome,
  searchText,
} from '../../../src/miniApps/pos/itemSearch.js';
import { addEntry, buttonAsks, entryFromButton, toSaveRows } from '../../../src/miniApps/pos/saleRows.js';

// Hledání položek a čtečka (#222 U25, U26): co s načteným kódem, položka
// z hledání jako řádek prodeje a běh hledání, který nepustí starý výsledek
// přes nový.

const COFFEE = { id: 10, code: 'KAVA', name: 'Káva', unit: 'ks', price: 45, available: true, reason: null };
const FREE = { id: 11, code: 'RUZNE', name: 'Různé zboží', unit: 'ks', price: null, available: true, reason: null };
const OLD = { id: 12, code: 'STARE', name: 'Staré zboží', unit: 'ks', price: 10, available: false, reason: 'položka je v archivu' };

test('hledaný text je bez řídicích znaků, okrajových mezer a v mezi délky', () => {
  assert.equal(searchText('  ká\tva \r\n'), 'ká va');
  assert.equal(searchText('8594000123456\n'), '8594000123456');
  assert.equal(searchText(null), '');
  assert.equal(searchText(42), '');
  assert.equal(Array.from(searchText('č'.repeat(SEARCH_MAX_LENGTH + 10))).length, SEARCH_MAX_LENGTH);
});

test('textem se hledá od dvou znaků', () => {
  assert.equal(canSearch(''), false);
  assert.equal(canSearch('k'), false);
  assert.equal(canSearch('ká'), true);
});

test('položka z hledání se přidá jako řádek bez tlačítka a slučuje se', () => {
  const button = itemAsButton(COFFEE);
  assert.equal(buttonAsks(button), null);

  let { rows } = addEntry([], entryFromButton(button), 'a');
  ({ rows } = addEntry(rows, entryFromButton(button), 'b'));
  assert.equal(rows.length, 1, 'stejná položka, text i cena = jeden řádek (U19)');
  assert.equal(rows[0].quantity, 2000);
  assert.deepEqual(toSaveRows(rows), [{ key: 'a', item: 10, quantity: 2 }], 'bez tlačítka a bez ceny — cenu určí server');
});

test('položka bez ceny se ptá na cenu a cena jde na server jako cena od obsluhy', () => {
  const button = itemAsButton(FREE);
  assert.equal(buttonAsks(button), 'price');

  const { rows } = addEntry([], entryFromButton(button, { price: 12050 }), 'a');
  assert.deepEqual(toSaveRows(rows), [{ key: 'a', item: 11, quantity: 1, price: 120.5 }]);
});

test('jediná prodejná shoda kódu se přidá', () => {
  assert.deepEqual(scanOutcome({ items: [COFFEE], more: false }), { kind: 'add', item: COFFEE });
  // Stará položka v archivu se stejným EAN přidání nebrání.
  assert.deepEqual(scanOutcome({ items: [COFFEE, OLD] }), { kind: 'add', item: COFFEE });
});

test('jediná neprodejná shoda řekne důvod', () => {
  assert.deepEqual(scanOutcome({ items: [OLD] }), { kind: 'unavailable', item: OLD });
});

test('víc shod nebo žádná otevře hledání', () => {
  assert.deepEqual(scanOutcome({ items: [] }), { kind: 'search' });
  assert.deepEqual(scanOutcome({ items: [COFFEE, FREE] }), { kind: 'search' });
  assert.deepEqual(scanOutcome({ items: [OLD, { ...OLD, id: 13 }] }), { kind: 'search' });
  assert.deepEqual(scanOutcome({ items: [COFFEE], more: true }), { kind: 'search' }, 'neúplný výsledek není jediná shoda');
  assert.deepEqual(scanOutcome(null), { kind: 'search' });
  assert.deepEqual(scanOutcome({ items: 'x' }), { kind: 'search' });
});

test('čtečka přidává jen na kase s hledáním, která jde ukládat, a mimo dialog', () => {
  assert.equal(scanGate({ searchEnabled: true, blocked: false, dialogOpen: false }), 'ok');
  assert.equal(scanGate({ searchEnabled: false, blocked: false, dialogOpen: false }), 'off');
  assert.equal(scanGate({ searchEnabled: false, blocked: true, dialogOpen: true }), 'off', 'kasa bez hledání na čtečku nereaguje vůbec');
  assert.equal(scanGate({ searchEnabled: true, blocked: true, dialogOpen: true }), 'blocked');
  assert.equal(scanGate({ searchEnabled: true, blocked: false, dialogOpen: true }), 'dialog');
});

// --- běh hledání ----------------------------------------------------------

function harness({ delay = 250 } = {}) {
  const states = [];
  const calls = [];
  const timers = [];
  const search = createItemSearch({
    delay,
    onState: (state) => states.push(state),
    search: (text) =>
      new Promise((resolve, reject) => {
        calls.push({ text, resolve, reject });
      }),
    setTimer: (fn, ms) => {
      const timer = { fn, ms, cleared: false };
      timers.push(timer);
      return timer;
    },
    clearTimer: (timer) => {
      timer.cleared = true;
    },
  });
  const fire = () => timers.filter((timer) => !timer.cleared && !timer.fired).forEach((timer) => ((timer.fired = true), timer.fn()));
  const tick = () => new Promise((resolve) => setImmediate(resolve));
  return { search, states, calls, timers, fire, tick, last: () => states[states.length - 1] };
}

const ok = (items, more = false) => ({ success: true, data: { items, more } });

test('psaní se zdrží a hledá se jen poslední text', async () => {
  const h = harness();
  h.search.type('ká');
  h.search.type('káv');
  h.search.type('káva ');

  assert.equal(h.calls.length, 0, 'dokud prodleva neuplyne, nic se neposílá');
  assert.deepEqual(h.timers.map((timer) => [timer.ms, timer.cleared]), [[250, true], [250, true], [250, false]]);
  assert.deepEqual(h.last(), { status: 'loading', text: 'káva', items: [], more: false });

  h.fire();
  assert.deepEqual(h.calls.map((call) => call.text), ['káva']);
  h.calls[0].resolve(ok([COFFEE]));
  await h.tick();
  assert.deepEqual(h.last(), { status: 'ready', text: 'káva', items: [COFFEE], more: false });
});

test('krátký a prázdný text nehledá a starý dotaz zahodí', async () => {
  const h = harness();
  h.search.now('káva');
  h.search.type('k');
  assert.deepEqual(h.last(), { status: 'short', text: 'k', items: [], more: false });
  h.search.type('  ');
  assert.deepEqual(h.last(), { status: 'idle', text: '', items: [], more: false });

  h.calls[0].resolve(ok([COFFEE]));
  await h.tick();
  assert.equal(h.last().status, 'idle', 'výsledek dotazu, který už neplatí, se nehlásí');
  assert.equal(h.calls.length, 1);
});

test('pomalejší starší odpověď nepřepíše novější', async () => {
  const h = harness();
  h.search.now('ká');
  h.search.now('čaj');
  h.calls[1].resolve(ok([FREE]));
  await h.tick();
  h.calls[0].resolve(ok([COFFEE]));
  await h.tick();

  assert.deepEqual(h.last(), { status: 'ready', text: 'čaj', items: [FREE], more: false });
});

test('při načítání zůstávají vidět položky minulého výsledku', async () => {
  const h = harness();
  h.search.now('ká');
  h.calls[0].resolve(ok([COFFEE], true));
  await h.tick();

  h.search.type('káv');
  assert.deepEqual(h.last(), { status: 'loading', text: 'káv', items: [COFFEE], more: true });
});

test('chyba sítě, odmítnutí i vypršelé přihlášení jsou neúspěch, ne prázdný výsledek', async () => {
  for (const settle of [(call) => call.resolve({ success: false, error: { code: 'NETWORK_ERROR' } }), (call) => call.resolve(null), (call) => call.reject(new Error('x'))]) {
    const h = harness();
    h.search.now('káva');
    settle(h.calls[0]);
    await h.tick();
    assert.deepEqual(h.last(), { status: 'failed', text: 'káva', items: [], more: false });

    // Zkusit znovu hledá hned.
    h.search.now('káva');
    assert.equal(h.calls.length, 2);
  }
});

test('po skončení se nic neposílá ani nehlásí', async () => {
  const h = harness();
  h.search.type('káva');
  h.search.now('čaj');
  const reported = h.states.length;
  h.search.stop();
  h.calls[0].resolve(ok([FREE]));
  await h.tick();
  h.fire();

  assert.equal(h.states.length, reported);
  assert.equal(h.calls.length, 1);
});
