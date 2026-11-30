import { test } from 'node:test';
import assert from 'node:assert/strict';
import { opensInTab } from '../../src/utils/attachmentTypes.js';

test('PDF a rastrové obrázky se otevírají v nové záložce', () => {
  assert.equal(opensInTab('application/pdf'), true);
  assert.equal(opensInTab('image/png'), true);
  assert.equal(opensInTab('image/jpeg'), true);
  assert.equal(opensInTab('IMAGE/PNG'), true);
  assert.equal(opensInTab('application/pdf; charset=binary'), true);
});

test('typ, který umí nést skript, se v záložce neotevírá', () => {
  // Stránka z blob: adresy běží v originu aplikace.
  assert.equal(opensInTab('image/svg+xml'), false);
  assert.equal(opensInTab('text/html'), false);
  assert.equal(opensInTab('application/xhtml+xml'), false);
  assert.equal(opensInTab('text/xml'), false);
});

test('ostatní a neznámé typy se stahují', () => {
  assert.equal(opensInTab('application/zip'), false);
  assert.equal(opensInTab('application/octet-stream'), false);
  assert.equal(opensInTab(''), false);
  assert.equal(opensInTab(null), false);
  assert.equal(opensInTab(undefined), false);
});
