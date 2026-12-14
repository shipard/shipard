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
