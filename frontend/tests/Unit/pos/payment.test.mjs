import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addEntry, entryFromButton, stepRow } from '../../../src/miniApps/pos/saleRows.js';
import { adoptOpened, beginSave, doneSale, finishSave, newSale, withRows } from '../../../src/miniApps/pos/saleSync.js';
import {
  METHOD_CARD,
  METHOD_CASH,
  PAY_CHOOSING,
  PAY_FAILED,
  PAY_SENDING,
  PAY_VERIFYING,
  beginPay,
  canConfirm,
  changeDue,
  chosen,
  createPayRun,
  defaultMethod,
  finishPay,
  isLocked,
  isPayable,
  openPayment,
  payRetryDelay,
  paymentMethods,
  quickNotes,
  receivedMinor,
  receivedTooLow,
  refusedRowIndexes,
  resolveCheck,
  withMethod,
  withReceived,
} from '../../../src/miniApps/pos/payment.js';

// Úhrada prodeje (#222 U29–U35): částku dává server, Přijato je nepovinné,
// a dokud obrazovka neví, jak úhrada dopadla, posílá totéž volání znovu.

const UUID = '11111111-2222-4333-8444-555555555555';
const NEXT = '99999999-2222-4333-8444-555555555555';
const COFFEE = { id: 1, item: 10, text: 'Espresso', unit: 'ks', ask: 'none', price: 45.5 };
const newUuid = () => NEXT;

const REGISTER = { payCash: true, payCard: true, cardRefusal: null };
const PAYABLES = { cash: { enabled: true, amount: 46 }, card: { enabled: true, amount: 45.5, reason: null } };
const PAID = { docId: 501, docNumber: 'PR-501', method: 'cash', amount: 46, completedAt: '2026-12-24 18:30:00' };
const NETWORK = { success: false, error: { code: 'NETWORK_ERROR', message: 'Network error' } };

function serverRow(key, quantity) {
  return { key, item: 10, button: 1, text: 'Espresso', unit: 'ks', quantity, unitPrice: 45.5, amount: quantity * 45.5, priceSource: 'item' };
}

/** Uložený prodej s jednou kávou a částkami k úhradě ze serveru. */
function savedSale(payables = PAYABLES, revision = 1) {
  const first = newSale(UUID, 1);
  const dirty = withRows(first, addEntry(first.rows, entryFromButton(COFFEE), 'a').rows);
  return finishSave(
    beginSave(dirty).state,
    { success: true, data: { status: 'saved', sale: { uuid: UUID, state: 'open', revision, rows: [serverRow('a', 1)], total: 45.5, payables } } },
    newUuid,
  );
}

const ok = (data) => ({ success: true, data });
const paidAnswer = ok({ status: 'paid', sale: { uuid: UUID, state: 'done', paid: PAID } });

/** Úhrada hotově ve fázi odeslání. */
function sending(sale = savedSale()) {
  return beginPay(openPayment(METHOD_CASH), sale, 4600);
}

// --- způsoby úhrady a částky (U30, U32) ---

test('způsoby úhrady kasy nesou částky ze serveru — hotovost zaokrouhlenou, kartu na haléře', () => {
  const methods = paymentMethods(REGISTER, PAYABLES);

  assert.deepEqual(methods, [
    { method: 'cash', enabled: true, minor: 4600, reason: null },
    { method: 'card', enabled: true, minor: 4550, reason: null },
  ]);
  assert.equal(defaultMethod(methods), 'cash');
  assert.deepEqual(paymentMethods({ payCash: false, payCard: true, cardRefusal: null }, PAYABLES).map((entry) => entry.method), ['card']);
});

test('karta bez terminálu je vidět, ale neaktivní s důvodem (U32)', () => {
  const reason = 'Pokladna této kasy nemá výchozí platební terminál.';
  const payables = { cash: { enabled: true, amount: 46 }, card: { enabled: false, amount: 45.5, reason } };

  const card = paymentMethods(REGISTER, payables)[1];
  assert.deepEqual([card.enabled, card.reason], [false, reason]);

  // Dokud se prodej ukládá, částky nejsou — důvod řekne kasa.
  const waiting = paymentMethods({ ...REGISTER, cardRefusal: reason }, null);
  assert.deepEqual(waiting.map((entry) => [entry.method, entry.enabled, entry.minor]), [['cash', true, null], ['card', false, null]]);
  assert.equal(waiting[1].reason, reason);
  assert.equal(defaultMethod(waiting), 'cash');

  // Kasa jen na kartu, kterou platit nejde: úhrada nemá čím začít platit.
  const onlyCard = paymentMethods({ payCash: false, payCard: true, cardRefusal: reason }, null);
  assert.equal(defaultMethod(onlyCard), 'card');
  assert.equal(onlyCard[0].enabled, false);
  assert.equal(defaultMethod([]), null);
});

test('platit jde jen prodej, který server potvrdil (U30)', () => {
  const sale = savedSale();
  assert.equal(isPayable(sale), true);

  const dirty = withRows(sale, stepRow(sale.rows, 'a', 1));
  assert.equal(isPayable(dirty), false, 'rozepsaný prodej se nejdřív uloží');
  assert.equal(isPayable(beginSave(dirty).state), false, 'právě ukládaný');
  assert.equal(isPayable({ ...sale, problem: 'offline' }), false);
  assert.equal(isPayable({ ...sale, payables: null }), false, 'bez částek ze serveru');
  assert.equal(isPayable(newSale(UUID, 1)), false, 'prázdný prodej');
  assert.equal(isPayable(doneSale(sale, PAID)), false, 'zaplacený prodej');
  assert.equal(isPayable(null), false);
});

// --- přijato, vrátit a bankovky (U31) ---

test('Přijato je nepovinné: prázdné znamená přesnou částku', () => {
  const pay = openPayment(METHOD_CASH);

  assert.equal(receivedMinor(pay), null);
  assert.equal(changeDue(pay, 4600), null);
  assert.equal(receivedTooLow(pay, 4600), false);
  assert.equal(canConfirm(pay, savedSale(), paymentMethods(REGISTER, PAYABLES)), true);
});

test('vrátit je přijato minus částka k úhradě; menší přijato potvrdit nejde', () => {
  const sale = savedSale();
  const methods = paymentMethods(REGISTER, PAYABLES);

  const enough = withReceived(openPayment(METHOD_CASH), '100');
  assert.equal(receivedMinor(enough), 10000);
  assert.equal(changeDue(enough, 4600), 5400);
  assert.equal(canConfirm(enough, sale, methods), true);

  const exact = withReceived(openPayment(METHOD_CASH), '46,00');
  assert.deepEqual([changeDue(exact, 4600), canConfirm(exact, sale, methods)], [0, true]);

  for (const text of ['45.99', '0', '45,', '12.345', 'abc']) {
    const low = withReceived(openPayment(METHOD_CASH), text);
    assert.equal(receivedTooLow(low, 4600), true, text);
    assert.equal(changeDue(low, 4600), null, text);
    assert.equal(canConfirm(low, sale, methods), false, text);
  }
});

test('přepnutí na kartu Přijato zahodí a karta se potvrzuje bez něj', () => {
  const cash = withReceived(openPayment(METHOD_CASH), '20');
  const card = withMethod(cash, METHOD_CARD);

  assert.deepEqual([card.method, card.received, card.phase], ['card', '', PAY_CHOOSING]);
  assert.equal(receivedMinor(card), null);
  assert.equal(canConfirm(card, savedSale(), paymentMethods(REGISTER, PAYABLES)), true);
  assert.equal(chosen(card, paymentMethods(REGISTER, PAYABLES)).minor, 4550, 'kartou na haléře');
  assert.equal(withMethod(card, METHOD_CARD), card);
});

test('rychlé bankovky: jen ty, které na částku stačí, od nejmenší a nejvýš čtyři', () => {
  const czk = [100, 200, 500, 1000, 2000, 5000];

  assert.deepEqual(quickNotes(czk, 4600), [10000, 20000, 50000, 100000]);
  assert.deepEqual(quickNotes(czk, 10000), [10000, 20000, 50000, 100000], 'bankovka přesně na částku stačí');
  assert.deepEqual(quickNotes(czk, 10001), [20000, 50000, 100000, 200000]);
  assert.deepEqual(quickNotes(czk, 450000), [500000]);
  assert.deepEqual(quickNotes(czk, 500001), []);
  assert.deepEqual(quickNotes([5, 10, 20, 50], 1235), [2000, 5000], 'EUR');
  assert.deepEqual(quickNotes([], 4600), [], 'měna bez bankovek');
  assert.deepEqual(quickNotes(czk, null), [], 'částku ještě neznáme');
});

test('úhradu nejde potvrdit způsobem, který nejde použít, ani bez částky ze serveru', () => {
  const sale = savedSale();
  const noCard = paymentMethods(REGISTER, { ...PAYABLES, card: { enabled: false, amount: 45.5, reason: 'bez terminálu' } });

  assert.equal(canConfirm(openPayment(METHOD_CARD), sale, noCard), false);
  assert.equal(canConfirm(openPayment(METHOD_CASH), sale, noCard), true);
  assert.equal(canConfirm(openPayment(METHOD_CASH), sale, paymentMethods(REGISTER, null)), false, 'částka není');
  assert.equal(canConfirm(openPayment(METHOD_CASH), withRows(sale, stepRow(sale.rows, 'a', 1)), noCard), false, 'neuložený prodej');
  assert.equal(canConfirm(null, sale, noCard), false);
});

// --- odeslání a výsledek (U33–U35) ---

test('úhrada nese revizi a částku, kterou obsluha viděla, a zamkne obrazovku', () => {
  const sale = savedSale(PAYABLES, 7);
  const { pay, request } = beginPay(withReceived(openPayment(METHOD_CASH), '100'), sale, 4600);

  assert.deepEqual(request, { sale: UUID, register: 1, revision: 7, method: 'cash', amount: 46 });
  assert.equal(pay.request, request);
  assert.equal(pay.phase, PAY_SENDING);
  assert.equal(isLocked(pay), true);
  assert.equal(canConfirm(pay, sale, paymentMethods(REGISTER, PAYABLES)), false, 'druhý stisk nic neodešle');
  assert.equal(withMethod(pay, METHOD_CARD), pay, 'zamčenou úhradu nejde měnit');
  assert.equal(withReceived(pay, '5'), pay);
  assert.equal(isLocked(openPayment(METHOD_CASH)), false);
  assert.equal(isLocked(null), false);
});

test('zaplaceno: obrazovka dostane výsledek', () => {
  const outcome = finishPay(sending().pay, paidAnswer);

  assert.deepEqual([outcome.kind, outcome.pay], ['paid', null]);
  assert.equal(outcome.paid, PAID);
});

test('ztracená odpověď: úhrada zůstává zamčená a posílá se totéž znovu (U34)', () => {
  const { pay, request } = sending();

  const lost = finishPay(pay, NETWORK);
  assert.equal(lost.kind, 'retry');
  assert.deepEqual([lost.pay.phase, lost.pay.failures, isLocked(lost.pay)], [PAY_VERIFYING, 1, true]);
  assert.equal(lost.pay.request, request, 'tělo volání se nemění');

  // Tentýž prodej právě platí jiné volání (první pokus ještě běží).
  const busy = finishPay(lost.pay, ok({ status: 'busy' }));
  assert.deepEqual([busy.kind, busy.pay.failures], ['retry', 2]);

  // Opakování najde prodej dokončený a vrátí tutéž prodejku.
  const paid = finishPay(busy.pay, paidAnswer);
  assert.deepEqual([paid.kind, paid.paid.docId], ['paid', 501]);

  assert.equal(finishPay(pay, { success: false }).kind, 'retry', 'odpověď bez kódu');
  assert.equal(finishPay(pay, ok({ status: 'whatever' })).kind, 'retry', 'odpověď, které okno nerozumí');
});

test('konflikt a zmizelý prodej úhradu ukončí beze změny na serveru (U35)', () => {
  const server = { uuid: UUID, state: 'open', revision: 2, rows: [serverRow('a', 2)], payables: PAYABLES };

  const conflict = finishPay(sending().pay, ok({ status: 'conflict', sale: server }));
  assert.deepEqual([conflict.kind, conflict.pay, conflict.sale], ['conflict', null, server]);

  const missing = finishPay(sending().pay, ok({ status: 'missing' }));
  assert.deepEqual([missing.kind, missing.pay], ['missing', null]);
});

test('odmítnutá prodejka i odmítnutý vstup vrací důvody k řádkům (U37, U38)', () => {
  const details = [
    { field: 'rows.1', code: 'item_noVatGroup', message: 'Položku nejde prodat: bez daňové skupiny.' },
    { field: '_form', code: 'fiscal_period_closed', message: 'Účetní období je uzavřené.' },
  ];

  const refused = finishPay(sending().pay, ok({ status: 'refused', details }));
  assert.deepEqual([refused.kind, refused.pay, refused.details], ['refused', null, details]);
  assert.deepEqual([...refusedRowIndexes(refused.details)], [1]);

  const invalid = finishPay(sending().pay, { success: false, error: { code: 'MINI_APP_INVALID', details: [{ field: 'method', code: 'method_unavailable', message: 'Tuhle úhradu kasa nepřijímá.' }] } });
  assert.deepEqual([invalid.kind, invalid.pay, invalid.details[0].code], ['refused', null, 'method_unavailable']);
  assert.deepEqual([...refusedRowIndexes(invalid.details)], []);
  assert.deepEqual([...refusedRowIndexes([{ field: 'rows.0.item' }, { field: 'rows.12' }, { field: 'rowsx.3' }, null])], [0, 12]);
});

test('zdroj dat jen ke čtení: nic nevzniklo a obrazovka úhrady to řekne', () => {
  const outcome = finishPay(sending().pay, { success: false, error: { code: 'DS_READ_ONLY' } });

  assert.equal(outcome.kind, 'failed');
  assert.deepEqual([outcome.pay.phase, outcome.pay.problem, isLocked(outcome.pay)], [PAY_FAILED, 'readOnly', false]);
});

test('chyba serveru: obrazovka se zeptá na prodej, protože úhrada je celá, nebo žádná', () => {
  const { pay } = sending();
  const failed = finishPay(pay, { success: false, error: { code: 'MINI_APP_FAILED' } });
  assert.deepEqual([failed.kind, failed.pay.phase, isLocked(failed.pay)], ['check', PAY_VERIFYING, true]);

  const open = (sale) => ok({ sale });

  // Prodej je rozpracovaný v placené revizi: prodejka nevznikla, jde to zkusit znovu.
  const nothing = resolveCheck(failed.pay, open({ uuid: UUID, state: 'open', revision: 1, rows: [serverRow('a', 1)] }));
  assert.equal(nothing.kind, 'failed');
  assert.deepEqual([nothing.pay.phase, nothing.pay.problem, isLocked(nothing.pay)], [PAY_FAILED, 'server', false]);
  assert.equal(canConfirm(nothing.pay, savedSale(), paymentMethods(REGISTER, PAYABLES)), true, 'Zkusit znovu');

  // Prodej je dokončený: prodejka vznikla, i když odpověď byla chyba.
  const paid = resolveCheck(failed.pay, open({ uuid: UUID, state: 'done', paid: PAID }));
  assert.deepEqual([paid.kind, paid.paid.docId, paid.pay], ['paid', 501, null]);

  assert.equal(resolveCheck(failed.pay, open({ uuid: UUID, state: 'open', revision: 2, rows: [] })).kind, 'conflict');
  assert.equal(resolveCheck(failed.pay, open(null)).kind, 'missing');
  // Ani dotaz neprošel: dál se neví, zkouší se úhrada znovu.
  assert.deepEqual([resolveCheck(failed.pay, NETWORK).kind, resolveCheck(failed.pay, NETWORK).pay.phase], ['retry', PAY_VERIFYING]);
  assert.equal(resolveCheck(failed.pay, open({ uuid: UUID, state: 'done', paid: { docId: null } })).kind, 'retry');
  assert.equal(resolveCheck(failed.pay, null).kind, 'expired');
});

test('vypršelé přihlášení během úhrady: zamčeno, výsledek zjistí obrazovka po přihlášení', () => {
  const outcome = finishPay(sending().pay, null);

  assert.deepEqual([outcome.kind, isLocked(outcome.pay)], ['expired', true]);
});

test('prodlevy opakování úhrady rostou jako u ukládání', () => {
  assert.deepEqual([1, 2, 3, 4, 9].map(payRetryDelay), [2000, 5000, 10000, 30000, 30000]);
});

test('obnovená stránka po zaplacení otevře prodej s výsledkem, ne prázdný (U34)', () => {
  const opened = adoptOpened(newSale(UUID, 1), { uuid: UUID, state: 'done', paid: PAID }, newUuid);

  assert.equal(opened.uuid, UUID);
  assert.deepEqual(opened.done.result, { docId: 501, docNumber: 'PR-501', method: 'cash', amountMinor: 4600, completedAt: '2026-12-24 18:30:00', receivedMinor: null });
  assert.equal(isPayable(opened), false);
});

// --- běh úhrady ---

/** Běh nad připravenými odpověďmi; časovač se pouští ručně. */
function harness(answers, checks = []) {
  let pay = null;
  const sent = [];
  const outcomes = [];
  const timers = [];
  const checked = [];
  const run = createPayRun({
    send: (body) => {
      sent.push(body);
      const answer = answers.shift();
      return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer);
    },
    check: () => {
      checked.push(pay.request.sale);
      return Promise.resolve(checks.shift());
    },
    getPay: () => pay,
    setPay: (next) => {
      pay = next;
    },
    onOutcome: (outcome) => outcomes.push(outcome),
    setTimer: (fn, ms) => {
      timers.push({ fn, ms });
      return timers.length;
    },
    clearTimer: () => {},
  });
  return {
    run, sent, outcomes, timers, checked,
    get pay() {
      return pay;
    },
    begin() {
      pay = sending().pay;
      run.start();
    },
    flush: () => new Promise((resolve) => setTimeout(resolve, 0)),
  };
}

test('běh: výpadek po stisku Zaplaceno — totéž volání znovu a jediný výsledek', async () => {
  const h = harness([new Error('offline'), NETWORK, paidAnswer]);
  h.begin();
  await h.flush();

  assert.equal(h.pay.phase, PAY_VERIFYING, 'obsluha vidí „Ověřuji, zda prodejka vznikla“');
  assert.deepEqual(h.timers.map((timer) => timer.ms), [2000]);
  assert.equal(h.run.waiting(), true);
  assert.deepEqual(h.outcomes, [], 'výsledek ještě není');

  h.timers[0].fn();
  await h.flush();
  assert.deepEqual(h.timers.map((timer) => timer.ms), [2000, 5000]);

  h.timers[1].fn();
  await h.flush();

  assert.equal(h.sent.length, 3);
  assert.deepEqual(h.sent[1], h.sent[0], 'stejné tělo — revize i částka');
  assert.deepEqual(h.sent[2], h.sent[0]);
  assert.deepEqual(h.outcomes.map((outcome) => outcome.kind), ['paid']);
  assert.equal(h.pay, null);
});

test('běh: jedno odeslání naráz, i když obsluha stiskne dvakrát', async () => {
  const h = harness([paidAnswer]);
  h.begin();
  h.run.start();
  h.run.start();
  await h.flush();

  assert.equal(h.sent.length, 1);
  assert.equal(h.outcomes.length, 1);
});

test('běh: po chybě serveru se zeptá na prodej a řekne, že prodejka nevznikla', async () => {
  const stillOpen = ok({ sale: { uuid: UUID, state: 'open', revision: 1, rows: [serverRow('a', 1)] } });
  const h = harness([{ success: false, error: { code: 'MINI_APP_FAILED' } }], [stillOpen]);
  h.begin();
  await h.flush();

  assert.deepEqual(h.checked, [UUID]);
  assert.deepEqual(h.outcomes.map((outcome) => outcome.kind), ['failed']);
  assert.deepEqual([h.pay.phase, h.pay.problem], [PAY_FAILED, 'server']);
  assert.equal(h.timers.length, 0);
});

test('běh: chyba serveru, ale prodejka vznikla — dotaz na prodej vrátí výsledek', async () => {
  const h = harness([{ success: false, error: { code: 'MINI_APP_FAILED' } }], [ok({ sale: { uuid: UUID, state: 'done', paid: PAID } })]);
  h.begin();
  await h.flush();

  assert.deepEqual(h.outcomes.map((outcome) => [outcome.kind, outcome.paid?.docId]), [['paid', 501]]);
  assert.equal(h.pay, null);
});

test('běh: návrat spojení nečeká na další pokus', async () => {
  const h = harness([NETWORK, paidAnswer]);
  h.begin();
  await h.flush();
  assert.equal(h.run.waiting(), true);

  h.run.poke();
  await h.flush();

  assert.equal(h.sent.length, 2);
  assert.deepEqual(h.outcomes.map((outcome) => outcome.kind), ['paid']);
  h.run.poke();
  assert.equal(h.sent.length, 2, 'bez čekání poke nic neposílá');
});

test('běh: zastavený běh už nic neposílá ani nehlásí', async () => {
  const h = harness([NETWORK, paidAnswer]);
  h.begin();
  h.run.stop();
  await h.flush();

  assert.deepEqual([h.sent.length, h.outcomes.length, h.timers.length], [1, 0, 0]);
});
