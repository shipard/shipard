// Tlačítka bloku obsahu `actions` (#197 U21) — čistá funkce pro
// `ContentBlock.svelte`. Hostitel bez obsluhy akcí (prvek `content`
// formuláře, read-only náhled) blok nevykreslí — stejné pravidlo jako
// buňka-odkaz tabulky; výchozí varianta tlačítka je `secondary` jako
// u tlačítek hlavičky detailu.

/**
 * @param {{type?: string, items?: Array<object>}|null} block
 * @param {boolean} hasHost hostitel předal `onAction`
 * @returns {Array<{action: object, key: string, variant: string, icon: string|null}>}
 */
export function contentActionButtons(block, hasHost) {
  if (!hasHost || block?.type !== 'actions' || !Array.isArray(block.items)) {
    return [];
  }
  return block.items
    .filter((action) => action && typeof action.id === 'string' && action.id !== '')
    .map((action) => ({
      action,
      key: action.id,
      variant: action.variant ?? 'secondary',
      icon: typeof action.icon === 'string' && action.icon !== '' ? action.icon : null,
    }));
}
