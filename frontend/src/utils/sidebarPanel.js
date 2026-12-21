// Sidebar jako nastavitelný panel (#218 D216–D221, U1, U5, U6) — čisté
// funkce pro `stores/sidebarPanel.svelte.js`, `components/shells/
// SidebarShell.svelte` a proužek `components/chrome/SidebarStrip.svelte`.
// Pravidla: docs/design-system.md §8 Sidebar a Nastavitelné panely.
//
// Všechny šířky jsou v rem jako čísla (vzor utils/panelWidth.js). ID zdroje
// dat jde parametrem — `api/config.js` čte adresu stránky a v unit testu
// načíst nejde.
import { clampPanelWidth, pxToRem, remValue } from './panelWidth.js';
import { panelWidthKey, readStoredPanelWidth, writeStoredPanelWidth } from './storedPanelWidth.js';
import { readStoredFlag, writeStoredFlag } from './storedFlag.js';

/** Klíče úložiště; na dev serveru s příponou zdroje dat (`panelWidthKey`). */
export const SIDEBAR_WIDTH_KEY = 'shpd_sidebar_width';
export const SIDEBAR_HIDDEN_KEY = 'shpd_sidebar_hidden';

/**
 * O kolik rem se ukazatel musí od stisku na proužku posunout doprava, aby
 * šlo o tažení, ne o klik (U5).
 */
export const STRIP_DRAG_THRESHOLD = 0.25;

/**
 * Meze sidebaru jako čísla v rem z konstant layout storu (řetězce
 * `'16.25rem'` — v té podobě je hlídá check-css-units.py). `collapseBelow`
 * je práh skrytí tažením: polovina minima.
 *
 * @param {{defaultWidth: string, min: string, max: string}} limits
 * @returns {{defaultWidth: number, min: number, max: number, collapseBelow: number}}
 */
export function sidebarLimits({ defaultWidth, min, max }) {
  const minWidth = remValue(min);
  return Object.freeze({
    defaultWidth: remValue(defaultWidth),
    min: minWidth,
    max: remValue(max),
    collapseBelow: minWidth / 2,
  });
}

/**
 * Kreslená šířka sidebaru a strop táhla (U5).
 *
 *  - strop = `min(největší šířka, okno / 2)`, nikdy pod minimem;
 *  - šířka = uložená (bez uložené výchozí) sevřená mezi minimum a strop.
 *
 * Ořez podle okna není volba uživatele: uložená širší šířka se jen kreslí
 * užší a po rozšíření okna se vrátí — volající ji nepřepisuje. Nezměřené
 * okno (nečíslo, ≤ 0) → šířka bez ořezu oknem.
 *
 * @param {number|null} stored      uložená šířka v rem
 * @param {number} windowWidth      šířka okna (shellu) v rem
 * @param {{defaultWidth: number, min: number, max: number}} limits
 * @returns {{width: number, max: number}}
 */
export function sidebarLayout(stored, windowWidth, limits) {
  const { defaultWidth, min, max } = limits;
  const wanted = Number.isFinite(stored) && stored > 0 ? stored : defaultWidth;
  const measured = Number.isFinite(windowWidth) && windowWidth > 0;
  const ceiling = measured ? Math.max(min, Math.min(max, windowWidth / 2)) : max;
  return { width: clampPanelWidth(wanted, min, ceiling), max: ceiling };
}

/**
 * Stav při tažení z proužku skrytého sidebaru (U5). Dokud se ukazatel od
 * stisku neposunul doprava o víc než `STRIP_DRAG_THRESHOLD`, sidebar se
 * neukáže (stisk bez pohybu je klik); pak se ukáže v šířce podle polohy
 * ukazatele, nejméně na minimu a nejvýš na stropu. Návrat ukazatele pod
 * práh ho v témže tažení zase schová.
 *
 * @param {number} deltaPx          posun ukazatele od stisku v px
 * @param {number} pointerPx        poloha ukazatele od levé hrany proužku v px
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @param {{min: number, max: number}} bounds
 * @returns {{shown: boolean, width: number}}
 */
export function stripDragState(deltaPx, pointerPx, rootFontSizePx, { min, max }) {
  const delta = pxToRem(deltaPx, rootFontSizePx);
  const pointer = pxToRem(pointerPx, rootFontSizePx);
  if (!Number.isFinite(delta) || !Number.isFinite(pointer) || delta <= STRIP_DRAG_THRESHOLD) {
    return { shown: false, width: clampPanelWidth(min, min, max) };
  }
  return { shown: true, width: clampPanelWidth(pointer, min, max) };
}

/**
 * Uložený stav sidebaru pro zařízení a zdroj dat (D221, U6): skrytí
 * a šířka nastavená uživatelem (`null` = výchozí). Skrytí šířku nemění —
 * po znovuzobrazení má sidebar poslední nastavenou šířku.
 *
 * @param {string|null} dataSourceId  `DATA_SOURCE_ID`, v produkci `null`
 * @param {{min: number}} limits
 * @returns {{hidden: boolean, width: number|null}}
 */
export function readSidebarPanel(dataSourceId, limits) {
  return {
    hidden: readStoredFlag(panelWidthKey(SIDEBAR_HIDDEN_KEY, dataSourceId)),
    width: readStoredPanelWidth(panelWidthKey(SIDEBAR_WIDTH_KEY, dataSourceId), limits.min),
  };
}

/**
 * Uloží skrytí sidebaru (`'1'` / žádný klíč). Vrací, co teď platí.
 *
 * @param {string|null} dataSourceId
 * @param {boolean} hidden
 * @returns {boolean}
 */
export function writeSidebarHidden(dataSourceId, hidden) {
  const value = hidden === true;
  writeStoredFlag(panelWidthKey(SIDEBAR_HIDDEN_KEY, dataSourceId), value);
  return value;
}

/**
 * Uloží šířku sidebaru nastavenou uživatelem; `null` klíč smaže = výchozí
 * šířka. Šířka nad největší se uloží jako největší (strop podle okna se
 * neukládá nikdy — ten se počítá až při kreslení). Vrací, co teď platí.
 *
 * @param {string|null} dataSourceId
 * @param {number|null} width   šířka v rem
 * @param {{min: number, max: number}} limits
 * @returns {number|null}
 */
export function writeSidebarWidth(dataSourceId, width, limits) {
  const capped = Number.isFinite(width) ? Math.min(width, limits.max) : width;
  return writeStoredPanelWidth(panelWidthKey(SIDEBAR_WIDTH_KEY, dataSourceId), capped, limits.min);
}
