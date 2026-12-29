import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  CELL_KEY_OPEN, CELL_KEY_TYPE, cellKeyIntent, cellWithOverride, choiceAriaLabel, choiceBody, choiceErrorText, choiceLookup, donePhase, failedPhase, idlePhase,
  isChoiceCell, isPending, nextPendingIndex, replaceRowById, rowLabelOf, runningPhase, shownChoice,
} from '../../src/components/ui/choiceCell.js';
import { initialValues, requestValues } from '../../src/components/viewer/recordActionRequest.js';

// Výběr v buňce (#225 D9) — tvar jako posílá server.
const CHOICE = {
  action: { id: 'imports.core.chooseTarget', target: { table: 'imports_core_map_entries', recordId: 15 } },
  field: 'target',
  lookup: { table: 'economy_accounting_accounts', filter: { account_level: 4 }, prefer: { number_prefix: '518' } },
  value: null,
  resolved: null,
  placeholder: 'Vyber účet',
};
const CHOSEN = { ...CHOICE, value: 7, resolved: { primary: '518100', secondary: 'Služby' } };
const ITEM = { id: 9, primary: '518200', secondary: 'Nájemné' };

test('isChoiceCell: jen objekt s výběrem', () => {
  assert.equal(isChoiceCell({ choice: CHOICE }), true);
  assert.equal(isChoiceCell('text'), false);
  assert.equal(isChoiceCell({ text: 'x', class: 'muted' }), false);
  assert.equal(isChoiceCell([{ text: 'x' }]), false);
  assert.equal(isChoiceCell(null), false);
  assert.equal(isChoiceCell({ choice: null }), false);
});

test('choiceLookup: prefer platí jen pro prázdné hledání', () => {
  assert.deepEqual(choiceLookup(CHOICE, ''), {
    table: 'economy_accounting_accounts', filter: { account_level: 4, number_prefix: '518' },
  });
  assert.deepEqual(choiceLookup(CHOICE, '  '), {
    table: 'economy_accounting_accounts', filter: { account_level: 4, number_prefix: '518' },
  });
  assert.deepEqual(choiceLookup(CHOICE, '602'), { table: 'economy_accounting_accounts', filter: { account_level: 4 } });
  assert.deepEqual(choiceLookup({ lookup: { table: 't' } }, ''), { table: 't', filter: {} });
});

test('choiceBody: hodnota pole akce', () => {
  assert.deepEqual(choiceBody(CHOICE, 9), { values: { target: 9 } });
});

test('stav buňky: v klidu ukazuje hodnotu serveru', () => {
  assert.deepEqual(shownChoice(CHOICE, idlePhase()), { value: null, resolved: null });
  assert.deepEqual(shownChoice(CHOSEN, idlePhase()), { value: 7, resolved: CHOSEN.resolved });
  assert.equal(isPending(CHOICE, idlePhase()), true);
  assert.equal(isPending(CHOSEN, idlePhase()), false);
});

test('stav buňky: běžící výběr ukazuje vybranou položku', () => {
  const phase = runningPhase(ITEM);
  assert.equal(phase.status, 'running');
  assert.deepEqual(shownChoice(CHOICE, phase), { value: 9, resolved: { primary: '518200', secondary: 'Nájemné' } });
  assert.equal(isPending(CHOICE, phase), false);
});

test('stav buňky: po chybě se vrací hodnota serveru a zůstává text chyby', () => {
  const phase = failedPhase('Syntetický účet vybrat nejde.');
  assert.equal(phase.status, 'error');
  assert.equal(phase.error, 'Syntetický účet vybrat nejde.');
  assert.deepEqual(shownChoice(CHOSEN, phase), { value: 7, resolved: CHOSEN.resolved });
  assert.deepEqual(shownChoice(CHOICE, phase), { value: null, resolved: null });
  assert.equal(isPending(CHOICE, phase), true);
});

test('stav buňky: po úspěchu drží vybranou položku do nové buňky od serveru', () => {
  const phase = donePhase(runningPhase(ITEM));
  assert.equal(phase.status, 'idle');
  assert.equal(phase.error, null);
  assert.equal(shownChoice(CHOICE, phase).value, 9);
  // Nová buňka = klid; ukazuje se, co poslal server.
  assert.equal(shownChoice({ ...CHOICE, value: 9, resolved: { primary: '518200' } }, idlePhase()).resolved.primary, '518200');
});

test('choiceErrorText: zpráva pole z 422, jinak zpráva chyby, jinak náhradní', () => {
  const invalid = { success: false, error: { code: 'RECORD_ACTION_INVALID', message: 'Invalid', details: [
    { field: 'target', code: 'invalid', message: 'Účet je archivovaný.' },
  ] } };
  assert.equal(choiceErrorText(invalid, 'x'), 'Účet je archivovaný.');
  assert.equal(choiceErrorText({ success: false, error: { message: 'Jen ke čtení' } }, 'x'), 'Jen ke čtení');
  assert.equal(choiceErrorText(null, 'Nepodařilo se'), 'Nepodařilo se');
});

test('nextPendingIndex: další nevyřízený za aktuálním, dokola', () => {
  assert.equal(nextPendingIndex([false, true, false, true], 1), 3);
  assert.equal(nextPendingIndex([true, false, false, false], 2), 0);
  assert.equal(nextPendingIndex([false, false, true], 2), -1, 'sám sebe nepočítá');
  assert.equal(nextPendingIndex([false, false, false], 0), -1);
  assert.equal(nextPendingIndex([], -1), -1);
});

test('choiceAriaLabel: název sloupce a řádku', () => {
  assert.equal(choiceAriaLabel('Cíl', '518 — Ostatní služby'), 'Cíl — 518 — Ostatní služby');
  assert.equal(choiceAriaLabel('Cíl', ''), 'Cíl');
});

test('rowLabelOf: text první buňky, která není výběr', () => {
  const columns = [{ id: 'target' }, { id: 'key' }, { id: 'name' }];
  assert.equal(rowLabelOf({ target: { choice: CHOICE }, key: { text: '518', class: 'primary' }, name: 'Služby' }, columns), '518');
  assert.equal(rowLabelOf({ target: { choice: CHOICE }, key: null, name: [{ text: 'Služby', badge: 'neutral' }] }, columns), 'Služby');
  assert.equal(rowLabelOf({ target: { choice: CHOICE } }, columns), '');
});

test('replaceRowById: nahradí jen řádek se stejným id a zachová pořadí', () => {
  const rows = [{ id: 1, cells: { a: 'x' } }, { id: 2, cells: { a: 'y' } }];
  const next = replaceRowById(rows, { id: 2, cells: { a: 'z' } });
  assert.deepEqual(next.map((row) => row.cells.a), ['x', 'z']);
  assert.equal(next[0], rows[0]);
  assert.deepEqual(replaceRowById(rows, { id: 9, cells: {} }), rows);
});

test('cellWithOverride: buňka bloku table po výběru', () => {
  const row = { name: 'Položka', account: { choice: CHOICE } };
  assert.equal(cellWithOverride(row, 0, 'account', {}), row.account);
  assert.deepEqual(cellWithOverride(row, 0, 'account', { '0:account': CHOSEN }), { choice: CHOSEN });
  assert.equal(cellWithOverride(row, 1, 'account', { '0:account': CHOSEN }), row.account);
  assert.equal(cellWithOverride(row, 0, 'name', { '0:account': CHOSEN }), 'Položka');
});

test('pole lookup v dialogu akce: výchozí id a hodnota pro server', () => {
  const fields = [
    { id: 'account', type: 'lookup', label: 'Účet', required: true, default: 7, lookup: { table: 'accounts' } },
    { id: 'other', type: 'lookup', label: 'Jiný', lookup: { table: 'accounts' } },
  ];
  const values = initialValues(fields);
  assert.deepEqual(values, { account: 7, other: null });
  assert.deepEqual(requestValues(fields, values), { account: 7, other: null });
});

// Psaní rovnou do buňky (#225 D9, U8).
const key = (k, extra = {}) => ({ key: k, ...extra });

test('cellKeyIntent: znak začíná psaní', () => {
  for (const k of ['5', 'a', 'Z', 'č', 'ř', 'Ň', '/', '-', '.', '€', '😀']) {
    assert.equal(cellKeyIntent(key(k)), CELL_KEY_TYPE, k);
  }
  assert.equal(cellKeyIntent(key('A', { shiftKey: true })), CELL_KEY_TYPE);
});

test('cellKeyIntent: mrtvá klávesa a IME začínají psaní — znak se složí až v poli', () => {
  assert.equal(cellKeyIntent(key('Dead')), CELL_KEY_TYPE);
  assert.equal(cellKeyIntent(key('Dead', { shiftKey: true })), CELL_KEY_TYPE);
  assert.equal(cellKeyIntent(key('Process')), CELL_KEY_TYPE);
  assert.equal(cellKeyIntent(key('Unidentified', { keyCode: 229 })), CELL_KEY_TYPE);
  assert.equal(cellKeyIntent(key('a', { isComposing: true })), CELL_KEY_TYPE);
});

test('cellKeyIntent: šipka dolů otevře bez textu, Enter a mezerník nechává tlačítku', () => {
  assert.equal(cellKeyIntent(key('ArrowDown')), CELL_KEY_OPEN);
  assert.equal(cellKeyIntent(key('ArrowDown', { altKey: true })), CELL_KEY_OPEN);
  assert.equal(cellKeyIntent(key('Enter')), null);
  assert.equal(cellKeyIntent(key(' ')), null);
});

test('cellKeyIntent: zkratky s Ctrl, Alt a Cmd se neberou', () => {
  assert.equal(cellKeyIntent(key('c', { ctrlKey: true })), null);
  assert.equal(cellKeyIntent(key('v', { metaKey: true })), null);
  assert.equal(cellKeyIntent(key('d', { altKey: true })), null);
  assert.equal(cellKeyIntent(key('b', { ctrlKey: true, shiftKey: true })), null);
  assert.equal(cellKeyIntent(key('ArrowDown', { ctrlKey: true })), null);
  assert.equal(cellKeyIntent(key('ArrowDown', { metaKey: true })), null);
  assert.equal(cellKeyIntent(key('Dead', { altKey: true })), null);
});

test('cellKeyIntent: AltGr píše znak, i když ho Windows hlásí jako Ctrl + Alt', () => {
  const altGraph = { getModifierState: (name) => name === 'AltGraph' };
  assert.equal(cellKeyIntent(key('@', { ctrlKey: true, altKey: true, ...altGraph })), CELL_KEY_TYPE);
  assert.equal(cellKeyIntent(key('\\', { ...altGraph })), CELL_KEY_TYPE);
  assert.equal(cellKeyIntent(key('@', { ctrlKey: true, altKey: true, getModifierState: () => false })), null);
});

test('cellKeyIntent: ostatní klávesy buňce nepatří', () => {
  for (const k of ['Tab', 'Escape', 'ArrowUp', 'ArrowLeft', 'Backspace', 'Delete', 'F2', 'Shift', 'Control', 'Home', 'Unidentified', '']) {
    assert.equal(cellKeyIntent(key(k)), null, k);
  }
  assert.equal(cellKeyIntent(key('a', { defaultPrevented: true })), null);
  assert.equal(cellKeyIntent(null), null);
  assert.equal(cellKeyIntent({}), null);
});
