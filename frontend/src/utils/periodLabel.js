/**
 * Label zvoleného období dle vzoru starého Shipardu:
 * „2026 / 8", „2026 / 2Q", „2026 / 1|2", „2026" (celý rok);
 * nezarovnaný interval (deep-link) degraduje na „2026 / 2–4".
 *
 * Sdílí ho výběr období reportů a filtr období viewerů (#213 U2).
 *
 * @param {{fiscalYear: string, monthFrom: number, monthTo: number}|null} value
 * @param {Array<{name: string, months: number}>} fiscalYears
 * @returns {string}
 */
export function formatPeriodLabel(value, fiscalYears = []) {
  if (!value) return '';
  const { fiscalYear, monthFrom: a, monthTo: b } = value;
  const months = fiscalYears.find((y) => String(y.name) === String(fiscalYear))?.months ?? 12;
  if (a === 1 && b === months) return String(fiscalYear);
  if (a === b) return `${fiscalYear} / ${a}`;
  if (b - a === 2 && a % 3 === 1) return `${fiscalYear} / ${(a + 2) / 3}Q`;
  if (b - a === 5 && (a === 1 || a === 7)) return `${fiscalYear} / ${a === 1 ? 1 : 2}|2`;
  return `${fiscalYear} / ${a}–${b}`;
}
