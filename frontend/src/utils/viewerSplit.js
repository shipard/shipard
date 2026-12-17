// Porovnání změřené šířky s prahem: úzká sub-tabulka formuláře (#209
// D174), široký detail s náhledem přílohy (#202 D162) a velký obsahový
// modal (#209 D171, D178) — čisté funkce pro měření šířky ve
// FormSubTable.svelte, ViewerDetail.svelte, FormDialog.svelte
// a components/ui/contentModalSize.js. Práh úzkého vieweru se seznamem
// (#133 D58) tu není — závisí na nastavené šířce seznamu a počítá ho
// `panelLayout()` v utils/panelWidth.js (#212).
// Prahy (`DETAIL_SPLIT_MIN`, `SUBTABLE_STACK_BELOW` ve
// stores/layout.svelte.js) jsou v rem kvůli většímu písmu prohlížeče; na px
// se přepočítávají vždy z aktuální velikosti písma kořene, nikdy
// z konstanty 16.
//
// Práh se předává parametrem — store s runami nejde načíst v unit testu.

/**
 * Délka v rem jako px. Jiná jednotka, nečíselná hodnota nebo neplatná
 * velikost písma → NaN (volající rozhodne, co s tím).
 *
 * @param {string} value            např. '55rem'
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @returns {number}
 */
export function remToPx(value, rootFontSizePx) {
  const match = /^\s*(\d*\.?\d+)rem\s*$/.exec(String(value));
  if (!match || !Number.isFinite(rootFontSizePx) || rootFontSizePx <= 0) {
    return NaN;
  }
  return parseFloat(match[1]) * rootFontSizePx;
}

/**
 * Je prvek užší než práh? Šířka rovná prahu úzká není. Nespočitatelný práh
 * nebo šířka → false (rozvržení jako bez prahu). Dnes sub-tabulka formuláře
 * (`SUBTABLE_STACK_BELOW`); jméno nese původ — úzký viewer (#133 D58),
 * jehož práh od #212 počítá `panelLayout()`.
 *
 * @param {number} widthPx          změřená šířka prvku v px
 * @param {string} minWidth         práh v rem
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @returns {boolean}
 */
export function isNarrowViewer(widthPx, minWidth, rootFontSizePx) {
  const min = remToPx(minWidth, rootFontSizePx);
  if (!Number.isFinite(min) || !Number.isFinite(widthPx)) {
    return false;
  }
  return widthPx < min;
}

/**
 * Je detail záznamu dost široký na náhled přílohy vedle údajů (#202 D162)?
 * Rozhoduje vlastní šířka detailu, ne okna. Šířka rovná prahu široká je —
 * stejná hrana jako u vieweru (přesně na prahu úzký není). Nespočitatelný
 * práh nebo šířka → false (detail jako bez rozdělení).
 *
 * @param {number} widthPx          šířka kořene detailu v px
 * @param {string} minWidth         práh v rem (DETAIL_SPLIT_MIN)
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @returns {boolean}
 */
export function isWideDetail(widthPx, minWidth, rootFontSizePx) {
  const min = remToPx(minWidth, rootFontSizePx);
  if (!Number.isFinite(min) || !Number.isFinite(widthPx)) {
    return false;
  }
  return widthPx >= min;
}

/**
 * Vejde se do okna modal aspoň `minWidth` široký s okrajem `margin` kolem
 * (#209 D171, U3)? Podle toho je obsahový modal — formulář i detail
 * záznamu — velký (D178, D179; `contentModalSize()`): rozhoduje šířka OKNA,
 * protože šířka obsahu závisí na velikosti modalu. Okno přesně na hraně se
 * vejde. Nespočitatelný práh, okraj nebo šířka → false (běžná velikost).
 *
 * @param {number} viewportWidthPx  vnitřní šířka okna v px
 * @param {string} minWidth         nejmenší šířka karty v rem (DETAIL_SPLIT_MIN)
 * @param {string} margin           okraj kolem karty v rem — obě strany dohromady
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @returns {boolean}
 */
export function fitsWideModal(viewportWidthPx, minWidth, margin, rootFontSizePx) {
  const min = remToPx(minWidth, rootFontSizePx);
  const edge = remToPx(margin, rootFontSizePx);
  if (!Number.isFinite(min) || !Number.isFinite(edge) || !Number.isFinite(viewportWidthPx)) {
    return false;
  }
  return viewportWidthPx - edge >= min;
}
