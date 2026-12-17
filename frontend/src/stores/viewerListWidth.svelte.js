// Šířka seznamu vieweru (#212 D180, D181, U4) — jedna společná pro všechny
// viewery, pamatuje se pro zařízení a zdroj dat (localStorage, klíč
// `shpd_viewer_list_width`, na dev serveru s příponou zdroje dat).
//
// Store drží jen to, co si uživatel sám nastavil: `stored` je šířka v rem,
// `null` = nic uloženo, platí výchozí `VIEWER_LIST_WIDTH`. Kreslenou šířku
// (ořez podle šířky vieweru) počítá každý viewer sám přes `panelLayout()`
// a sem se nikdy nezapisuje. Hodnota je `$state` — vykreslený viewer se
// změně přizpůsobí hned, ne až po novém otevření.
import { DATA_SOURCE_ID } from '../api/config.js';
import {
  VIEWER_LIST_WIDTH,
  VIEWER_LIST_MIN_WIDTH,
  VIEWER_DETAIL_MIN_WIDTH,
} from './layout.svelte.js';
import { panelLimits } from '../utils/panelWidth.js';
import {
  panelWidthKey,
  readStoredPanelWidth,
  writeStoredPanelWidth,
} from '../utils/storedPanelWidth.js';

const STORAGE_KEY = panelWidthKey('shpd_viewer_list_width', DATA_SOURCE_ID);

// Meze seznamu v rem jako čísla: výchozí a nejmenší šířka seznamu,
// nejužší detail vedle něj.
const LIMITS = panelLimits({
  defaultWidth: VIEWER_LIST_WIDTH,
  min: VIEWER_LIST_MIN_WIDTH,
  restMin: VIEWER_DETAIL_MIN_WIDTH,
});

let stored = $state(readStoredPanelWidth(STORAGE_KEY, LIMITS.min));

/**
 * Uloží šířku nastavenou uživatelem (puštění táhla, klávesa); `null` =
 * výchozí šířka, klíč se smaže (dvojklik na táhle).
 *
 * @param {number|null} width   šířka v rem
 */
function set(width) {
  stored = writeStoredPanelWidth(STORAGE_KEY, width, LIMITS.min);
}

export const viewerListWidthStore = {
  get stored() { return stored; },
  get limits() { return LIMITS; },
  set,
};
