import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  stateBadge,
  addonButtons,
  managedNote,
  needsPolling,
  finishedChange,
  changeToast,
  changeOutcome,
  changeActionKey,
  changeAuthor,
  disableDialog,
  ruleMessage,
} from '../../src/utils/addons.js';

test('stateBadge: každý stav má štítek, neznámý je neutrální', () => {
  assert.deepEqual(stateBadge('disabled'), { style: 'neutral', labelKey: 'addons.state.disabled' });
  assert.deepEqual(stateBadge('enabled'), { style: 'success', labelKey: 'addons.state.enabled' });
  assert.equal(stateBadge('dependency').labelKey, 'addons.state.dependency');
  assert.equal(stateBadge('running').labelKey, 'addons.state.running');
  assert.deepEqual(stateBadge('incomplete'), { style: 'danger', labelKey: 'addons.state.incomplete' });
  assert.deepEqual(stateBadge('whatever'), { style: 'neutral', labelKey: 'addons.state.unknown' });
});

test('addonButtons: tlačítka jen z akcí serveru, ne ze stavu', () => {
  assert.deepEqual(addonButtons({ state: 'disabled', actions: ['enable'] }).map((b) => b.id), ['enable']);
  assert.deepEqual(addonButtons({ state: 'enabled', actions: ['disable'] }).map((b) => b.id), ['disable']);
  assert.deepEqual(addonButtons({ state: 'incomplete', actions: ['finish'] }).map((b) => b.id), ['finish']);
  // Doplněk aktivní jako závislost, běžící změna, nedostupné zapnutí: bez tlačítka.
  assert.deepEqual(addonButtons({ state: 'dependency', actions: [] }), []);
  assert.deepEqual(addonButtons({ state: 'disabled', actions: [] }), []);
  assert.deepEqual(addonButtons({ state: 'enabled' }), []);
  assert.deepEqual(addonButtons(null), []);
  // Neznámá akce se přeskočí; Zapnout je hlavní akce, Vypnout vedlejší.
  assert.deepEqual(addonButtons({ actions: ['uninstall', 'disable', 'enable'] }).map((b) => [b.id, b.variant]), [
    ['enable', 'primary'],
    ['disable', 'secondary'],
  ]);
  assert.equal(addonButtons({ actions: ['finish'] })[0].labelKey, 'addons.action.finish');
});

test('managedNote: věta jen u doplňku spravovaného správcem serveru', () => {
  assert.equal(managedNote({ state: 'enabled', managed: true, actions: [] }), 'addons.managed');
  assert.equal(managedNote({ state: 'incomplete', managed: true }), 'addons.managed');
  assert.equal(managedNote({ state: 'enabled', managed: false }), null);
  // Starší odpověď bez pole a cokoli jiného než `true` větu nemá.
  assert.equal(managedNote({ state: 'enabled' }), null);
  assert.equal(managedNote({ managed: 'yes' }), null);
  assert.equal(managedNote(null), null);
});

test('needsPolling: jen když běží změna nebo upgrade', () => {
  assert.equal(needsPolling({ busy: true, change: null }), true);
  assert.equal(needsPolling({ busy: false }), false);
  assert.equal(needsPolling(null), false);
  assert.equal(needsPolling({}), false);
});

test('finishedChange: sledovaná změna doběhla', () => {
  const running = { busy: true, change: { id: 5 }, history: [{ id: 5, state: 'running' }] };
  const done = { busy: false, change: null, history: [{ id: 6, state: 'done' }, { id: 5, state: 'done' }] };

  assert.deepEqual(finishedChange(5, done), { id: 5, state: 'done' });
  // Pořád běží, nebo hned naběhla další změna.
  assert.equal(finishedChange(5, running), null);
  assert.equal(finishedChange(5, { busy: true, change: { id: 6 }, history: [] }), null);
  // Nesleduje se nic (upgrade z nasazení bez změny, první načtení).
  assert.equal(finishedChange(null, done), null);
  assert.equal(finishedChange(undefined, done), null);
  // Změna z historie vypadla — výsledek neznáme.
  assert.equal(finishedChange(5, { busy: false, history: [] }), null);
  assert.equal(finishedChange(5, null), null);
});

test('changeToast: text podle akce a výsledku', () => {
  assert.deepEqual(
    changeToast({ action: 'enable', state: 'done', module: 'facility.buildings', moduleName: 'Budovy' }),
    { key: 'addons.toast.enable', params: { name: 'Budovy' }, level: 'success' },
  );
  assert.equal(changeToast({ action: 'disable', state: 'done', moduleName: 'Budovy' }).key, 'addons.toast.disable');
  assert.equal(changeToast({ action: 'upgrade', state: 'done', moduleName: 'Budovy' }).key, 'addons.toast.upgrade');
  assert.deepEqual(
    changeToast({ action: 'enable', state: 'incomplete', module: 'facility.buildings' }),
    { key: 'addons.toast.incomplete', params: { name: 'facility.buildings' }, level: 'warning' },
  );
  assert.equal(changeToast({ action: 'disable', state: 'failed', moduleName: 'Budovy' }).key, 'addons.toast.failed');
  assert.deepEqual(changeToast(null), { key: 'addons.toast.failed', params: { name: '' }, level: 'warning' });
});

test('changeOutcome: výsledek změny', () => {
  assert.deepEqual(changeOutcome({ state: 'done' }), { tone: 'success', labelKey: 'addons.result.done' });
  assert.deepEqual(changeOutcome({ state: 'running' }), { tone: 'info', labelKey: 'addons.result.running' });
  assert.deepEqual(changeOutcome({ state: 'incomplete' }), { tone: 'warning', labelKey: 'addons.result.incomplete' });
  // Nedokončenou změnu později uzavřel úspěšný upgrade.
  assert.deepEqual(
    changeOutcome({ state: 'incomplete', completedLater: '2026-11-29T10:00:00+00:00' }),
    { tone: 'success', labelKey: 'addons.result.completedLater' },
  );
  assert.deepEqual(changeOutcome({ state: 'failed' }), { tone: 'danger', labelKey: 'addons.result.failed' });
  assert.deepEqual(changeOutcome({ state: 'failed', interrupted: true }), { tone: 'danger', labelKey: 'addons.result.interrupted' });
  assert.equal(changeOutcome(null).labelKey, 'addons.result.unknown');
});

test('changeActionKey', () => {
  assert.equal(changeActionKey({ action: 'enable' }), 'addons.changeAction.enable');
  assert.equal(changeActionKey({ action: 'disable' }), 'addons.changeAction.disable');
  assert.equal(changeActionKey({ action: 'upgrade' }), 'addons.changeAction.upgrade');
  assert.equal(changeActionKey({ action: 'nuke' }), 'addons.changeAction.unknown');
  assert.equal(changeActionKey(null), 'addons.changeAction.unknown');
});

test('changeAuthor: uživatel aplikace jménem, konzole s uživatelem systému', () => {
  assert.deepEqual(changeAuthor({ source: 'app', userName: 'Jana Správcová' }), { text: 'Jana Správcová' });
  assert.deepEqual(changeAuthor({ source: 'app', userName: null }), { key: 'addons.history.unknownUser', params: {} });
  assert.deepEqual(changeAuthor({ source: 'cli', osUser: 'jana' }), { key: 'addons.history.console', params: { user: 'jana' } });
  assert.deepEqual(changeAuthor({ source: 'cli', osUser: null }), { key: 'addons.history.consoleUnknown', params: {} });
  // Jméno uživatele se u konzole nebere, i kdyby přišlo.
  assert.deepEqual(changeAuthor({ source: 'cli', osUser: 'root', userName: 'x' }).params, { user: 'root' });
});

test('disableDialog: blok brání potvrzení, varování ne', () => {
  const clean = disableDialog({ findings: [], modules: [{ id: 'facility.buildings', name: 'Budovy' }], fingerprint: 'abc' });
  assert.deepEqual(clean, { blocks: [], warnings: [], modules: ['Budovy'], canConfirm: true, fingerprint: 'abc' });

  const warned = disableDialog({
    findings: [{ severity: 'warning', message: 'Smluv: 3', count: 3, module: 'facility.buildings' }],
    modules: [{ id: 'facility.buildings', name: 'Budovy' }, { id: 'facility.core' }],
    fingerprint: 'f1',
  });
  assert.deepEqual(warned.warnings, ['Smluv: 3']);
  assert.deepEqual(warned.modules, ['Budovy', 'facility.core']);
  assert.equal(warned.canConfirm, true);

  const blocked = disableDialog({
    findings: [
      { severity: 'warning', message: 'Platných registrací: 1' },
      { severity: 'block', message: 'Tržeb: 2' },
      { severity: 'block', message: '' },
      { severity: 'note', message: 'ignorováno' },
    ],
    fingerprint: 'f2',
  });
  assert.deepEqual(blocked.blocks, ['Tržeb: 2']);
  assert.deepEqual(blocked.warnings, ['Platných registrací: 1']);
  assert.equal(blocked.canConfirm, false);
  assert.deepEqual(blocked.modules, []);

  // Tělo chyby 409 nese nálezy v `details` stejného tvaru; prázdný vstup nespadne.
  assert.deepEqual(disableDialog(null), { blocks: [], warnings: [], modules: [], canConfirm: true, fingerprint: '' });
  assert.equal(disableDialog({ fingerprint: 42 }).fingerprint, '');
});

test('ruleMessage: klíč podle kódu pravidla a kdo doplněk potřebuje', () => {
  assert.deepEqual(
    ruleMessage({ code: 'ADDON_RULES', details: [{ code: 'requiredBy', requiredBy: [{ id: 'a.b', name: 'Místnosti' }, { id: 'c.d' }] }] }),
    { key: 'addons.rule.requiredBy', params: { modules: 'Místnosti, c.d', prerequisites: '' } },
  );
  assert.deepEqual(
    ruleMessage({ details: [{ code: 'alreadyActive' }] }),
    { key: 'addons.rule.alreadyActive', params: { modules: '', prerequisites: '' } },
  );
  // #216 D2: doplněk potřebuje moduly, které zdroj dat nemá.
  assert.deepEqual(
    ruleMessage({ details: [{ code: 'missingPrerequisite', prerequisites: [{ id: 'docs.core', name: 'Doklady' }, { id: 'base.places' }] }] }),
    { key: 'addons.rule.missingPrerequisite', params: { modules: '', prerequisites: 'Doklady, base.places' } },
  );
  assert.equal(ruleMessage({ details: [{ code: 'notAllowed' }] }).key, 'addons.rule.notAllowed');
  assert.equal(ruleMessage({ details: [{ code: 'notOffered' }] }).key, 'addons.rule.notOffered');
  assert.equal(ruleMessage({ details: [{ code: 'somethingNew' }] }).key, 'addons.rule.unknown');
  assert.equal(ruleMessage({ details: { findings: [] } }).key, 'addons.rule.unknown');
  assert.equal(ruleMessage(null).key, 'addons.rule.unknown');
});
