import { test } from 'node:test';
import assert from 'node:assert/strict';
import { listToolbarActions, recordToolbarActions } from '../../src/utils/viewerToolbar.js';

const CREATE = { id: 'create', label: 'Přidat', variant: 'primary' };
const EDIT = { id: 'edit', label: 'Otevřít', variant: 'secondary' };
const REGISTRY = { id: 'import_from_registry', label: 'Z registru' };

test('lišta nese akce seznamu v pořadí ze serveru, Otevřít bez výběru neaktivní', () => {
  const actions = listToolbarActions([CREATE, EDIT, REGISTRY], false);

  assert.deepEqual(actions.map(a => a.id), ['create', 'edit', 'import_from_registry']);
  assert.equal(actions[1].disabled, true);
  assert.equal(actions[0].disabled, undefined);
  assert.equal(actions[2].disabled, undefined);
});

test('s řádkem, který jde otevřít, je Otevřít aktivní — seznam akcí je stejný', () => {
  const without = listToolbarActions([CREATE, EDIT, REGISTRY], false);
  const selected = listToolbarActions([CREATE, EDIT, REGISTRY], true);

  assert.deepEqual(selected.map(a => a.id), without.map(a => a.id));
  assert.equal(selected[1].disabled, false);
});

test('lišta definici ze serveru nemění', () => {
  const toolbar = [CREATE, EDIT];
  listToolbarActions(toolbar, false);

  assert.deepEqual(toolbar, [CREATE, EDIT]);
  assert.equal('disabled' in EDIT, false);
});

test('viewer bez akcí a bez Otevřít', () => {
  assert.deepEqual(listToolbarActions(null, true), []);
  assert.deepEqual(listToolbarActions(undefined, false), []);
  assert.deepEqual(listToolbarActions([CREATE], false), [CREATE]);
});

test('hlavička draweru nese Otevřít, akce seznamu ne', () => {
  assert.deepEqual(
    recordToolbarActions([CREATE, EDIT, REGISTRY], [CREATE, EDIT, REGISTRY]),
    [EDIT],
  );
});

test('zamčený záznam nemá v hlavičce draweru Otevřít', () => {
  assert.deepEqual(recordToolbarActions([CREATE, REGISTRY], [CREATE, EDIT, REGISTRY]), []);
});

test('akce, kterou lišta seznamu nenese, v hlavičce draweru zůstává', () => {
  const extra = { id: 'special', label: 'Zvláštní' };

  assert.deepEqual(recordToolbarActions([EDIT, extra], [CREATE, EDIT]), [EDIT, extra]);
  assert.deepEqual(recordToolbarActions(null, null), []);
});
