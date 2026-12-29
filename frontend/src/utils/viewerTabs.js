// Záložky vieweru (meta.bottomTabs) — čisté funkce nad definicemi a počty,
// docs/frontend.md § Záložky vieweru. Kontrakt drží na serveru
// `Core\Viewer\ViewerTabs` (#225 D10):
//
//  - `placement`: `bottom` (lišta pod seznamem) | `top` (nad seznamem),
//  - `open`: `default` | `firstNonEmpty` — u druhého frontend první dotaz
//    na řádky pošle bez záložky a aktivní mu řekne odpověď,
//  - počty jdou s první stránkou řádků jako seznam `{id, count}`,
//  - záložka s `hideEmpty` se bez záznamů neukazuje.
//
// Id záložky je pro frontend neprůhledné (string i int) — porovnává se
// jako text, protože z adresy a z odkazu přichází vždy jako string.

export const TABS_BOTTOM = 'bottom';
export const TABS_TOP = 'top';
export const OPEN_FIRST_NON_EMPTY = 'firstNonEmpty';

/** Kde lišta záložek leží; neznámá hodnota = pod seznamem. */
export function tabsPlacement(bottomTabs) {
  return bottomTabs?.placement === TABS_TOP ? TABS_TOP : TABS_BOTTOM;
}

/** Záložka podle id (porovnání jako text), nebo `null`. */
export function findTab(tabs, id) {
  if (id === null || id === undefined) return null;
  return (tabs ?? []).find(tab => String(tab.id) === String(id)) ?? null;
}

/**
 * Záložka, se kterou se viewer otevře: záložka z odkazu (`open_viewer`
 * s `target.tab`), pokud ji viewer má; jinak u vieweru, který otevírá na
 * první neprázdné, `null` — vybere ji server s prvními řádky; jinak
 * `default` z meta (musí být v seznamu) a nakonec první záložka.
 * Viewer bez záložek → `null`.
 *
 * @param {{tabs?: Array<{id: string|number}>, default?: string|number|null, open?: string}|null|undefined} bottomTabs
 * @param {string|number|null} [pendingTab]
 * @returns {string|number|null}
 */
export function initialTab(bottomTabs, pendingTab = null) {
  const tabs = bottomTabs?.tabs ?? [];
  if (tabs.length === 0) return null;
  const pending = findTab(tabs, pendingTab);
  if (pending) return pending.id;
  if (bottomTabs?.open === OPEN_FIRST_NON_EMPTY) return null;
  const preset = findTab(tabs, bottomTabs?.default ?? null);
  return preset ? preset.id : tabs[0].id;
}

/**
 * Aktivní záložka po odpovědi řádků: `active` z odpovědi (server vybral
 * první neprázdnou), pokud ji viewer má; jinak dosavadní.
 */
export function activeTabAfter(tabs, current, responseTabs) {
  const picked = findTab(tabs, responseTabs?.active ?? null);
  return picked ? picked.id : current;
}

/**
 * Počty z odpovědi jako mapa text id → počet. `null` = odpověď počty
 * nenese (viewer je nedává).
 *
 * @param {Array<{id: string|number, count: number}>|null|undefined} list
 * @returns {Map<string, number>|null}
 */
export function countsById(list) {
  if (!Array.isArray(list)) return null;
  const counts = new Map();
  for (const item of list) {
    if (item === null || typeof item !== 'object') continue;
    const count = Number(item.count);
    if (Number.isFinite(count)) counts.set(String(item.id), Math.max(0, Math.trunc(count)));
  }
  return counts;
}

/** Počet záložky, nebo `null`, když ho odpověď neřekla. */
export function tabCount(counts, id) {
  const count = counts?.get(String(id));
  return count === undefined ? null : count;
}

/**
 * Záložky k vykreslení: záložka s `hideEmpty` je vidět, jen když má
 * záznamy — nebo je právě aktivní (po vyřízení posledního záznamu
 * nezmizí uživateli pod rukama). Bez známého počtu se neukazuje.
 *
 * @param {Array<{id: string|number, hideEmpty?: boolean}>} tabs
 * @param {Map<string, number>|null} counts
 * @param {string|number|null} activeId
 */
export function shownTabs(tabs, counts, activeId) {
  return (tabs ?? []).filter((tab) => {
    if (tab.hideEmpty !== true) return true;
    if (activeId !== null && activeId !== undefined && String(tab.id) === String(activeId)) return true;
    return (tabCount(counts, tab.id) ?? 0) > 0;
  });
}
