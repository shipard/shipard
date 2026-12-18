// Tlačítko Kopírovat u bloku obsahu `code` (#191 D41) — čisté funkce pro
// `ContentBlock.svelte`. Blok nabídne kopírování jen s `copy: true`
// a jen tam, kde prohlížeč schránku dává: v nezabezpečeném kontextu
// (http mimo localhost) `navigator.clipboard` chybí a tlačítko se
// neukáže. Do schránky jde přesně `text` bloku, bez úprav.

/**
 * @param {{type?: string, text?: unknown, copy?: unknown}|null|undefined} block
 * @param {{writeText?: Function}|null|undefined} clipboard `navigator.clipboard`
 * @returns {boolean}
 */
export function canCopyCode(block, clipboard) {
  return (
    block?.type === 'code' &&
    block.copy === true &&
    typeof block.text === 'string' &&
    typeof clipboard?.writeText === 'function'
  );
}

/**
 * @param {{text: string}} block
 * @param {{writeText: (text: string) => Promise<void>}} clipboard
 * @returns {Promise<boolean>} `false` = schránka zápis odmítla
 */
export async function copyCode(block, clipboard) {
  try {
    await clipboard.writeText(block.text);
    return true;
  } catch {
    return false;
  }
}
