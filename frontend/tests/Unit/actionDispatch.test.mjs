// Sdílený spouštěč akcí (#194 D4, U5): výběr obsluhy podle druhu akce,
// navigační volání (včetně plochého tvaru `open_viewer` z detailu), klíč
// akce pro stránku s víc záznamy a rozbor neúspěšné akce záznamu.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  HANDLER_CONFIRM, HANDLER_DETAIL, HANDLER_DIALOG, HANDLER_NAVIGATE, HANDLER_RUN,
  STALE_ERROR_CODES, actionFailure, actionHandler, actionKey, detailNavigates, detailTarget,
} from '../../src/components/actions/actionDispatch.js';
import { NAV_ACTION_KINDS, isNavAction, navCall } from '../../src/utils/navActionCall.js';

const recordTarget = { table: 'test_uihost_records', recordId: 7 };

test('navigační druhy jdou obsluhou navigace', () => {
  assert.deepEqual(NAV_ACTION_KINDS, ['open_viewer', 'open_panel', 'open_report', 'open_page']);
  for (const kind of NAV_ACTION_KINDS) {
    assert.equal(actionHandler({ id: 'a', kind, target: {} }), HANDLER_NAVIGATE);
  }
});

test('open_detail jde náhledem záznamu', () => {
  assert.equal(actionHandler({ id: 'a', kind: 'open_detail', target: {} }), HANDLER_DETAIL);
});

test('akce záznamu: dialog má přednost před potvrzením, bez obojího běží rovnou', () => {
  const base = { id: 'test.m.a', kind: 'record_action', target: recordTarget };
  assert.equal(actionHandler({ ...base, dialog: { fields: [] }, confirm: 'Opravdu?' }), HANDLER_DIALOG);
  assert.equal(actionHandler({ ...base, dialog: null, confirm: 'Opravdu?' }), HANDLER_CONFIRM);
  assert.equal(actionHandler({ ...base, dialog: null, confirm: null }), HANDLER_RUN);
  assert.equal(actionHandler(base), HANDLER_RUN);
});

test('druhy, které řeší hostitel sám, spouštěč nezná', () => {
  for (const kind of ['open_form', 'select_row', 'apply_extracted', undefined]) {
    assert.equal(actionHandler({ id: 'a', kind }), null);
  }
  assert.equal(actionHandler(null), null);
  assert.equal(actionHandler(undefined), null);
});

test('navCall: open_viewer z target i z plochých polí akce', () => {
  assert.deepEqual(
    navCall({ kind: 'open_viewer', target: { viewerId: 'docs.core.heads', recordId: 5, viewGroup: 'active', filters: { partner: 3 } } }),
    { method: 'navigateToViewer', args: ['docs.core.heads', 5, 'active', { partner: 3 }, null, null] },
  );
  assert.deepEqual(
    navCall({ kind: 'open_viewer', viewerId: 'economy.accbal.ledger', recordId: 9 }),
    { method: 'navigateToViewer', args: ['economy.accbal.ledger', 9, null, null, null, null] },
  );
  assert.deepEqual(
    navCall({ kind: 'open_viewer', target: { viewerId: 'base.persons.persons' } }),
    { method: 'navigateToViewer', args: ['base.persons.persons', null, null, null, null, null] },
  );
  // Plochá pole mají přednost — tak je četl detail záznamu.
  assert.deepEqual(
    navCall({ kind: 'open_viewer', viewerId: 'a.b.c', target: { viewerId: 'x.y.z', recordId: 2 } }).args,
    ['a.b.c', 2, null, null, null, null],
  );
  // Layout v cíli (#225 D9) — viewer se otevře jako tabulka; jiná hodnota než text se nebere.
  assert.deepEqual(
    navCall({ kind: 'open_viewer', target: { viewerId: 'economy.items.items', filters: { account: 'missing' }, layout: 'grid' } }).args,
    ['economy.items.items', null, null, { account: 'missing' }, 'grid', null],
  );
  assert.equal(navCall({ kind: 'open_viewer', target: { viewerId: 'a.b.c', layout: 3 } }).args[4], null);
  // Záložka v cíli (#225 D10) — id je text nebo číslo (i 0); prázdný text a jiný typ se nebere.
  assert.deepEqual(
    navCall({ kind: 'open_viewer', target: { viewerId: 'a.b.c', filters: { map: 7 }, layout: 'grid', tab: 'toChoose' } }).args,
    ['a.b.c', null, null, { map: 7 }, 'grid', 'toChoose'],
  );
  assert.equal(navCall({ kind: 'open_viewer', target: { viewerId: 'a.b.c', tab: 0 } }).args[5], 0);
  assert.equal(navCall({ kind: 'open_viewer', target: { viewerId: 'a.b.c', tab: '' } }).args[5], null);
  assert.equal(navCall({ kind: 'open_viewer', target: { viewerId: 'a.b.c', tab: ['x'] } }).args[5], null);
});

test('navCall: panel, report a stránka', () => {
  assert.deepEqual(
    navCall({ kind: 'open_panel', label: 'Doplňky', target: { panelId: 'addons' } }),
    { method: 'navigateToPanel', args: ['addons', 'Doplňky'] },
  );
  assert.deepEqual(
    navCall({ kind: 'open_panel', target: { panelId: 'addons' } }).args,
    ['addons', null],
  );
  assert.deepEqual(
    navCall({ kind: 'open_report', target: { reportId: 'economy.vat.returnLive', params: { year: 2026 } } }),
    { method: 'navigateToReport', args: ['economy.vat.returnLive', { year: 2026 }] },
  );
  assert.deepEqual(
    navCall({ kind: 'open_report', target: { reportId: 'economy.vat.returnLive' } }).args,
    ['economy.vat.returnLive', null],
  );
  assert.deepEqual(
    navCall({ kind: 'open_page', target: { pageId: 'test.pages.demo' } }),
    { method: 'navigateToPage', args: ['test.pages.demo'] },
  );
});

test('navCall: akce bez cíle a jiný druh nikam nevedou', () => {
  for (const kind of NAV_ACTION_KINDS) {
    assert.equal(navCall({ kind, target: {} }), null, kind);
    assert.equal(navCall({ kind }), null, kind);
  }
  assert.equal(navCall({ kind: 'record_action', target: recordTarget }), null);
  assert.equal(navCall({ kind: 'open_detail', target: { viewerId: 'a.b.c', recordId: 1 } }), null);
  assert.equal(navCall(null), null);
  assert.equal(navCall(undefined), null);
});

test('actionKey rozliší tutéž akci u různých záznamů', () => {
  const a = { id: 'test.m.close', kind: 'record_action', target: { table: 't', recordId: 1 } };
  const b = { id: 'test.m.close', kind: 'record_action', target: { table: 't', recordId: 2 } };
  assert.notEqual(actionKey(a), actionKey(b));
  assert.equal(actionKey(a), actionKey({ ...a, target: { recordId: 1, table: 't' } }), 'pořadí klíčů cíle nerozhoduje');
  assert.notEqual(actionKey(a), actionKey({ ...a, id: 'test.m.open' }));
  assert.equal(actionKey(a), 'test.m.close|recordId=1|table=t');
});

test('actionKey: akce bez cíle a vnořené hodnoty cíle', () => {
  assert.equal(actionKey({ id: 'refresh' }), 'refresh');
  assert.equal(actionKey({ id: 'r', target: { reportId: 'x', params: { year: 2026 } } }), 'r|reportId=x');
  assert.equal(actionKey(null), '');
});

test('detailTarget chce viewer i záznam', () => {
  assert.deepEqual(
    detailTarget({ viewerId: 'docs.core.heads', recordId: 4, tabId: 'rows' }),
    { viewerId: 'docs.core.heads', recordId: 4, tabId: 'rows' },
  );
  assert.deepEqual(
    detailTarget({ viewerId: 'docs.core.heads', recordId: 0 }),
    { viewerId: 'docs.core.heads', recordId: 0, tabId: null },
  );
  assert.equal(detailTarget({ viewerId: 'docs.core.heads' }), null);
  assert.equal(detailTarget({ recordId: 4 }), null);
  assert.equal(detailTarget(null), null);
  assert.equal(detailTarget(undefined), null);
});

const translateCode = (code) => `<${code}>`;

test('actionFailure: bez odpovědi nic (klient už odhlásil)', () => {
  assert.equal(actionFailure(null, translateCode), null);
  assert.equal(actionFailure(undefined, translateCode), null);
});

test('actionFailure: chyba vstupu akce bez dialogu dá texty do hlášky', () => {
  const result = {
    success: false,
    status: 422,
    error: { code: 'RECORD_ACTION_INVALID', message: 'Invalid', details: [
      { field: '_form', message: 'Zdroj je zamčený.' },
      { field: 'mode', code: 'required' },
    ] },
  };
  const failure = actionFailure(result, translateCode);
  assert.equal(failure.stale, false);
  assert.ok(failure.messages.includes('Zdroj je zamčený.'));
});

test('actionFailure: akce, která pro záznam už neplatí, chce nové načtení', () => {
  for (const code of STALE_ERROR_CODES) {
    assert.deepEqual(
      actionFailure({ success: false, status: 409, error: { code, message: 'x' } }, translateCode),
      { messages: [], stale: true },
      code,
    );
  }
  assert.deepEqual(
    actionFailure({ success: false, status: 403, error: { code: 'DS_READ_ONLY', message: 'x' } }, translateCode),
    { messages: [], stale: false },
  );
  assert.deepEqual(
    actionFailure({ success: false, status: 500, error: null }, translateCode),
    { messages: [], stale: false },
  );
});

// Odkaz z náhledu detailu (#225 D24).
test('isNavAction: jen druhy, které nikam nic neukládají a neotevírají dialog', () => {
  for (const kind of NAV_ACTION_KINDS) assert.equal(isNavAction({ kind }), true, kind);
  for (const kind of ['open_detail', 'record_action', 'open_form', 'select_row', undefined]) {
    assert.equal(isNavAction({ kind }), false, String(kind));
  }
  assert.equal(isNavAction(null), false);
});

test('detailNavigates: náhled nad dialogem akce nikam neodchází', () => {
  assert.equal(detailNavigates(false), true);
  assert.equal(detailNavigates(true), false, 'odchod by zahodil rozepsané hodnoty');
});

test('navCall: odkaz nálezu otevře Položky map na záznamu, mapě a záložce', () => {
  const action = { kind: 'open_viewer', target: { viewerId: 'imports.core.mapEntries', recordId: 41, filters: { map: '3' }, tab: 'chosen' } };
  assert.deepEqual(navCall(action), {
    method: 'navigateToViewer',
    args: ['imports.core.mapEntries', 41, null, { map: '3' }, null, 'chosen'],
  });
});
