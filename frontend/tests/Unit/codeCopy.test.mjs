import { test } from 'node:test';
import assert from 'node:assert/strict';
import { canCopyCode, copyCode } from '../../src/components/content/codeCopy.js';

const clipboard = () => {
  const written = [];
  return { written, writeText: async (text) => void written.push(text) };
};

test('tlačítko jen u bloku code s copy: true', () => {
  const c = clipboard();
  assert.equal(canCopyCode({ type: 'code', text: 'ls', copy: true }, c), true);
  assert.equal(canCopyCode({ type: 'code', text: 'ls' }, c), false);
  assert.equal(canCopyCode({ type: 'code', text: 'ls', copy: false }, c), false);
  assert.equal(canCopyCode({ type: 'code', text: 'ls', copy: 'true' }, c), false);
  assert.equal(canCopyCode({ type: 'text', text: 'ls', copy: true }, c), false);
  assert.equal(canCopyCode({ type: 'code', copy: true }, c), false);
  assert.equal(canCopyCode(null, c), false);
});

test('bez schránky (nezabezpečený kontext) se tlačítko neukáže', () => {
  const block = { type: 'code', text: 'ls', copy: true };
  assert.equal(canCopyCode(block, undefined), false);
  assert.equal(canCopyCode(block, null), false);
  assert.equal(canCopyCode(block, {}), false);
});

test('do schránky jde přesně text bloku', async () => {
  const c = clipboard();
  const text = "cd /x && printf '%s\\n' \"a  b\"\n  druhý řádek\n";
  assert.equal(await copyCode({ type: 'code', text, copy: true }, c), true);
  assert.deepEqual(c.written, [text]);
});

test('odmítnutý zápis vrací false a nevyhodí', async () => {
  const denied = { writeText: async () => { throw new Error('denied'); } };
  assert.equal(await copyCode({ text: 'ls' }, denied), false);
});
