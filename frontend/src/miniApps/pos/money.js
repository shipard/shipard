// Částky a množství kasy v celých číslech (#222 D7): ceny v haléřích,
// množství v tisícinách. Sčítání a násobení ve floatech by na obrazovce
// dalo jiný haléř než server — místní celek je sice jen předběžný (po
// uložení platí server), ale lišit se od něj nemá.
//
// Meze jsou tytéž jako na serveru (`Sale\SaleRows`): množství kladné
// s nejvýš třemi desetinnými místy, cena kladná s nejvýš dvěma.

/** Největší množství řádku v tisícinách (99 999,999). */
export const MAX_QUANTITY_MILLI = 99_999_999;

/** Největší cena za jednotku v haléřích (9 999 999,99). */
export const MAX_PRICE_MINOR = 999_999_999;

/** Jedna celá jednotka množství v tisícinách. */
export const ONE_MILLI = 1000;

/**
 * Částka ze serveru (číslo na dvě desetinná místa) → haléře.
 *
 * @param {number|string|null|undefined} value
 * @returns {number|null} `null` = hodnota chybí nebo není číslo
 */
export function toMinor(value) {
  if (value === null || value === undefined || value === '') return null;
  const number = Number(value);
  return Number.isFinite(number) ? Math.round(number * 100) : null;
}

/** Haléře → číslo pro server a pro formátování. */
export function fromMinor(minor) {
  return minor / 100;
}

/**
 * Množství ze serveru (číslo na tři desetinná místa) → tisíciny.
 *
 * @param {number|string|null|undefined} value
 * @returns {number|null}
 */
export function toMilli(value) {
  if (value === null || value === undefined || value === '') return null;
  const number = Number(value);
  return Number.isFinite(number) ? Math.round(number * 1000) : null;
}

/** Tisíciny → číslo pro server a pro formátování. */
export function fromMilli(milli) {
  return milli / 1000;
}

/**
 * Částka řádku v haléřích: množství × cena, zaokrouhleno na haléře od nuly
 * (jako `round()` na serveru). Součin tisícin a haléřů se u velkých čísel
 * nevejde do přesného rozsahu Number, proto BigInt.
 *
 * @param {number} quantityMilli  množství v tisícinách (kladné)
 * @param {number} priceMinor     cena za jednotku v haléřích (kladná)
 * @returns {number}
 */
export function amountMinor(quantityMilli, priceMinor) {
  const product = BigInt(quantityMilli) * BigInt(priceMinor);
  return Number((product + 500n) / 1000n);
}

/**
 * Číslo, jak ho zadá obsluha (klávesnice na obrazovce i hardwarová,
 * desetinná čárka i tečka) → celé číslo v jednotkách `10^-decimals`.
 *
 * @param {string} text
 * @param {number} decimals  nejvíc desetinných míst
 * @returns {number|null} `null` = není číslo nebo má víc desetinných míst
 */
export function parseScaled(text, decimals) {
  const match = /^([0-9]{0,12})(?:[.,]([0-9]*))?$/.exec(String(text ?? '').trim());
  if (!match) return null;
  const whole = match[1];
  const fraction = match[2] ?? '';
  if ((whole === '' && fraction === '') || fraction.length > decimals) return null;
  const scaled = Number(`${whole === '' ? '0' : whole}${fraction.padEnd(decimals, '0')}`);
  return Number.isSafeInteger(scaled) ? scaled : null;
}

/**
 * Množství od obsluhy → tisíciny; mimo meze `null`.
 *
 * @param {string} text
 * @returns {number|null}
 */
export function parseQuantity(text) {
  const milli = parseScaled(text, 3);
  return milli !== null && milli > 0 && milli <= MAX_QUANTITY_MILLI ? milli : null;
}

/**
 * Cena od obsluhy → haléře; mimo meze `null`.
 *
 * @param {string} text
 * @returns {number|null}
 */
export function parsePrice(text) {
  const minor = parseScaled(text, 2);
  return minor !== null && minor > 0 && minor <= MAX_PRICE_MINOR ? minor : null;
}

/**
 * Celé číslo v jednotkách `10^-decimals` jako text k úpravě v poli —
 * s desetinnou tečkou a bez zbytečných nul („1.5“, „2“). Hodnotu pro
 * obrazovku formátuje `utils/formatNumber.js`, ne tahle funkce.
 *
 * @param {number} scaled
 * @param {number} decimals
 * @returns {string}
 */
export function scaledToInput(scaled, decimals) {
  const digits = String(Math.abs(scaled)).padStart(decimals + 1, '0');
  const whole = digits.slice(0, digits.length - decimals);
  const fraction = digits.slice(digits.length - decimals).replace(/0+$/, '');
  return fraction === '' ? whole : `${whole}.${fraction}`;
}
