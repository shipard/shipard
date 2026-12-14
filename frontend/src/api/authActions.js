/**
 * Čisté parsování startup auth akcí z URL (?auth_action=…&token=…) — mailové
 * linky: `set-password` (reset hesla; starší pozvánky) a `invite` (pozvánka
 * s volbou způsobu přihlášení, #44 D8). Bez importů a bez window, aby šlo
 * testovat v node:test (vzor api/oidc.js).
 */

const KINDS = ['set-password', 'invite'];

/**
 * @param {string} search window.location.search (včetně '?')
 * @returns {{kind: 'set-password' | 'invite', token: string} | null}
 */
export function parseAuthAction(search) {
  const params = new URLSearchParams(search);

  const kind = params.get('auth_action');
  if (KINDS.includes(kind)) {
    const token = params.get('token');
    if (token) {
      return { kind, token };
    }
  }

  return null;
}
