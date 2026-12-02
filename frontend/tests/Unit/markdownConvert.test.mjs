// Převod Markdown ↔ dokument editoru (#192 D1b, D4, D8, D16), adresy odkazů
// a rozklad sloučených buněk. Node bere balíčky bez aliasu Vite — skutečný
// balík `entities`, ne náhradu z `entitiesShim.js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  parseMarkdown, toMarkdown, normalizeMarkdown, resolveHref,
} from '../../src/utils/markdown/convert.js';
import { safeHref } from '../../src/utils/markdown/schema.js';
import { expandSpanGrid } from '../../src/utils/markdown/spanGrid.js';

const TEMPLATE = { template: true };

/** Normalizovaná podoba je pevný bod: druhý převod ji nezmění. */
function stable(text, options = {}) {
  const out = normalizeMarkdown(text, options);
  assert.equal(normalizeMarkdown(out, options), out, 'druhý převod text změnil');
  return out;
}

test('tělo e-mailu projde převodem beze změny', () => {
  const body = [
    'Dobrý den,',
    '',
    'v příloze najdete doklad: Faktura FV-2026/0001.',
    '',
    'Částka k úhradě: 1 210,50 Kč',
    'Datum splatnosti: 14. 10. 2026',
    '',
    'S pozdravem',
    'Firma s.r.o.',
  ].join('\n');
  assert.equal(stable(body), body);
});

test('escapovaná interpunkce se čte jako text a píše jen tam, kde je potřeba', () => {
  assert.equal(stable('Dobrý den\\,\n\nsplatnost\\: 14\\. 10\\. 2026'), 'Dobrý den,\n\nsplatnost: 14. 10. 2026');
  assert.equal(stable('Firma \\*Hvězda\\* s\\.r\\.o\\.'), 'Firma \\*Hvězda\\* s.r.o.');
});

test('jeden konec řádku je nový řádek, ne mezera', () => {
  const doc = parseMarkdown('první\ndruhý');
  assert.equal(doc.firstChild.childCount, 3);
  assert.equal(doc.firstChild.child(1).type.name, 'hard_break');
  assert.equal(toMarkdown(doc), 'první\ndruhý');
});

test('tvrdé zalomení CommonMark se uloží jako prostý konec řádku', () => {
  assert.equal(stable('řádek 1\nřádek 2  \nřádek 3\\\nřádek 4'), 'řádek 1\nřádek 2\nřádek 3\nřádek 4');
});

/** Odstavec zůstane odstavcem: jeden blok, žádný seznam, nadpis ani tabulka. */
function staysParagraph(source, options = {}) {
  const out = stable(source, options);
  const doc = parseMarkdown(out, options);
  assert.equal(doc.childCount, 1, `„${out}“ se rozpadl na víc bloků`);
  assert.equal(doc.firstChild.type.name, 'paragraph', `„${out}“ není odstavec`);
  return out;
}

test('řádek za zalomením, který vypadá jako začátek bloku, zůstane textem', () => {
  // Text e-mailu z doby před editorem: převod ho escapuje, editor ho nesmí pokazit.
  assert.equal(
    staysParagraph('posíláme fakturu\n1\\. splátka do 15\\. 1\\. 2026\n\\- zbytek později'),
    'posíláme fakturu\n1\\. splátka do 15. 1. 2026\n\\- zbytek později',
  );
  assert.equal(staysParagraph('text\n\\# není nadpis'), 'text\n\\# není nadpis');
  assert.equal(staysParagraph('text\n\\> není citace'), 'text\n\\> není citace');
  assert.equal(staysParagraph('text\n\\+ není odrážka'), 'text\n\\+ není odrážka');
  assert.equal(staysParagraph('text\n\\=\\=\\='), 'text\n\\===');
  assert.equal(staysParagraph('text\n\\-\\-\\-'), 'text\n\\---');
  assert.equal(staysParagraph('a \\| b\n\\|\\-\\-\\-\\|\\-\\-\\-\\|'), 'a | b\n\\|---|---|');
  assert.equal(staysParagraph('a \\| b\n\\:\\-\\- \\| \\-\\-\\:'), 'a | b\n\\:-- | --:');
});

test('číslo se závorkou a osamocené číslo s tečkou nejsou seznam', () => {
  assert.equal(staysParagraph('1\\) první bod'), '1\\) první bod');
  assert.equal(staysParagraph('text\n2\\) druhý'), 'text\n2\\) druhý');
  assert.equal(staysParagraph('1\\.'), '1\\.');
  // Uprostřed řádku se neescapuje nic.
  assert.equal(staysParagraph('viz bod 1) a 2. řádek'), 'viz bod 1) a 2. řádek');
});

test('začátek řádku v šabloně: značka Twig na začátku nic neescapuje', () => {
  assert.equal(
    staysParagraph('Dobrý den\n1\\. splátka {{ data.dates.due|date }}\n{{ data.supplier.name }} - dodavatel', TEMPLATE),
    'Dobrý den\n1\\. splátka {{ data.dates.due|date }}\n{{ data.supplier.name }} - dodavatel',
  );
});

test('číslo s tečkou v buňce tabulky se neescapuje', () => {
  assert.equal(stable('| Splátka | Částka |\n| --- | --- |\n| 1. | 100 |'), '| Splátka | Částka |\n| ------- | ------ |\n| 1.      | 100    |');
});

test('nadpis první úrovně se uloží jako druhá, čtvrtá jako třetí', () => {
  assert.equal(stable('# Nadpis'), '## Nadpis');
  assert.equal(stable('#### Menší'), '### Menší');
  assert.equal(stable('### Třetí'), '### Třetí');
});

test('odrážky se píšou pomlčkou, číslování zůstává', () => {
  assert.equal(stable('* a\n* b'), '- a\n- b');
  assert.equal(stable('+ a'), '- a');
  assert.equal(stable('1. x\n2. y'), '1. x\n2. y');
});

test('tučné, kurzíva, přeškrtnutí, citace a odkaz', () => {
  const text = '**tučně** *kurzíva* ~~pryč~~ [web](https://example.com)\n\n> citace';
  assert.equal(stable(text), text);
});

test('tabulka se zarovnáním a svislou čárou v buňce', () => {
  const out = stable('| Položka | Cena |\n|:--|--:|\n| A \\| B | 10 |\n| **t** | ~~x~~ |');
  assert.equal(out, [
    '| Položka |  Cena |',
    '| :------ | ----: |',
    '| A \\| B  |    10 |',
    '| **t**   | ~~x~~ |',
  ].join('\n'));

  const table = parseMarkdown(out).firstChild;
  assert.equal(table.type.name, 'table');
  assert.equal(table.firstChild.firstChild.type.name, 'table_header');
  assert.equal(table.firstChild.child(1).attrs.align, 'right');
  assert.equal(table.child(1).firstChild.textContent, 'A | B');
});

test('zarovnání na střed a prázdná tabulka', () => {
  assert.equal(stable('| a |\n|:-:|\n| b |'), '|  a  |\n| :-: |\n|  b  |');
  assert.equal(stable('|  |  |\n|--|--|\n|  |  |'), '|     |     |\n| --- | --- |\n|     |     |');
});

test('prázdný text dá prázdný řetězec', () => {
  assert.equal(normalizeMarkdown(''), '');
  assert.equal(normalizeMarkdown(null), '');
  assert.equal(normalizeMarkdown('   \n\n'), '');
  assert.equal(normalizeMarkdown('text\n\n\n'), 'text');
});

test('co schéma nezná, zůstane textem', () => {
  assert.equal(stable('<b>tag</b>'), '<b>tag</b>');
  assert.equal(stable('`kód`'), '\\`kód\\`');
  assert.equal(parseMarkdown('<script>alert(1)</script>').textContent, '<script>alert(1)</script>');
  // Odkaz s nepovolenou adresou odkazem není.
  const doc = parseMarkdown('[x](javascript:alert(1))');
  let links = 0;
  doc.descendants((node) => { links += node.marks.filter((mark) => mark.type.name === 'link').length; });
  assert.equal(links, 0);
});

test('šablona: výraz Twig se neescapuje', () => {
  assert.equal(stable('{{ a * b }} a {{ x_y|money }}', TEMPLATE), '{{ a * b }} a {{ x_y|money }}');
  assert.equal(stable('{% if a %}ano{% else %}ne{% endif %}', TEMPLATE), '{% if a %}ano{% else %}ne{% endif %}');
  assert.equal(stable('{# pozn_a * b #}', TEMPLATE), '{# pozn_a * b #}');
});

test('šablona: text kolem značky se escapuje dál', () => {
  assert.equal(stable('2 \\* 3 = {{ a * b }}', TEMPLATE), '2 \\* 3 = {{ a * b }}');
});

test('šablona: filtr v buňce tabulky buňku nerozdělí', () => {
  const out = stable('| a | b |\n|---|---|\n| {{ částka|money }} | {% if x %}ano{% endif %} |', TEMPLATE);
  assert.equal(out, [
    '| a                  | b                        |',
    '| ------------------ | ------------------------ |',
    '| {{ částka|money }} | {% if x %}ano{% endif %} |',
  ].join('\n'));
  const row = parseMarkdown(out, TEMPLATE).firstChild.child(1);
  assert.equal(row.childCount, 2);
  assert.equal(row.firstChild.textContent, '{{ částka|money }}');
});

test('šablona: značka v tučném a v adrese odkazu', () => {
  assert.equal(stable('**{{ data.name }}**', TEMPLATE), '**{{ data.name }}**');
  assert.equal(stable('[web]({{ data.url }})', TEMPLATE), '[web]({{ data.url }})');
  assert.equal(stable('[web](https://example.com/{{ id }})', TEMPLATE), '[web](https://example.com/{{ id }})');
  assert.equal(stable('[a]({{ url("x") }})', TEMPLATE), '[a]({{ url("x") }})');
});

test('šablona: bloky kolem řídicích značek zůstávají bloky', () => {
  const text = '{% if a %}\n\n- x\n\n{% endif %}';
  assert.equal(stable(text, TEMPLATE), text);
});

test('mimo šablonu jsou složené závorky obyčejný text', () => {
  assert.equal(stable('{{ a * b }}'), '{{ a \\* b }}');
  const row = parseMarkdown('| a | b |\n|---|---|\n| {{ x|money }} | y |').firstChild.child(1);
  assert.equal(row.firstChild.textContent, '{{ x');
});

test('safeHref: jen http(s) a mailto', () => {
  assert.equal(safeHref('https://example.com'), 'https://example.com');
  assert.equal(safeHref('HTTP://example.com'), 'HTTP://example.com');
  assert.equal(safeHref('mailto:a@example.com'), 'mailto:a@example.com');
  assert.equal(safeHref('a@example.com'), 'mailto:a@example.com');
  assert.equal(safeHref('example.com/cesta'), 'https://example.com/cesta');
  assert.equal(safeHref('  example.com  '), 'https://example.com');
  assert.equal(safeHref('javascript:alert(1)'), null);
  assert.equal(safeHref('data:text/html,x'), null);
  assert.equal(safeHref('file:///etc/passwd'), null);
  assert.equal(safeHref(''), null);
  assert.equal(safeHref(null), null);
});

test('resolveHref: značka Twig jako adresa jen v šabloně', () => {
  assert.equal(resolveHref('{{ data.url }}', TEMPLATE), '{{ data.url }}');
  assert.equal(resolveHref('{{ data.url }}'), 'https://{{ data.url }}');
  assert.equal(resolveHref('javascript:alert(1)', TEMPLATE), null);
  assert.equal(resolveHref('example.com', TEMPLATE), 'https://example.com');
});

test('rozklad buněk: tabulka bez slučování se nemění', () => {
  assert.deepEqual(expandSpanGrid([[{}, {}], [{}, {}]]), [[0, 1], [0, 1]]);
  assert.deepEqual(expandSpanGrid([]), []);
});

test('rozklad buněk: colspan nechá obsah vlevo a doplní prázdné buňky', () => {
  assert.deepEqual(
    expandSpanGrid([[{ colspan: 2 }, {}], [{}, {}, {}]]),
    [[0, null, 1], [0, 1, 2]],
  );
  assert.deepEqual(expandSpanGrid([[{ colspan: '3' }]]), [[0, null, null]]);
});

test('rozklad buněk: rowspan posune buňky dalšího řádku do svých sloupců', () => {
  assert.deepEqual(
    expandSpanGrid([[{ rowspan: 2 }, {}, {}], [{}, {}], [{}, {}, {}]]),
    [[0, 1, 2], [null, 0, 1], [0, 1, 2]],
  );
  // Sloučená buňka uprostřed a vpravo.
  assert.deepEqual(
    expandSpanGrid([[{}, { rowspan: 3 }, {}], [{}, {}], [{}, {}]]),
    [[0, 1, 2], [0, null, 1], [0, null, 1]],
  );
  assert.deepEqual(
    expandSpanGrid([[{ rowspan: 2 }, {}, { rowspan: 2 }], [{}], [{}, {}, {}]]),
    [[0, 1, 2], [null, 0, null], [0, 1, 2]],
  );
});

test('rozklad buněk: colspan a rowspan zároveň', () => {
  assert.deepEqual(
    expandSpanGrid([[{ colspan: 2, rowspan: 2 }, {}], [{}], [{}, {}, {}]]),
    [[0, null, 1], [null, null, 0], [0, 1, 2]],
  );
});

test('rozklad buněk: kratší řádek pod sloučenou buňkou se doplní', () => {
  assert.deepEqual(
    expandSpanGrid([[{}, {}, { rowspan: 2 }], [], [{}, {}, {}]]),
    [[0, 1, 2], [null, null, null], [0, 1, 2]],
  );
});

test('rozklad buněk: nesmyslné rozpětí se bere jako jedna buňka, obří má strop', () => {
  assert.deepEqual(expandSpanGrid([[{ colspan: 0, rowspan: -3 }, { colspan: 'x' }]]), [[0, 1]]);
  assert.equal(expandSpanGrid([[{ colspan: 100000 }]])[0].length, 64);
});
