// API stránky Doplňky (tasks/addons-settings-page.md, #178 D1–D9):
//   GET  /_ui/addons                      — doplňky se stavem, běžící změna, historie
//   GET  /_ui/addons/{id}/disable-check   — nálezy kontrol před vypnutím + jejich otisk
//   POST /_ui/addons/{id}/enable          — zapnutí na pozadí (202)
//   POST /_ui/addons/{id}/disable         — vypnutí na pozadí (202)
//   POST /_ui/addons/{id}/finish          — dokončení nedokončené změny (202)
//
// Jen pro administrátora. Změna běží na serveru odpojená — odpověď 202 nese
// jen založenou změnu, průběh se sleduje opakovaným GET.
import { get, post } from './client.js';

/**
 * @returns {Promise<{success: boolean, data?: {
 *   addons: Array<{id: string, name: string, description: ?string,
 *     state: 'disabled'|'enabled'|'dependency'|'running'|'incomplete',
 *     requiredBy: Array<{id: string, name: string}>, help: Array<{title: string, url: string}>,
 *     actions: Array<'enable'|'disable'|'finish'>, lastChange: ?object,
 *     message?: ?string, outputTail?: ?string}>,
 *   change: ?object, history: object[], busy: boolean, available: boolean
 * }, error?: object}>}
 */
export function fetchAddons() {
  return get('/_ui/addons');
}

/**
 * @param {string} id
 * @returns {Promise<{success: boolean, data?: {findings: object[], modules: Array<{id: string, name: string}>,
 *   blocked: boolean, fingerprint: string}, error?: object}>}
 */
export function fetchDisableCheck(id) {
  return get(`/_ui/addons/${encodeURIComponent(id)}/disable-check`);
}

export function enableAddon(id) {
  return post(`/_ui/addons/${encodeURIComponent(id)}/enable`, {});
}

/**
 * Vypnutí s potvrzením varování: `fingerprint` je otisk nálezů, které
 * uživatel viděl v dialogu — server ho porovná s aktuálními.
 */
export function disableAddon(id, fingerprint) {
  return post(`/_ui/addons/${encodeURIComponent(id)}/disable`, {
    acknowledgeWarnings: true,
    fingerprint,
  });
}

export function finishAddon(id) {
  return post(`/_ui/addons/${encodeURIComponent(id)}/finish`, {});
}
