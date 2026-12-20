/**
 * Zkratka palety příkazů: ⌘K na Macu, Ctrl+K jinde. Klávesa je tady jednou,
 * aby ji šlo porovnat se zkratkami vyhrazenými nativní aplikaci
 * (`NATIVE_RESERVED_SHORTCUTS`, docs/native-bridge.md §2.7) — aplikace ⌘K
 * nepoužije a webová aplikace nepoužije její zkratky. Čisté JS bez importů.
 */

/** `event.key` zkratky palety. */
export const PALETTE_SHORTCUT_KEY = 'k';

/**
 * Je stisk zkratka palety?
 *
 * @param {{key: string, ctrlKey?: boolean, metaKey?: boolean}} event
 */
export function isPaletteShortcut(event) {
  return event.key === PALETTE_SHORTCUT_KEY && (event.ctrlKey === true || event.metaKey === true);
}
