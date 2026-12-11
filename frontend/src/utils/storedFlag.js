// Příznak uživatelské volby v `localStorage` — zapnutý = hodnota '1',
// vypnutý = klíč chybí. Nedostupné úložiště (soukromý režim, zákaz
// v prohlížeči) nesmí shodit rozhraní: čtení vrací vypnuto a zápis se
// tiše zahodí, volba pak platí jen pro aktuální sezení.
//
// Každá volba má vlastní klíč — skrytý náhled přílohy v detailu a ve
// formuláři jsou dvě nezávislé volby (#202 D167, U14).

export function readStoredFlag(key) {
  try {
    return localStorage.getItem(key) === '1';
  } catch {
    return false;
  }
}

export function writeStoredFlag(key, on) {
  try {
    if (on) {
      localStorage.setItem(key, '1');
    } else {
      localStorage.removeItem(key);
    }
  } catch {
    // noop — volba platí jen pro aktuální sezení
  }
}
