// Klíčová slova v poli hledání vieweru (#214) — čisté funkce nad
// definicemi filtrů (`meta.filters` s `keywords`) a skupinami stavů.
// docs/frontend.md § Klíčová slova v hledání.
//
// `typ:firma`, `obdobi:2026/4q`, `je:po-splatnosti`: slovo se známým
// klíčem nastaví filtr a z pole zmizí, zbytek textu se hledá. Tady je
// rozklad textu, převod hodnoty na hodnotu filtru a návrhy pro nabídku;
// dohledání záznamu (`lookup`) volá komponenta (`ViewerSearchField`).
//
// Modul neimportuje překlady — slova jazyka rozhraní dostává parametrem
// `words` (`{is, states: {active, archive, trash, all}, all}`), anglická
// slova platí v každém jazyce a jsou tady jako konstanty.

import { foldDiacritics } from './paletteMatch.js';
import {
  supportedFilters, placementOf, splitFilters, filterOptions, isActiveValue,
  formatPeriodValue, PLACEMENT_HIDDEN,
} from './viewerFilters.js';
import { formatPeriodLabel } from './periodLabel.js';

/** Nejvýš tolik klíčů a hodnot nabídka ukáže (U7). */
export const MAX_KEY_SUGGESTIONS = 6;
export const MAX_VALUE_SUGGESTIONS = 8;

/** Tolik příkladů má nápovědný řádek (U8). */
export const HINT_EXAMPLES = 3;

/** Anglická slova — platí vedle slov jazyka rozhraní. */
export const IS_WORD_EN = 'is';
export const ALL_WORD_EN = 'all';
export const STATE_WORDS_EN = { active: 'active', archive: 'archived', trash: 'trash', all: 'all' };

/**
 * Text pro porovnání: bez velikosti písmen a diakritiky, pomlčka = mezera
 * (U4). Stejně jako pomlčka se bere každý znak, který není písmeno ani
 * číslice — „Zál. faktury vyd.“ je `zal faktury vyd`.
 */
export function fold(text) {
  return foldDiacritics(String(text ?? '')).replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
}

/** Slovo pro zápis do pole: jako `fold()`, mezery jako pomlčky. */
export function slug(text) {
  return fold(text).replace(/ /g, '-');
}

/**
 * Rozklad textu na slova. Slovo končí mezerou; hodnota za dvojtečkou smí
 * být v uvozovkách a pak mezery obsahuje (`partner:"alfa beta"`).
 * Neuzavřená uvozovka sahá do konce textu.
 *
 * @param {string} text
 * @returns {Array<{start: number, end: number, raw: string, key: string|null,
 *   value: string, quoted: boolean, closed: boolean}>}
 *   `key` = text před první dvojtečkou (null bez dvojtečky nebo s prázdným
 *   klíčem), `value` = hodnota bez uvozovek.
 */
export function tokenize(text) {
  const source = String(text ?? '');
  const tokens = [];
  let i = 0;
  while (i < source.length) {
    if (/\s/.test(source[i])) {
      i++;
      continue;
    }
    const start = i;
    let colon = -1;
    let quoted = false;
    let closed = false;
    while (i < source.length && !/\s/.test(source[i])) {
      if (source[i] === ':' && colon === -1) {
        colon = i;
        if (source[i + 1] === '"') {
          quoted = true;
          const close = source.indexOf('"', i + 2);
          closed = close !== -1;
          i = closed ? close + 1 : source.length;
          break;
        }
      }
      i++;
    }
    const raw = source.slice(start, i);
    if (colon <= start) {
      tokens.push({ start, end: i, raw, key: null, value: '', quoted: false, closed: false });
      continue;
    }
    const value = quoted
      ? source.slice(colon + 2, closed ? i - 1 : i)
      : source.slice(colon + 1, i);
    tokens.push({ start, end: i, raw, key: source.slice(start, colon), value, quoted, closed });
  }
  return tokens;
}

/**
 * Index klíčových slov vieweru.
 *
 * - `keys` — filtry s hodnotou (`klíč:hodnota`): složený klíč → záznam
 *   `{filter, keyword}`; `keyList` tytéž záznamy v pořadí definic;
 * - `isWords` — slova `je` / `is`;
 * - `isValues` — hodnoty slova `je`: zaškrtávací filtry, skupiny stavů
 *   a datové skupiny, v pořadí přednosti (U3). Slovo, které už má dřívější
 *   cíl, pozdější nedostane; `collisions` je vyjmenuje (upozornění ve
 *   vývoji);
 * - `hasFilterKeys` — viewer má aspoň jeden filtr s klíčem (nápovědný
 *   řádek a napovídání klíčů, U8);
 * - `empty` — viewer klíčová slova nemá vůbec (obyčejné pole).
 *
 * @param {Array<object>|null|undefined} filterDefs definice z `meta.filters`
 * @param {Array<{id: string, label: string}>|null|undefined} viewGroups
 *   skupiny tlačítka stavu včetně „Vše“; prázdné = bez tlačítka stavu
 * @param {{is: string, all: string, states: Record<string, string>}} words
 */
export function keywordIndex(filterDefs, viewGroups, words) {
  const keys = new Map();
  const keyList = [];
  const isValues = [];
  const taken = new Map();
  const collisions = [];

  const addIsValue = (entry, candidates) => {
    const aliases = [];
    for (const candidate of candidates) {
      const folded = fold(candidate);
      if (folded === '' || aliases.includes(folded)) continue;
      if (taken.has(folded)) {
        collisions.push({ word: slug(candidate), kept: taken.get(folded), dropped: entry.id });
        continue;
      }
      taken.set(folded, entry.id);
      aliases.push(folded);
    }
    if (aliases.length > 0) {
      isValues.push({ ...entry, word: aliases[0].replace(/ /g, '-'), aliases });
    }
  };

  const defs = supportedFilters(filterDefs)
    .filter(f => placementOf(f) !== PLACEMENT_HIDDEN && Array.isArray(f.keywords) && f.keywords.length > 0);

  for (const filter of defs) {
    if (filter.type === 'checkbox') {
      addIsValue({ kind: 'filter', id: `filter:${filter.id}`, filter, label: filter.label }, filter.keywords);
      continue;
    }
    const entry = { filter, keyword: String(filter.keywords[0]) };
    let added = false;
    for (const keyword of filter.keywords) {
      const folded = fold(keyword);
      if (folded === '' || keys.has(folded)) continue;
      keys.set(folded, entry);
      added = true;
    }
    if (added) keyList.push(entry);
  }

  const groups = viewGroups ?? [];
  // Nejdřív slova stavu všech skupin, pak slova z popisků — popisek datové
  // skupiny nesmí sebrat slovo standardní skupině.
  const fromLabel = [];
  for (const group of groups) {
    const id = String(group.id);
    const entry = { kind: 'viewGroup', id: `viewGroup:${id}`, viewGroup: id, label: group.label };
    if (STATE_WORDS_EN[id] !== undefined) {
      addIsValue(entry, [words?.states?.[id], STATE_WORDS_EN[id], group.label]);
    } else {
      fromLabel.push(entry);
    }
  }
  for (const entry of fromLabel) {
    addIsValue(entry, [entry.label]);
  }

  const isWords = isValues.length > 0
    ? [...new Set([fold(words?.is ?? IS_WORD_EN), IS_WORD_EN])].filter(w => w !== '')
    : [];
  const hasFilterKeys = defs.length > 0;

  return {
    keys,
    keyList,
    isWords,
    isWord: isWords[0] ?? IS_WORD_EN,
    isValues,
    allWords: [...new Set([fold(words?.all ?? ALL_WORD_EN), ALL_WORD_EN])].filter(w => w !== ''),
    collisions,
    hasFilterKeys,
    empty: keys.size === 0 && isValues.length === 0,
  };
}

/** Cíl klíče slova: filtr, slovo `je`, nebo null (neznámý klíč = text). */
export function keywordTarget(token, index) {
  if (!token || token.key === null) return null;
  const folded = fold(token.key);
  if (index.isWords.includes(folded)) return { kind: 'is' };
  const entry = index.keys.get(folded);
  return entry ? { kind: 'filter', filter: entry.filter, keyword: entry.keyword } : null;
}

/**
 * Rozklad textu pole hledání.
 *
 * @param {string} text
 * @param {number|null} cursor pozice kurzoru; null = kurzor mimo text
 * @param {ReturnType<typeof keywordIndex>} index
 * @returns {{tokens: Array<object>, query: string, current: object|null}}
 *   `tokens` nesou navíc `keyword` (slovo se známým klíčem) a `target`;
 *   `query` = text pro hledání bez klíčových slov — dokončených
 *   i nedokončených (U5); `current` = slovo pod kurzorem.
 */
export function parseSearch(text, cursor, index) {
  const source = String(text ?? '');
  const tokens = tokenize(source).map((token) => {
    const target = keywordTarget(token, index);
    return { ...token, keyword: target !== null, target };
  });
  const query = tokens.filter(t => !t.keyword).map(t => t.raw).join(' ');
  const current = cursor == null
    ? null
    : tokens.find(t => t.start <= cursor && cursor <= t.end) ?? null;
  return { tokens, query, current };
}

/**
 * Výběr podle začátku názvu: přesná shoda vyhrává nad začátkem jiného
 * názvu (U4). Vrací kandidáty — jeden = jednoznačné.
 *
 * @template T
 * @param {T[]} items
 * @param {(item: T) => string[]} namesOf složené názvy položky
 * @param {string} needle složená hodnota
 * @returns {T[]}
 */
function matchByPrefix(items, namesOf, needle) {
  const exact = items.filter(item => namesOf(item).includes(needle));
  if (exact.length > 0) return exact.slice(0, 1);
  return items.filter(item => namesOf(item).some(name => name.startsWith(needle)));
}

/** Volby období ze slova: `2026`, `2026/4q`, `2026/1|2` | `2026/1p`, `2026/10`. */
function periodCandidates(filter) {
  const granularities = filter.granularities ?? [];
  const years = filter.fiscalYears ?? [];
  const make = (year, text, monthFrom, monthTo) => {
    const period = { fiscalYear: String(year.name), monthFrom, monthTo };
    return {
      text,
      aliases: [text],
      value: formatPeriodValue(period, years),
      label: formatPeriodLabel(period, years),
    };
  };
  const whole = [];
  const quarters = [];
  const halves = [];
  const months = [];
  for (const year of years) {
    const name = slug(year.name);
    const count = Number(year.months) || 0;
    if (granularities.includes('year') && count > 0) {
      whole.push(make(year, name, 1, count));
    }
    if (granularities.includes('quarter')) {
      for (let q = 1; q <= Math.floor(count / 3); q++) {
        quarters.push(make(year, `${name}/${q}q`, 3 * q - 2, 3 * q));
      }
    }
    if (granularities.includes('halfYear')) {
      for (let h = 1; h <= Math.floor(count / 6); h++) {
        const candidate = make(year, `${name}/${h}|2`, 6 * h - 5, 6 * h);
        candidate.aliases.push(`${name}/${h}p`);
        halves.push(candidate);
      }
    }
    if (granularities.includes('month')) {
      for (let m = 1; m <= count; m++) {
        months.push(make(year, `${name}/${m}`, m, m));
      }
    }
  }
  // Roky napřed — prázdná hodnota nabídne roky, ne čtvrtletí nejnovějšího.
  return [...whole, ...quarters, ...halves, ...months];
}

/** Hodnota období bez mezer a velikosti písmen; pomlčky zůstávají. */
function foldPeriod(text) {
  return foldDiacritics(String(text ?? '')).replace(/\s+/g, '');
}

/**
 * Převod klíčového slova na hodnotu filtru nebo skupinu stavů (U4, U6).
 *
 * @param {object} token slovo z `parseSearch()` se známým klíčem
 * @param {ReturnType<typeof keywordIndex>} index
 * @param {{values?: Record<string, string>, filters?: Array<object>}} [ctx]
 *   `values` = hodnoty filtrů (závislý select čte hodnotu rodiče),
 *   `filters` = definice (popisek rodiče do vysvětlení)
 * @returns {{status: 'ok', kind: 'filter', filterId: string, value: string, label: string|null}
 *   | {status: 'ok', kind: 'viewGroup', viewGroup: string}
 *   | {status: 'lookup', filter: object, term: string}
 *   | {status: 'incomplete'}
 *   | {status: 'invalid', reason: string, label: string, value: string, parentLabel?: string}
 *   | {status: 'ambiguous', label: string, value: string}
 *   | {status: 'text'}}
 *   `text` = slovo klíč nemá a hledá se jako text.
 */
export function resolveKeyword(token, index, ctx = {}) {
  const target = token?.target ?? keywordTarget(token, index);
  if (!target) return { status: 'text' };
  const raw = String(token.value ?? '');
  if (raw.trim() === '' || (token.quoted && !token.closed)) return { status: 'incomplete' };
  const needle = fold(raw);

  if (target.kind === 'is') {
    const label = index.isWord;
    if (needle === '') return { status: 'incomplete' };
    const found = matchByPrefix(index.isValues, v => v.aliases, needle);
    if (found.length === 0) return { status: 'invalid', reason: 'noMatch', label, value: raw };
    if (found.length > 1) return { status: 'ambiguous', label, value: raw };
    return isValueResolution(found[0]);
  }

  const filter = target.filter;
  const label = String(filter.label ?? target.keyword);

  if (filter.type === 'text') {
    return { status: 'ok', kind: 'filter', filterId: filter.id, value: raw.trim(), label: null };
  }
  if (filter.type === 'lookup') {
    return { status: 'lookup', filter, term: raw.trim() };
  }
  if (filter.type === 'period') {
    const typed = foldPeriod(raw);
    if (index.allWords.includes(typed)) {
      return { status: 'ok', kind: 'filter', filterId: filter.id, value: '', label: null };
    }
    const found = periodCandidates(filter).find(c => c.aliases.includes(typed));
    if (!found) return { status: 'invalid', reason: 'noMatch', label, value: raw };
    return { status: 'ok', kind: 'filter', filterId: filter.id, value: found.value, label: found.label };
  }
  if (filter.type === 'select') {
    if (filter.parentFilter && !isActiveValue(ctx.values?.[filter.parentFilter])) {
      const parent = (ctx.filters ?? []).find(f => f.id === filter.parentFilter);
      return {
        status: 'invalid', reason: 'parentFirst', label, value: raw,
        parentLabel: String(parent?.label ?? filter.parentFilter),
      };
    }
    if (needle === '') return { status: 'incomplete' };
    const found = matchByPrefix(filterOptions(filter, ctx.values), o => [fold(o.label)], needle);
    if (found.length === 1) {
      return {
        status: 'ok', kind: 'filter', filterId: filter.id,
        value: String(found[0].value), label: String(found[0].label),
      };
    }
    if (found.length > 1) return { status: 'ambiguous', label, value: raw };
    // „Vše“ není volba, je to zrušení filtru — jen když tak nezačíná volba.
    if (index.allWords.includes(needle)) {
      return { status: 'ok', kind: 'filter', filterId: filter.id, value: '', label: null };
    }
    return { status: 'invalid', reason: 'noMatch', label, value: raw };
  }
  return { status: 'text' };
}

function isValueResolution(entry) {
  return entry.kind === 'viewGroup'
    ? { status: 'ok', kind: 'viewGroup', viewGroup: entry.viewGroup }
    : { status: 'ok', kind: 'filter', filterId: entry.filter.id, value: '1', label: null };
}

/**
 * Výsledek dohledání záznamu pro `lookup` (U4): jedna shoda = nastavit,
 * víc = nabídka (shoda celého názvu vyhrává), žádná = neplatné.
 *
 * @param {object} filter
 * @param {string} term
 * @param {Array<{id: number|string, primary: string}>} items
 */
export function resolveLookup(filter, term, items) {
  const label = String(filter.label ?? '');
  const list = items ?? [];
  if (list.length === 0) return { status: 'invalid', reason: 'noMatch', label, value: term };
  const needle = fold(term);
  const exact = list.filter(item => fold(item.primary) === needle);
  const picked = list.length === 1 ? list[0] : (exact.length === 1 ? exact[0] : null);
  if (!picked) return { status: 'ambiguous', label, value: term };
  return {
    status: 'ok', kind: 'filter', filterId: filter.id,
    value: String(picked.id), label: String(picked.primary),
  };
}

/**
 * Návrhy nabídky pro slovo pod kurzorem (U7).
 *
 * - slovo bez dvojtečky → klíče začínající tím textem (`kind: 'key'`,
 *   `insert` = text, kterým se slovo nahradí);
 * - za dvojtečkou → hodnoty (`kind: 'value'`, `resolution` = co výběr
 *   nastaví);
 * - `note` = vysvětlení neplatné hodnoty (U6); `lookup` = hodnoty dohledá
 *   komponenta.
 *
 * @param {object|null} token
 * @param {ReturnType<typeof keywordIndex>} index
 * @param {{values?: Record<string, string>, filters?: Array<object>}} [ctx]
 * @returns {{items: Array<object>, note: object|null, lookup: {filter: object, term: string}|null}}
 */
export function suggestions(token, index, ctx = {}) {
  const none = { items: [], note: null, lookup: null };
  if (!token || index.empty) return none;

  if (token.key === null) {
    // Klíče se napovídají jen vieweru s filtry — samotné `je:` pro stav
    // by vyskakovalo při každém hledání slova na „j“.
    if (!index.hasFilterKeys || token.raw.includes(':')) return none;
    const needle = fold(token.raw);
    if (needle === '') return none;
    const items = [];
    for (const entry of index.keyList) {
      const matched = entry.filter.keywords.find(k => fold(k).startsWith(needle));
      if (matched === undefined) continue;
      items.push({
        kind: 'key', id: `key:${entry.filter.id}`, text: `${matched}:`,
        detail: String(entry.filter.label ?? ''), insert: `${matched}:`,
      });
    }
    const isWord = index.isWords.find(w => w.startsWith(needle));
    if (isWord !== undefined) {
      items.push({ kind: 'key', id: 'key:is', text: `${isWord}:`, detail: null, isKey: true, insert: `${isWord}:` });
    }
    return { ...none, items: items.slice(0, MAX_KEY_SUGGESTIONS) };
  }

  const target = token.target ?? keywordTarget(token, index);
  if (!target) return none;
  const raw = String(token.value ?? '');
  const needle = fold(raw);
  const resolution = resolveKeyword({ ...token, target }, index, ctx);
  const note = resolution.status === 'invalid' ? resolution : null;

  if (target.kind === 'is') {
    const matching = index.isValues.filter(v => v.aliases.some(a => a.startsWith(needle)));
    const list = matching.length > 0 ? matching : index.isValues;
    return {
      ...none,
      note,
      // Ukazuje se slovo, které psanému textu odpovídá (alias `all` u „vse“).
      items: list.slice(0, MAX_VALUE_SUGGESTIONS).map(v => ({
        kind: 'value', id: v.id,
        text: (v.aliases.find(alias => alias.startsWith(needle)) ?? v.aliases[0]).replace(/ /g, '-'),
        detail: String(v.label ?? ''),
        resolution: isValueResolution(v),
      })),
    };
  }

  const filter = target.filter;
  if (filter.type === 'lookup') {
    return { ...none, lookup: raw.trim() === '' ? null : { filter, term: raw.trim() } };
  }
  if (filter.type === 'period') {
    const typed = foldPeriod(raw);
    const candidates = periodCandidates(filter);
    const matching = candidates.filter(c => c.aliases.some(a => a.startsWith(typed)));
    const allWord = index.allWords.find(w => w.startsWith(typed));
    const clearing = allWord !== undefined && typed !== '';
    // Bez shody se ukážou všechny volby — kromě psaní slova „vse“.
    const items = (matching.length > 0 || clearing ? matching : candidates)
      .slice(0, MAX_VALUE_SUGGESTIONS)
      .map(c => ({
        kind: 'value', id: `period:${c.text}`, text: c.text, detail: c.label,
        resolution: { status: 'ok', kind: 'filter', filterId: filter.id, value: c.value, label: c.label },
      }));
    if (clearing || (allWord !== undefined && isActiveValue(ctx.values?.[filter.id]))) {
      items.splice(MAX_VALUE_SUGGESTIONS - 1);
      items.push({
        kind: 'value', id: 'period:all', text: allWord, detail: null, clears: true,
        resolution: { status: 'ok', kind: 'filter', filterId: filter.id, value: '', label: null },
      });
    }
    // Rozepsaná hodnota (`2026/`) ještě neplatná není — vysvětlení až bez voleb.
    return { ...none, note: matching.length === 0 && !clearing ? note : null, items };
  }
  if (filter.type === 'select') {
    if (note?.reason === 'parentFirst') return { ...none, note };
    const options = filterOptions(filter, ctx.values);
    const matching = options.filter(o => fold(o.label).startsWith(needle));
    return {
      ...none,
      note,
      items: (matching.length > 0 ? matching : options).slice(0, MAX_VALUE_SUGGESTIONS).map(o => ({
        kind: 'value', id: `option:${o.value}`, text: String(o.label), detail: null,
        resolution: {
          status: 'ok', kind: 'filter', filterId: filter.id, value: String(o.value), label: String(o.label),
        },
      })),
    };
  }
  return none;
}

/**
 * Příklady pro nápovědný řádek (U8): nejvýš tři platná klíčová slova
 * z filtrů tohoto vieweru v pořadí tlačítek lišty, hodnota z dat filtru.
 * Text a lookup příklad nemají (není z čeho); zbylé místo doplní stav.
 * Viewer bez filtru s klíčem příklady nemá.
 *
 * @returns {string[]}
 */
export function hintExamples(filterDefs, viewGroups, words) {
  const index = keywordIndex(filterDefs, viewGroups, words);
  if (!index.hasFilterKeys) return [];
  const examples = [];
  const add = (example) => {
    if (example && !examples.includes(example) && examples.length < HINT_EXAMPLES) examples.push(example);
  };

  const split = splitFilters(filterDefs, {});
  const ordered = [...split.bar, ...split.more.filter(f => !split.bar.includes(f))];
  for (const filter of ordered) {
    if (!Array.isArray(filter.keywords) || filter.keywords.length === 0) continue;
    const keyword = String(filter.keywords[0]);
    if (filter.type === 'checkbox') {
      const entry = index.isValues.find(v => v.kind === 'filter' && v.filter.id === filter.id);
      add(entry ? `${index.isWord}:${entry.word}` : null);
    } else if (filter.type === 'period') {
      const first = periodCandidates(filter)[0];
      add(first ? `${keyword}:${first.text}` : null);
    } else if (filter.type === 'select' && !filter.parentFilter) {
      const option = (filter.options ?? [])[0];
      if (!option) continue;
      // Kratší zápis, pokud je jednoznačný; jinak celý název s pomlčkami.
      const short = fold(option.label).split(' ')[0];
      const token = { key: keyword, value: short, quoted: false, closed: false };
      const resolved = resolveKeyword(token, index, {});
      const value = resolved.status === 'ok' && resolved.value === String(option.value) ? short : slug(option.label);
      add(value === '' ? null : `${keyword}:${value}`);
    }
  }
  for (const preferred of ['archive', 'all']) {
    const entry = index.isValues.find(v => v.kind === 'viewGroup' && v.viewGroup === preferred);
    add(entry ? `${index.isWord}:${entry.word}` : null);
  }
  return examples;
}

/**
 * Text pole bez daných slov (po použití klíčového slova, U5). Zbytek textu
 * zůstává; kurzor patří na konec.
 *
 * @param {string} text
 * @param {Array<{start: number, end: number}>} tokens
 * @returns {string}
 */
export function withoutTokens(text, tokens) {
  let result = String(text ?? '');
  const ordered = [...tokens].sort((a, b) => b.start - a.start);
  for (const token of ordered) {
    const before = result.slice(0, token.start);
    const after = result.slice(token.end);
    result = after.trim() === '' ? before : before + after.replace(/^\s+/, '');
  }
  return result.replace(/^\s+/, '');
}

/**
 * Text pole s jedním slovem nahrazeným (výběr klíče v nabídce doplní
 * `klíč:`) a pozice kurzoru za ním.
 *
 * @returns {{text: string, cursor: number}}
 */
export function replaceToken(text, token, replacement) {
  const source = String(text ?? '');
  const next = source.slice(0, token.start) + replacement + source.slice(token.end);
  return { text: next, cursor: token.start + replacement.length };
}
