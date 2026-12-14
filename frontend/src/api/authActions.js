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

/**
 * Co ukáže obrazovka odkazu z e-mailu (#44 D8). Reset hesla je vždy jen
 * formulář hesla. Pozvánka nabízí způsoby přihlášení podle politiky zdroje
 * dat z `/_app/info`: heslo jen při `auth.local`, tlačítko za každého
 * poskytovatele. Než se politika načte (`auth` je null), platí bezpečný
 * výchozí stav shodný s přihlašovací obrazovkou — jen heslo.
 *
 * `choice` = člověk si vybírá ze dvou a víc způsobů (věta „stačí jeden“);
 * `empty` = pozvánka bez jediného způsobu, chyba nastavení zdroje dat.
 *
 * @param {'set-password' | 'invite' | null} kind
 * @param {{local?: boolean, providers?: Array<{id?: string, label?: string}>} | null | undefined} auth
 * @returns {{invite: boolean, password: boolean, providers: Array<{id: string, label: string}>, choice: boolean, empty: boolean}}
 */
export function tokenScreenContent(kind, auth) {
  if (kind !== 'invite') {
    return { invite: false, password: true, providers: [], choice: false, empty: false };
  }

  const password = auth?.local !== false;
  const providers = (Array.isArray(auth?.providers) ? auth.providers : [])
    .filter((provider) => typeof provider?.id === 'string' && provider.id !== '')
    .map((provider) => ({ id: provider.id, label: provider.label || provider.id }));
  const ways = (password ? 1 : 0) + providers.length;

  return { invite: true, password, providers, choice: ways > 1, empty: ways === 0 };
}
