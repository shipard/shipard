import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addEntry, entryFromButton, fromServerRows, stepRow, toSaveRows } from '../../../src/miniApps/pos/saleRows.js';
import {
  RETRY_DELAYS_MS,
  adoptOpened,
  adoptPayConflict,
  beginSave,
  createSaveLoop,
  dismissNotice,
  doneSale,
  failureKind,
  finishSave,
  isDirty,
  isDone,
  leavesRegister,
  needsServerCancel,
  newSale,
  rejectedRowIndexes,
  retryDelay,
  retrySave,
  saveStatus,
  shouldSave,
  withRows,
} from '../../../src/miniApps/pos/saleSync.js';

// Ukládání rozpracovaného prodeje (#222 U14, U15, U17): jedno uložení
// naráz, výpadek prodej nezastaví, novější revizi okno nepřepíše.

const UUID = '11111111-2222-4333-8444-555555555555';
const NEXT = '99999999-2222-4333-8444-555555555555';
const COFFEE = { id: 1, item: 10, text: 'Espresso', unit: 'ks', ask: 'none', price: 45 };
const TEA = { id: 2, item: 11, text: 'Čaj', unit: 'ks', ask: 'none', price: 30 };

const newUuid = () => NEXT;

/** Řádek, jak ho vrací server. */
function serverRow(key, button, quantity) {
  return {
    key, item: button.item, button: button.id, text: button.text, unit: button.unit,
    quantity, unitPrice: button.price, amount: quantity * button.price, priceSource: 'item',
  };
}

const saved = (revision, rows) => ({ success: true, data: { status: 'saved', sale: { uuid: UUID, state: 'open', revision, rows, total: 0 } } });
const conflict = (revision, rows) => ({ success: true, data: { status: 'conflict', sale: { uuid: UUID, state: 'open', revision, rows, total: 0 } } });
const NETWORK = { success: false, error: { code: 'NETWORK_ERROR', message: 'Network error' } };

/** Prodej s jednou kávou na obrazovce. */
function withCoffee(state = newSale(UUID, 1), key = 'a') {
  return withRows(state, addEntry(state.rows, entryFromButton(COFFEE), key).rows);
}

// --- čisté přechody ---

test('nový prodej není co ukládat — na serveru vznikne až prvním řádkem', () => {
  const state = newSale(UUID, 1);
  assert.equal(isDirty(state), false);
  assert.equal(shouldSave(state), false);
  assert.equal(saveStatus(state), 'saved');
  assert.equal(needsServerCancel(state), false);
});

test('první uložení posílá celý prodej s revizí 0', () => {
  const state = withCoffee();
  assert.equal(shouldSave(state), true);
  assert.equal(saveStatus(state), 'saving');

  const { state: saving, request } = beginSave(state);
  assert.deepEqual(request, { sale: UUID, register: 1, revision: 0, rows: toSaveRows(state.rows) });
  assert.equal(shouldSave(saving), false, 'běží nejvýš jedno uložení');

  const done = finishSave(saving, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  assert.equal(done.revision, 1);
  assert.equal(done.sending, null);
  assert.equal(saveStatus(done), 'saved');
  assert.equal(needsServerCancel(done), true);
});

test('co se změní během uložení, jde dalším uložením', () => {
  const { state: saving } = beginSave(withCoffee());
  const meanwhile = withRows(saving, stepRow(saving.rows, 'a', 1));
  assert.equal(shouldSave(meanwhile), false);

  const done = finishSave(meanwhile, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  assert.equal(done.rows[0].quantity, 2000, 'množství z obrazovky zůstává');
  assert.equal(shouldSave(done), true);
  assert.equal(beginSave(done).request.revision, 1);
  assert.equal(beginSave(done).request.rows[0].quantity, 2);
});

test('potvrzení přináší text a cenu ze serveru', () => {
  const { state: saving } = beginSave(withCoffee());
  const pricier = { ...serverRow('a', COFFEE, 1), text: 'Espresso velké', unitPrice: 50 };

  const done = finishSave(saving, saved(1, [pricier]), newUuid);
  assert.deepEqual([done.rows[0].text, done.rows[0].price], ['Espresso velké', 5000]);
  assert.equal(isDirty(done), false);
});

test('výpadek: neuloženo, řádky zůstávají a zkouší se to znovu', () => {
  const { state: saving } = beginSave(withCoffee());

  const failed = finishSave(saving, NETWORK, newUuid);
  assert.equal(saveStatus(failed), 'unsaved');
  assert.equal(failed.failures, 1);
  assert.equal(failed.rows.length, 1);
  assert.equal(shouldSave(failed), true, 'další pokus je dovolený');

  // Obsluha pokračuje i bez spojení.
  const more = withRows(failed, addEntry(failed.rows, entryFromButton(TEA), 'b').rows);
  assert.equal(saveStatus(more), 'unsaved');

  const again = finishSave(beginSave(more).state, NETWORK, newUuid);
  assert.equal(again.failures, 2);

  const recovered = finishSave(beginSave(again).state, saved(1, [serverRow('a', COFFEE, 1), serverRow('b', TEA, 1)]), newUuid);
  assert.deepEqual([recovered.failures, recovered.problem, saveStatus(recovered)], [0, null, 'saved']);
});

test('vypršelé přihlášení a chyba serveru jsou výpadek, ne ztráta prodeje', () => {
  for (const envelope of [null, { success: false, error: { code: 'MINI_APP_FAILED' } }, { success: false, error: { code: 'DS_UNAVAILABLE' } }, { success: true, data: {} }]) {
    const failed = finishSave(beginSave(withCoffee()).state, envelope, newUuid);
    assert.equal(saveStatus(failed), 'unsaved');
    assert.equal(failed.rows.length, 1);
  }
  assert.equal(failureKind(null), 'offline');
});

test('prodleva dalšího pokusu roste a má strop', () => {
  assert.deepEqual([1, 2, 3, 4, 5, 50].map(retryDelay), [2000, 5000, 10000, 30000, 30000, 30000]);
  assert.equal(retryDelay(0), RETRY_DELAYS_MS[0]);
});

test('novější revizi okno nepřepíše: převezme stav ze serveru a řekne to', () => {
  let state = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  state = withRows(state, stepRow(state.rows, 'a', 1));

  // Jiné okno mezitím uložilo čaj.
  const after = finishSave(beginSave(state).state, conflict(2, [serverRow('a', COFFEE, 1), serverRow('b', TEA, 3)]), newUuid);

  assert.equal(after.notice, 'conflict');
  assert.equal(after.revision, 2);
  assert.deepEqual(after.rows.map((row) => [row.key, row.quantity]), [['a', 1000], ['b', 3000]]);
  assert.equal(after.uuid, UUID, 'je to pořád tentýž prodej');
  assert.equal(shouldSave(after), false, 'místní změna se neposílá znovu');
  assert.equal(dismissNotice(after).notice, null);
});

test('prodej zrušený jinde: okno začíná nový', () => {
  const state = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  const changed = withRows(state, stepRow(state.rows, 'a', 1));

  const after = finishSave(beginSave(changed).state, { success: true, data: { status: 'missing' } }, newUuid);
  assert.deepEqual([after.uuid, after.revision, after.rows, after.notice, after.register], [NEXT, 0, [], 'missing', 1]);
  assert.equal(shouldSave(after), false);
});

test('prodej zaplacený jinde: okno zůstává u něj a čeká na výsledek (U34)', () => {
  const state = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  const changed = withRows(state, stepRow(state.rows, 'a', 1));

  const after = finishSave(beginSave(changed).state, { success: true, data: { status: 'done' } }, newUuid);

  assert.deepEqual([after.uuid, after.revision, after.rows, after.notice], [UUID, 1, [], null], 'tentýž prodej, bez řádků');
  assert.deepEqual(after.done, { result: null }, 'výsledek načte obrazovka z open');
  assert.equal(isDone(after), true);
  assert.equal(shouldSave(after), false, 'dokončený prodej se neukládá');
  assert.equal(saveStatus(after), 'saved');
  assert.equal(needsServerCancel(after), false, 'a nejde zrušit');

  const paid = { docId: 501, docNumber: 'PR-501', method: 'cash', amount: 46, completedAt: '2026-12-24 18:30:00' };
  const loaded = adoptOpened(after, { uuid: UUID, state: 'done', paid }, newUuid);
  assert.deepEqual(loaded.done.result, { docId: 501, docNumber: 'PR-501', method: 'cash', amountMinor: 4600, completedAt: '2026-12-24 18:30:00', receivedMinor: null });

  // Server říká, že prodej dokončený není: platí jeho stav.
  const reopened = adoptOpened(after, { uuid: UUID, state: 'open', revision: 1, rows: [serverRow('a', COFFEE, 1)] }, newUuid);
  assert.deepEqual([isDone(reopened), reopened.rows.length, reopened.notice], [false, 1, null]);
});

test('částky k úhradě patří potvrzenému stavu a obnova je drží aktuální (U30)', () => {
  const payables = { cash: { enabled: true, amount: 46 }, card: { enabled: false, amount: 45.5, reason: 'bez terminálu' } };
  const response = saved(1, [serverRow('a', COFFEE, 1)]);
  response.data.sale.payables = payables;
  const state = finishSave(beginSave(withCoffee()).state, response, newUuid);
  assert.deepEqual(state.payables, payables);

  const same = { uuid: UUID, state: 'open', revision: 1, rows: [serverRow('a', COFFEE, 1)], payables };
  assert.equal(adoptOpened(state, same, newUuid), state, 'stejná revize a stejné částky = nic nového');

  // Pokladna dostala terminál: revize stejná, kartou už platit jde.
  const withCard = { ...same, payables: { ...payables, card: { enabled: true, amount: 45.5, reason: null } } };
  const refreshed = adoptOpened(state, withCard, newUuid);
  assert.equal(refreshed.payables.card.enabled, true);
  assert.equal(refreshed.rows, state.rows, 'řádky zůstávají');

  const opened = adoptOpened(newSale(UUID, 1), same, newUuid);
  assert.deepEqual(opened.payables, payables, 'obnovená stránka je má z open');
});

test('zaplacený prodej nese výsledek, s přijatou hotovostí jen v okně, které platilo', () => {
  const state = finishSave(beginSave(withCoffee()).state, saved(3, [serverRow('a', COFFEE, 1)]), newUuid);
  const paid = { docId: 501, docNumber: 'PR-501', method: 'cash', amount: 45.5, completedAt: '2026-12-24 18:30:00' };

  const done = doneSale(state, paid, 5000);

  assert.deepEqual([done.uuid, done.register, done.revision, done.rows, done.savedRows], [UUID, 1, 3, [], []]);
  assert.deepEqual([done.done.result.amountMinor, done.done.result.receivedMinor], [4550, 5000]);
  assert.equal(isDirty(done), false);
  assert.equal(adoptOpened(done, { uuid: UUID, state: 'done', paid }, newUuid), done, 'obnova výsledek nepřepíše — přijato by zmizelo');
  assert.equal(adoptOpened(done, null, newUuid), done);
});

test('úhrada skončila konfliktem: platí stav ze serveru a obsluha to ví (U35)', () => {
  const state = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  const server = { uuid: UUID, state: 'open', revision: 2, rows: [serverRow('a', COFFEE, 2)], payables: { cash: { enabled: true, amount: 90 } } };

  const after = adoptPayConflict(state, server);

  assert.deepEqual([after.revision, after.rows[0].quantity, after.notice], [2, 2000, 'payConflict']);
  assert.deepEqual(after.payables, server.payables);
  assert.equal(isDirty(after), false);
});

test('odmítnuté řádky zůstávají, neposílají se dokola a oprava je pustí znovu', () => {
  const details = [{ field: 'rows.0.item', code: 'item_itemArchived', message: 'Položku nejde prodat: položka je v archivu.' }];
  const rejected = finishSave(
    beginSave(withCoffee()).state,
    { success: false, error: { code: 'MINI_APP_INVALID', message: details[0].message, details } },
    newUuid,
  );

  assert.equal(saveStatus(rejected), 'rejected');
  assert.deepEqual(rejected.details, details);
  assert.equal(rejected.rows.length, 1, 'prodej se nezahazuje');
  assert.equal(rejected.failures, 0);
  assert.equal(shouldSave(rejected), false);

  const fixed = withRows(rejected, []);
  assert.deepEqual([fixed.problem, fixed.details], [null, []]);
  // Prodej, který server nezná a je zase prázdný, ukládat netřeba.
  assert.equal(shouldSave(fixed), false);
});

test('zdroj dat jen ke čtení se neukládá opakovaně', () => {
  const readOnly = finishSave(beginSave(withCoffee()).state, { success: false, error: { code: 'DS_READ_ONLY' } }, newUuid);

  assert.equal(saveStatus(readOnly), 'readOnly');
  assert.equal(shouldSave(readOnly), false);
  const more = withRows(readOnly, addEntry(readOnly.rows, entryFromButton(TEA), 'b').rows);
  assert.equal(shouldSave(more), false, 'ani po další změně');
  assert.equal(more.rows.length, 2);
});

test('zkusit znovu po zdroji dat jen ke čtení: uložení se pustí, jiný stav se nemění', () => {
  const readOnly = finishSave(beginSave(withCoffee()).state, { success: false, error: { code: 'DS_READ_ONLY' } }, newUuid);
  const retried = retrySave(readOnly);

  assert.equal(shouldSave(retried), true);
  assert.equal(retried.rows, readOnly.rows);

  const offline = finishSave(beginSave(withCoffee()).state, NETWORK, newUuid);
  assert.equal(retrySave(offline), offline);
});

test('odmítnuté řádky podle cest chyb', () => {
  const details = [
    { field: 'rows.1.item', code: 'item_itemArchived', message: 'x' },
    { field: 'rows.1.price', code: 'price_not_allowed', message: 'x' },
    { field: 'rows.12', code: 'x', message: 'x' },
    { field: '_form', code: 'too_many_rows', message: 'x' },
    { field: 'register', code: 'register_unavailable', message: 'x' },
  ];
  const rejected = finishSave(beginSave(withCoffee()).state, { success: false, error: { code: 'MINI_APP_INVALID', details } }, newUuid);

  assert.deepEqual([...rejectedRowIndexes(rejected)], [1, 12]);
  assert.deepEqual([...rejectedRowIndexes(withCoffee())], []);
  // Oprava odmítnutí ruší.
  assert.deepEqual([...rejectedRowIndexes(withRows(rejected, []))], []);
});

test('změna, která nic nemění, stav nechává', () => {
  const state = withCoffee();
  assert.equal(withRows(state, state.rows), state);
  assert.equal(dismissNotice(state), state);
});

// --- prodej z operace open (U17) ---

test('obnovená stránka pokračuje v prodeji, který si prohlížeč pamatuje', () => {
  const opened = adoptOpened(newSale(UUID, 1), { uuid: UUID, state: 'open', revision: 4, rows: [serverRow('a', COFFEE, 2)], total: 90 }, newUuid);

  assert.deepEqual([opened.uuid, opened.revision, opened.notice], [UUID, 4, null]);
  assert.deepEqual(opened.rows, fromServerRows([serverRow('a', COFFEE, 2)]));
  assert.equal(isDirty(opened), false);
});

test('prodej, který server nezná, zůstává novým prodejem téhož UUID', () => {
  const state = newSale(UUID, 1);
  assert.equal(adoptOpened(state, null, newUuid), state);
});

test('obnova za běhu: změna jinde se převezme s hláškou, zmizelý a dokončený prodej začne nový', () => {
  const state = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);

  assert.equal(adoptOpened(state, { uuid: UUID, state: 'open', revision: 1, rows: [] }, newUuid), state, 'stejná revize = nic nového');

  const changed = adoptOpened(state, { uuid: UUID, state: 'open', revision: 3, rows: [serverRow('a', COFFEE, 5)] }, newUuid);
  assert.deepEqual([changed.revision, changed.rows[0].quantity, changed.notice], [3, 5000, 'conflict']);

  const missing = adoptOpened(state, null, newUuid);
  assert.deepEqual([missing.uuid, missing.rows, missing.notice], [NEXT, [], 'missing']);

  // Dokončený prodej bez prodejky (nemá nastat): začíná nový.
  const done = adoptOpened(state, { uuid: UUID, state: 'done' }, newUuid);
  assert.deepEqual([done.uuid, done.notice], [NEXT, 'done']);
  const stale = adoptOpened(newSale(UUID, 1), { uuid: UUID, state: 'done', paid: { docId: null } }, newUuid);
  assert.deepEqual([stale.uuid, stale.notice], [NEXT, null]);

  // Zaplacený prodej se otevře s výsledkem, ne jako prázdný — za běhu i po obnovení stránky (U34).
  const paid = { docId: 501, docNumber: 'PR-501', method: 'card', amount: 45, completedAt: '2026-12-24 18:30:00' };
  for (const before of [state, newSale(UUID, 1)]) {
    const result = adoptOpened(before, { uuid: UUID, state: 'done', paid }, newUuid);
    assert.deepEqual([result.uuid, result.rows, result.notice], [UUID, [], null]);
    assert.deepEqual([result.done.result.docId, result.done.result.method, result.done.result.amountMinor], [501, 'card', 4500]);
  }
});

test('obnova nepřepíše rozepsané změny ani běžící uložení', () => {
  const state = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  const dirty = withRows(state, stepRow(state.rows, 'a', 1));
  const newer = { uuid: UUID, state: 'open', revision: 9, rows: [] };

  assert.equal(adoptOpened(dirty, newer, newUuid), dirty);
  const saving = beginSave(dirty).state;
  assert.equal(adoptOpened(saving, null, newUuid), saving);
});

test('kasa přestala prodávat: obrazovka odchází jen s prázdným prodejem, výsledek úhrady zůstává (U44)', () => {
  const REFUSED = { success: false, error: { code: 'MINI_APP_INVALID', message: 'Na této kase teď prodávat nejde.' } };
  const empty = newSale(UUID, 1);

  assert.equal(leavesRegister(empty, REFUSED), true, 'prázdný prodej: zpět na výběr kasy');
  assert.equal(leavesRegister(empty, NETWORK), false, 'výpadek není důvod odejít');
  assert.equal(leavesRegister(empty, { success: true, data: {} }), false);
  assert.equal(leavesRegister(empty, null), false);

  // Řádky na obrazovce zůstávají — rozepsané i uložené.
  assert.equal(leavesRegister(withCoffee(), REFUSED), false);
  const stored = finishSave(beginSave(withCoffee()).state, saved(1, [serverRow('a', COFFEE, 1)]), newUuid);
  assert.equal(leavesRegister(stored, REFUSED), false);

  // Zaplacený prodej nemá řádky, ale jeho výsledek (částka k vrácení) zůstává.
  const paid = { docId: 501, docNumber: 'PR-501', method: 'cash', amount: 46, completedAt: '2026-12-24 18:30:00' };
  assert.equal(leavesRegister(doneSale(stored, paid, 5000), REFUSED), false, 'výsledek s prodejkou');
  assert.equal(leavesRegister(doneSale(stored), REFUSED), false, 'i dokud se výsledek načítá');

  // Nový prodej po výsledku je zase prázdný: obrazovka odejde.
  assert.equal(leavesRegister(newSale(NEXT, 1), REFUSED), true);
});

// --- smyčka ---

/** Smyčka nad stavem v proměnné, s ručními časovači a řízenými odpověďmi. */
function harness(initial) {
  let state = initial;
  const calls = [];
  const timers = [];
  const pending = [];
  const loop = createSaveLoop({
    write: (operation, body) => {
      calls.push({ operation, body });
      return new Promise((resolve, reject) => pending.push({ resolve, reject }));
    },
    getState: () => state,
    setState: (next) => {
      state = next;
    },
    newUuid,
    setTimer: (fn, ms) => {
      const timer = { fn, ms, cleared: false };
      timers.push(timer);
      return timer;
    },
    clearTimer: (timer) => {
      timer.cleared = true;
    },
  });
  return {
    loop,
    calls,
    timers,
    get state() {
      return state;
    },
    change(rows) {
      state = withRows(state, rows);
      loop.poke();
    },
    /** Okno prodej nahradilo jiným (zrušení, přepnutí kasy). */
    replace(next) {
      state = next;
    },
    /** Odpoví na nejstarší čekající volání a nechá doběhnout navazující kroky. */
    async answer(envelope) {
      const settled = loop.settled();
      pending.shift().resolve(envelope);
      await settled;
    },
    async fail(error) {
      const settled = loop.settled();
      pending.shift().reject(error);
      await settled;
    },
  };
}

test('smyčka: běží nejvýš jedno uložení a změny mezitím jdou dalším', async () => {
  const h = harness(newSale(UUID, 1));
  h.loop.poke();
  assert.equal(h.calls.length, 0, 'prázdný prodej se neukládá');

  h.change(addEntry(h.state.rows, entryFromButton(COFFEE), 'a').rows);
  h.change(stepRow(h.state.rows, 'a', 1));
  h.change(addEntry(h.state.rows, entryFromButton(TEA), 'b').rows);
  assert.equal(h.calls.length, 1);
  assert.equal(h.calls[0].operation, 'save');
  assert.deepEqual(h.calls[0].body.rows.map((row) => row.quantity), [1]);

  await h.answer(saved(1, [serverRow('a', COFFEE, 1)]));
  assert.equal(h.calls.length, 2, 'po odpovědi jde hned další uložení');
  assert.deepEqual(h.calls[1].body, {
    sale: UUID, register: 1, revision: 1,
    rows: [{ key: 'a', item: 10, quantity: 2, button: 1 }, { key: 'b', item: 11, quantity: 1, button: 2 }],
  });

  await h.answer(saved(2, [serverRow('a', COFFEE, 2), serverRow('b', TEA, 1)]));
  assert.equal(h.calls.length, 2);
  assert.equal(saveStatus(h.state), 'saved');
  assert.equal(h.state.revision, 2);
});

test('smyčka: po výpadku to zkouší znovu s rostoucí prodlevou a obsluha pokračuje', async () => {
  const h = harness(newSale(UUID, 1));
  h.change(addEntry(h.state.rows, entryFromButton(COFFEE), 'a').rows);

  await h.answer(NETWORK);
  assert.equal(saveStatus(h.state), 'unsaved');
  assert.deepEqual(h.timers.map((timer) => timer.ms), [2000]);
  assert.equal(h.loop.waiting(), true);
  assert.equal(h.calls.length, 1, 'bez prodlevy se znovu neposílá');

  // Časovač vyprší → druhý pokus; ten spadne výjimkou klienta.
  h.timers[0].fn();
  assert.equal(h.calls.length, 2);
  await h.fail(new Error('boom'));
  assert.deepEqual(h.timers.map((timer) => timer.ms), [2000, 5000]);

  // Obsluha přidá řádek dřív, než časovač vyprší: zkusí se hned a s oběma řádky.
  h.change(addEntry(h.state.rows, entryFromButton(TEA), 'b').rows);
  assert.equal(h.calls.length, 3);
  assert.equal(h.timers[1].cleared, true, 'čekající pokus se ruší, neposílá se dvakrát');
  assert.equal(h.calls[2].body.revision, 0);
  assert.equal(h.calls[2].body.rows.length, 2);

  await h.answer(saved(1, [serverRow('a', COFFEE, 1), serverRow('b', TEA, 1)]));
  assert.equal(saveStatus(h.state), 'saved');
  assert.equal(h.loop.waiting(), false);
});

test('smyčka: konflikt převezme stav ze serveru a nic dalšího neposílá', async () => {
  const h = harness(newSale(UUID, 1));
  h.change(addEntry(h.state.rows, entryFromButton(COFFEE), 'a').rows);

  await h.answer(conflict(3, [serverRow('x', TEA, 2)]));

  assert.equal(h.state.notice, 'conflict');
  assert.deepEqual(h.state.rows.map((row) => row.key), ['x']);
  assert.equal(h.calls.length, 1);
  assert.equal(h.timers.length, 0);
});

test('smyčka: odmítnutý vstup a zdroj dat jen ke čtení se neopakují', async () => {
  for (const code of ['MINI_APP_INVALID', 'DS_READ_ONLY']) {
    const h = harness(newSale(UUID, 1));
    h.change(addEntry(h.state.rows, entryFromButton(COFFEE), 'a').rows);
    await h.answer({ success: false, error: { code, details: [] } });

    assert.equal(h.calls.length, 1, code);
    assert.equal(h.timers.length, 0, code);
    h.loop.poke();
    assert.equal(h.calls.length, 1, code);
  }
});

test('smyčka: odpověď pro prodej, který okno mezitím nahradilo, se zahodí', async () => {
  const h = harness(newSale(UUID, 1));
  h.change(addEntry(h.state.rows, entryFromButton(COFFEE), 'a').rows);

  // Zavřená obrazovka: zastavená smyčka stav nemění.
  h.loop.stop();
  await h.answer(saved(1, [serverRow('a', COFFEE, 1)]));
  assert.equal(h.state.revision, 0);
  assert.notEqual(h.state.sending, null);

  // Nahrazení prodeje bez čekání na odpověď: ta už novému prodeji nepatří.
  const g = harness(newSale(UUID, 1));
  g.change(addEntry(g.state.rows, entryFromButton(COFFEE), 'a').rows);
  g.replace(newSale(NEXT, 1));
  await g.answer(saved(1, [serverRow('a', COFFEE, 1)]));
  assert.deepEqual([g.state.uuid, g.state.revision, g.state.rows], [NEXT, 0, []]);
  assert.equal(g.calls.length, 1);

  // Výjimka přímo z volání klienta je výpadek, ne pád smyčky.
  let state = withCoffee();
  const timers = [];
  const loop = createSaveLoop({
    write: () => {
      throw new Error('boom');
    },
    getState: () => state,
    setState: (next) => {
      state = next;
    },
    newUuid,
    setTimer: (fn, ms) => timers.push(ms),
    clearTimer: () => {},
  });
  loop.poke();
  await loop.settled();
  assert.equal(saveStatus(state), 'unsaved');
  assert.deepEqual(timers, [2000]);
});
