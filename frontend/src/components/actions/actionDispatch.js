/**
 * Sdílený spouštěč akcí (#194 D4, U5) — čisté funkce nad akcí ze serveru
 * (`{id, kind, label, target, confirm?, dialog?}`) a nad obálkou `{success,
 * data, error}` z api/client.js. Komponenta `ActionHost.svelte` podle nich
 * akci provede; používá ji detail záznamu (`Viewer.svelte`) i stránka
 * modulu (`ContentPage.svelte`).
 */
import { NAV_ACTION_KINDS } from '../../utils/navActionCall.js';
import { isInvalid, responseErrors } from '../viewer/recordActionRequest.js';

/** Obsluhy, které spouštěč zná. */
export const HANDLER_NAVIGATE = 'navigate';
export const HANDLER_DETAIL = 'detail';
export const HANDLER_DIALOG = 'dialog';
export const HANDLER_CONFIRM = 'confirm';
export const HANDLER_RUN = 'run';

/**
 * Chyby, po kterých akce pro záznam už neplatí (záznam se od vykreslení
 * změnil nebo zmizel) — dialog se zavře a pohled se načte znovu.
 */
export const STALE_ERROR_CODES = ['RECORD_ACTION_NOT_AVAILABLE', 'RECORD_ACTION_NOT_FOUND', 'RECORD_NOT_FOUND'];

/**
 * Kterou obsluhou akce půjde: navigace, read-only náhled záznamu, nebo akce
 * záznamu — s dialogem, s potvrzením, anebo rovnou. `null` = spouštěč akci
 * nezná (pevná id detailu, `open_form`, `select_row` řeší hostitel sám).
 *
 * @param {{kind?: string, dialog?: object|null, confirm?: string|null}|null|undefined} action
 * @returns {string|null}
 */
export function actionHandler(action) {
  const kind = action?.kind;
  if (NAV_ACTION_KINDS.includes(kind)) return HANDLER_NAVIGATE;
  if (kind === 'open_detail') return HANDLER_DETAIL;
  if (kind === 'record_action') {
    if (action.dialog) return HANDLER_DIALOG;
    if (action.confirm) return HANDLER_CONFIRM;
    return HANDLER_RUN;
  }
  return null;
}

/**
 * Klíč akce včetně cíle. Na stránce modulu se tatáž akce záznamu opakuje
 * u víc záznamů — samotné `id` by při běhu zablokovalo tlačítka všech.
 *
 * @param {{id?: string, target?: object}|null|undefined} action
 * @returns {string}
 */
export function actionKey(action) {
  const target = action?.target ?? {};
  const parts = [action?.id ?? ''];
  for (const key of Object.keys(target).sort()) {
    const value = target[key];
    if (value === null || typeof value !== 'object') {
      parts.push(`${key}=${value}`);
    }
  }
  return parts.join('|');
}

/**
 * Cíl read-only náhledu záznamu (`open_detail`, i záložní cesta
 * `select_row`): `{viewerId, recordId, tabId}`, nebo `null` bez vieweru
 * či záznamu.
 *
 * @param {{viewerId?: string, recordId?: number|null, tabId?: string|null}|null|undefined} target
 */
export function detailTarget(target) {
  if (!target?.viewerId || target.recordId == null) return null;
  return { viewerId: target.viewerId, recordId: target.recordId, tabId: target.tabId ?? null };
}

/**
 * Smí náhled záznamu spouštět navigační odkazy ze svého obsahu (#225 D24)?
 * Ne nad otevřeným dialogem akce — odchod by zahodil rozepsané hodnoty.
 *
 * @param {boolean} dialogOpen je otevřený dialog akce záznamu
 */
export function detailNavigates(dialogOpen) {
  return dialogOpen !== true;
}

/**
 * Co s neúspěšnou akcí záznamu mimo chyby polí dialogu: `messages` = texty
 * k ukázání (prázdné = použít text chyby odpovědi), `stale` = akce pro
 * záznam už neplatí. `null` = bez odpovědi (401, klient už odhlásil).
 *
 * Akce bez dialogu může dostat i 422 (chyba vstupu z akce) — její texty
 * jdou do `messages`.
 *
 * @param {object|null|undefined} result obálka z api/client.js
 * @param {(code: string) => string|null} translateCode text obecné chyby pole
 * @returns {{messages: string[], stale: boolean}|null}
 */
export function actionFailure(result, translateCode) {
  if (!result) return null;
  if (isInvalid(result)) {
    return { messages: responseErrors(result, [], translateCode).form, stale: false };
  }
  return { messages: [], stale: STALE_ERROR_CODES.includes(result.error?.code) };
}
