// Klíčová slova v poli hledání vieweru (#214 U3–U10) — rozklad textu,
// převod hodnoty na hodnotu filtru, návrhy nabídky a nápovědný řádek.

import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  fold,
  slug,
  tokenize,
  keywordIndex,
  parseSearch,
  resolveKeyword,
  resolveLookup,
  suggestions,
  hintExamples,
  withoutTokens,
  replaceToken,
  MAX_KEY_SUGGESTIONS,
  MAX_VALUE_SUGGESTIONS,
} from '../../src/utils/viewerKeywords.js';

const WORDS_CS = { is: 'je', all: 'vse', states: { active: 'aktivni', archive: 'archiv', trash: 'kos', all: 'vse' } };
const WORDS_EN = { is: 'is', all: 'all', states: { active: 'active', archive: 'archived', trash: 'trash', all: 'all' } };

const YEARS = [
  { id: 7, name: '2026', months: 12 },
  { id: 6, name: '2025', months: 12 },
  { id: 5, name: '2024', months: 5 },
];

const PERIOD = {
  id: 'period', label: 'Období', type: 'period', placement: 'bar', keywords: ['obdobi', 'period'],
  fiscalYears: YEARS, granularities: ['month', 'quarter', 'year'],
};
const TYPE = {
  id: 'person_type', label: 'Typ', type: 'select', placement: 'bar', keywords: ['typ', 'type'],
  options: [
    { value: 1, label: 'Firma' },
    { value: 2, label: 'Fyzická osoba' },
    { value: 3, label: 'Fyzická osoba – podnikatel' },
    { value: 4, label: 'Úřad' },
  ],
};
const PARTNER = {
  id: 'partner', label: 'Partner', type: 'lookup', placement: 'bar', keywords: ['partner'],
  lookup: { table: 'base_persons_persons' },
};
const VS = { id: 'payment_reference', label: 'VS', type: 'text', keywords: ['vs'] };
const OVERDUE = { id: 'overdue', label: 'Po splatnosti', type: 'checkbox', keywords: ['po-splatnosti', 'overdue'] };
const CLOSED = { id: 'include_closed', label: 'Včetně uzavřených', type: 'checkbox', keywords: ['uzavrene', 'closed'] };
const SOURCE = { id: 'source_kind', label: 'Zdroj', type: 'select', placement: 'hidden', options: [{ value: 'api', label: 'API' }] };
const MAP = {
  id: 'map', label: 'Mapa', type: 'select', keywords: ['mapa', 'map'],
  options: [{ value: 10, label: 'Účty' }, { value: 11, label: 'Osoby' }],
};
const ACTION = {
  id: 'action', label: 'Akce', type: 'select', keywords: ['akce', 'action'], parentFilter: 'map',
  options: [{ value: 'a', label: 'Založit', parent: 10 }, { value: 'b', label: 'Zmapovat', parent: 11 }],
};

const STATE_GROUPS = [
  { id: 'active', label: 'Aktivní' },
  { id: 'archive', label: 'Archív' },
  { id: 'trash', label: 'Koš' },
  { id: 'all', label: 'Vše' },
];

const ALL_FILTERS = [PERIOD, TYPE, PARTNER, VS, OVERDUE, CLOSED, SOURCE];

function index(filters = ALL_FILTERS, groups = STATE_GROUPS, words = WORDS_CS) {
  return keywordIndex(filters, groups, words);
}

/** Rozklad jednoho slova a jeho převod. */
function resolve(text, { filters = ALL_FILTERS, groups = STATE_GROUPS, words = WORDS_CS, values = {} } = {}) {
  const idx = index(filters, groups, words);
  const parsed = parseSearch(text, null, idx);
  const token = parsed.tokens.find(t => t.keyword) ?? parsed.tokens[0];
  return resolveKeyword(token, idx, { values, filters });
}

// --- fold / slug ---

test('fold: bez diakritiky a velikosti písmen, pomlčka = mezera', () => {
  assert.equal(fold('Po-Splatnosti'), 'po splatnosti');
  assert.equal(fold('  Fyzická   osoba '), 'fyzicka osoba');
  assert.equal(slug('Fyzická osoba'), 'fyzicka-osoba');
  assert.equal(fold('Zál. faktury vyd.'), 'zal faktury vyd');
  assert.equal(slug('Zál. faktury vyd.'), 'zal-faktury-vyd');
  assert.equal(fold('Fyzická osoba – podnikatel'), 'fyzicka osoba podnikatel');
  assert.equal(fold(null), '');
});

// --- tokenize ---

test('tokenize: slova s pozicemi, klíč a hodnota', () => {
  const tokens = tokenize('servis typ:firma  obdobi:2026/4q');
  assert.deepEqual(tokens.map(t => [t.start, t.end, t.raw, t.key, t.value]), [
    [0, 6, 'servis', null, ''],
    [7, 16, 'typ:firma', 'typ', 'firma'],
    [18, 32, 'obdobi:2026/4q', 'obdobi', '2026/4q'],
  ]);
});

test('tokenize: hodnota v uvozovkách smí mít mezery', () => {
  const tokens = tokenize('partner:"alfa beta" zbytek');
  assert.equal(tokens.length, 2);
  assert.deepEqual(
    { raw: tokens[0].raw, value: tokens[0].value, quoted: tokens[0].quoted, closed: tokens[0].closed },
    { raw: 'partner:"alfa beta"', value: 'alfa beta', quoted: true, closed: true },
  );
  assert.equal(tokens[1].raw, 'zbytek');
});

test('tokenize: neuzavřená uvozovka sahá do konce textu', () => {
  const [token] = tokenize('partner:"alfa be');
  assert.equal(token.value, 'alfa be');
  assert.equal(token.closed, false);
  assert.equal(token.end, 16);
});

test('tokenize: dvojtečka na začátku a další dvojtečky v hodnotě', () => {
  assert.equal(tokenize(':abc')[0].key, null);
  const [token] = tokenize('vs:12:30');
  assert.equal(token.key, 'vs');
  assert.equal(token.value, '12:30');
  assert.deepEqual(tokenize('   '), []);
});

// --- keywordIndex ---

test('keywordIndex: klíče filtrů, alias, skrytý filtr a filtr bez klíče', () => {
  const idx = index([...ALL_FILTERS, { id: 'note', label: 'Poznámka', type: 'text' }]);
  assert.deepEqual([...idx.keys.keys()], ['obdobi', 'period', 'typ', 'type', 'partner', 'vs']);
  assert.equal(idx.keys.get('period').filter.id, 'period');
  assert.equal(idx.keys.get('period').keyword, 'obdobi');
  assert.deepEqual(idx.keyList.map(e => e.filter.id), ['period', 'person_type', 'partner', 'payment_reference']);
  assert.equal(idx.hasFilterKeys, true);
  assert.equal(idx.empty, false);
});

test('keywordIndex: je / is — zaškrtávací filtry a skupiny stavů', () => {
  const idx = index();
  assert.deepEqual(idx.isWords, ['je', 'is']);
  assert.deepEqual(idx.isValues.map(v => [v.word, v.kind]), [
    ['po-splatnosti', 'filter'],
    ['uzavrene', 'filter'],
    ['aktivni', 'viewGroup'],
    ['archiv', 'viewGroup'],
    ['kos', 'viewGroup'],
    ['vse', 'viewGroup'],
  ]);
  assert.deepEqual(idx.isValues.find(v => v.word === 'archiv').aliases, ['archiv', 'archived']);
  assert.deepEqual(idx.collisions, []);
});

test('keywordIndex: anglické rozhraní má jen anglická slova', () => {
  const idx = index(ALL_FILTERS, [{ id: 'active', label: 'Active' }, { id: 'all', label: 'All' }], WORDS_EN);
  assert.deepEqual(idx.isWords, ['is']);
  assert.deepEqual(idx.isValues.filter(v => v.kind === 'viewGroup').map(v => v.aliases), [['active'], ['all']]);
});

test('keywordIndex: skupina se standardním id bere i slovo z vlastního popisku', () => {
  const idx = index([], [{ id: 'active', label: 'Otevřené' }, { id: 'archive', label: 'Uzavřené' }, { id: 'all', label: 'Vše' }]);
  assert.deepEqual(idx.isValues[0].aliases, ['aktivni', 'active', 'otevrene']);
  assert.deepEqual(idx.isValues[1].aliases, ['archiv', 'archived', 'uzavrene']);
  assert.equal(idx.hasFilterKeys, false, 'stav není filtr s klíčem');
  assert.equal(idx.empty, false);
});

test('keywordIndex: datová skupina slovem z popisku', () => {
  const idx = index([OVERDUE], [
    { id: 'b1', label: 'Pohledávky' },
    { id: 'b2', label: 'Ostatní závazky' },
    { id: 'all', label: 'Vše' },
  ]);
  assert.deepEqual(idx.isValues.map(v => v.word), ['po-splatnosti', 'vse', 'pohledavky', 'ostatni-zavazky']);
});

test('keywordIndex: při kolizi vyhrává zaškrtávací filtr, pak stav, pak datová skupina', () => {
  const idx = index(
    [{ ...OVERDUE, keywords: ['pohledavky'] }],
    [{ id: 'b1', label: 'Pohledávky' }, { id: 'b2', label: 'Archiv' }, { id: 'archive', label: 'Archív' }],
  );
  assert.deepEqual(idx.isValues.map(v => [v.id, v.word]), [
    ['filter:overdue', 'pohledavky'],
    ['viewGroup:archive', 'archiv'],
  ]);
  assert.deepEqual(idx.collisions.map(c => [c.word, c.kept, c.dropped]), [
    ['pohledavky', 'filter:overdue', 'viewGroup:b1'],
    ['archiv', 'viewGroup:archive', 'viewGroup:b2'],
  ]);
});

test('keywordIndex: viewer bez klíčů a bez stavů je prázdný', () => {
  const idx = index([SOURCE, { id: 'note', label: 'Poznámka', type: 'text' }], []);
  assert.equal(idx.empty, true);
  assert.deepEqual(idx.isWords, []);
  assert.equal(parseSearch('je:archiv typ:firma', null, idx).query, 'je:archiv typ:firma');
});

// --- parseSearch ---

test('parseSearch: text pro hledání je bez klíčových slov', () => {
  const parsed = parseSearch('servis typ:firma praha je:archiv', null, index());
  assert.equal(parsed.query, 'servis praha');
  assert.deepEqual(parsed.tokens.map(t => t.keyword), [false, true, false, true]);
});

test('parseSearch: nedokončené klíčové slovo se nehledá (U5)', () => {
  const idx = index();
  assert.equal(parseSearch('servis typ:f', 12, idx).query, 'servis');
  assert.equal(parseSearch('typ:', 4, idx).query, '');
  assert.equal(parseSearch('partner:"alfa be', 16, idx).query, '');
});

test('parseSearch: neznámý klíč je obyčejný text', () => {
  const parsed = parseSearch('http://x 12:30 nazev:abc', null, index());
  assert.equal(parsed.query, 'http://x 12:30 nazev:abc');
  assert.ok(parsed.tokens.every(t => !t.keyword));
});

test('parseSearch: alias a velká písmena v klíči', () => {
  const parsed = parseSearch('Period:2026 TYPE:firma IS:overdue', null, index());
  assert.equal(parsed.query, '');
  assert.deepEqual(parsed.tokens.map(t => t.target.kind), ['filter', 'filter', 'is']);
});

test('parseSearch: slovo pod kurzorem — uprostřed, na konci, v mezeře', () => {
  const idx = index();
  const text = 'servis typ:firma praha';
  assert.equal(parseSearch(text, 10, idx).current.raw, 'typ:firma');
  assert.equal(parseSearch(text, 16, idx).current.raw, 'typ:firma', 'kurzor těsně za slovem');
  assert.equal(parseSearch(text, 0, idx).current.raw, 'servis');
  assert.equal(parseSearch('servis  praha', 7, idx).current, null, 'mezi dvěma mezerami');
  assert.equal(parseSearch('typ:firma ', 10, idx).current, null, 'za mezerou');
  assert.equal(parseSearch(text, null, idx).current, null);
});

// --- resolveKeyword: select ---

test('select: začátek názvu bez diakritiky', () => {
  assert.deepEqual(resolve('typ:fir'), {
    status: 'ok', kind: 'filter', filterId: 'person_type', value: '1', label: 'Firma',
  });
  assert.equal(resolve('typ:ur').value, '4');
  assert.equal(resolve('typ:ÚŘAD').value, '4');
  assert.equal(resolve('type:firma').value, '1', 'anglický alias klíče');
});

test('select: přesná shoda vyhrává nad začátkem jiného názvu', () => {
  assert.equal(resolve('typ:"fyzická osoba"').value, '2');
  assert.equal(resolve('typ:fyzicka-osoba').value, '2', 'pomlčka = mezera');
});

test('select: víc shod je nejednoznačné, žádná neplatné', () => {
  assert.deepEqual(resolve('typ:f'), { status: 'ambiguous', label: 'Typ', value: 'f' });
  assert.deepEqual(resolve('typ:xyz'), { status: 'invalid', reason: 'noMatch', label: 'Typ', value: 'xyz' });
});

test('select: prázdná hodnota a neuzavřená uvozovka jsou nedokončené', () => {
  assert.deepEqual(resolve('typ:'), { status: 'incomplete' });
  assert.deepEqual(resolve('typ:"fir'), { status: 'incomplete' });
});

test('select: vse / all filtr zruší, pokud tak nezačíná volba', () => {
  assert.deepEqual(resolve('typ:vse'), { status: 'ok', kind: 'filter', filterId: 'person_type', value: '', label: null });
  assert.equal(resolve('typ:all').value, '');
  const filters = [{ ...TYPE, options: [...TYPE.options, { value: 9, label: 'Všechny úřady' }] }];
  assert.equal(resolve('typ:vse', { filters }).value, '9');
});

test('závislý select: bez rodiče neplatné s popiskem rodiče, s rodičem jen jeho volby', () => {
  const filters = [MAP, ACTION];
  assert.deepEqual(resolve('akce:zal', { filters }), {
    status: 'invalid', reason: 'parentFirst', label: 'Akce', value: 'zal', parentLabel: 'Mapa',
  });
  assert.equal(resolve('akce:zal', { filters, values: { map: '10' } }).value, 'a');
  assert.equal(resolve('akce:zma', { filters, values: { map: '10' } }).status, 'invalid');
});

// --- resolveKeyword: period ---

test('period: rok, čtvrtletí, měsíc', () => {
  assert.deepEqual(resolve('obdobi:2026'), {
    status: 'ok', kind: 'filter', filterId: 'period', value: '7', label: '2026',
  });
  assert.deepEqual(resolve('obdobi:2026/4q'), {
    status: 'ok', kind: 'filter', filterId: 'period', value: '7:10-12', label: '2026 / 4Q',
  });
  assert.equal(resolve('obdobi:2026/4Q').value, '7:10-12');
  assert.equal(resolve('obdobi:2025/10').value, '6:10-10');
  assert.equal(resolve('obdobi:2025/10').label, '2025 / 10');
  assert.equal(resolve('period:2025/1').value, '6:1-1');
});

test('period: pololetí jen kde ho filtr nabízí', () => {
  const half = { ...PERIOD, granularities: ['halfYear', 'year'] };
  assert.equal(resolve('obdobi:2026/1|2', { filters: [half] }).value, '7:1-6');
  assert.equal(resolve('obdobi:2026/2p', { filters: [half] }).value, '7:7-12');
  assert.equal(resolve('obdobi:2026/2p', { filters: [half] }).label, '2026 / 2|2');
  assert.equal(resolve('obdobi:2026/1p').status, 'invalid', 'filtr pololetí nenabízí');
});

test('period: granularita mimo definici a neexistující rok jsou neplatné', () => {
  const yearOnly = { ...PERIOD, granularities: ['year'] };
  assert.equal(resolve('obdobi:2026/4q', { filters: [yearOnly] }).status, 'invalid');
  assert.equal(resolve('obdobi:2026/10', { filters: [yearOnly] }).status, 'invalid');
  const noYear = { ...PERIOD, granularities: ['month'] };
  assert.equal(resolve('obdobi:2026', { filters: [noYear] }).status, 'invalid');
  assert.deepEqual(resolve('obdobi:2019'), { status: 'invalid', reason: 'noMatch', label: 'Období', value: '2019' });
  assert.equal(resolve('obdobi:2026/13').status, 'invalid');
  assert.equal(resolve('obdobi:2026/5q').status, 'invalid');
});

test('period: kratší fiskální rok má jen své měsíce a celá čtvrtletí', () => {
  assert.equal(resolve('obdobi:2024/5').value, '5:5-5');
  assert.equal(resolve('obdobi:2024/6').status, 'invalid');
  assert.equal(resolve('obdobi:2024/1q').value, '5:1-3');
  assert.equal(resolve('obdobi:2024/2q').status, 'invalid');
  assert.equal(resolve('obdobi:2024').value, '5');
});

test('period: vse / all filtr zruší', () => {
  assert.deepEqual(resolve('obdobi:vse'), { status: 'ok', kind: 'filter', filterId: 'period', value: '', label: null });
  assert.equal(resolve('period:all').value, '');
  assert.equal(resolve('obdobi:all', { words: WORDS_EN }).value, '');
});

// --- resolveKeyword: text, lookup, je ---

test('text: hodnota tak, jak je — bez uvozovek', () => {
  assert.deepEqual(resolve('vs:2026001'), {
    status: 'ok', kind: 'filter', filterId: 'payment_reference', value: '2026001', label: null,
  });
  assert.equal(resolve('vs:"12 34"').value, '12 34');
  assert.equal(resolve('vs:Ábc').value, 'Ábc', 'text se nepřevádí');
});

test('lookup: hodnotu dohledá komponenta', () => {
  const resolved = resolve('partner:"alfa beta"');
  assert.equal(resolved.status, 'lookup');
  assert.equal(resolved.filter.id, 'partner');
  assert.equal(resolved.term, 'alfa beta');
});

test('resolveLookup: jedna shoda nastaví, víc nabídne, žádná je neplatná', () => {
  const one = [{ id: 42, primary: 'Alfa s.r.o.' }];
  assert.deepEqual(resolveLookup(PARTNER, 'alf', one), {
    status: 'ok', kind: 'filter', filterId: 'partner', value: '42', label: 'Alfa s.r.o.',
  });
  const more = [...one, { id: 43, primary: 'Alfa' }];
  assert.equal(resolveLookup(PARTNER, 'alf', more).status, 'ambiguous');
  assert.equal(resolveLookup(PARTNER, 'ALFA', more).value, '43', 'shoda celého názvu vyhrává');
  assert.deepEqual(resolveLookup(PARTNER, 'xyz', []), {
    status: 'invalid', reason: 'noMatch', label: 'Partner', value: 'xyz',
  });
});

test('je: zaškrtávací filtr', () => {
  assert.deepEqual(resolve('je:po-splatnosti'), {
    status: 'ok', kind: 'filter', filterId: 'overdue', value: '1', label: null,
  });
  assert.equal(resolve('is:overdue').filterId, 'overdue');
  assert.equal(resolve('je:uzav').filterId, 'include_closed', 'začátek slova');
});

test('je: skupina stavů a datová skupina', () => {
  assert.deepEqual(resolve('je:archiv'), { status: 'ok', kind: 'viewGroup', viewGroup: 'archive' });
  assert.equal(resolve('is:archived').viewGroup, 'archive');
  assert.equal(resolve('je:kos').viewGroup, 'trash');
  assert.equal(resolve('je:vse').viewGroup, 'all');
  const groups = [{ id: 'b1', label: 'Pohledávky' }, { id: 'b2', label: 'Závazky' }, { id: 'all', label: 'Vše' }];
  assert.equal(resolve('je:pohledavky', { groups }).viewGroup, 'b1');
  assert.equal(resolve('je:zav', { groups }).viewGroup, 'b2');
});

test('je: nejednoznačné, neznámé a viewer bez tlačítka stavu', () => {
  assert.equal(resolve('je:a').status, 'ambiguous', 'aktivni × archiv');
  assert.deepEqual(resolve('je:xyz'), { status: 'invalid', reason: 'noMatch', label: 'je', value: 'xyz' });
  assert.equal(resolve('je:archiv', { groups: [] }).status, 'invalid', 'pevná skupina ze sidebaru');
  assert.equal(resolve('je:archiv', { filters: [], groups: [] }).status, 'text');
});

test('neznámý klíč se převádět nedá', () => {
  assert.deepEqual(resolve('nazev:abc'), { status: 'text' });
});

// --- suggestions ---

function suggest(text, cursor = text.length, { filters = ALL_FILTERS, groups = STATE_GROUPS, values = {} } = {}) {
  const idx = index(filters, groups);
  const parsed = parseSearch(text, cursor, idx);
  return suggestions(parsed.current, idx, { values, filters });
}

test('suggestions: slovo bez dvojtečky nabídne klíče s popiskem filtru', () => {
  const { items } = suggest('p');
  assert.deepEqual(items.map(i => [i.kind, i.text, i.detail]), [
    ['key', 'period:', 'Období'],
    ['key', 'partner:', 'Partner'],
  ]);
  assert.deepEqual(suggest('ob').items.map(i => i.insert), ['obdobi:']);
  assert.deepEqual(suggest('j').items.map(i => [i.text, i.isKey]), [['je:', true]]);
  assert.deepEqual(suggest('xyz').items, []);
});

test('suggestions: klíčů nejvýš šest', () => {
  const filters = Array.from({ length: 9 }, (_, i) => ({ id: `t${i}`, label: `T${i}`, type: 'text', keywords: [`t${i}`] }));
  assert.equal(suggest('t', 1, { filters }).items.length, MAX_KEY_SUGGESTIONS);
});

test('suggestions: viewer jen se stavem klíč je: nenapovídá, hodnoty ano', () => {
  assert.deepEqual(suggest('j', 1, { filters: [] }).items, []);
  assert.deepEqual(suggest('je:', 3, { filters: [] }).items.map(i => i.text), ['aktivni', 'archiv', 'kos', 'vse']);
});

test('suggestions: hodnoty výběru podle začátku, neplatná hodnota s vysvětlením a všemi volbami', () => {
  assert.deepEqual(suggest('typ:').items.map(i => i.text), ['Firma', 'Fyzická osoba', 'Fyzická osoba – podnikatel', 'Úřad']);
  const f = suggest('typ:f');
  assert.deepEqual(f.items.map(i => i.text), ['Firma', 'Fyzická osoba', 'Fyzická osoba – podnikatel']);
  assert.equal(f.note, null, 'nejednoznačné není neplatné');
  assert.deepEqual(f.items[0].resolution, {
    status: 'ok', kind: 'filter', filterId: 'person_type', value: '1', label: 'Firma',
  });
  const bad = suggest('typ:xyz');
  assert.equal(bad.note.reason, 'noMatch');
  assert.equal(bad.items.length, 4);
});

test('suggestions: období — roky napřed, nejnovější první, nejvýš osm', () => {
  const empty = suggest('obdobi:');
  assert.deepEqual(empty.items.slice(0, 3).map(i => [i.text, i.detail]), [
    ['2026', '2026'], ['2025', '2025'], ['2024', '2024'],
  ]);
  assert.equal(empty.items.length, MAX_VALUE_SUGGESTIONS);
  assert.deepEqual(suggest('obdobi:2026/1').items.map(i => i.text), ['2026/1q', '2026/1', '2026/10', '2026/11', '2026/12']);
  assert.equal(suggest('obdobi:2026/4q').items[0].resolution.value, '7:10-12');
  assert.equal(suggest('obdobi:2026/').note, null, 'rozepsaná hodnota není neplatná');
  const bad = suggest('obdobi:2019');
  assert.equal(bad.note.reason, 'noMatch');
  assert.equal(bad.items.length, MAX_VALUE_SUGGESTIONS, 'bez shody všechny volby');
});

test('suggestions: období nabídne zrušení při psaní a u aktivního filtru', () => {
  assert.deepEqual(suggest('obdobi:v').items.map(i => [i.text, i.clears]), [['vse', true]]);
  assert.ok(!suggest('obdobi:').items.some(i => i.clears));
  const active = suggest('obdobi:', 7, { values: { period: '7' } });
  assert.equal(active.items.length, MAX_VALUE_SUGGESTIONS);
  assert.equal(active.items.at(-1).clears, true);
});

test('suggestions: je: nabídne zaškrtávací filtry a skupiny stavů', () => {
  assert.deepEqual(suggest('je:').items.map(i => [i.text, i.detail]), [
    ['po-splatnosti', 'Po splatnosti'],
    ['uzavrene', 'Včetně uzavřených'],
    ['aktivni', 'Aktivní'],
    ['archiv', 'Archív'],
    ['kos', 'Koš'],
    ['vse', 'Vše'],
  ]);
  assert.deepEqual(suggest('je:a').items.map(i => i.text), ['aktivni', 'archiv', 'all'], 'alias, který textu odpovídá');
  assert.deepEqual(suggest('je:archiv').items[0].resolution, { status: 'ok', kind: 'viewGroup', viewGroup: 'archive' });
});

test('suggestions: lookup hledá komponenta, text návrhy nemá', () => {
  const partner = suggest('partner:al');
  assert.deepEqual(partner.items, []);
  assert.equal(partner.lookup.term, 'al');
  assert.equal(partner.lookup.filter.id, 'partner');
  assert.equal(suggest('partner:').lookup, null);
  assert.deepEqual(suggest('vs:12'), { items: [], note: null, lookup: null });
});

test('suggestions: závislý select bez rodiče jen vysvětlí', () => {
  const s = suggest('akce:', 5, { filters: [MAP, ACTION] });
  assert.deepEqual(s.items, []);
  assert.equal(s.note, null, 'prázdná hodnota ještě není neplatná');
  const typed = suggest('akce:z', 6, { filters: [MAP, ACTION] });
  assert.equal(typed.note.reason, 'parentFirst');
  assert.deepEqual(typed.items, []);
  assert.deepEqual(suggest('akce:', 5, { filters: [MAP, ACTION], values: { map: '11' } }).items.map(i => i.text), ['Zmapovat']);
});

test('suggestions: kurzor mimo slovo a neznámý klíč nic nenabízí', () => {
  assert.deepEqual(suggest('typ:firma ', 10).items, []);
  assert.deepEqual(suggest('nazev:a').items, []);
});

// --- hintExamples ---

test('hintExamples: tři platné příklady v pořadí tlačítek', () => {
  assert.deepEqual(hintExamples(ALL_FILTERS, STATE_GROUPS, WORDS_CS), ['obdobi:2026', 'typ:firma', 'je:po-splatnosti']);
  // Slova filtrů dává server v jazyce rozhraní; jazyk frontendu mění jen `je`.
  assert.equal(hintExamples(ALL_FILTERS, STATE_GROUPS, WORDS_EN)[2], 'is:po-splatnosti');
});

test('hintExamples: každý příklad jde použít', () => {
  const idx = index();
  for (const example of hintExamples(ALL_FILTERS, STATE_GROUPS, WORDS_CS)) {
    const token = parseSearch(example, null, idx).tokens[0];
    assert.equal(resolveKeyword(token, idx, {}).status, 'ok', example);
  }
});

test('hintExamples: nejednoznačný začátek volby se zapíše celý', () => {
  const filters = [{ ...TYPE, options: TYPE.options.slice(1) }];
  assert.deepEqual(hintExamples(filters, [], WORDS_CS), ['typ:fyzicka-osoba']);
});

test('hintExamples: text a lookup příklad nemají, zbytek doplní stav', () => {
  assert.deepEqual(hintExamples([PARTNER, VS, OVERDUE], STATE_GROUPS, WORDS_CS), ['je:po-splatnosti', 'je:archiv', 'je:vse']);
  assert.deepEqual(hintExamples([{ ...PERIOD, granularities: ['month'] }], [], WORDS_CS), ['obdobi:2026/1']);
});

test('hintExamples: viewer bez filtru s klíčem nápovědný řádek nemá', () => {
  assert.deepEqual(hintExamples([], STATE_GROUPS, WORDS_CS), []);
  assert.deepEqual(hintExamples([SOURCE], STATE_GROUPS, WORDS_CS), []);
});

// --- withoutTokens / replaceToken ---

test('withoutTokens: slovo zmizí, zbytek textu zůstane', () => {
  const idx = index();
  const cut = (text) => withoutTokens(text, parseSearch(text, null, idx).tokens.filter(t => t.keyword));
  assert.equal(cut('typ:firma '), '');
  assert.equal(cut('servis typ:firma '), 'servis ');
  assert.equal(cut('servis typ:firma praha'), 'servis praha');
  assert.equal(cut('typ:firma servis'), 'servis');
  assert.equal(cut('typ:firma obdobi:2026 je:archiv'), '');
  assert.equal(cut('a typ:firma b je:archiv c'), 'a b c');
});

test('replaceToken: výběr klíče doplní klíč: a kurzor za něj', () => {
  const idx = index();
  const text = 'servis ob praha';
  const token = parseSearch(text, 9, idx).current;
  assert.deepEqual(replaceToken(text, token, 'obdobi:'), { text: 'servis obdobi: praha', cursor: 14 });
});
