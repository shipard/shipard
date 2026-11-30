import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createObjectUrlCache } from '../../src/utils/objectUrlCache.js';

/** Cache nad falešným načítáním: URL = `blob:<klíč>#<pořadí>`, eviduje uvolnění. */
function fixture(options = {}) {
  const loads = [];
  const revoked = [];
  let counter = 0;
  const sizes = options.sizes ?? {};
  const failing = new Set(options.failing ?? []);

  const cache = createObjectUrlCache({
    load: async (key) => {
      loads.push(key);
      if (options.gate) await options.gate;
      if (failing.has(key)) return null;
      return { key, size: sizes[key] ?? 10 };
    },
    createUrl: (blob) => `blob:${blob.key}#${++counter}`,
    revokeUrl: (url) => revoked.push(url),
    limit: options.limit ?? 3,
    maxBytes: options.maxBytes ?? 1000,
  });
  return { cache, loads, revoked };
}

test('druhé čtení téhož klíče nenačítá znovu', async () => {
  const { cache, loads } = fixture();
  const first = await cache.get('1:200');
  const second = await cache.get('1:200');

  assert.equal(first, 'blob:1:200#1');
  assert.equal(second, first);
  assert.deepEqual(loads, ['1:200']);
  assert.equal(cache.peek('1:200'), first);
});

test('souběžná čtení sdílejí jedno načtení', async () => {
  const { cache, loads } = fixture();
  const [a, b] = await Promise.all([cache.get('1:200'), cache.get('1:200')]);

  assert.equal(a, b);
  assert.deepEqual(loads, ['1:200']);
});

test('nad mezí vyřadí nejdéle nepoužitou položku a uvolní její URL', async () => {
  const { cache, revoked } = fixture({ limit: 3 });
  await cache.get('a');
  await cache.get('b');
  await cache.get('c');
  // „a“ je znovu použitá — nejstarší je teď „b“.
  await cache.get('a');
  await cache.get('d');

  assert.equal(cache.size, 3);
  assert.deepEqual(revoked, ['blob:b#2']);
  assert.equal(cache.peek('b'), null);
  assert.notEqual(cache.peek('a'), null);
});

test('peek počítá jako použití', async () => {
  const { cache, revoked } = fixture({ limit: 2 });
  await cache.get('a');
  await cache.get('b');
  cache.peek('a');
  await cache.get('c');

  assert.deepEqual(revoked, ['blob:b#2']);
});

test('mez velikosti vyřazuje podle součtu bajtů', async () => {
  const { cache, revoked } = fixture({ limit: 10, maxBytes: 100, sizes: { a: 60, b: 30, c: 40 } });
  await cache.get('a');
  await cache.get('b');
  assert.equal(cache.bytes, 90);

  await cache.get('c');
  assert.deepEqual(revoked, ['blob:a#1']);
  assert.equal(cache.bytes, 70);
});

test('položka větší než mez velikosti v cache zůstane sama', async () => {
  const { cache, revoked } = fixture({ limit: 10, maxBytes: 100, sizes: { a: 10, big: 500 } });
  await cache.get('a');
  await cache.get('big');

  assert.deepEqual(revoked, ['blob:a#1']);
  assert.equal(cache.size, 1);
  assert.notEqual(cache.peek('big'), null);
});

test('neúspěšné načtení se neukládá a další čtení to zkusí znovu', async () => {
  const { cache, loads } = fixture({ failing: ['x'] });

  assert.equal(await cache.get('x'), null);
  assert.equal(cache.size, 0);
  assert.equal(await cache.get('x'), null);
  assert.deepEqual(loads, ['x', 'x']);
});

test('výjimka při načítání je neúspěch, ne pád', async () => {
  const cache = createObjectUrlCache({
    load: async () => {
      throw new Error('network');
    },
    createUrl: () => 'blob:never',
    revokeUrl: () => {},
  });

  assert.equal(await cache.get('x'), null);
  assert.equal(cache.size, 0);
});

test('clear uvolní všechna URL', async () => {
  const { cache, revoked } = fixture();
  await cache.get('a');
  await cache.get('b');
  cache.clear();

  assert.deepEqual(revoked.sort(), ['blob:a#1', 'blob:b#2']);
  assert.equal(cache.size, 0);
  assert.equal(cache.bytes, 0);
  assert.equal(cache.peek('a'), null);
});

test('načítání rozběhnuté před clear už nic neuloží', async () => {
  let release;
  const gate = new Promise((resolve) => {
    release = resolve;
  });
  const { cache, revoked } = fixture({ gate });

  const running = cache.get('a');
  cache.clear();
  release();

  assert.equal(await running, null);
  assert.equal(cache.size, 0);
  assert.deepEqual(revoked, []);
});

test('po clear se klíč načte znovu', async () => {
  const { cache, loads } = fixture();
  await cache.get('a');
  cache.clear();
  const again = await cache.get('a');

  assert.equal(again, 'blob:a#2');
  assert.deepEqual(loads, ['a', 'a']);
});
