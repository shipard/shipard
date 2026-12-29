// Filtry vieweru (meta.filters) — čisté funkce nad definicemi a hodnotami,
// docs/frontend.md § Filtry vieweru. Kontrakt definice drží na serveru
// `Core\Viewer\ViewerFilter` (#213 U1): `id`, `label`, `type`, `placement`,
// `options`, `default` (string; '1' pro checkbox), `parentFilter`, u období
// `fiscalYears` + `granularities`, u lookupu `lookup`.
//
// Hodnoty drží viewer jako plain objekt id → string; prázdná hodnota =
// filtr neaktivní (klíč chybí). Rozdělení filtrů do lišty, popisky
// aktivních hodnot, výchozí hodnoty a precedence pending filtrů z akce
// open_viewer (pending > default) jsou tady — na jednom místě
// a testovatelné bez Svelte.

import { formatPeriodLabel } from './periodLabel.js';

/** Typy filtrů, které frontend umí vykreslit; neznámý typ se přeskakuje
 *  — i pro defaulty. */
export const SUPPORTED_FILTER_TYPES = ['select', 'text', 'checkbox', 'period', 'lookup'];

/** Nejvýš tolik filtrů smí mít vlastní tlačítko v liště (D191). */
export const MAX_BAR_FILTERS = 3;

/** Umístění filtru (kontrakt `ViewerFilter` na serveru, #213 U1). */
export const PLACEMENT_BAR = 'bar';
export const PLACEMENT_MORE = 'more';
export const PLACEMENT_HIDDEN = 'hidden';

export function supportedFilters(filterDefs) {
  return (filterDefs ?? []).filter(f => SUPPORTED_FILTER_TYPES.includes(f?.type)
    // Období bez fiskálních roků není z čeho vybírat.
    && (f.type !== 'period' || (f.fiscalYears ?? []).length > 0)
    // Lookup bez tabulky nemá kde hledat.
    && (f.type !== 'lookup' || !!f.lookup?.table));
}

/** Má filtr hodnotu? Prázdný řetězec, null a undefined = neaktivní. */
export function isActiveValue(value) {
  return value != null && String(value) !== '';
}

/** Umístění filtru podle definice; chybějící nebo neznámé = pod „+ Filtr“. */
export function placementOf(filter) {
  const placement = filter?.placement;
  return placement === PLACEMENT_BAR || placement === PLACEMENT_HIDDEN ? placement : PLACEMENT_MORE;
}

/**
 * Rozdělení filtrů do lišty (#213 U1, U5):
 *
 * - `bar`   — vlastní tlačítka: období vždy první, ostatní v pořadí
 *             definice, nejvýš `MAX_BAR_FILTERS`;
 * - `more`  — pod „+ Filtr“: filtry `more` a přebytek nad limit, v pořadí
 *             definice; skryté (`hidden`) tu nejsou;
 * - `extra` — aktivní filtry mimo `bar` (z „+ Filtr“ a skryté z prokliku):
 *             v liště dostanou vlastní tlačítko za tlačítky `bar`, aby
 *             aktivní filtr byl vždy vidět a šel zrušit;
 * - `overflow` — id filtrů, které chtěly tlačítko a nevešly se do limitu
 *             (volající na ně ve vývoji upozorní).
 *
 * @param {Array<object>|null|undefined} filterDefs
 * @param {Record<string, unknown>|null|undefined} values
 * @returns {{bar: object[], more: object[], extra: object[], overflow: string[]}}
 */
export function splitFilters(filterDefs, values) {
  const defs = supportedFilters(filterDefs);
  const wantBar = defs.filter(f => placementOf(f) === PLACEMENT_BAR);
  const ordered = [
    ...wantBar.filter(f => f.type === 'period'),
    ...wantBar.filter(f => f.type !== 'period'),
  ];
  const bar = ordered.slice(0, MAX_BAR_FILTERS);
  const barIds = new Set(bar.map(f => f.id));

  return {
    bar,
    more: defs.filter(f => placementOf(f) !== PLACEMENT_HIDDEN && !barIds.has(f.id)),
    extra: defs.filter(f => !barIds.has(f.id) && isActiveValue(values?.[f.id])),
    overflow: ordered.slice(MAX_BAR_FILTERS).map(f => f.id),
  };
}

/**
 * Filtry panelu filtrů (úzká lišta, telefon — #213 U10): všechny kromě
 * skrytých, období první, ostatní v pořadí definice.
 */
export function panelFilters(filterDefs) {
  const defs = supportedFilters(filterDefs).filter(f => placementOf(f) !== PLACEMENT_HIDDEN);
  return [...defs.filter(f => f.type === 'period'), ...defs.filter(f => f.type !== 'period')];
}

/** Aktivní skryté filtry (z prokliku) — panel je ukáže jako štítky s ×. */
export function activeHiddenFilters(filterDefs, values) {
  return supportedFilters(filterDefs)
    .filter(f => placementOf(f) === PLACEMENT_HIDDEN && isActiveValue(values?.[f.id]));
}

/** Filtry s hodnotou — i skryté a i výchozí (rok v deníku je aktivní filtr). */
export function activeFilters(filterDefs, values) {
  return supportedFilters(filterDefs).filter(f => isActiveValue(values?.[f.id]));
}

/** Počet aktivních filtrů pro tlačítko Filtr; stav (viewGroup) se nepočítá. */
export function activeFilterCount(filterDefs, values) {
  return activeFilters(filterDefs, values).length;
}

/**
 * Volby selectu. Závislý select (`parentFilter`) nabízí jen volby
 * s `parent` rovným hodnotě rodiče; bez zvoleného rodiče žádné.
 */
export function filterOptions(filter, values) {
  const options = filter?.options ?? [];
  if (!filter?.parentFilter) return options;
  const parentValue = values?.[filter.parentFilter];
  if (!isActiveValue(parentValue)) return [];
  return options.filter(o => String(o.parent) === String(parentValue));
}

/** Závislý select bez zvoleného rodiče nejde otevřít. */
export function isFilterDisabled(filter, values) {
  return filter?.parentFilter != null && !isActiveValue(values?.[filter.parentFilter]);
}

/**
 * Popisek aktivní hodnoty pro tlačítko filtru (#213 U6). Přednost má
 * popisek, který frontend zná z výběru (`known[id] = {value, label}` —
 * lookup), pak definice (období, volba selectu), pak `filterLabels`
 * z odpovědi `rows` (`labels[id]` — lookup a skrytý filtr z prokliku),
 * nakonec syrová hodnota. Checkbox hodnotu nemá — je to přepínač.
 *
 * @param {object} filter
 * @param {unknown} value
 * @param {{known?: Record<string, {value: unknown, label: string}>, labels?: Record<string, string>}} [sources]
 * @returns {string}
 */
export function filterValueLabel(filter, value, { known, labels } = {}) {
  if (!isActiveValue(value) || filter?.type === 'checkbox') return '';
  const text = String(value);

  const picked = known?.[filter.id];
  if (picked && String(picked.value) === text && isActiveValue(picked.label)) {
    return String(picked.label);
  }
  if (filter.type === 'period') {
    const period = parsePeriodValue(text, filter.fiscalYears);
    if (period) return formatPeriodLabel(period, filter.fiscalYears);
  }
  const option = (filter.options ?? []).find(o => String(o.value) === text);
  if (option) return String(option.label);
  if (isActiveValue(labels?.[filter.id])) return String(labels[filter.id]);
  return text;
}

/**
 * Hodnoty po změně jednoho filtru: prázdná hodnota filtr ruší a změna
 * rodiče závislého selectu ruší hodnotu potomka — jinak by zůstal aktivní
 * filtr na volbu cizího rodiče.
 *
 * @returns {Record<string, string>} nový objekt, vstup se nemění
 */
export function changedValues(filterDefs, values, id, value) {
  const next = { ...(values ?? {}) };
  if (isActiveValue(value)) {
    next[id] = String(value);
  } else {
    delete next[id];
  }
  for (const f of supportedFilters(filterDefs)) {
    if (f.parentFilter === id) delete next[f.id];
  }
  return next;
}

/**
 * Hodnoty po „Zrušit všechny filtry“: výchozí hodnoty z definic (deník
 * a saldokonto se vrátí na aktuální rok), filtry z prokliku zmizí.
 */
export function defaultValues(filterDefs) {
  return initialFilterValues(filterDefs, null);
}

/**
 * Liší se hodnoty od výchozích? „Zrušit všechny filtry“ má smysl jen
 * tehdy — deník s výchozím rokem a ničím dalším není co rušit.
 */
export function differsFromDefaults(filterDefs, values) {
  const defaults = defaultValues(filterDefs);
  const ids = new Set([
    ...Object.keys(defaults),
    ...supportedFilters(filterDefs).map(f => f.id).filter(id => isActiveValue(values?.[id])),
  ]);
  for (const id of ids) {
    if (String(values?.[id] ?? '') !== String(defaults[id] ?? '')) return true;
  }
  return false;
}

/**
 * Hodnota filtru období → výběr mřížky období. Hodnota je `"<id roku>"`
 * (celý rok) nebo `"<id roku>:<od>-<do>"` (interval běžných měsíců);
 * prázdná, neplatná nebo s neznámým rokem = null (Vše).
 *
 * @param {unknown} value
 * @param {Array<{id: number, name: string, months: number}>} fiscalYears
 * @returns {{fiscalYear: string, monthFrom: number, monthTo: number}|null}
 */
export function parsePeriodValue(value, fiscalYears) {
  const m = /^(\d+)(?::(\d+)-(\d+))?$/.exec(String(value ?? '').trim());
  if (!m) return null;
  const year = (fiscalYears ?? []).find(y => String(y.id) === m[1]);
  if (!year) return null;
  const monthFrom = m[2] === undefined ? 1 : Number(m[2]);
  const monthTo = m[3] === undefined ? year.months : Number(m[3]);
  if (monthFrom < 1 || monthTo > year.months || monthFrom > monthTo) return null;
  return { fiscalYear: String(year.name), monthFrom, monthTo };
}

/**
 * Výběr mřížky období → hodnota filtru. Celý rok (1…počet měsíců) je holé
 * id roku — zahrnuje i otevírací období a shoduje se s hodnotou prokliků;
 * null nebo neznámý rok = prázdná hodnota (Vše).
 *
 * @param {{fiscalYear: string, monthFrom: number, monthTo: number}|null} period
 * @param {Array<{id: number, name: string, months: number}>} fiscalYears
 * @returns {string}
 */
export function formatPeriodValue(period, fiscalYears) {
  if (!period) return '';
  const year = (fiscalYears ?? []).find(y => String(y.name) === String(period.fiscalYear));
  if (!year) return '';
  if (period.monthFrom === 1 && period.monthTo === year.months) return String(year.id);
  return `${year.id}:${period.monthFrom}-${period.monthTo}`;
}

/**
 * Počáteční hodnoty filtrů při otevření vieweru: výchozí hodnoty
 * podporovaných filtrů s neprázdným `default`, přes ně pending filtry
 * z open_viewer (vítězí — volající, který chce jiné období, ho posílá
 * explicitně). Hodnoty jsou vždy stringy (select porovnává String(value),
 * checkbox '1'); prázdný default se ignoruje. Default závislého selectu
 * (parentFilter) platí jen když má rodič hodnotu — bez ní je select
 * disabled a hodnota by zůstala neviditelně aktivní.
 *
 * @param {Array<{id: string, type: string, default?: unknown, parentFilter?: string}>} filterDefs
 * @param {Record<string, string>|null|undefined} pending
 * @returns {Record<string, string>}
 */
export function initialFilterValues(filterDefs, pending) {
  const defs = supportedFilters(filterDefs);
  const values = {};
  for (const f of defs) {
    const value = f.default == null ? '' : String(f.default);
    if (value !== '') {
      values[f.id] = value;
    }
  }
  for (const [id, value] of Object.entries(pending ?? {})) {
    if (value == null || value === '') {
      delete values[id];
    } else {
      values[id] = String(value);
    }
  }
  for (const f of defs) {
    if (f.parentFilter && values[f.id] != null && !values[f.parentFilter]) {
      delete values[f.id];
    }
  }
  return values;
}

/**
 * Stav seznamu jako část adresy dotazu na řádky: hledání, skupina stavů,
 * aktivní záložka a hodnoty filtrů (`&search=…&filter[…]=…`). Sdílí ho
 * dotaz na stránku řádků a dotaz na jeden řádek po výběru v buňce — ten
 * podle něj vrací počty záložek (#225 D10). Prázdné hodnoty se neposílají;
 * záložka `null` = viewer žádnou nemá, nebo ji vybere server.
 *
 * @param {{search?: string|null, viewGroup?: string|null, bottomTab?: string|number|null, filters?: Record<string, unknown>|null}} state
 * @returns {string} prázdný text, nebo části začínající `&`
 */
export function listStateQuery({ search = null, viewGroup = null, bottomTab = null, filters = null } = {}) {
  let query = '';
  if (search) {
    query += `&search=${encodeURIComponent(search)}`;
  }
  if (viewGroup) {
    query += `&filter[viewGroup]=${encodeURIComponent(viewGroup)}`;
  }
  if (bottomTab !== null && bottomTab !== undefined) {
    query += `&filter[bottomTab]=${encodeURIComponent(bottomTab)}`;
  }
  for (const [id, value] of Object.entries(filters ?? {})) {
    if (value === '' || value === null || value === undefined) continue;
    query += `&filter[${encodeURIComponent(id)}]=${encodeURIComponent(value)}`;
  }
  return query;
}
