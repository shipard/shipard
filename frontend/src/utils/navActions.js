// Navigační akce karet feedu (docs/alerts.md §9) mimo feed — bublina
// položky stavového řádku (#128 U3), detail záznamu a stránka modulu přes
// sdílený spouštěč akcí (#194 D4). Druhy, které nikam nic neukládají
// a neotevírají dialog: jsou to holá volání navigationStore, stejná jako
// v `Dashboard.svelte` → handleCardAction. Které volání akce znamená, říká
// čistá `navCall()` (`navActionCall.js`).
import { navigationStore } from '../stores/navigation.svelte.js';
import { NAV_ACTION_KINDS, navCall } from './navActionCall.js';

export { NAV_ACTION_KINDS };

/**
 * Provede navigační akci. Vrací false pro jiný druh, pro akci bez cíle
 * a pro cíl, který v navigaci není (report nebo stránka mimo strom).
 *
 * @param {{kind: string, label?: string, target?: object}} action
 * @returns {boolean}
 */
export function runNavAction(action) {
  const call = navCall(action);
  if (call === null) return false;
  return navigationStore[call.method](...call.args) !== false;
}
