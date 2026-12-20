// Posun fixních vrstev nad stavový řádek (#128 D5): chat, toast a šuplík
// detailu čtou aktuální výšku řádku z `--shpd-statusbar-offset` na <html>
// (výchozí hodnota tokenu je nula). Sdílí ho obal hlavní aplikace
// (`AppShell`) a hostitel miniaplikací. Výraz je stejný jako výška řádku
// ve `StatusBar`.
export const STATUS_BAR_OFFSET = 'calc(var(--shpd-statusbar-height) + env(safe-area-inset-bottom))';

/**
 * Nastaví posun a vrátí funkci, která ho zase zruší (úklid efektu).
 *
 * @param {HTMLElement} [root]
 * @returns {() => void}
 */
export function applyStatusBarOffset(root = document.documentElement) {
  root.style.setProperty('--shpd-statusbar-offset', STATUS_BAR_OFFSET);
  return () => root.style.removeProperty('--shpd-statusbar-offset');
}
