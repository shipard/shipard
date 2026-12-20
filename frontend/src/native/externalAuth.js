/**
 * Přihlášení přes externího poskytovatele v nativní aplikaci (#177 U79, U83;
 * docs/native-bridge.md §3.9). Poskytovatelé identity přihlášení ve vloženém
 * WebView odmítají a navigace na cizí origin by v aplikaci skončila
 * v Safari — přihlášení proto otevře metoda mostu `auth.external`
 * v systémovém přihlašovacím okně.
 *
 * Stránka vytvoří `verifier`, na start pošle jeho otisk (výzvu) a kód
 * z návratové adresy `shipard://auth?…` vymění jen s verifierem. Kdo
 * návratovou adresu zachytí, bez něj relaci nedostane.
 *
 * Čisté JS bez `t()`, `api/client.js` a `api/config.js` — adresy a volání
 * serveru dostává od volajícího, takže jde zkoušet v `npm test` a rozbor
 * `callbackUrl` používá i stránka Most ve vývojářském dashboardu.
 */
import { hasCapability, isNativeAvailable, nativeCall, nativeInfo } from './bridge.js';
import { AUTH_EXTERNAL_CALLBACK_SCHEME } from './contract.js';
import { parseOidcRedirect, parseSignInReturn } from '../api/oidc.js';

/** Capability mostu, bez které se přihlášení nemění. */
export const EXTERNAL_AUTH_CAPABILITY = 'auth.external';

/**
 * Shipard ID — poskytovatel, který přes most nejde (U79): vede na portál
 * hostingu, ten je v aplikaci povolený origin a navigace ve WebView sdílí
 * jeho relaci. Stejná hodnota jako `AuthPolicy::HOSTING_PROVIDER_ID`.
 */
export const HOSTING_PROVIDER_ID = 'shipard-id';

/** Začátek návratové adresy, malými písmeny. */
const CALLBACK_PREFIX = `${AUTH_EXTERNAL_CALLBACK_SCHEME}://auth`;

function base64url(bytes) {
  let binary = '';
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/**
 * Nový verifier: 32 náhodných bajtů v base64url bez zarovnání (43 znaků).
 *
 * @param {Crypto} [crypto]
 */
export function createVerifier(crypto = globalThis.crypto) {
  return base64url(crypto.getRandomValues(new Uint8Array(32)));
}

/**
 * Výzva k verifieru — PKCE S256: base64url(SHA-256(verifier)), 43 znaků.
 *
 * @param {string} verifier
 * @param {Crypto} [crypto]
 * @returns {Promise<string>}
 */
export async function challengeOf(verifier, crypto = globalThis.crypto) {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier));
  return base64url(new Uint8Array(digest));
}

/**
 * Jde přihlášení přes tohoto poskytovatele mostem? Jen když je na stránce
 * most s capability `auth.external` a poskytovatel není Shipard ID. Když
 * `info` mostu selže, přihlášení se nemění.
 *
 * @param {string} providerId
 * @returns {Promise<boolean>}
 */
export async function usesExternalAuth(providerId) {
  if (providerId === HOSTING_PROVIDER_ID || !isNativeAvailable()) return false;
  try {
    await nativeInfo();
  } catch {
    return false;
  }
  return hasCapability(EXTERNAL_AUTH_CAPABILITY);
}

/**
 * Rozbor adresy, na kterou se systémové okno vrátilo:
 *
 *   shipard://auth?login=oidc&code=…[&op_auth=…|&app=…]
 *       → { kind: 'handoff', code, opAuthTxn, miniAppId }
 *   shipard://auth?login_error=…
 *       → { kind: 'error', error }
 *   cokoli jiného (cizí schéma, jiná cesta, chybějící kód) → null
 *
 * Parametry čtou stejné funkce jako adresu stránky po návratu od
 * poskytovatele v prohlížeči (`api/oidc.js`). Adresa se nerozebírá přes
 * `URL` — prohlížeče se u vlastních schémat liší.
 *
 * @param {unknown} callbackUrl
 * @returns {{kind: 'handoff', code: string, opAuthTxn: string|null, miniAppId: string|null} | {kind: 'error', error: string} | null}
 */
export function parseCallbackUrl(callbackUrl) {
  if (typeof callbackUrl !== 'string') return null;
  if (callbackUrl.slice(0, CALLBACK_PREFIX.length).toLowerCase() !== CALLBACK_PREFIX) return null;

  // Za `auth` smí být jen query (nepovinné lomítko před ním, fragment se zahodí).
  const match = /^\/?\?([^#]*)/.exec(callbackUrl.slice(CALLBACK_PREFIX.length));
  if (!match) return null;

  const search = `?${match[1]}`;
  const redirect = parseOidcRedirect(search);
  if (redirect?.kind === 'handoff') {
    return { kind: 'handoff', code: redirect.code, ...parseSignInReturn(search) };
  }
  if (redirect?.kind === 'error') {
    return { kind: 'error', error: redirect.error };
  }
  return null;
}

/**
 * Přihlášení v systémovém přihlašovacím okně: výzva → `auth.external` →
 * rozbor `callbackUrl` → výměna kódu s verifierem.
 *
 * Nikdy nezamítne. Výsledek:
 *   { status: 'signedIn', response, opAuthTxn, miniAppId } — `response` je
 *       odpověď výměny kódu (jako po přihlášení heslem)
 *   { status: 'cancelled' } — uživatel okno zavřel
 *   { status: 'error', error } — kód chyby přihlášení (`login.error.<kód>`)
 *   { status: 'failed' } — chyba mostu nebo adresa mimo kontrakt
 *
 * @param {object} options
 * @param {(challenge: string) => string} options.startUrl  absolutní adresa startu s výzvou
 * @param {(code: string, verifier: string) => Promise<object>} options.exchange
 * @param {Crypto} [options.crypto]
 */
export async function signInExternally({ startUrl, exchange, crypto = globalThis.crypto }) {
  let verifier;
  let result;
  try {
    verifier = createVerifier(crypto);
    const challenge = await challengeOf(verifier, crypto);
    result = await nativeCall('auth.external', {
      url: startUrl(challenge),
      callbackScheme: AUTH_EXTERNAL_CALLBACK_SCHEME,
    });
  } catch (error) {
    return error?.code === 'CANCELLED' ? { status: 'cancelled' } : { status: 'failed' };
  }

  const callback = parseCallbackUrl(result.callbackUrl);
  if (callback === null) return { status: 'failed' };
  if (callback.kind === 'error') return { status: 'error', error: callback.error };

  // Stejné kódy jako po návratu od poskytovatele v prohlížeči (`main.js`).
  try {
    const response = await exchange(callback.code, verifier);
    if (!response?.success) return { status: 'error', error: 'oidc_invalid_state' };
    return { status: 'signedIn', response, opAuthTxn: callback.opAuthTxn, miniAppId: callback.miniAppId };
  } catch {
    return { status: 'error', error: 'oidc_provider_error' };
  }
}

/**
 * Start přihlášení přes poskytovatele z přihlašovací obrazovky. Bez mostu,
 * bez capability a pro Shipard ID naviguje stránku jako vždy
 * (`{ status: 'navigated' }`), jinak vrací výsledek {@link signInExternally}.
 *
 * @param {object} options
 * @param {string} options.providerId
 * @param {(challenge?: string|null) => string} options.startUrl  adresa startu (cesta od kořene), s výzvou pro most
 * @param {string} options.origin    origin stránky — most chce absolutní adresu na něm
 * @param {(url: string) => void} options.navigate
 * @param {(code: string, verifier: string) => Promise<object>} options.exchange
 * @param {Crypto} [options.crypto]
 */
export async function startProviderSignIn({ providerId, startUrl, origin, navigate, exchange, crypto = globalThis.crypto }) {
  if (!(await usesExternalAuth(providerId))) {
    navigate(startUrl(null));
    return { status: 'navigated' };
  }
  return signInExternally({
    startUrl: (challenge) => origin + startUrl(challenge),
    exchange,
    crypto,
  });
}
