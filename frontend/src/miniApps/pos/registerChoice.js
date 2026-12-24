// Výběr kasy a paměť prohlížeče (#222 D4, U17, U24) — čisté funkce.
//
// Pořadí výběru: kasa zařízení → naposledy použitá v prohlížeči → jediná
// kasa → obrazovka s výběrem. Kasu zařízení určuje server (operace
// `registers`, pole `fixed`); jinou pak vybrat nejde. Server se na zařízení
// ptá podle `deviceId` z mostu (U22, U23) — je to nápověda, ne oprávnění,
// takže bez mostu, bez odpovědi i s chybou mostu se kasa otevře jako
// v prohlížeči.
//
// Paměť prohlížeče je `localStorage` pro zařízení a zdroj dat (na dev
// serveru sdílí zdroje dat jeden origin). Nedostupné úložiště nesmí kasu
// shodit: čtení vrací „nic“, zápis se tiše zahodí. ID zdroje dat jde
// parametrem — `api/config.js` čte adresu stránky a v unit testu načíst nejde.

export const REGISTER_KEY = 'shpd_pos_register';
export const SALE_KEY = 'shpd_pos_sale';

/** Jak dlouho kasa při startu čeká na `info` mostu, než pokračuje bez zařízení. */
export const DEVICE_INFO_TIMEOUT_MS = 2000;

const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
// `deviceId` se nepřepisuje — server ho porovnává přesně, i s velkými písmeny.
const DEVICE_ID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * `deviceId` z mostu pro operaci `registers`, nebo `null`.
 *
 * Kasa na něj nesmí čekat donekonečna ani kvůli němu spadnout: chyba mostu,
 * odpověď mimo tvar a ticho delší než `timeout` znamenají „bez zařízení“.
 *
 * @param {(() => Promise<object>)|null} readInfo  `info` mostu; `null` = most není
 * @param {{timeout?: number, setTimer?: Function, clearTimer?: Function}} [options]
 * @returns {Promise<string|null>}
 */
export async function deviceIdFromBridge(readInfo, { timeout = DEVICE_INFO_TIMEOUT_MS, setTimer = setTimeout, clearTimer = clearTimeout } = {}) {
  if (typeof readInfo !== 'function') return null;
  let timer = null;
  try {
    const info = await Promise.race([
      Promise.resolve().then(readInfo),
      new Promise((resolve) => {
        timer = setTimer(() => resolve(null), timeout);
      }),
    ]);
    const id = info?.deviceId;
    return typeof id === 'string' && DEVICE_ID_PATTERN.test(id) ? id : null;
  } catch {
    return null;
  } finally {
    if (timer !== null) clearTimer(timer);
  }
}

/**
 * Co nabídka říká o zařízení (U22, U23) — pro hlášky výběru kasy.
 *
 * @param {object} offer  odpověď operace `registers`
 * @returns {{registerUnavailable: boolean, cashDesk: string|null}}
 *          `registerUnavailable` = kasa zařízení teď neprodává a platí jako
 *          nevyplněná; `cashDesk` = pokladna zařízení, na jejíž kasy je
 *          nabídka zúžená
 */
export function deviceNotes(offer) {
  return {
    registerUnavailable: offer?.fixedUnavailable === true,
    cashDesk: typeof offer?.deviceCashDesk === 'string' ? offer.deviceCashDesk : null,
  };
}

/**
 * Která kasa se otevře (U24).
 *
 * @param {{registers: Array<{id: number}>, fixed: number|null}} offer  odpověď operace `registers`
 * @param {number|null} remembered  kasa naposledy použitá v prohlížeči
 * @returns {{kind: 'open', id: number, locked: boolean}|{kind: 'choose'}|{kind: 'none'}}
 *          `locked` = kasu určilo zařízení a jinou vybrat nejde
 */
export function chooseRegister(offer, remembered) {
  const registers = offer?.registers ?? [];
  const has = (id) => id !== null && id !== undefined && registers.some((register) => register.id === id);

  if (registers.length === 0) return { kind: 'none' };
  if (has(offer.fixed)) return { kind: 'open', id: offer.fixed, locked: true };
  if (has(remembered)) return { kind: 'open', id: remembered, locked: false };
  if (registers.length === 1) return { kind: 'open', id: registers[0].id, locked: false };
  return { kind: 'choose' };
}

/**
 * Jde kasu přepnout? Jen s prázdným prodejem, když ji neurčilo zařízení
 * a je z čeho vybírat.
 *
 * @param {{registers: Array<object>, fixed: number|null}} offer
 * @param {boolean} locked
 * @param {Array<object>} rows  řádky rozpracovaného prodeje
 */
export function canSwitchRegister(offer, locked, rows) {
  return !locked && (offer?.registers ?? []).length > 1 && rows.length === 0;
}

/**
 * UUID prodeje, se kterým se kasa otevře (U17): rozpracovaný prodej, který
 * si prohlížeč pamatuje pro tuhle kasu, jinak nový.
 *
 * @param {{register: number, uuid: string}|null} remembered
 * @param {number} registerId
 * @param {() => string} newUuid
 */
export function saleUuidFor(remembered, registerId, newUuid) {
  return remembered !== null && remembered.register === registerId ? remembered.uuid : newUuid();
}

/** Klíč úložiště: na dev serveru s příponou zdroje dat. */
export function posStorageKey(baseKey, dataSourceId) {
  return dataSourceId ? `${baseKey}:${dataSourceId}` : baseKey;
}

function readItem(key) {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
}

function writeItem(key, value) {
  try {
    if (value === null) {
      localStorage.removeItem(key);
    } else {
      localStorage.setItem(key, value);
    }
  } catch {
    // noop — paměť pak platí jen pro tohle otevření kasy
  }
}

/** Kasa naposledy použitá v prohlížeči, nebo `null`. */
export function readRememberedRegister(dataSourceId) {
  const raw = readItem(posStorageKey(REGISTER_KEY, dataSourceId));
  return raw !== null && /^[1-9][0-9]{0,9}$/.test(raw) ? Number(raw) : null;
}

export function writeRememberedRegister(dataSourceId, registerId) {
  writeItem(posStorageKey(REGISTER_KEY, dataSourceId), registerId === null ? null : String(registerId));
}

/**
 * Rozpracovaný prodej, který si prohlížeč pamatuje; poškozený záznam = žádný.
 *
 * @returns {{register: number, uuid: string}|null}
 */
export function readRememberedSale(dataSourceId) {
  const raw = readItem(posStorageKey(SALE_KEY, dataSourceId));
  if (raw === null) return null;
  try {
    const parsed = JSON.parse(raw);
    const register = parsed?.register;
    const uuid = parsed?.uuid;
    if (Number.isInteger(register) && register > 0 && typeof uuid === 'string' && UUID_PATTERN.test(uuid)) {
      return { register, uuid };
    }
  } catch {
    // poškozený záznam
  }
  return null;
}

/** @param {{register: number, uuid: string}|null} sale */
export function writeRememberedSale(dataSourceId, sale) {
  writeItem(
    posStorageKey(SALE_KEY, dataSourceId),
    sale === null ? null : JSON.stringify({ register: sale.register, uuid: sale.uuid }),
  );
}
