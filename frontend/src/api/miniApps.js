// Miniaplikace (#184 U4, U5): seznam dostupných miniaplikací a jejich
// vlastní endpointy — operace třídy miniaplikace na serveru.
import { get, post } from './client.js';

/** Miniaplikace dostupné přihlášenému uživateli: `[{id, name, icon, component}]`. */
export function list() {
  return get('/_ui/mini-apps');
}

/**
 * Operace čtení (GET) — parametry jdou do query stringu.
 *
 * @param {string} miniAppId
 * @param {string} operation
 * @param {Record<string, string|number|boolean>} [params]
 */
export function read(miniAppId, operation, params = {}) {
  const query = new URLSearchParams(
    Object.entries(params).map(([key, value]) => [key, String(value)]),
  ).toString();
  return get(`/_ui/mini-apps/${miniAppId}/op/${operation}${query === '' ? '' : `?${query}`}`);
}

/**
 * Operace zápisu (POST) — tělo jde jako JSON. Ve zdroji dat jen ke čtení
 * vrací 403 `DS_READ_ONLY`.
 *
 * @param {string} miniAppId
 * @param {string} operation
 * @param {object} [body]
 */
export function write(miniAppId, operation, body = {}) {
  return post(`/_ui/mini-apps/${miniAppId}/op/${operation}`, body);
}

/** Klient vlastních endpointů jedné miniaplikace — dostává ho její komponenta. */
export function miniAppApi(miniAppId) {
  return {
    read: (operation, params) => read(miniAppId, operation, params),
    write: (operation, body) => write(miniAppId, operation, body),
  };
}
