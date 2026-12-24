import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isViewerId, parseRecordLink, recordPath } from '../../src/utils/recordLink.js';

// Adresa záznamu v hlavní aplikaci (#222 U42).

test('adresa záznamu: viewer a id záznamu v adrese hlavní aplikace', () => {
  assert.equal(recordPath('/8yft-3sf7-jpg3-pqv7', 'docs.cashRegister.heads', 1415), '/8yft-3sf7-jpg3-pqv7/app/?viewer=docs.cashRegister.heads&record=1415');
  assert.equal(recordPath('', 'docs.cashRegister.heads', '7'), '/app/?viewer=docs.cashRegister.heads&record=7', 'produkce bez prefixu zdroje dat');
});

test('adresa záznamu: neplatný viewer nebo záznam adresu nedá', () => {
  for (const [viewerId, recordId] of [['docs', 1], ['', 1], ['docs.heads', 0], ['docs.heads', -3], ['docs.heads', '1e3'], ['docs.heads', null], ['../x.y', 1], ['docs.heads&x=1', 1], [null, 1]]) {
    assert.equal(recordPath('', viewerId, recordId), null, `${viewerId} / ${recordId}`);
  }
});

test('odkaz z adresy: čte se celý, nebo vůbec', () => {
  assert.deepEqual(parseRecordLink('?viewer=docs.cashRegister.heads&record=1415'), { viewerId: 'docs.cashRegister.heads', recordId: 1415 });
  assert.deepEqual(parseRecordLink('?record=5&viewer=base.persons.persons&x=1'), { viewerId: 'base.persons.persons', recordId: 5 });
  assert.deepEqual(parseRecordLink(recordPath('', 'docs.cashRegister.heads', 12).split('/app/')[1]), { viewerId: 'docs.cashRegister.heads', recordId: 12 }, 'co recordPath složí, parseRecordLink přečte');

  for (const search of ['', '?', '?viewer=docs.cashRegister.heads', '?record=5', '?viewer=docs&record=5', '?viewer=docs.heads&record=abc', '?viewer=docs.heads&record=0', '?viewer=docs.heads&record=', '?viewer=<script>&record=1', '?report=x&fy=2026', null, undefined]) {
    assert.equal(parseRecordLink(search), null, String(search));
  }
});

test('id vieweru je tečková notace', () => {
  for (const id of ['docs.cashRegister.heads', 'base.persons.persons', 'core.ai.modelCatalog', 'a.b']) assert.equal(isViewerId(id), true, id);
  for (const id of ['docs', 'Docs.heads', 'docs..heads', 'docs.heads.', '.docs.heads', 'docs heads', 'docs/heads', 7, null]) assert.equal(isViewerId(id), false, String(id));
});
