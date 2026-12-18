/**
 * Akce lišty vieweru (#213 D196, D197) — čisté funkce nad seznamy akcí
 * ze serveru.
 *
 * `meta.toolbar` jsou **akce seznamu** a výběrem řádku se nemění. Jediná
 * akce, která se k vybranému řádku váže, je Otevřít (`edit`): v liště je
 * vždy a bez řádku, který jde otevřít, je neaktivní. `toolbar` odpovědi
 * detailu nese totéž pro jeden záznam (zamčený záznam `edit` nemá) —
 * čte ho hlavička draweru a horní pruh telefonu.
 */

/** Id akce Otevřít. */
export const OPEN_ACTION_ID = 'edit';

/**
 * Akce lišty: seznam ze serveru, Otevřít s `disabled` podle výběru.
 *
 * @param {Array<{id: string}>|null|undefined} toolbar `meta.toolbar`
 * @param {boolean} canOpen je vybraný řádek, jehož detail akci Otevřít nese
 * @returns {Array<object>}
 */
export function listToolbarActions(toolbar, canOpen) {
  return (toolbar ?? []).map(action => (
    action.id === OPEN_ACTION_ID ? { ...action, disabled: !canOpen } : action
  ));
}

/**
 * Akce záznamu pro hlavičku draweru: z `toolbar` detailu Otevřít a to,
 * co lišta seznamu nenese. Akce seznamu (Přidat, Z registru, Importovat
 * výpis…) má lišta hned nad drawerem — dvakrát vedle sebe být nemají.
 *
 * @param {Array<{id: string}>|null|undefined} detailToolbar `toolbar` odpovědi detailu
 * @param {Array<{id: string}>|null|undefined} listToolbar `meta.toolbar`
 * @returns {Array<object>}
 */
export function recordToolbarActions(detailToolbar, listToolbar) {
  const listIds = new Set((listToolbar ?? []).map(action => action.id));
  return (detailToolbar ?? []).filter(
    action => action.id === OPEN_ACTION_ID || !listIds.has(action.id)
  );
}
