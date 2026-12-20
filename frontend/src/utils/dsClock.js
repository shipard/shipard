// Dnešek a teď v časové zóně zdroje dat (#179 D7).
//
// V databázi je místní čas zóny zdroje dat a server posílá hodnoty bez
// posunu — obrazovka je ukazuje, jak přišly. Výchozí hodnotu „dnes“ a „teď“
// ale počítá prohlížeč, a ten může stát v jiné zóně než zdroj dat: uživatel
// v Londýně by v 0:30 pražského času předvyplnil včerejšek. Zónu zdroje dat
// nese `/_app/info` (`appInfoStore.timeZone`).
//
// Tohle je **výpočet, ne zobrazení** — datum na obrazovce dál formátuje jen
// `utils/formatDate.js`. `Intl.DateTimeFormat` tu slouží jen k rozkladu
// okamžiku na části v zóně (proto výjimka v dateFormatUsage.test.mjs).
//
// Čisté funkce: zóna i okamžik jsou parametry. Bez zóny (boot před
// `/_app/info`, starší server) a s neznámou zónou platí zóna prohlížeče.

/** @type {Map<string, Intl.DateTimeFormat>} */
const formatters = new Map();

/** Formátovač částí okamžiku v zóně; `null` zóna = zóna prohlížeče. */
function formatterFor(zone) {
  const key = zone ?? '';
  let formatter = formatters.get(key);
  if (!formatter) {
    const options = {
      calendar: 'gregory',
      numberingSystem: 'latn',
      hourCycle: 'h23',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    };
    try {
      formatter = new Intl.DateTimeFormat('en-US', zone ? { ...options, timeZone: zone } : options);
    } catch {
      // Zónu prohlížeč nezná — zóna prohlížeče je lepší než pád dialogu.
      formatter = new Intl.DateTimeFormat('en-US', options);
    }
    formatters.set(key, formatter);
  }
  return formatter;
}

/** Části okamžiku v zóně jako řetězce s nulami. */
function partsIn(zone, now) {
  const parts = {};
  for (const part of formatterFor(zone).formatToParts(now)) {
    parts[part.type] = part.value;
  }
  return parts;
}

/**
 * Dnešní datum v zóně zdroje dat — hodnota `<input type="date">`.
 * @param {string|null|undefined} zone jméno IANA (`Europe/Prague`); bez něj zóna prohlížeče
 * @param {Date} [now]
 * @returns {string} `YYYY-MM-DD`
 */
export function todayIn(zone, now = new Date()) {
  const p = partsIn(zone || null, now);
  return `${p.year}-${p.month}-${p.day}`;
}

/**
 * Teď v zóně zdroje dat na minuty — hodnota `<input type="datetime-local">`.
 * @param {string|null|undefined} zone jméno IANA; bez něj zóna prohlížeče
 * @param {Date} [now]
 * @returns {string} `YYYY-MM-DDTHH:MM`
 */
export function nowLocalIn(zone, now = new Date()) {
  const p = partsIn(zone || null, now);
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}

/**
 * Čas na vteřiny v zóně zdroje dat — pro hodiny, které tikají.
 * @param {string|null|undefined} zone jméno IANA; bez něj zóna prohlížeče
 * @param {Date} [now]
 * @returns {string} `HH:MM:SS`
 */
export function nowSecondsIn(zone, now = new Date()) {
  const p = partsIn(zone || null, now);
  return `${p.hour}:${p.minute}:${p.second}`;
}

/**
 * O kolik se hodiny prohlížeče liší od hodin serveru, v milisekundách —
 * kladné číslo = prohlížeč jde napřed. Okamžik serveru se přiřazuje středu
 * mezi odesláním dotazu a přijetím odpovědi (cesta tam a zpět se bere jako
 * stejně dlouhá), takže nejistota je nejvýš polovina doby dotazu.
 *
 * @param {number} serverMs okamžik serveru (ms od epochy) z odpovědi
 * @param {number} sentMs hodiny prohlížeče při odeslání dotazu
 * @param {number} receivedMs hodiny prohlížeče při přijetí odpovědi
 * @returns {{driftMs: number, uncertaintyMs: number}|null} `null` = nejde určit
 */
export function clockDrift(serverMs, sentMs, receivedMs) {
  if (![serverMs, sentMs, receivedMs].every(Number.isFinite) || receivedMs < sentMs) {
    return null;
  }
  const roundTrip = receivedMs - sentMs;
  return {
    driftMs: Math.round(sentMs + roundTrip / 2 - serverMs),
    uncertaintyMs: Math.ceil(roundTrip / 2),
  };
}

/**
 * Rozdíl hodin slovy: `ahead` / `behind` s celými vteřinami, nebo `inSync`,
 * když je rozdíl pod prahem (výchozí 1 s) nebo se ztrácí v nejistotě měření.
 *
 * @param {{driftMs: number, uncertaintyMs: number}|null} drift
 * @param {number} [thresholdMs]
 * @returns {{kind: 'unknown'|'inSync'|'ahead'|'behind', seconds: number}}
 */
export function describeDrift(drift, thresholdMs = 1000) {
  if (!drift) return { kind: 'unknown', seconds: 0 };
  const size = Math.abs(drift.driftMs);
  if (size < Math.max(thresholdMs, drift.uncertaintyMs)) return { kind: 'inSync', seconds: 0 };
  return { kind: drift.driftMs > 0 ? 'ahead' : 'behind', seconds: Math.round(size / 1000) };
}
