// Rozložení prodejní obrazovky (#222 U27): na šířku vlevo řádky a celkem,
// vpravo tlačítka; na výšku a na telefonu řádky nahoře, tlačítka dole.
// Rozhoduje změřená plocha obrazovky kasy, ne okno — čistá funkce pro
// měření v Pos.svelte.
import { remToPx } from '../../utils/viewerSplit.js';

/** Nejužší plocha, která unese dva sloupce — hranice shellu aplikace (D42). */
export const POS_TWO_COLUMNS_MIN = '48rem';

/**
 * Má obrazovka dva sloupce? Plocha musí být širší než vyšší a aspoň
 * `48rem` široká; plocha přesně na hraně šířky dva sloupce má. Nezměřená
 * plocha → jeden sloupec.
 *
 * @param {number} widthPx
 * @param {number} heightPx
 * @param {number} rootFontSizePx  computed font-size kořene v px
 */
export function hasTwoColumns(widthPx, heightPx, rootFontSizePx) {
  const min = remToPx(POS_TWO_COLUMNS_MIN, rootFontSizePx);
  if (!Number.isFinite(min) || !Number.isFinite(widthPx) || !Number.isFinite(heightPx)) return false;
  return widthPx >= min && widthPx > heightPx;
}
