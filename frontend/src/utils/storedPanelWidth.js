// Uložená šířka nastavitelného panelu (#212 D180, U3, U7) — `localStorage`
// pro dané zařízení a zdroj dat (vzor viewerLayout.js: šířky různých zdrojů
// dat na stejném originu se nesmí míchat). Hodnota je šířka v rem jako
// číslo na dvě desetinná místa.
//
// Výchozí šířka = ŽÁDNÝ klíč: budoucí změna výchozí šířky tak platí pro
// každého, kdo šířku neměnil. Ukládá se jen to, co uživatel sám nastavil —
// ořez podle šířky okna se sem nikdy nezapisuje.
//
// Nedostupné úložiště (soukromý režim, zákaz v prohlížeči) nesmí shodit
// rozhraní: čtení vrací „nic uloženo“ a zápis se tiše zahodí, šířka pak
// platí jen pro aktuální sezení (vzor storedFlag.js).
//
// ID zdroje dat jde parametrem — `api/config.js` čte adresu stránky
// a v unit testu načíst nejde. Každý panel má vlastní klíč a meze.
import { roundRem } from './panelWidth.js';

/**
 * Klíč úložiště: na dev serveru s příponou zdroje dat.
 *
 * @param {string} baseKey            např. 'shpd_viewer_list_width'
 * @param {string|null} dataSourceId  `DATA_SOURCE_ID`, v produkci `null`
 * @returns {string}
 */
export function panelWidthKey(baseKey, dataSourceId) {
  return dataSourceId ? `${baseKey}:${dataSourceId}` : baseKey;
}

/**
 * Platná šířka k uložení nebo z úložiště: nečíslo a hodnota ≤ 0 → `null`
 * (jako žádný klíč), pod minimem → minimum, jinak na dvě desetinná místa.
 * Strop se tu neřeší — ten závisí na okně a ořezává se až při kreslení.
 *
 * @param {unknown} value   číslo nebo text z úložiště
 * @param {number} min      nejmenší šířka v rem
 * @returns {number|null}
 */
export function normalizePanelWidth(value, min) {
  if (value === null || value === undefined || value === '') {
    return null;
  }
  const width = Number(value);
  if (!Number.isFinite(width) || width <= 0) {
    return null;
  }
  return roundRem(Math.max(width, min));
}

/**
 * Uložená šířka panelu v rem, nebo `null` (nic uloženo = výchozí šířka).
 *
 * @param {string} key
 * @param {number} min
 * @returns {number|null}
 */
export function readStoredPanelWidth(key, min) {
  try {
    return normalizePanelWidth(localStorage.getItem(key), min);
  } catch {
    return null;
  }
}

/**
 * Uloží šířku panelu; `null` (a neplatná hodnota) klíč smaže = výchozí
 * šířka. Vrací, co teď platí — i když úložiště není dostupné.
 *
 * @param {string} key
 * @param {number|null} width   šířka v rem
 * @param {number} min
 * @returns {number|null}
 */
export function writeStoredPanelWidth(key, width, min) {
  const value = normalizePanelWidth(width, min);
  try {
    if (value === null) {
      localStorage.removeItem(key);
    } else {
      localStorage.setItem(key, String(value));
    }
  } catch {
    // noop — šířka platí jen pro aktuální sezení
  }
  return value;
}
