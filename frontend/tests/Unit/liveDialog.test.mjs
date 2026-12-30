import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  DIALOG_WIDTH, DIALOG_WIDTH_WIDE, LIVE_TYPING_DELAY, asksAgain, canSubmit, confirmOf, createLiveSequence, describeDelay, describesOnOpen,
  describeValues, dialogSize, groupedFields, mergeValues, seenTypes, shownValue, shownValues,
} from '../../src/components/viewer/liveDialog.js';
import { contentModalSize } from '../../src/components/ui/contentModalSize.js';
import { clientErrors, requestBody } from '../../src/components/viewer/recordActionRequest.js';

// Živý dialog (#225 D1) — tvar jako fixtura backendu: zapnuté Doklady vynutí
// Osoby (zakázané pole s hodnotou serveru) a přidají rok.
const PERSONS = { id: 'persons', type: 'checkbox', label: 'Osoby', default: false, group: 'Co převést', meta: '12' };
const DOCUMENTS = { id: 'documents', type: 'checkbox', label: 'Doklady', default: false, group: 'Co převést' };
const YEAR = {
  id: 'year', type: 'select', label: 'Od roku', required: true, group: 'Období',
  options: [{ value: '2025', label: '2025' }, { value: '2026', label: '2026' }],
};
const CLOSED = [PERSONS, DOCUMENTS];
const OPEN = [{ ...PERSONS, disabled: true, value: true, disabledReason: 'Potřebují to Doklady' }, { ...DOCUMENTS, default: true }, YEAR];

test('describeDelay: přepínače hned, psaná pole po pauze', () => {
  assert.equal(describeDelay(PERSONS), 0);
  assert.equal(describeDelay(YEAR), 0);
  assert.equal(describeDelay({ type: 'text' }), LIVE_TYPING_DELAY);
  assert.equal(describeDelay({ type: 'number' }), LIVE_TYPING_DELAY);
});

test('mergeValues: zapamatované zůstává, nové pole dostane výchozí', () => {
  const values = mergeValues({ persons: false, documents: true }, OPEN);
  assert.deepEqual(values, { persons: false, documents: true, year: null });
});

test('mergeValues: hodnota pole, které teď není vidět, se neztratí', () => {
  const values = mergeValues({ persons: false, documents: false, year: '2026' }, CLOSED);
  assert.equal(values.year, '2026');
});

test('mergeValues: select mimo novou nabídku se vrací na výchozí', () => {
  const narrowed = { ...YEAR, default: '2025', options: [{ value: '2025', label: '2025' }] };
  assert.equal(mergeValues({ year: '2026' }, [narrowed]).year, '2025');
  assert.equal(mergeValues({ year: 2025 }, [narrowed]).year, 2025);
});

test('vlastní volba se po povolení pole vrátí', () => {
  // Uživatel má Osoby vypnuté, zapne Doklady: pole ukazuje hodnotu serveru…
  let values = mergeValues({ persons: false, documents: true }, OPEN);
  assert.equal(shownValue(OPEN[0], values), true);
  // …a po vypnutí Dokladů zase jeho vlastní volbu.
  values = mergeValues({ ...values, documents: false }, CLOSED);
  assert.equal(shownValue(CLOSED[0], values), false);
});

test('shownValues: zakázané pole hodnotou serveru, jen pole dialogu', () => {
  const values = { persons: false, documents: true, year: '2026', hidden: 'x' };
  assert.deepEqual(shownValues(OPEN, values), { persons: true, documents: true, year: '2026' });
  assert.deepEqual(shownValues([{ id: 'n', type: 'notice', text: 'T' }, { id: 'f', type: 'file' }], values), {});
});

test('describeValues: vlastní volby bez hesel a souborů', () => {
  const seen = seenTypes({}, [...OPEN, { id: 'secret', type: 'password' }, { id: 'note', type: 'text' }]);
  const sent = describeValues({ persons: false, documents: true, year: '2026', secret: 'hunter2', note: '  ' }, seen);
  assert.deepEqual(sent, { persons: false, documents: true, year: '2026', note: null });
});

test('seenTypes: pamatuje typ i pole, které už vidět není', () => {
  const seen = seenTypes(seenTypes({}, OPEN), CLOSED);
  assert.equal(seen.year, 'select');
});

test('tělo provedení nese u zakázaného pole hodnotu, kterou uživatel vidí', () => {
  const sent = shownValues(OPEN, { persons: false, documents: true, year: '2026' });
  assert.deepEqual(requestBody(OPEN, sent, {}), { values: { persons: true, documents: true, year: '2026' } });
});

test('clientErrors: povinnost zakázaného pole se nehlídá', () => {
  const required = { id: 'from', type: 'date', label: 'Od', required: true, disabled: true, value: null };
  assert.deepEqual(clientErrors([required, YEAR], { from: '', year: null }, {}), { year: 'required' });
});

test('createLiveSequence: platí jen odpověď na poslední požadavek', () => {
  const sequence = createLiveSequence();
  const first = sequence.begin();
  const second = sequence.begin();
  assert.equal(sequence.isCurrent(first), false);
  assert.equal(sequence.isCurrent(second), true);
});

test('createLiveSequence: cancel zneplatní rozeslané požadavky', () => {
  const sequence = createLiveSequence();
  const sent = sequence.begin();
  sequence.cancel();
  assert.equal(sequence.isCurrent(sent), false);
  assert.equal(sequence.isCurrent(sequence.begin()), true);
});

test('canSubmit: živý dialog až s odpovědí na poslední změnu a bez chyby', () => {
  assert.equal(canSubmit({ live: false, pending: false, failed: false, submitting: false }), true);
  assert.equal(canSubmit({ live: false, pending: true, failed: true, submitting: false }), true);
  assert.equal(canSubmit({ live: true, pending: true, failed: false, submitting: false }), false);
  assert.equal(canSubmit({ live: true, pending: false, failed: true, submitting: false }), false);
  assert.equal(canSubmit({ live: true, pending: false, failed: false, submitting: false }), true);
  assert.equal(canSubmit({ live: true, pending: false, failed: false, submitting: true }), false);
});

test('canSubmit: dialog se zákazem odeslání nejde odeslat nikdy', () => {
  assert.equal(canSubmit({ live: true, pending: false, failed: false, submitting: false, blocked: true }), false);
  assert.equal(canSubmit({ live: false, pending: false, failed: false, submitting: false, blocked: true }), false);
  assert.equal(canSubmit({ live: true, pending: false, failed: false, submitting: false, blocked: false }), true);
});

test('describesOnOpen: jen živý dialog se zástupným popisem', () => {
  assert.equal(describesOnOpen({ live: true, deferred: true, fields: [] }), true);
  assert.equal(describesOnOpen({ live: true, fields: [] }), false);
  assert.equal(describesOnOpen({ deferred: true, fields: [] }), false);
  assert.equal(describesOnOpen(null), false);
});

test('confirmOf: potvrzení před odesláním z popisu dialogu (#225 D23)', () => {
  const confirm = { name: 'confirm_ab12', title: 'Změna něco zahodí', text: null, items: ['Jedna.', 'Dvě.'], submitLabel: 'Uložit výběr' };
  assert.deepEqual(confirmOf({ confirm }), { ...confirm, text: '' });
  assert.deepEqual(
    confirmOf({ confirm: { name: 'sure', title: 'Opravdu?', text: 'Text.', items: [], submitLabel: null } }),
    { name: 'sure', title: 'Opravdu?', text: 'Text.', items: [], submitLabel: null },
  );
  assert.deepEqual(confirmOf({ confirm: { name: 'sure', items: ['A', '', 3] } }), { name: 'sure', title: '', text: '', items: ['A'], submitLabel: null });

  for (const none of [null, undefined, {}, { confirm: null }, { confirm: 'ano' }, { confirm: { title: 'Bez jména' } }, { confirm: { name: '' } }]) {
    assert.equal(confirmOf(none), null);
  }
});

test('asksAgain: znovu se ptá jen jiné potvrzení než to, které uživatel potvrdil', () => {
  const dialog = (name) => ({ confirm: { name, title: 'T', text: 'x', items: [] } });

  assert.equal(asksAgain('confirm_aaaa', dialog('confirm_bbbb')), true, 'stav se změnil — potvrzení krylo jinou změnu');
  assert.equal(asksAgain('confirm_aaaa', dialog('confirm_aaaa')), false, 'server odmítl z jiného důvodu');
  assert.equal(asksAgain('confirm_aaaa', {}), false, 'nový popis potvrzení nechce');
  assert.equal(asksAgain(null, dialog('confirm_bbbb')), false, 'odesláno bez potvrzení');
});

test('groupedFields: nadpis jen u prvního pole skupiny', () => {
  const rows = groupedFields([...OPEN, { id: 'note', type: 'text', label: 'Poznámka' }]);
  assert.deepEqual(rows.map((row) => row.heading), ['Co převést', null, 'Období', null]);
});

// Průvodce (#225 D17): široký živý dialog má výšku obsahových modalů,
// šířka mu zůstává — a nic jiného pevnou výšku nedostane.
const LIMITS = { minWidth: '70rem', maxWidth: '120rem', maxHeight: '80rem' };

test('dialogSize: široký živý dialog má pevnou výšku obsahového modalu', () => {
  const big = contentModalSize(1920, 16, LIMITS);
  assert.deepEqual(dialogSize({ wide: true, live: true }, big), {
    fixed: true, width: DIALOG_WIDTH_WIDE, height: big.height, maxHeight: big.maxHeight,
  });
  // Užší okno: běžná výška obsahového modalu, strop výšky nechává na Modal.
  const normal = contentModalSize(1000, 16, LIMITS);
  assert.equal(normal.big, false);
  assert.deepEqual(dialogSize({ wide: true, live: true }, normal), {
    fixed: true, width: DIALOG_WIDTH_WIDE, height: normal.height, maxHeight: undefined,
  });
});

test('dialogSize: ostatní dialogy mají výšku podle obsahu', () => {
  const big = contentModalSize(1920, 16, LIMITS);
  const free = { fixed: false, height: undefined, maxHeight: undefined };
  assert.deepEqual(dialogSize({ wide: true, live: false }, big), { ...free, width: DIALOG_WIDTH_WIDE });
  assert.deepEqual(dialogSize({ wide: false, live: true }, big), { ...free, width: DIALOG_WIDTH });
  assert.deepEqual(dialogSize({ wide: false, live: false }, big), { ...free, width: DIALOG_WIDTH });
});
