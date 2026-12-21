// Nastavitelná šířka panelu (#212 D183–D186, U1, U6, U7) — čisté funkce
// bez run pro táhlo `components/ui/PanelResizer.svelte` a jeho hostitele
// (dnes seznam vieweru, později sidebar). Pravidla:
// docs/design-system.md §8 Nastavitelné panely.
//
// Všechno se počítá v rem jako číslo: uložená šířka je v rem, takže při
// větším písmu prohlížeče roste panel i jeho meze. Na px a zpět se
// přepočítává vždy z aktuální velikosti písma kořene, nikdy z konstanty 16.
//
// Nic tu neukládá — ořez podle šířky kontejneru není volba uživatele.
import { remToPx } from './viewerSplit.js';

/** Krok šipky na táhle a krok se Shiftem, v rem (U6). */
export const PANEL_KEY_STEP = 1;
export const PANEL_KEY_STEP_LARGE = 5;

/**
 * Číslo z délky v rem (`'25rem'` → 25). Jiná jednotka nebo nečíslo → NaN.
 *
 * @param {string} value
 * @returns {number}
 */
export function remValue(value) {
  return remToPx(value, 1);
}

/**
 * Délka v px jako rem podle písma kořene. Neplatný vstup → NaN.
 *
 * @param {number} px
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @returns {number}
 */
export function pxToRem(px, rootFontSizePx) {
  if (!Number.isFinite(px) || !Number.isFinite(rootFontSizePx) || rootFontSizePx <= 0) {
    return NaN;
  }
  return px / rootFontSizePx;
}

/** Šířka v rem na dvě desetinná místa — tak se ukládá (U3). */
export function roundRem(width) {
  return Math.round(width * 100) / 100;
}

/**
 * Meze panelu jako čísla v rem z konstant layout storu (řetězce `'25rem'`
 * — v té podobě je hlídá check-css-units.py).
 *
 * @param {{defaultWidth: string, min: string, restMin: string}} limits
 *   `restMin` = kolik nejméně musí zbýt sousedovi (detail vedle seznamu)
 * @returns {{defaultWidth: number, min: number, restMin: number}}
 */
export function panelLimits({ defaultWidth, min, restMin }) {
  return Object.freeze({
    defaultWidth: remValue(defaultWidth),
    min: remValue(min),
    restMin: remValue(restMin),
  });
}

/**
 * Kreslená šířka panelu a úzký kontejner (U1).
 *
 *  - strop = `min(kontejner − restMin, kontejner / 2)`;
 *  - podlaha při ořezu = `min(uložená, výchozí)` — zúžením okna se široký
 *    panel zmenšuje nejvýš na výchozí šířku; kdo si nastavil užší, má
 *    podlahu svou šířku;
 *  - šířka = `max(podlaha, min(uložená, strop))`;
 *  - úzký kontejner (soused se vedle nevejde) = užší než podlaha + restMin;
 *    kontejner přesně na hraně úzký není.
 *
 * `max` je největší šířka, kterou jde v tomhle kontejneru nastavit (mez
 * táhla, klávesa End) — strop, ale nikdy pod kreslenou šířkou.
 *
 * Bez uložené šířky (`null`, nečíslo, ≤ 0) platí výchozí; uložená pod
 * minimem se zvedne na minimum. Nezměřený kontejner (nečíslo, ≤ 0) →
 * uložená nebo výchozí šířka bez ořezu a `narrow: false` (rozvržení jako
 * před měřením).
 *
 * @param {number|null} stored      uložená šířka v rem
 * @param {number} container        šířka kontejneru (těla vieweru) v rem
 * @param {{defaultWidth: number, min: number, restMin: number}} limits
 * @returns {{width: number, narrow: boolean, max: number}}
 */
export function panelLayout(stored, container, limits) {
  const { defaultWidth, min, restMin } = limits;
  const wanted = Number.isFinite(stored) && stored > 0 ? Math.max(stored, min) : defaultWidth;
  if (!Number.isFinite(container) || container <= 0) {
    return { width: wanted, narrow: false, max: wanted };
  }
  const floor = Math.min(wanted, defaultWidth);
  const ceiling = Math.min(container - restMin, container / 2);
  const width = Math.max(floor, Math.min(wanted, ceiling));
  return {
    width,
    narrow: container < floor + restMin,
    max: Math.max(width, ceiling),
  };
}

/** Šířka sevřená do mezí táhla. */
export function clampPanelWidth(width, min, max) {
  return Math.min(Math.max(width, min), Math.max(min, max));
}

/**
 * Šířka při tažení: šířka na začátku tažení + posun ukazatele, v mezích.
 * Neplatné písmo kořene nebo posun → šířka ze začátku tažení.
 *
 * @param {number} startWidth       šířka na začátku tažení v rem
 * @param {number} deltaPx          posun ukazatele od začátku tažení v px
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @param {{min: number, max: number}} bounds
 * @returns {number}
 */
export function dragPanelWidth(startWidth, deltaPx, rootFontSizePx, { min, max }) {
  const delta = pxToRem(deltaPx, rootFontSizePx);
  if (!Number.isFinite(delta)) {
    return startWidth;
  }
  return clampPanelWidth(startWidth + delta, min, max);
}

/**
 * Je ukazatel při tažení pod prahem skrytí (#218 U5)? Poloha ukazatele =
 * šířka na začátku tažení + posun, bez sevření do mezí — panel na minimu
 * se dál nezužuje, ale ukazatel pokračuje. Poloha přesně na prahu skrytá
 * není. Bez prahu (`null`, nečíslo) a s neplatným písmem kořene → false
 * (táhlo bez skrývání, seznam vieweru).
 *
 * @param {number} startWidth           šířka na začátku tažení v rem
 * @param {number} deltaPx              posun ukazatele od začátku tažení v px
 * @param {number} rootFontSizePx       computed font-size kořene v px
 * @param {number|null} collapseBelow   práh skrytí v rem
 * @returns {boolean}
 */
export function dragCollapsed(startWidth, deltaPx, rootFontSizePx, collapseBelow) {
  if (!Number.isFinite(collapseBelow)) {
    return false;
  }
  const delta = pxToRem(deltaPx, rootFontSizePx);
  if (!Number.isFinite(delta)) {
    return false;
  }
  return startWidth + delta < collapseBelow;
}

/**
 * Šířka po klávese na táhle (U6): ← / → o `1rem`, se Shiftem o `5rem`,
 * Home = nejmenší, End = největší. Jiná klávesa → `null` (táhlo ji nechá
 * být).
 *
 * @param {number} width            současná šířka v rem
 * @param {string} key              `KeyboardEvent.key`
 * @param {boolean} shiftKey
 * @param {{min: number, max: number}} bounds
 * @returns {number|null}
 */
export function keyPanelWidth(width, key, shiftKey, { min, max }) {
  const step = shiftKey ? PANEL_KEY_STEP_LARGE : PANEL_KEY_STEP;
  switch (key) {
    case 'ArrowLeft':
      return clampPanelWidth(width - step, min, max);
    case 'ArrowRight':
      return clampPanelWidth(width + step, min, max);
    case 'Home':
      return clampPanelWidth(min, min, max);
    case 'End':
      return clampPanelWidth(max, min, max);
    default:
      return null;
  }
}
