import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {
  parseJsonc, readPosDataset, plain, minorFromText, amountFromMinor, insideViewport, numberGaps, posUrl, PosWalkthroughState,
} from './pos.mjs';

function tmpSet() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'shpd-pos-set-'));
  fs.mkdirSync(path.join(dir, 'items'));
  fs.mkdirSync(path.join(dir, 'posRegisters'));
  fs.writeFileSync(path.join(dir, 'items/0001-rohlik.jsonc'), '{ "code": "ROHLIK", "name": "Rohlík" }');
  fs.writeFileSync(path.join(dir, 'items/0002-vanocka.jsonc'), '// bez tlačítka\n{ "code": "VANOCKA", "name": "Vánočka // máslová", "ean": "2000000000022", }');
  fs.writeFileSync(path.join(dir, 'posRegisters/0002-stanek.jsonc'), JSON.stringify({ register: { code: 'STANEK', name: 'Stánek', sortOrder: 2 }, groups: [] }));
  fs.writeFileSync(
    path.join(dir, 'posRegisters/0001-hlavni.jsonc'),
    JSON.stringify({
      register: { code: 'HLAVNI', name: 'Hlavní kasa', sortOrder: 1 },
      groups: [{ name: 'Pečivo', buttons: [{ item: 'ROHLIK', ask: 'quantity' }, { item: 'VANOCKA', label: 'Vánočka' }] }],
    }),
  );
  return dir;
}

test('parseJsonc: komentáře mimo řetězce a čárka před závorkou', () => {
  assert.deepEqual(parseJsonc('{ /* a */ "a": "x // y", // konec\n "b": [1, 2,], }'), { a: 'x // y', b: [1, 2] });
  assert.deepEqual(parseJsonc('{"a": "uvozovka \\" a , }"}'), { a: 'uvozovka " a , }' });
});

test('readPosDataset: názvy, čárové kódy, tlačítka a kasy ze sady', () => {
  const dir = tmpSet();
  try {
    const set = readPosDataset(dir);
    assert.equal(set.itemName('ROHLIK'), 'Rohlík');
    assert.equal(set.itemName('VANOCKA'), 'Vánočka // máslová');
    assert.equal(set.ean('VANOCKA'), '2000000000022');
    assert.throws(() => set.ean('ROHLIK'), /čárový kód/);
    assert.throws(() => set.item('NENI'), /NENI/);
    assert.deepEqual(set.registerNames(), ['Hlavní kasa', 'Stánek']);
    assert.deepEqual(set.groupNames('HLAVNI'), ['Pečivo']);
    assert.deepEqual(set.button('HLAVNI', 'ROHLIK'), { group: 'Pečivo', text: 'Rohlík', ask: 'quantity' });
    assert.deepEqual(set.button('HLAVNI', 'VANOCKA'), { group: 'Pečivo', text: 'Vánočka', ask: null });
    assert.deepEqual(set.buttonTexts('HLAVNI', 'Pečivo'), ['Rohlík', 'Vánočka']);
    assert.equal(set.hasButton('STANEK', 'ROHLIK'), false);
    assert.throws(() => set.button('STANEK', 'ROHLIK'), /STANEK/);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('čísla z obrazovky', () => {
  assert.equal(plain(' 1\u00a0234,50\u00a0CZK \n'), '1 234,50 CZK');
  assert.equal(minorFromText('1\u00a0234,50 CZK'), 123450);
  assert.equal(minorFromText('437,00 CZK'), 43700);
  assert.equal(minorFromText('0,35 kg × 219,00'), 35);
  assert.equal(minorFromText('3,5'), 350);
  assert.equal(minorFromText('63'), 6300);
  assert.equal(minorFromText('-12,30'), -1230);
  assert.equal(minorFromText('—'), null);
  assert.equal(amountFromMinor(43700), 437);
  assert.equal(amountFromMinor(6990), 69.9);
});

test('insideViewport: celý prvek v okně', () => {
  const viewport = { width: 390, height: 844 };
  assert.equal(insideViewport({ x: 0, y: 0, width: 390, height: 40 }, viewport), true);
  assert.equal(insideViewport({ x: 300, y: 10, width: 91, height: 40 }, viewport), false);
  assert.equal(insideViewport({ x: 10, y: 820, width: 50, height: 40 }, viewport), false);
  assert.equal(insideViewport({ x: -4, y: 10, width: 50, height: 40 }, viewport), false);
  assert.equal(insideViewport({ x: 10, y: 10, width: 0, height: 40 }, viewport), false);
  assert.equal(insideViewport(null, viewport), false);
});

test('posUrl', () => {
  assert.equal(posUrl('http://127.0.0.1/abcd/app/'), 'http://127.0.0.1/abcd/app/pos/');
  assert.equal(posUrl('http://127.0.0.1/abcd/app'), 'http://127.0.0.1/abcd/app/pos/');
});

test('PosWalkthroughState: zápis nese provedené prodeje', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'shpd-pos-state-'));
  try {
    const state = new PosWalkthroughState({ expected: 2, outputDir: dir });
    state.begin('pos:cash');
    state.sold({ step: 'pos:cash', register: 'HLAVNI', method: 'cash', amount: 437, total: 436.91, number: 'P1', docId: 5, rows: [] });
    state.applied_(5);
    state.sold({ step: 'pos:stand', register: 'STANEK', method: 'cash', amount: 67, total: 67, number: 'P2', docId: 6, rows: [] });
    state.sold({ step: 'pos:card', register: 'HLAVNI', method: 'card', amount: 69.9, total: 69.9, number: 'P3', docId: 7, rows: [] });
    state.cancelled += 1;
    assert.deepEqual(state.salesOf('HLAVNI').map((sale) => sale.number), ['P3', 'P1']);
    state.finish(0);
    const written = JSON.parse(fs.readFileSync(state.write(), 'utf8'));
    assert.equal(written.expected, 2);
    assert.equal(written.applied[0].cardId, 'pos:cash');
    assert.equal(written.performed.sales.length, 3);
    assert.equal(written.performed.cancelled, 1);
    assert.equal(written.complete, true);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('numberGaps: čísla prodejek jedné řady jdou za sebou', () => {
  assert.deepEqual(numberGaps(['14POK2600001', '14POK2600002', '14POK2600003']), []);
  assert.deepEqual(numberGaps(['14POK2600009', '14POK2600010']), []);
  assert.deepEqual(numberGaps(['A99', 'A100']), []);
  assert.deepEqual(numberGaps(['14POK2600001']), []);
  assert.deepEqual(numberGaps([]), []);
});

test('numberGaps: vynechané číslo, stejné číslo a číslo bez pořadí je mezera', () => {
  assert.deepEqual(numberGaps(['14POK2600001', '14POK2600003']), [{ after: '14POK2600001', next: '14POK2600003' }]);
  assert.deepEqual(numberGaps(['14POK2600002', '14POK2600002']), [{ after: '14POK2600002', next: '14POK2600002' }]);
  assert.deepEqual(numberGaps(['A-1', 'koncept']), [{ after: 'A-1', next: 'koncept' }]);
  assert.deepEqual(numberGaps(['A-7', 'B-8']), [{ after: 'A-7', next: 'B-8' }]);
});
