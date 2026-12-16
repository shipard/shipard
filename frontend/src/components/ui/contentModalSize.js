// Velikost obsahového modalu — editační formulář (`FormDialog`) a detail
// záznamu v modalu (`ViewerDetailModal`) ji berou odsud, ať se nerozejdou
// (#209 D178, D179; pravidlo „obsahové modaly mají jednotnou velikost“,
// docs/design-system.md §10).
//
// Rozhoduje JEN šířka okna: velikost nezávisí na definici formuláře,
// záznamu ani přílohách, takže se po otevření ani po prvním uložení nemění
// (dřívější pravidlo D171 modal po načtení definice zvětšovalo — bliklo to).
//
// Meze (`DETAIL_SPLIT_MIN`, `FORM_PREVIEW_MAX_WIDTH` / `_HEIGHT`) se
// předávají parametrem — store s runami (stores/layout.svelte.js) nejde
// načíst v unit testu. Volající předává `CONTENT_MODAL_LIMITS` ze storu.

import { fitsWideModal } from '../../utils/viewerSplit.js';

// Okraj kolem velkého modalu, obě strany dohromady: `--shpd-space-lg`
// z každé strany — tolik nechává i `max-width` karty v Modal. V rem pro
// práh okna, v CSS výrazu přes token.
export const CONTENT_MODAL_EDGE = '3rem';
const EDGE_CSS = 'var(--shpd-space-lg) * 2';

// Běžná velikost pod prahem okna (D177): škáluje se s oknem mezi mezemi.
const NORMAL_WIDTH = 'clamp(75rem, 80vw, 106.25rem)';
const NORMAL_HEIGHT = 'clamp(45rem, 88vh, 68.75rem)';

/**
 * Rozměry obsahového modalu podle šířky okna.
 *  - okno, do kterého se vejde karta aspoň `limits.minWidth` s okrajem
 *    (`fitsWideModal`) → VELKÝ modal skoro přes celé okno, nejvýš
 *    `limits.maxWidth` × `limits.maxHeight`; `maxHeight` ruší výchozí strop
 *    výšky karty v `Modal` (`90vh`);
 *  - užší okno, nespočitatelná šířka nebo písmo → běžná velikost
 *    (`clamp()`), `maxHeight` nezadaný. Telefon řeší `Modal` sám (fullscreen
 *    pod `48rem`).
 *
 * @param {number} viewportWidthPx  vnitřní šířka okna v px
 * @param {number} rootFontSizePx   computed font-size kořene v px
 * @param {{minWidth: string, maxWidth: string, maxHeight: string}} limits
 * @returns {{big: boolean, width: string, height: string, maxHeight: string|undefined}}
 */
export function contentModalSize(viewportWidthPx, rootFontSizePx, limits) {
  const big = fitsWideModal(viewportWidthPx, limits?.minWidth, CONTENT_MODAL_EDGE, rootFontSizePx);
  if (!big) {
    return { big: false, width: NORMAL_WIDTH, height: NORMAL_HEIGHT, maxHeight: undefined };
  }
  return {
    big: true,
    width: `min(100vw - ${EDGE_CSS}, ${limits.maxWidth})`,
    height: `min(100dvh - ${EDGE_CSS}, ${limits.maxHeight})`,
    maxHeight: `100dvh - ${EDGE_CSS}`,
  };
}
