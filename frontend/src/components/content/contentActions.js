// Tlačítka bloku obsahu `actions` (#197 U21) a odkaz v buňce tabulky —
// čisté funkce pro `ContentBlock.svelte`. Hostitel bez obsluhy akcí (prvek
// `content` formuláře) blok nevykreslí a odkaz nechá textem; výchozí
// varianta tlačítka je `secondary` jako u tlačítek hlavičky detailu.
//
// Hostitel smí akce **zúžit** (`accepts`, #225 D24): náhled záznamu jen ke
// čtení pouští jen navigační odkazy, takže akce záznamu ani další náhled
// se v něm nekreslí jako mrtvé tlačítko.

/**
 * Smí hostitel akci spustit? Bez obsluhy nic; bez zúžení všechno.
 * @param {object|null|undefined} action
 * @param {boolean} hasHost hostitel předal `onAction`
 * @param {((action: object) => boolean)|null} [accepts] zúžení hostitele
 */
export function contentActionAllowed(action, hasHost, accepts = null) {
  if (!hasHost || action === null || typeof action !== 'object') return false;
  return typeof accepts === 'function' ? accepts(action) === true : true;
}

/**
 * @param {{type?: string, items?: Array<object>}|null} block
 * @param {boolean} hasHost hostitel předal `onAction`
 * @param {((action: object) => boolean)|null} [accepts] zúžení hostitele
 * @returns {Array<{action: object, key: string, variant: string, icon: string|null}>}
 */
export function contentActionButtons(block, hasHost, accepts = null) {
  if (!hasHost || block?.type !== 'actions' || !Array.isArray(block.items)) {
    return [];
  }
  return block.items
    .filter((action) => action && typeof action.id === 'string' && action.id !== '')
    .filter((action) => contentActionAllowed(action, hasHost, accepts))
    .map((action) => ({
      action,
      key: action.id,
      variant: action.variant ?? 'secondary',
      icon: typeof action.icon === 'string' && action.icon !== '' ? action.icon : null,
    }));
}
