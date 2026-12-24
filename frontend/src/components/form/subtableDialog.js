/**
 * Co se stane s dialogem řádku sub-tabulky po uložení — čistá funkce.
 *
 * `onSaved` se volá po každém uložení včetně přechodu stavu, který formulář
 * nezavírá (Opravit). Dialog proto nejde zavřít bezpodmínečně:
 *
 *   - `close`       zavřít — formulář bez stavů má jedinou akci Uložit
 *                   a nový řádek se zavírá vždy (tlačítko Přidat);
 *   - `stayOnSaved` zůstat na právě uloženém řádku — nový řádek s varováním
 *                   (#118 D19: hodnotu jde rovnou opravit a banner nezmizí
 *                   neviděn) a nový řádek, jehož formulář má vlastní
 *                   sub-tabulku (#222: pod skupinou se hned zakládají
 *                   tlačítka, ta ale potřebují id uložené skupiny);
 *   - `keep`        nechat být — existující řádek se stavy (zavření řeší
 *                   přechod s `close_form`) nebo existující řádek s varováním.
 *
 * Bez DOM a bez Svelte — `FormSubTable.svelte` jen provede, co funkce vrátí.
 *
 * @param {{id?: unknown, warnings?: unknown}|null|undefined} record uložený záznam
 * @param {{hasDocStates?: boolean, wasNew?: boolean, hasSubtables?: boolean}|null|undefined} info
 * @returns {'close'|'stayOnSaved'|'keep'}
 */
export function afterRowSaved(record, info) {
  const hasWarnings = Array.isArray(record?.warnings) && record.warnings.length > 0;
  const wasNew = info?.wasNew === true;
  const saved = record?.id != null;

  if (wasNew && saved && (hasWarnings || info?.hasSubtables === true)) {
    return 'stayOnSaved';
  }
  if ((!info?.hasDocStates || wasNew) && !hasWarnings) {
    return 'close';
  }
  return 'keep';
}
