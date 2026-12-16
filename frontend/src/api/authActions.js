/**
 * Čisté parsování startup auth akcí z URL (?auth_action=…&token=…) — mailové
 * linky: `set-password` (reset hesla; starší pozvánky) a `invite` (pozvánka
 * s volbou způsobu přihlášení, #44 D8). Bez importů a bez window, aby šlo
 * testovat v node:test (vzor api/oidc.js).
 */

const KINDS = ['set-password', 'invite'];

// Návrat připojení účtu pozvánkou (#44 D17) — stav potvrzení a stav chyby.
const LINK_KINDS = ['link-confirm', 'invite-error'];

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
 * Kterou obrazovku ukáže aplikace. Obrazovka odkazu z e-mailu i potvrzení
 * připojení účtu mají přednost před relací v prohlížeči (#44 D19) — pozvánka otevřená tam, kde je
 * přihlášený jiný uživatel, by se jinak bez hlášky ztratila v jeho aplikaci.
 *
 * @param {{unavailable?: boolean, opAuth?: boolean, tokenKind?: string | null, authenticated?: boolean}} state
 * @returns {'status' | 'opAuth' | 'token' | 'link' | 'app' | 'login'}
 */
export function startScreen({ unavailable = false, opAuth = false, tokenKind = null, authenticated = false }) {
  if (unavailable) return 'status';
  if (opAuth) return authenticated ? 'opAuth' : 'login';
  if (KINDS.includes(tokenKind)) return 'token';
  if (LINK_KINDS.includes(tokenKind)) return 'link';
  return authenticated ? 'app' : 'login';
}

/**
 * Vztah relace v prohlížeči k uživateli, kterému stránka patří (#44 D19):
 * `other` = dokončení jeho relaci ukončí a stránka to předem napíše,
 * `same` = pozvaný si přidává druhý způsob (bez poznámky), `none` = nikdo
 * přihlášený není.
 *
 * @param {{login?: string, full_name?: string} | null | undefined} sessionUser přihlášený uživatel, nebo null
 * @param {string | null | undefined} login přihlašovací jméno z odpovědi serveru
 * @returns {{relation: 'none' | 'same' | 'other', name: string}}
 */
export function browserSession(sessionUser, login) {
  if (!sessionUser) return { relation: 'none', name: '' };
  return {
    relation: sessionUser.login === login ? 'same' : 'other',
    name: sessionUser.full_name || sessionUser.login || '',
  };
}

// Chyby připojení účtu pozvánkou s vlastním textem (`invite.error.<kód>`).
const INVITE_ERRORS = [
  'oidc_denied', 'oidc_invalid_state', 'oidc_identity_taken',
  'oidc_invite_invalid', 'oidc_link_browser_mismatch', 'oidc_provider_error',
];

/**
 * Text chyby připojení účtu pozvánkou a jestli radit otevřít pozvánku
 * znovu — u neplatné pozvánky by to nepomohlo, tu musí poslat správce.
 * Kód jde z adresy, neznámý proto dostane obecný text.
 *
 * @param {string} code kód z `?invite_error=` nebo z endpointů potvrzení
 * @returns {{textKey: string, reopen: boolean}}
 */
export function inviteErrorView(code) {
  return {
    textKey: `invite.error.${INVITE_ERRORS.includes(code) ? code : 'generic'}`,
    reopen: code !== 'oidc_invite_invalid',
  };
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
