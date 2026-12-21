// Stav sidebaru (#218 D216–D221, U1, U6) — připnutý / skrytý a šířka
// nastavená uživatelem, pro zařízení a zdroj dat (localStorage, klíče
// `shpd_sidebar_hidden` a `shpd_sidebar_width`, na dev serveru s příponou
// zdroje dat). Jedna hodnota pro všechny módy (aplikace, Nastavení, účet).
//
// Pamatuje se jen připnutý / skrytý: vysunutí (překryv přes obsah) je vždy
// dočasné a drží ho `components/shells/SidebarShell.svelte`. Na telefonu
// stav nic nedělá — drawer je vždy plný sidebar a uložená volba se nemění.
//
// `stored` je šířka v rem, `null` = nic uloženo, platí výchozí
// `SIDEBAR_WIDTH`. Kreslenou šířku (ořez na polovinu okna) počítá shell
// přes `sidebarLayout()` a sem se nikdy nezapisuje.
import { DATA_SOURCE_ID } from '../api/config.js';
import { SIDEBAR_WIDTH, SIDEBAR_MIN_WIDTH, SIDEBAR_MAX_WIDTH } from './layout.svelte.js';
import {
  sidebarLimits,
  readSidebarPanel,
  writeSidebarHidden,
  writeSidebarWidth,
} from '../utils/sidebarPanel.js';

const LIMITS = sidebarLimits({
  defaultWidth: SIDEBAR_WIDTH,
  min: SIDEBAR_MIN_WIDTH,
  max: SIDEBAR_MAX_WIDTH,
});

const initial = readSidebarPanel(DATA_SOURCE_ID, LIMITS);

let hidden = $state(initial.hidden);
let stored = $state(initial.width);

function setHidden(value) {
  hidden = writeSidebarHidden(DATA_SOURCE_ID, value);
}

/** Skryje sidebar do proužku; šířka zůstává. */
function hide() {
  setHidden(true);
}

/** Připne sidebar vedle obsahu (i z vysunutého stavu). */
function pin() {
  setHidden(false);
}

/** Zkratka Ctrl+B / ⌘B: skrytý ↔ připnutý (D218). */
function toggle() {
  setHidden(!hidden);
}

/**
 * Uloží šířku nastavenou uživatelem (puštění táhla, klávesa); `null` =
 * výchozí šířka, klíč se smaže (dvojklik na táhle).
 *
 * @param {number|null} width   šířka v rem
 */
function setWidth(width) {
  stored = writeSidebarWidth(DATA_SOURCE_ID, width, LIMITS);
}

export const sidebarPanelStore = {
  get hidden() { return hidden; },
  get stored() { return stored; },
  get limits() { return LIMITS; },
  hide,
  pin,
  toggle,
  setWidth,
};
