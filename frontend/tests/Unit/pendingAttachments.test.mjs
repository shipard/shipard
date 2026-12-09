import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addPending, removePending, uploadPending } from '../../src/utils/pendingAttachments.js';

// Stačí tvar `File`, který funkce čtou — název, velikost, čas změny.
const file = (name, size = 100, lastModified = 1) => ({ name, size, lastModified });

const contract = file('smlouva.pdf', 2048);
const photo = file('foto.jpg', 4096);
const plan = file('plan.png', 512);

test('addPending: přidává na konec a původní pole nemění', () => {
  const before = [contract];
  const after = addPending(before, [photo, plan]);
  assert.deepEqual(after, [contract, photo, plan]);
  assert.deepEqual(before, [contract]);
  assert.notEqual(after, before);
});

test('addPending: stejný soubor podruhé nepřidá', () => {
  assert.deepEqual(addPending([contract], [{ ...contract }, photo]), [contract, photo]);
});

test('addPending: duplicita uvnitř jednoho výběru zůstane jednou', () => {
  assert.deepEqual(addPending([], [photo, { ...photo }]), [photo]);
});

test('addPending: stejný název s jinou velikostí nebo časem je jiný soubor', () => {
  const bigger = file('smlouva.pdf', 9999);
  const newer = file('smlouva.pdf', 2048, 2);
  assert.deepEqual(addPending([contract], [bigger, newer]), [contract, bigger, newer]);
});

test('addPending: bere i objekt podobný poli (FileList) a prázdný vstup', () => {
  const fileList = { 0: contract, 1: photo, length: 2 };
  assert.deepEqual(addPending([], fileList), [contract, photo]);
  assert.deepEqual(addPending([contract], null), [contract]);
  assert.deepEqual(addPending(null, [photo]), [photo]);
});

test('removePending: odebere jen soubor na pozici a původní pole nemění', () => {
  const before = [contract, photo, plan];
  assert.deepEqual(removePending(before, 1), [contract, plan]);
  assert.deepEqual(before, [contract, photo, plan]);
});

test('removePending: pozice mimo seznam nic neodebere', () => {
  assert.deepEqual(removePending([contract], 5), [contract]);
});

test('uploadPending: nahrává postupně v pořadí seznamu', async () => {
  const order = [];
  let running = 0;
  const upload = async (f) => {
    assert.equal(running, 0, 'soubory se nesmí nahrávat souběžně');
    running++;
    await new Promise((resolve) => setTimeout(resolve, 1));
    order.push(f.name);
    running--;
    return { success: true };
  };
  const result = await uploadPending([contract, photo, plan], upload);
  assert.deepEqual(order, ['smlouva.pdf', 'foto.jpg', 'plan.png']);
  assert.deepEqual(result, { uploaded: 3, failed: [] });
});

test('uploadPending: selhání jednoho souboru nezastaví další', async () => {
  const upload = async (f) => (f === photo ? { success: false, error: { code: 'UPLOAD_ERROR' } } : { success: true });
  assert.deepEqual(await uploadPending([contract, photo, plan], upload), {
    uploaded: 2,
    failed: ['foto.jpg'],
  });
});

test('uploadPending: výjimka (odpověď není JSON, chyba sítě) je selhání, ne pád', async () => {
  const upload = async (f) => {
    if (f === contract) throw new SyntaxError('Unexpected token <');
    return { success: true };
  };
  assert.deepEqual(await uploadPending([contract, photo], upload), {
    uploaded: 1,
    failed: ['smlouva.pdf'],
  });
});

test('uploadPending: odpověď bez `success` je selhání', async () => {
  assert.deepEqual(await uploadPending([contract, photo], async () => null), {
    uploaded: 0,
    failed: ['smlouva.pdf', 'foto.jpg'],
  });
});

test('uploadPending: hlásí průběh po každém souboru, i po neúspěšném', async () => {
  const progress = [];
  await uploadPending(
    [contract, photo],
    async (f) => ({ success: f !== contract }),
    (done, total) => progress.push([done, total]),
  );
  assert.deepEqual(progress, [[1, 2], [2, 2]]);
});

test('uploadPending: prázdná fronta nic nevolá', async () => {
  let calls = 0;
  const result = await uploadPending([], async () => { calls++; return { success: true }; });
  assert.deepEqual(result, { uploaded: 0, failed: [] });
  assert.equal(calls, 0);
});
