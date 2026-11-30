// Navigační akce karet feedu (docs/alerts.md §9) mimo feed — bublina
// položky stavového řádku (#128 U3). Jen tři druhy, které nikam nic
// neukládají a neotevírají dialog: jsou to holá volání navigationStore,
// stejná jako v `Dashboard.svelte` → handleCardAction.
import { navigationStore } from '../stores/navigation.svelte.js';

export const NAV_ACTION_KINDS = ['open_viewer', 'open_panel', 'open_report'];

/**
 * Provede navigační akci. Vrací false pro jiný druh nebo cíl, který
 * v navigaci není (report mimo strom).
 *
 * @param {{kind: string, label?: string, target?: object}} action
 * @returns {boolean}
 */
export function runNavAction(action) {
  const target = action?.target ?? {};
  switch (action?.kind) {
    case 'open_viewer':
      navigationStore.navigateToViewer(
        target.viewerId, target.recordId ?? null, target.viewGroup ?? null, target.filters ?? null,
      );
      return true;
    case 'open_panel':
      navigationStore.navigateToPanel(target.panelId, action.label ?? null);
      return true;
    case 'open_report':
      return navigationStore.navigateToReport(target.reportId, target.params ?? null) !== false;
    default:
      return false;
  }
}
