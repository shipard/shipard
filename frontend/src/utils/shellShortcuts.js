/**
 * Klávesové zkratky shellu: paleta příkazů (⌘K na Macu, Ctrl+K jinde)
 * a sidebar (⌘B / Ctrl+B, #218 D218). Klávesy jsou tady jednou, aby je šlo
 * porovnat se zkratkami vyhrazenými nativní aplikaci
 * (`NATIVE_RESERVED_SHORTCUTS`, docs/native-bridge.md §2.7) — aplikace je
 * nepoužije a webová aplikace nepoužije její zkratky. Čisté JS bez importů.
 */

/** `event.key` zkratky palety. */
export const PALETTE_SHORTCUT_KEY = 'k';

/** `event.key` zkratky, která skryje nebo připne sidebar. */
export const SIDEBAR_SHORTCUT_KEY = 'b';

/**
 * Je stisk zkratka palety?
 *
 * @param {{key: string, ctrlKey?: boolean, metaKey?: boolean}} event
 */
export function isPaletteShortcut(event) {
  return event.key === PALETTE_SHORTCUT_KEY && (event.ctrlKey === true || event.metaKey === true);
}

/**
 * Je stisk zkratka sidebaru (#218 U4)? ⌘B / Ctrl+B bez Alt a Shiftu —
 * AltGr se hlásí jako Ctrl+Alt a Ctrl+Shift+B je lišta záložek prohlížeče.
 *
 * Nereaguje jen v editoru formátovaného textu (`contenteditable`), kde je
 * Ctrl+B tučné písmo; v `input` a `textarea` funguje — po otevření vieweru
 * je focus v hledání (#215). Rozhoduje cíl události, ne
 * `document.activeElement`: `isContentEditable` je pravda i pro potomka
 * editoru.
 *
 * @param {{key?: string, ctrlKey?: boolean, metaKey?: boolean, altKey?: boolean, shiftKey?: boolean, target?: unknown}} event
 * @param {{isContentEditable?: boolean} | null} [target] cíl události
 */
export function isSidebarShortcut(event, target = event?.target ?? null) {
  if (typeof event?.key !== 'string' || event.key.toLowerCase() !== SIDEBAR_SHORTCUT_KEY) {
    return false;
  }
  if (event.ctrlKey !== true && event.metaKey !== true) return false;
  if (event.altKey === true || event.shiftKey === true) return false;
  return target?.isContentEditable !== true;
}

/**
 * Zkratka pro popisek a nápovědu podle platformy: `⌘B` na Macu, `Ctrl+B`
 * jinde.
 *
 * @param {string} key `event.key` zkratky
 * @param {string} [platform] `navigator.platform`
 */
export function shortcutLabel(key, platform = globalThis.navigator?.platform ?? '') {
  const letter = String(key).toUpperCase();
  return /Mac|iPhone|iPad/.test(platform) ? `⌘${letter}` : `Ctrl+${letter}`;
}
