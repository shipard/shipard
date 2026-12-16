// Výchozí období reportu a výchozí instance tvrzení — čisté funkce nad
// katalogem reportů a dnešním datem. Dnešek je datum **v zóně zdroje dat**
// (`todayIn(appInfoStore.timeZone)`, #179 D7), ne `new Date()` prohlížeče,
// který může stát v jiné zóně.

import { fitPeriodToGranularities } from './reportParams.js';
import { todayIn } from './dsClock.js';

/**
 * Výchozí období = poslední celý měsíc existujícího fiskálního roku.
 * Fiskální roky v1 jsou zarovnané na kalendář (name = kalendářní rok) —
 * bez mapy fiskální↔kalendářní měsíc bereme pořadí měsíce v roce jako
 * kalendářní měsíc; u ne-kalendářního roku degraduje na poslední měsíc.
 *
 * Report bez měsíční granularity dostane nejmenší deklarované období,
 * do kterého ten měsíc patří (čtvrtletí → pololetí → rok).
 *
 * Dnešek je datum v zóně zdroje dat (`todayIn(appInfoStore.timeZone)`,
 * #179 D7) — ne `new Date()` prohlížeče, který může stát v jiné zóně.
 *
 * @param {Array<{name: string, months: number}>} fiscalYears (řazené dle name)
 * @param {string} [today] dnešek `YYYY-MM-DD`; výchozí zóna prohlížeče
 * @param {string[]|null} [granularities] granularity deklarace reportu
 * @returns {{fiscalYear: string, monthFrom: number, monthTo: number}|null} null bez fiskálních roků
 */
export function defaultPeriod(fiscalYears, today = todayIn(null), granularities = null) {
  if (!Array.isArray(fiscalYears) || fiscalYears.length === 0) return null;
  const currentYear = Number(today.slice(0, 4));
  const currentMonth = Number(today.slice(5, 7));
  const candidates = fiscalYears.filter((y) => Number(y.name) <= currentYear);
  const year = (candidates.length > 0 ? candidates : fiscalYears).at(-1);
  const month = Number(year.name) === currentYear
    ? Math.min(Math.max(currentMonth - 1, 1), year.months) // minulý měsíc; v lednu leden
    : year.months;
  return fitPeriodToGranularities(
    { fiscalYear: String(year.name), monthFrom: month, monthTo: month },
    year.months,
    granularities,
  );
}

/**
 * Výchozí instance tvrzení = poslední uzavřená (dateEnd < dnes) instance
 * typu reportu první registrace, která nějakou má; bez uzavřené poslední
 * existující. Null, když žádná registrace instanci daného typu nemá.
 *
 * @param {Array<{id: number, name: string,
 *   periods: Array<{id: number, type: string, name: string, dateBegin: string, dateEnd: string}>}>} registrations
 * @param {string} reportType 'return' | 'cs' | 'rs'
 * @param {string} [today] dnešek `YYYY-MM-DD` v zóně zdroje dat (#179 D7); výchozí zóna prohlížeče
 * @returns {{period: number}|null}
 */
export function defaultVatPeriod(registrations, reportType, today = todayIn(null)) {
  if (!Array.isArray(registrations) || registrations.length === 0) return null;
  for (const registration of registrations) {
    const periods = (registration.periods ?? [])
      .filter((p) => p.type === reportType)
      .sort((a, b) => a.dateBegin.localeCompare(b.dateBegin));
    if (periods.length === 0) continue;
    const closed = periods.filter((p) => p.dateEnd < today);
    const period = (closed.length > 0 ? closed : periods).at(-1);
    return { period: period.id };
  }
  return null;
}
