/**
 * Auth API functions — use raw fetch to avoid circular dependency with client.js
 * (client.js calls tryRefresh internally, so auth endpoints must bypass the wrapper).
 */

import { API_BASE_URL } from './config.js';
import { buildOidcStartUrl } from './oidc.js';
import { clearHostingList } from '../native/hostingList.js';

const TOKEN_KEY = 'shpd_token';

function getToken() {
  return localStorage.getItem(TOKEN_KEY);
}

/**
 * Log in with login name and password.
 * @param {string} loginName
 * @param {string} password
 * @returns {Promise<object>} API envelope {success, data, error?}
 */
export async function login(loginName, password) {
  const response = await fetch(`${API_BASE_URL}/_auth/login`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify({ login: loginName, password }),
  });

  return response.json();
}

/**
 * Refresh the current token.
 * @returns {Promise<object>} API envelope {success, data, error?}
 */
export async function refresh() {
  const token = getToken();

  const response = await fetch(`${API_BASE_URL}/_auth/refresh`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
      ...(token ? { 'Authorization': `Bearer ${token}` } : {}),
    },
  });

  return response.json();
}

/**
 * Komu patří odkaz z e-mailu (#44 D18) — stránka se ptá při otevření, token
 * se tím nespotřebuje. Neplatný odkaz = chyba INVALID_TOKEN.
 * @param {string} token
 * @returns {Promise<object>} API envelope {success, data: {kind, user: {fullName, login}, dataSource: {name}}, error?}
 */
export async function fetchTokenInfo(token) {
  const response = await fetch(`${API_BASE_URL}/_auth/token-info`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify({ token }),
  });

  return response.json();
}

/**
 * URL OIDC start endpointu pro daného providera — plná navigace prohlížeče
 * (window.location.href), ne fetch; server odpoví 302 na IdP.
 * @param {string} providerId
 * @param {string|null} [returnTo] query-suffix pro návrat po loginu ('?op_auth=…')
 * @param {string|null} [nativeChallenge] výzva přihlášení v nativní aplikaci (#177 U80)
 * @returns {string}
 */
export function oidcStartUrl(providerId, returnTo = null, nativeChallenge = null) {
  return buildOidcStartUrl(API_BASE_URL, providerId, returnTo, nativeChallenge);
}

/**
 * Vymění jednorázový handoff kód z OIDC callbacku za session token.
 * Vrací stejný envelope jako login ({token, expires_at, user}). Kód
 * z přihlášení v nativní aplikaci server vymění jen s `verifier`, ke
 * kterému dostal na startu výzvu (#177 U82).
 * @param {string} code
 * @param {string|null} [verifier]
 * @returns {Promise<object>} API envelope {success, data, error?}
 */
export async function exchangeOidc(code, verifier = null) {
  const response = await fetch(`${API_BASE_URL}/_auth/oidc/exchange`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify(verifier ? { code, verifier } : { code }),
  });

  return response.json();
}

/**
 * Zapomenuté heslo — {identifier} je login nebo e-mail. Server vrací vždy
 * 200 (anti-enumerace), odpověď nic neprozrazuje.
 * @param {string} identifier
 * @returns {Promise<object>} API envelope {success, data, error?}
 */
export async function forgotPassword(identifier) {
  const response = await fetch(`${API_BASE_URL}/_auth/password/forgot`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify({ identifier }),
  });

  return response.json();
}

/**
 * Nastavení hesla přes jednorázový token z mailu (pozvánka i reset).
 * @param {string} token
 * @param {string} password
 * @returns {Promise<object>} API envelope {success, data, error?}
 */
export async function resetPassword(token, password) {
  const response = await fetch(`${API_BASE_URL}/_auth/password/reset`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify({ token, password }),
  });

  return response.json();
}

/**
 * Start připojení účtu poskytovatele pozvánkou (#44 D9). Server token jen
 * ověří a vrátí `{url}` — adresu poskytovatele, na kterou aplikace naviguje
 * (`window.location`). Token pozvánky tak nejde v URL.
 * @param {string} token token pozvánky z e-mailu
 * @param {string} providerId
 * @returns {Promise<object>} API envelope {success, data: {url}, error?}
 */
export async function startInviteLink(token, providerId) {
  const response = await fetch(`${API_BASE_URL}/_auth/oidc/link-start`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify({ token, provider: providerId }),
  });

  return response.json();
}

/**
 * Endpointy potvrzení připojení účtu pozvánkou (#44 D17) — `{code}` z návratu
 * `?link_confirm=`. Leží pod cestou callbacku, protože jen tam prohlížeč
 * pošle cookie, která připojení váže na prohlížeč.
 */
async function postLinkStep(step, code) {
  const response = await fetch(`${API_BASE_URL}/_auth/oidc/callback/${step}`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept-Language': 'cs',
    },
    body: JSON.stringify({ code }),
  });

  return response.json();
}

/**
 * Co se potvrzením připojí.
 * @param {string} code
 * @returns {Promise<object>} API envelope {success, data: {account: {provider, name, email}, user: {fullName, login, email}, dataSource: {name}, emailMismatch}, error?}
 */
export function fetchPendingLink(code) {
  return postLinkStep('pending', code);
}

/**
 * Připojí účet a přihlásí pozvaného. Kód se tím spotřebuje.
 * @param {string} code
 * @returns {Promise<object>} stejný envelope jako login — pro authStore.setAuth()
 */
export function confirmInviteLink(code) {
  return postLinkStep('confirm', code);
}

/**
 * Zahodí čekající připojení, pozvánka platí dál.
 * @param {string} code
 * @returns {Promise<object>} API envelope
 */
export function cancelInviteLink(code) {
  return postLinkStep('cancel', code);
}

/**
 * Invalidate the current token (logout). Úspěch je 204 bez těla.
 * @returns {Promise<object>} API envelope {success, data, error?}
 */
export async function logout() {
  const token = getToken();

  // Nativní aplikace po odhlášení seznam zdrojů dat z hostingu zahodí
  // (docs/native-bridge.md §3.10, #177 U61). Volání běží souběžně
  // s odhlášením na serveru, doběhne před návratem — než aplikace přejde
  // na přihlášení — a na most se nečeká déle než sekundu. Bez mostu nic.
  const cleared = clearHostingList();

  try {
    const response = await fetch(`${API_BASE_URL}/_auth/logout`, {
      method: 'DELETE',
      headers: {
        'Content-Type': 'application/json',
        'Accept-Language': 'cs',
        ...(token ? { 'Authorization': `Bearer ${token}` } : {}),
      },
    });

    return response.status === 204 ? { success: true, data: null } : await response.json();
  } finally {
    await cleared;
  }
}
