/**
 * Pure OIDC helpery — bez přístupu k window a jen s čistými importy, aby
 * šly testovat v node:test (config.js čte window.location při importu).
 */
import { miniAppIdFromReturn } from '../utils/miniAppRoute.js';

/**
 * URL start endpointu pro plnou navigaci (ne fetch) — prohlížeč následuje
 * 302 na authorize URL providera. Volitelný returnTo (query-suffix tvaru
 * '?klic=hodnota', např. '?op_auth={txn}') server po úspěšném loginu
 * připojí k handoff redirectu — kontinuita OP flow přes plnou navigaci.
 *
 * `nativeChallenge` (výzva PKCE S256) = přihlášení v nativní aplikaci
 * (#177 U80): adresu neotevírá stránka, ale systémové přihlašovací okno
 * (`native/externalAuth.js`), a server se místo aplikace vrací na
 * `shipard://auth`.
 * @param {string} apiBaseUrl např. '/api/v1' nebo '/{ds-id}/api/v1'
 * @param {string} providerId
 * @param {string|null} [returnTo]
 * @param {string|null} [nativeChallenge]
 * @returns {string}
 */
export function buildOidcStartUrl(apiBaseUrl, providerId, returnTo = null, nativeChallenge = null) {
  let url = `${apiBaseUrl}/_auth/oidc/start?provider=${encodeURIComponent(providerId)}`;
  if (returnTo) {
    url += `&return=${encodeURIComponent(returnTo)}`;
  }
  if (nativeChallenge) {
    url += `&native=${encodeURIComponent(nativeChallenge)}`;
  }
  return url;
}

/**
 * Rozpozná OIDC návrat v query stringu SPA:
 *   ?login=oidc&code=…   → { kind: 'handoff', code }
 *   ?login_error=…       → { kind: 'error', error }
 *   ?link_confirm=…      → { kind: 'linkConfirm', code } — připojení účtu
 *                          pozvánkou čeká na potvrzení (#44 D17)
 *   ?invite_error=…      → { kind: 'inviteError', error } — připojení selhalo
 *   jinak                → null
 * @param {string} search window.location.search (včetně '?')
 * @returns {{kind: 'handoff' | 'linkConfirm', code: string} | {kind: 'error' | 'inviteError', error: string} | null}
 */
export function parseOidcRedirect(search) {
  const params = new URLSearchParams(search);

  if (params.get('login') === 'oidc') {
    const code = params.get('code');
    if (code) {
      return { kind: 'handoff', code };
    }
  }

  const error = params.get('login_error');
  if (error) {
    return { kind: 'error', error };
  }

  const confirmCode = params.get('link_confirm');
  if (confirmCode) {
    return { kind: 'linkConfirm', code: confirmCode };
  }

  const inviteError = params.get('invite_error');
  if (inviteError) {
    return { kind: 'inviteError', error: inviteError };
  }

  return null;
}

/**
 * Rozpozná příchod od OIDC OP hostingu (session bridge D10):
 *   ?op_auth={txn} → txn string, jinak null.
 * @param {string} search window.location.search (včetně '?')
 * @returns {string|null}
 */
export function parseOpAuth(search) {
  const txn = new URLSearchParams(search).get('op_auth');
  return txn || null;
}

/**
 * Návratové parametry přihlášení přes poskytovatele (`return_to`), které
 * server připojil za handoff kód: rozjednaná transakce OP hostingu
 * (`op_auth`) nebo miniaplikace, ze které přihlášení začalo (`app`).
 * Transakce OP má přednost — obojí najednou se neposílá.
 *
 * Čte je `main.js` z adresy stránky i přihlášení v nativní aplikaci
 * z `callbackUrl` mostu (#177 U83).
 * @param {string} search query string včetně '?'
 * @returns {{opAuthTxn: string|null, miniAppId: string|null}}
 */
export function parseSignInReturn(search) {
  const opAuthTxn = parseOpAuth(search);
  return { opAuthTxn, miniAppId: opAuthTxn ? null : miniAppIdFromReturn(search) };
}
