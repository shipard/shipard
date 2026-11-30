// Co smí frontend s přílohou udělat podle jejího typu — čisté funkce.

/** Typ bez parametrů (`application/pdf; charset=…` → `application/pdf`). */
function baseType(type) {
  return String(type ?? '').split(';')[0].trim().toLowerCase();
}

/**
 * Smí se soubor tohoto typu otevřít v nové záložce z object URL?
 *
 * Stránka z `blob:` adresy běží v originu aplikace, takže typ, který umí
 * nést skript (HTML, SVG jako samostatný dokument), by se dostal k session
 * přihlášeného uživatele. Otevírá se proto jen PDF a rastrové obrázky —
 * všechno ostatní se stahuje.
 *
 * @param {?string} type MIME typ přílohy nebo staženého blobu
 * @returns {boolean}
 */
export function opensInTab(type) {
  const mime = baseType(type);
  if (mime === 'application/pdf') return true;
  return mime.startsWith('image/') && mime !== 'image/svg+xml';
}
