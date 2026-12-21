/**
 * Focus v hledání vieweru (#215 D210–D215): kdy ho viewer po otevření dá
 * sám a kdy do hledání skočí zkratka `/`. Čisté funkce bez importů — stav
 * (hint navigace, otevřené vrstvy, `document.activeElement`) dostávají
 * parametrem; volá je `stores/navigation.svelte.js` a `Viewer.svelte`.
 */

/** `event.key` zkratky, která skočí do hledání vieweru (D215). */
export const SEARCH_SHORTCUT_KEY = '/';

/**
 * Atribut obsahu aplikace (`<main>` v `ContentArea.svelte`). Focus uvnitř
 * obsahu znamená, že uživatel po navigaci klikl jinam; focus mimo obsah je
 * prvek navigace, odkud přišel (sidebar, pás a záložky shellů).
 */
export const CONTENT_AREA_ATTRIBUTE = 'data-content-area';

/** Dotykové zařízení bez myši (D213) — rozhoduje dotyk, ne šířka okna. */
export const TOUCH_ONLY_QUERY = '(hover: none) and (pointer: coarse)';

function tagOf(element) {
  return typeof element?.tagName === 'string' ? element.tagName.toUpperCase() : '';
}

/**
 * Píše se do prvku? Pole, výběr a editor formátovaného textu.
 *
 * @param {{tagName?: string, isContentEditable?: boolean} | null | undefined} element
 */
export function isEditable(element) {
  if (!element) return false;
  const tag = tagOf(element);
  return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || element.isContentEditable === true;
}

/**
 * Má navigace na položku nastavit hint focusu do hledání (D210, D211)?
 * Jen položka, která otevře viewer — hint pro stránku nebo dashboard by
 * nikdo nevyzvedl a dostal by ho viewer, na který se uživatel vrátí.
 *
 * @param {{type?: string} | null | undefined} item
 * @param {boolean} focusSearch volba volajícího `navigate()`
 */
export function wantsSearchFocus(item, focusSearch) {
  return focusSearch === true && item?.type === 'viewer';
}

/**
 * Jak doručit focus po `navigate()` (D210, proklik #215): nová položka
 * viewer inicializuje a hint vyzvedne (`pending`); táž položka (klik na
 * už aktivní záložku, viewer schovaný pod AI záložkou wild shellu) se
 * neinicializuje — hint by nikdo nevyzvedl a zůstal by viset, proto
 * okamžitý požadavek (`request`).
 *
 * @param {string|number|null|undefined} currentId id aktivní položky před navigací
 * @param {{id?: string|number, type?: string} | null | undefined} item
 * @param {boolean} focusSearch volba volajícího `navigate()`
 * @returns {'pending'|'request'|'none'}
 */
export function searchFocusDelivery(currentId, item, focusSearch) {
  if (!wantsSearchFocus(item, focusSearch)) return 'none';
  return currentId != null && currentId === item?.id ? 'request' : 'pending';
}

/**
 * Má klik na sekci v liště wild shellu poslat focus viewru, který už je
 * aktivní (proklik #215)? Jen když ho uživatel znovu ukazuje — byl
 * schovaný pod AI záložkou nebo se přepíná z jiné sekce. Klik na sekci,
 * která už je vidět, nemění nic.
 *
 * @param {{sameLeaf: boolean, sectionChanged: boolean, wasAiTab: boolean}} state
 */
export function shouldRefocusShownViewer({ sameLeaf, sectionChanged, wasAiTab }) {
  return sameLeaf === true && (sectionChanged === true || wasAiTab === true);
}

/**
 * Je zařízení jen dotykové (D213)? Tablet s klávesnicí a trackpadem ani
 * úzké okno na počítači dotykové nejsou.
 *
 * @param {{matchMedia?: (query: string) => {matches: boolean}}} [win]
 */
export function isTouchOnly(win = globalThis) {
  if (typeof win?.matchMedia !== 'function') return false;
  return win.matchMedia(TOUCH_ONLY_QUERY).matches === true;
}

/**
 * Má viewer po načtení dát focus do hledání (D213, D214)? Volá se až
 * v okamžiku focusu, ne při navigaci — uživatel mohl mezitím kliknout
 * jinam nebo otevřít vrstvu.
 *
 * @param {object} state
 * @param {boolean} state.pending hint z navigace (`pendingSearchFocus`)
 * @param {boolean} state.touchOnly `isTouchOnly()`
 * @param {{tagName?: string, isContentEditable?: boolean, closest?: (selector: string) => unknown} | null} state.activeElement
 * @param {boolean} state.hasLayer `hasBlockingLayer()` — modal, paleta, bublina
 */
export function shouldAutoFocusSearch({ pending, touchOnly, activeElement, hasLayer }) {
  if (pending !== true || touchOnly === true || hasLayer === true) return false;
  if (!activeElement) return true;
  const tag = tagOf(activeElement);
  if (tag === 'BODY' || tag === 'HTML') return true;
  // Pole kdekoli (i mimo obsah) — uživatel píše, focus se mu nebere.
  if (isEditable(activeElement)) return false;
  if (typeof activeElement.closest !== 'function') return true;
  return activeElement.closest(`[${CONTENT_AREA_ATTRIBUTE}]`) == null;
}

/**
 * Je stisk zkratka hledání (D215)? `/` bez Ctrl / Alt / Cmd — Shift
 * povolený, na české klávesnici je `/` přes Shift. Ne při psaní do pole,
 * výběru nebo editoru, ne uprostřed skládání znaku, ne u držené klávesy
 * a ne, když stisk už spotřeboval někdo jiný. Otevřené vrstvy hlídá
 * volající (`hasBlockingLayer()`).
 *
 * @param {{key: string, ctrlKey?: boolean, altKey?: boolean, metaKey?: boolean, isComposing?: boolean, defaultPrevented?: boolean, repeat?: boolean}} event
 * @param {{tagName?: string, isContentEditable?: boolean} | null | undefined} activeElement
 */
export function isSearchShortcut(event, activeElement) {
  if (event.key !== SEARCH_SHORTCUT_KEY) return false;
  if (event.ctrlKey === true || event.altKey === true || event.metaKey === true) return false;
  if (event.isComposing === true || event.defaultPrevented === true || event.repeat === true) return false;
  return !isEditable(activeElement);
}
