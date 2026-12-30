// Navigační akce (`open_viewer`, `open_panel`, `open_report`, `open_page`)
// jako čistá data: které volání `navigationStore` akce znamená. Bez importu
// storu, aby šel výběr otestovat; provádí ho `utils/navActions.js`.

/** Druhy akcí, které jen navigují — nic neukládají a neotevírají dialog. */
export const NAV_ACTION_KINDS = ['open_viewer', 'open_panel', 'open_report', 'open_page'];

/**
 * Je akce navigační? Náhled záznamu jen ke čtení pouští ze svého obsahu
 * jen takové (#225 D24) — akce záznamu ani další náhled ne.
 * @param {{kind?: string}|null|undefined} action
 */
export function isNavAction(action) {
  return NAV_ACTION_KINDS.includes(action?.kind);
}

/**
 * Volání `navigationStore` pro navigační akci: `{method, args}`, nebo `null`
 * pro jiný druh a pro akci bez cíle.
 *
 * `open_viewer` čte cíl z `target` a — kvůli starším akcím detailu — i
 * z plochých polí akce (`viewerId`, `recordId`, `viewGroup`, `filters`).
 * Nepovinné `target.layout` (#225 D9) otevře viewer v daném layoutu
 * (`list` | `grid` | `tree`) — jednorázově, uložená volba se nemění.
 * Nepovinné `target.tab` (#225 D10) určí záložku vieweru (id z
 * `meta.bottomTabs`); záložku, kterou viewer nemá, ignoruje.
 *
 * @param {{kind?: string, label?: string, target?: object}} action
 * @returns {{method: string, args: any[]}|null}
 */
export function navCall(action) {
  const target = action?.target ?? {};
  switch (action?.kind) {
    case 'open_viewer': {
      const viewerId = action.viewerId ?? target.viewerId;
      if (!viewerId) return null;
      return {
        method: 'navigateToViewer',
        args: [
          viewerId,
          action.recordId ?? target.recordId ?? null,
          action.viewGroup ?? target.viewGroup ?? null,
          action.filters ?? target.filters ?? null,
          typeof target.layout === 'string' && target.layout !== '' ? target.layout : null,
          (typeof target.tab === 'string' && target.tab !== '') || typeof target.tab === 'number' ? target.tab : null,
        ],
      };
    }
    case 'open_panel':
      if (!target.panelId) return null;
      return { method: 'navigateToPanel', args: [target.panelId, action.label ?? null] };
    case 'open_report':
      if (!target.reportId) return null;
      return { method: 'navigateToReport', args: [target.reportId, target.params ?? null] };
    case 'open_page':
      if (!target.pageId) return null;
      return { method: 'navigateToPage', args: [target.pageId] };
    default:
      return null;
  }
}
