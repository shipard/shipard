// Úzká lišta vieweru (#213 D200, U10) — rozhodnutí, zda se plná lišta
// vejde. Přirozená šířka plné lišty se měří z neviditelné kopie, dostupná
// šířka z kontejneru lišty; samotná lišta se neměří (její šířka závisí na
// režimu — zpětná vazba).

/** O kolik musí být kontejner širší než plná lišta, aby se vrátila. */
export const COMPACT_HYSTERESIS_REM = 2;

/**
 * Má být lišta kompaktní?
 *
 * Do kompaktního režimu se přepne, jakmile je kontejner užší než plná
 * lišta; zpět až když je o `hysteresis` širší — jinak by lišta na hraně
 * kmitala. Bez změřených šířek (první vykreslení, skrytý tab) režim drží.
 *
 * @param {boolean} compact dosavadní režim
 * @param {number} available šířka kontejneru lišty (px)
 * @param {number} natural přirozená šířka plné lišty (px)
 * @param {number} hysteresis pásmo pro návrat (px)
 * @returns {boolean}
 */
export function nextCompact(compact, available, natural, hysteresis = 0) {
  if (!(available > 0) || !(natural > 0)) return compact;
  if (compact) return available < natural + Math.max(0, hysteresis);
  return available < natural;
}
