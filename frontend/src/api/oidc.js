/**
 * Pure OIDC helpery — bez importů a bez přístupu k window, aby šly
 * testovat v node:test (config.js čte window.location při importu).
 */

/**
 * URL start endpointu pro plnou navigaci (ne fetch) — prohlížeč následuje
 * 302 na authorize URL providera. Volitelný returnTo (query-suffix tvaru
 * '?klic=hodnota', např. '?op_auth={txn}') server po úspěšném loginu
 * připojí k handoff redirectu — kontinuita OP flow přes plnou navigaci.
 * @param {string} apiBaseUrl např. '/api/v1' nebo '/{ds-id}/api/v1'
 * @param {string} providerId
 * @param {string|null} [returnTo]
 * @returns {string}
 */
export function buildOidcStartUrl(apiBaseUrl, providerId, returnTo = null) {
  let url = `${apiBaseUrl}/_auth/oidc/start?provider=${encodeURIComponent(providerId)}`;
  if (returnTo) {
    url += `&return=${encodeURIComponent(returnTo)}`;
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
