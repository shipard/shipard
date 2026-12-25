// Účtenka v prohlížeči (#222 U45, U49, U51): řádky ze struktury, kterou
// posílá server. Vzory `tests/Fixtures/EscPos/*.receipt.json` vyrábí PHP ze
// stejné šablony jako bajty pro tiskárnu (`EscPosFixturesTest` je hlídá) —
// co se změní na účtence, projde i tudy.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { isAmountLike, receiptFromResponse, receiptPaper, receiptRows } from '../../src/utils/receiptRows.js';

const FIXTURES = join(dirname(fileURLToPath(import.meta.url)), '../../../tests/Fixtures/EscPos');
const SUFFIX = '.receipt.json';

const fixtures = Object.fromEntries(
  readdirSync(FIXTURES)
    .filter((file) => file.endsWith(SUFFIX))
    .sort()
    .map((file) => [file.slice(0, -SUFFIX.length), JSON.parse(readFileSync(join(FIXTURES, file), 'utf8'))]),
);

const STYLE = { bold: false, size: { w: 1, h: 1 }, font: 'normal' };
const text = (value, extra = {}) => ({ type: 'text', text: value, align: 'left', ...STYLE, ...extra });
const row = (left, right, extra = {}) => ({ type: 'row', left, right, ...STYLE, ...extra });

test('vzory účtenek: plátce, neplátce, storno, odběratel', () => {
  assert.deepEqual(Object.keys(fixtures), ['receipt-cancelled', 'receipt-customer', 'receipt-non-vat-payer', 'receipt-vat-payer']);
});

test('každý prvek vzoru se vykreslí, kromě ořezu a posunu papíru na konci', () => {
  for (const [name, fixture] of Object.entries(fixtures)) {
    const { rows, unknown } = receiptRows(fixture.elements);

    assert.deepEqual(unknown, [], `${name}: stránka rozumí všem prvkům`);
    // Šablona končí `<feed lines="3"/><cut/>` — obojí patří tiskárně.
    assert.equal(rows.length, fixture.elements.length - 2, name);
    assert.notEqual(rows[rows.length - 1].kind, 'feed', `${name}: účtenka nekončí prázdným místem`);
    assert.equal(rows[rows.length - 1].text, 'Děkujeme za nákup', name);
    assert.ok(rows.every((entry) => ['text', 'row', 'line', 'feed'].includes(entry.kind)), name);
  }
});

test('účtenka plátce: titulek, položky s odsazeným řádkem ceny, rekapitulace a Celkem', () => {
  const { rows } = receiptRows(fixtures['receipt-vat-payer'].elements);

  assert.deepEqual(rows[0], { kind: 'text', text: 'Tiskárna Vzorová s.r.o.', align: 'center', indent: 0, bold: true, size: 'normal', small: false });
  assert.deepEqual(rows[3], { kind: 'line', style: 'dashed' });
  // Dvojitá šířka tiskárny je v prohlížeči větší písmo.
  assert.deepEqual(
    rows.find((entry) => entry.text === 'Prodejka – daňový doklad'),
    { kind: 'text', text: 'Prodejka – daňový doklad', align: 'center', indent: 0, bold: false, size: 'large', small: false },
  );

  // Název položky je řádek bez pravé strany, pod ním malým písmem množství × cena.
  const name = rows.find((entry) => entry.left === 'Kancelářský papír A4, 500 listů, 80 g/m² – bílý');
  assert.deepEqual([name.right, name.rightWraps, name.small], [null, false, false]);
  const detail = rows[rows.indexOf(name) + 1];
  // Pevné mezery ze šablony (12 %) zůstávají — text jde bez náhrad kódové stránky.
  assert.match(detail.left, /^3 bal × 100,00 \(DPH 12\s%\)$/);
  assert.deepEqual(
    { ...detail, left: '' },
    { kind: 'row', left: '', right: '336,00', indent: 2, rightWraps: false, bold: false, size: 'normal', small: true },
  );

  const total = rows.find((entry) => entry.left === 'Celkem');
  assert.deepEqual([total.bold, total.size, total.rightWraps], [true, 'large', false]);
  assert.match(total.right, /^1\s546,00\sCZK$/);

  // Hodnota, která není číslo, se na úzkém papíře smí zalomit.
  assert.equal(rows.find((entry) => entry.left === 'Vystavil').rightWraps, true);
  assert.equal(rows.find((entry) => entry.left === 'Datum vystavení').rightWraps, false);
});

test('stornovaná prodejka nese výrazné označení nahoře, neplátce nemá rekapitulaci', () => {
  const cancelled = receiptRows(fixtures['receipt-cancelled'].elements).rows;
  assert.deepEqual(cancelled[0], { kind: 'text', text: 'STORNO', align: 'center', indent: 0, bold: true, size: 'huge', small: false });
  assert.deepEqual(cancelled[1], { kind: 'feed', lines: 1 });

  const nonPayer = receiptRows(fixtures['receipt-non-vat-payer'].elements).rows;
  assert.equal(nonPayer.some((entry) => entry.text === 'Rekapitulace DPH'), false);
  assert.equal(receiptRows(fixtures['receipt-vat-payer'].elements).rows.some((entry) => entry.text === 'Rekapitulace DPH'), true);

  const customer = receiptRows(fixtures['receipt-customer'].elements).rows;
  assert.ok(customer.some((entry) => entry.text === 'Papírnictví U Brány s.r.o.' && entry.bold && entry.align === 'left'));
});

test('ořez a zásuvka se vynechají, QR se vypíše jako text, posun na konci zmizí (U51)', () => {
  const { rows, unknown } = receiptRows([
    { type: 'drawer' },
    text('Začátek'),
    { type: 'feed', lines: 2 },
    { type: 'qr', data: 'https://example.test/uctenka/123' },
    { type: 'cut' },
    { type: 'feed', lines: 4 },
    { type: 'drawer' },
    { type: 'feed', lines: 1 },
  ]);

  assert.deepEqual(unknown, []);
  assert.deepEqual(rows.map((entry) => entry.kind), ['text', 'feed', 'text']);
  assert.deepEqual(rows[1], { kind: 'feed', lines: 2 }, 'posun uprostřed účtenky zůstává');
  assert.deepEqual(rows[2], { kind: 'text', text: 'https://example.test/uctenka/123', align: 'center', indent: 0, bold: false, size: 'normal', small: false });
});

test('neznámý prvek se přeskočí a jeho typ se vrátí k zapsání do konzole', () => {
  const { rows, unknown } = receiptRows([text('A'), { type: 'barcode', data: '123' }, null, 'text', { type: 7 }, text('B')]);

  assert.deepEqual(rows.map((entry) => entry.text), ['A', 'B']);
  assert.deepEqual(unknown, ['barcode', '?', '?', '?']);
  assert.deepEqual(receiptRows(null), { rows: [], unknown: [] });
  assert.deepEqual(receiptRows({ elements: [] }), { rows: [], unknown: [] }, 'bere seznam prvků, ne celou odpověď');
});

test('značky v textu položky zůstávají textem', () => {
  const { rows } = receiptRows([row('<b>Tučně</b> & </text><cut/>', '<i>1</i>')]);

  assert.equal(rows.length, 1);
  assert.equal(rows[0].left, '<b>Tučně</b> & </text><cut/>');
  assert.equal(rows[0].right, '<i>1</i>');
});

test('styl prvku: tučně, malé písmo, velikost a zarovnání', () => {
  const { rows } = receiptRows([
    text('a', { align: 'right', bold: true }),
    text('b', { align: 'justify', font: 'small' }),
    text('   c'),
    text('   d', { align: 'center' }),
    row('e', '1,00', { size: { w: 1, h: 2 } }),
    row('f', '1,00', { size: { w: 2, h: 2 } }),
    row('g', ''),
    { type: 'line', char: '=' },
    { type: 'line', char: '*' },
    { type: 'line' },
    { type: 'feed', lines: 99 },
    { type: 'feed', lines: 'x' },
    text('konec'),
  ]);

  assert.deepEqual([rows[0].align, rows[0].bold], ['right', true]);
  assert.deepEqual([rows[1].align, rows[1].small], ['left', true], 'neznámé zarovnání je vlevo');
  assert.deepEqual([rows[2].text, rows[2].indent], ['c', 3], 'mezery na začátku jsou odsazení');
  assert.deepEqual([rows[3].text, rows[3].indent], ['d', 0], 'vystředěný text se neodsazuje');
  assert.equal(rows[4].size, 'large', 'dvojitá výška');
  assert.equal(rows[5].size, 'huge', 'dvojitá šířka i výška');
  assert.equal(rows[6].right, null, 'prázdná pravá strana není sloupec');
  assert.deepEqual(rows.slice(7, 10).map((entry) => entry.style), ['double', 'solid', 'dashed']);
  assert.deepEqual(rows.slice(10, 12).map((entry) => entry.lines), [10, 1], 'posun má strop a výchozí hodnotu');
});

test('co se vpravo nesmí zlomit: částky, čísla, data a procenta', () => {
  for (const value of ['1 546,00 CZK', '1\u00a0546,00\u00a0Kč', '336,00', '-120,00', '−5,50 €', '30. 9. 2026', '21 %', '12:45', '0']) {
    assert.equal(isAmountLike(value), true, value);
  }
  for (const value of ['Hotovost', 'Jana Nováková', 'IT-PRINT-REC', 'CZ65 0800 0000 1920 0014 5399', '1 EUR = 25,123 CZK', '', null, 'CZK']) {
    assert.equal(isAmountLike(value), false, String(value));
  }
});

test('rozměry papíru: obsah se drží tiskové plochy, úzký papír má menší velké písmo', () => {
  assert.deepEqual(receiptPaper(80), { width: 80, margin: 4, large: 1.4, huge: 1.8, printable: 72 });
  assert.deepEqual(receiptPaper('58'), { width: 58, margin: 5, large: 1.2, huge: 1.6, printable: 48 });
  for (const unknown of [null, undefined, 0, 72, 'široká']) {
    assert.equal(receiptPaper(unknown).width, 80, `${unknown}: neznámá šířka je 80 mm`);
  }
});

test('odpověď serveru → stav náhledu', () => {
  const data = fixtures['receipt-vat-payer'];

  assert.deepEqual(receiptFromResponse({ success: true, data }), { status: 'ready', receipt: data });
  assert.equal(receiptFromResponse(null).status, 'expired', 'přihlášení vypršelo');
  // Prodejka v koši, v opravě a zmizelá účtenku nemá (U52) — opakování nepomůže.
  for (const code of ['PRINT_NOT_AVAILABLE', 'RECORD_NOT_FOUND', 'PRINT_DATA_MISSING']) {
    assert.equal(receiptFromResponse({ success: false, error: { code } }).status, 'unavailable', code);
  }
  for (const envelope of [{ success: false, error: { code: 'RENDER_FAILED' } }, { success: false }, { success: true, data: {} }, undefined]) {
    assert.equal(receiptFromResponse(envelope).status, 'failed');
  }
});
