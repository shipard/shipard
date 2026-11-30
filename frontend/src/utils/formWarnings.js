// Čisté funkce pro neblokující varování formuláře (#180) — `warnings[]`
// z úspěšné odpovědi uložení a přechodu stavu, položky `{field, code, message}`
// (docs/edit-forms.md §8 → Warningy). Funkce vstupní seznamy ani záznam
// nikdy nemění v místě.

/** Klíč duplicity: pole + kód + text. JSON kvůli oddělovači — text smí nést cokoli. */
function warningKey(warning) {
  return JSON.stringify([warning.field ?? null, warning.code ?? null, warning.message]);
}

/**
 * Sloučí seznamy varování v pořadí, v jakém přišly (D2). Totéž varování
 * z uložení dat i z přechodu stavu zůstane jednou — první výskyt vyhrává.
 * Cokoli jiného než pole se přeskočí, stejně jako položka bez textu.
 */
export function mergeWarnings(...lists) {
  const seen = new Set();
  const merged = [];
  for (const list of lists) {
    if (!Array.isArray(list)) continue;
    for (const warning of list) {
      if (warning == null || typeof warning !== 'object') continue;
      if (typeof warning.message !== 'string' || warning.message === '') continue;
      const key = warningKey(warning);
      if (seen.has(key)) continue;
      seen.add(key);
      merged.push(warning);
    }
  }
  return merged;
}

/**
 * Zavře se formulář po přechodu stavu? Jen když to přechod chce (`closeForm`)
 * a odpověď nenesla žádné varování (D1) — s varováním zůstane otevřený, aby
 * ho uživatel viděl.
 */
export function closesAfterTransition(closeForm, warnings) {
  return Boolean(closeForm) && !(Array.isArray(warnings) && warnings.length > 0);
}

/**
 * Záznam pro `onSaved` se sloučenými varováními. Prázdná varování = klíč
 * chybí, stejně jako v odpovědi serveru.
 */
export function withWarnings(record, warnings) {
  const { warnings: _replaced, ...rest } = record ?? {};
  return Array.isArray(warnings) && warnings.length > 0
    ? { ...rest, warnings }
    : rest;
}
