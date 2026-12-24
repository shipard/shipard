// Hledání položek a čtečka na prodejní obrazovce (#222 D9, U25, U26) — čisté
// funkce a běh hledání bez DOM. Jedno hledání pro psaní obsluhy i pro čtečku:
// operace `search` hledá buď text (název, kód, SKU, EAN), nebo přesnou shodu
// kódu (`exact`), a u každé položky říká cenu a jestli jde dnes prodat.
//
// Položka z hledání:
//   {id, code, name, unit, price, available, reason}
// `price` je `null`, když položka cenu nemá — pak ji zadá obsluha.
import { toMinor } from './money.js';

/** Nejkratší text, který se hledá — stejná mez jako na serveru. */
export const SEARCH_MIN_LENGTH = 2;
export const SEARCH_MAX_LENGTH = 64;

/** Prodleva mezi psaním a dotazem. */
export const SEARCH_DEBOUNCE_MS = 250;

/**
 * Hledaný text tak, jak ho vezme server: bez řídicích znaků, okrajových
 * mezer a nejvýš `SEARCH_MAX_LENGTH` znaků.
 *
 * @param {unknown} value
 * @returns {string}
 */
export function searchText(value) {
  if (typeof value !== 'string') return '';
  const clean = value.replace(/[\u0000-\u001f\u007f]+/g, ' ').trim();
  return Array.from(clean).slice(0, SEARCH_MAX_LENGTH).join('').trim();
}

/** Je text dost dlouhý na hledání textem? */
export function canSearch(text) {
  return Array.from(text).length >= SEARCH_MIN_LENGTH;
}

/**
 * Položka z hledání jako tlačítko bez záznamu — aby ji obrazovka přidávala
 * stejnou cestou jako tlačítko kasy (dotaz na cenu, slučování řádků).
 * Položka bez ceny se na cenu ptá.
 *
 * @param {{id: number, name: string, unit?: string, price: number|null}} item
 */
export function itemAsButton(item) {
  return {
    id: null,
    item: item.id,
    text: item.name,
    unit: item.unit ?? '',
    price: item.price ?? null,
    ask: toMinor(item.price) === null ? 'price' : 'none',
  };
}

/**
 * Co udělat s načteným kódem podle výsledku přesné shody (U26):
 *  - jediná prodejná položka → přidat;
 *  - jediná položka a neprodejná → říct důvod;
 *  - víc shod nebo žádná → otevřít hledání s načteným textem.
 * Neprodejná položka vedle jediné prodejné (stará v archivu se stejným EAN)
 * přidání nebrání.
 *
 * @param {{items?: Array<object>, more?: boolean}|null|undefined} result  data operace `search` s `exact`
 * @returns {{kind: 'add'|'unavailable', item: object}|{kind: 'search'}}
 */
export function scanOutcome(result) {
  const items = Array.isArray(result?.items) ? result.items : [];
  if (result?.more === true) return { kind: 'search' };
  const available = items.filter((item) => item.available === true);
  if (available.length === 1) return { kind: 'add', item: available[0] };
  if (available.length === 0 && items.length === 1) return { kind: 'unavailable', item: items[0] };
  return { kind: 'search' };
}

/**
 * Smí čtečka právě teď něco přidat? Jen otevřená kasa se zapnutým hledáním,
 * která jde ukládat, a žádný otevřený dialog množství, ceny nebo zrušení
 * prodeje (U25, U26).
 *
 * @param {{searchEnabled: boolean, blocked: boolean, dialogOpen: boolean}} state
 * @returns {'ok'|'off'|'blocked'|'dialog'}
 */
export function scanGate({ searchEnabled, blocked, dialogOpen }) {
  if (!searchEnabled) return 'off';
  if (blocked) return 'blocked';
  if (dialogOpen) return 'dialog';
  return 'ok';
}

/**
 * Běh hledání textem: psaní se zdrží o `delay`, výsledek staršího dotazu se
 * zahodí a při načítání zůstávají vidět položky minulého výsledku.
 *
 * Stav, který běh hlásí:
 *   {status, text, items, more}
 * `status` je `idle` (prázdný text), `short` (text kratší než mez),
 * `loading`, `ready` nebo `failed`.
 *
 * @param {object} deps
 * @param {(text: string) => Promise<{success: boolean, data?: {items?: Array<object>, more?: boolean}}|null>} deps.search
 * @param {(state: {status: string, text: string, items: Array<object>, more: boolean}) => void} deps.onState
 * @param {number} [deps.delay]
 * @param {(fn: () => void, ms: number) => unknown} [deps.setTimer]
 * @param {(timer: unknown) => void} [deps.clearTimer]
 */
export function createItemSearch({
  search,
  onState,
  delay = SEARCH_DEBOUNCE_MS,
  setTimer = (fn, ms) => setTimeout(fn, ms),
  clearTimer = (timer) => clearTimeout(timer),
}) {
  let token = 0;
  let timer = null;
  let shown = [];
  let more = false;

  function cancelTimer() {
    if (timer !== null) {
      clearTimer(timer);
      timer = null;
    }
  }

  async function run(text, mine) {
    let response = null;
    try {
      response = await search(text);
    } catch {
      response = null;
    }
    if (mine !== token) return;
    if (response?.success === true) {
      shown = Array.isArray(response.data?.items) ? response.data.items : [];
      more = response.data?.more === true;
      onState({ status: 'ready', text, items: shown, more });
    } else {
      shown = [];
      more = false;
      onState({ status: 'failed', text, items: [], more: false });
    }
  }

  function start(value, wait) {
    cancelTimer();
    token += 1;
    const mine = token;
    const text = searchText(value);
    if (!canSearch(text)) {
      shown = [];
      more = false;
      onState({ status: text === '' ? 'idle' : 'short', text, items: [], more: false });
      return;
    }
    onState({ status: 'loading', text, items: shown, more });
    if (wait > 0) {
      timer = setTimer(() => {
        timer = null;
        run(text, mine);
      }, wait);
    } else {
      run(text, mine);
    }
  }

  return {
    /** Obsluha píše — dotaz po prodlevě. */
    type: (value) => start(value, delay),
    /** Hledat hned (Enter, Zkusit znovu, text ze čtečky). */
    now: (value) => start(value, 0),
    /** Konec: žádný další dotaz ani hlášení stavu. */
    stop: () => {
      cancelTimer();
      token += 1;
    },
  };
}
