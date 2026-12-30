import { test } from 'node:test';
import assert from 'node:assert/strict';
import { contentActionAllowed, contentActionButtons } from '../../src/components/content/contentActions.js';
import { isNavAction } from '../../src/utils/navActionCall.js';

const block = {
  type: 'actions',
  items: [
    { id: 'add', label: 'Add', kind: 'open_form', variant: 'primary', icon: 'add', target: { table: 't' } },
    { id: 'open', label: 'Open', kind: 'open_viewer' },
  ],
};

test('blok bez hostitele nic nevykreslí', () => {
  assert.deepEqual(contentActionButtons(block, false), []);
});

test('tlačítka s výchozí variantou secondary a ikonou jen když je', () => {
  const buttons = contentActionButtons(block, true);
  assert.deepEqual(buttons.map((b) => [b.key, b.variant, b.icon]), [
    ['add', 'primary', 'add'],
    ['open', 'secondary', null],
  ]);
  assert.equal(buttons[0].action, block.items[0]);
});

test('jiný typ bloku a akce bez id se přeskočí', () => {
  assert.deepEqual(contentActionButtons({ type: 'table' }, true), []);
  assert.deepEqual(contentActionButtons({ type: 'actions', items: [{ label: 'x' }] }, true), []);
  assert.deepEqual(contentActionButtons(null, true), []);
});

// Náhled záznamu jen ke čtení (#225 D24): hostitel akce zúží na navigační.
test('contentActionAllowed: bez hostitele nic, bez zúžení všechno, se zúžením jen co hostitel umí', () => {
  const viewer = { kind: 'open_viewer', target: { viewerId: 'imports.core.mapEntries', recordId: 41 } };
  const detail = { kind: 'open_detail', target: { viewerId: 'imports.core.mapEntries', recordId: 41 } };
  const record = { id: 'x.run', kind: 'record_action', target: { table: 't', recordId: 1 } };

  for (const action of [viewer, detail, record]) {
    assert.equal(contentActionAllowed(action, false), false, 'bez obsluhy je odkaz prostý text');
    assert.equal(contentActionAllowed(action, false, isNavAction), false);
    assert.equal(contentActionAllowed(action, true), true, 'hostitel s obsluhou akcí dostává všechny');
  }
  assert.equal(contentActionAllowed(viewer, true, isNavAction), true);
  assert.equal(contentActionAllowed(detail, true, isNavAction), false, 'další náhled z náhledu ne');
  assert.equal(contentActionAllowed(record, true, isNavAction), false, 'akce záznamu z náhledu ne');
  for (const none of [null, undefined, 'open_viewer']) {
    assert.equal(contentActionAllowed(none, true), false);
  }
});

test('contentActionButtons: zúžení hostitele nechá jen tlačítka, která umí spustit', () => {
  const mixed = { type: 'actions', items: [
    { id: 'go', kind: 'open_viewer', label: 'Otevřít položky', target: { viewerId: 'x.y' } },
    { id: 'page', kind: 'open_page', label: 'Převod dat', target: { pageId: 'x.page' } },
    { id: 'x.act', kind: 'record_action', label: 'Převést', target: { table: 't', recordId: 7 } },
    { id: 'peek', kind: 'open_detail', label: 'Náhled', target: { viewerId: 'x.y', recordId: 1 } },
  ] };

  assert.deepEqual(contentActionButtons(mixed, true, isNavAction).map((button) => button.key), ['go', 'page']);
  assert.deepEqual(contentActionButtons(mixed, true).map((button) => button.key), ['go', 'page', 'x.act', 'peek']);
  assert.deepEqual(contentActionButtons(mixed, false, isNavAction), []);
});
