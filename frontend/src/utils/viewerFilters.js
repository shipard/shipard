// Výchozí hodnoty custom filtrů vieweru (meta.filters) — docs/frontend.md
// § Filtry vieweru. Definice filtru může nést `default` (string pro
// select / text / period, '1' pro checkbox); backend nic dalšího nedělá, hodnotu
// jen pošle v meta. Sloučení s pending filtry z akce open_viewer dělá
// tento modul, aby precedence (pending > default) byla na jednom místě
// a testovatelná bez Svelte.

/** Typy filtrů, které frontend umí vykreslit; neznámý typ se přeskakuje
 *  — i pro defaulty. */
export const SUPPORTED_FILTER_TYPES = ['select', 'text', 'checkbox', 'period'];

/** Umístění filtru (kontrakt `ViewerFilter` na serveru, #213 U1). */
export const PLACEMENT_BAR = 'bar';
export const PLACEMENT_MORE = 'more';
export const PLACEMENT_HIDDEN = 'hidden';

export function supportedFilters(filterDefs) {
  return (filterDefs ?? []).filter(f => SUPPORTED_FILTER_TYPES.includes(f?.type)
    // Období bez fiskálních roků není z čeho vybírat.
    && (f.type !== 'period' || (f.fiscalYears ?? []).length > 0));
}

/** Umístění filtru podle definice; chybějící nebo neznámé = pod „+ Filtr“. */
export function placementOf(filter) {
  const placement = filter?.placement;
  return placement === PLACEMENT_BAR || placement === PLACEMENT_HIDDEN ? placement : PLACEMENT_MORE;
}

/** Filtry, které má uživatel v nabídce — bez skrytých (jen z prokliku). */
export function offeredFilters(filterDefs) {
  return supportedFilters(filterDefs).filter(f => placementOf(f) !== PLACEMENT_HIDDEN);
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
