import { test } from 'node:test';
import assert from 'node:assert/strict';
import { contentActionButtons } from '../../src/components/content/contentActions.js';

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
