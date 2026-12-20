// Adresa miniaplikace (#184 U2, docs/mini-apps.md § 2) — čisté funkce bez
// `window`, ať jdou zkoušet v `npm test`. Obálku nad adresou stránky má
// `miniApps/route.js`.
//
// Miniaplikace žije na `/app/<id>/`, na vývojovém serveru na
// `/<ID zdroje dat>/app/<id>/`. Id je jedno slovo; tvar a rezervovaná id
// musí odpovídat `MiniAppDeclaration` na serveru.

const MINI_APP_ID = /^[a-z][a-zA-Z0-9]*$/;

// Skutečné adresáře v `public/app/` — miniaplikace se tak jmenovat nesmí.
const RESERVED_IDS = ['assets', 'icons'];

const DATA_SOURCE_ID = /^[a-z0-9]{4}(?:-[a-z0-9]{4}){3}$/;

/** Je hodnota platné id miniaplikace? */
export function isMiniAppId(value) {
  return typeof value === 'string' && MINI_APP_ID.test(value) && !RESERVED_IDS.includes(value);
}

/**
 * Id miniaplikace z cesty dokumentu, nebo `null` = hlavní aplikace.
 *
 * Miniaplikace je jen přesně `/app/<id>` (s lomítkem na konci i bez),
 * volitelně za ID zdroje dat. Neplatné id, rezervované id i hlubší cesta
 * dávají `null`.
 *
 * @param {string} pathname
 * @returns {string|null}
 */
export function miniAppIdFromPath(pathname) {
  const parts = String(pathname ?? '').split('/').filter((part) => part !== '');
  if (parts.length > 0 && DATA_SOURCE_ID.test(parts[0])) {
    parts.shift();
  }
  if (parts.length !== 2 || parts[0] !== 'app') {
    return null;
  }
  return isMiniAppId(parts[1]) ? parts[1] : null;
}

/**
 * Id miniaplikace z návratu od poskytovatele přihlášení
 * (`?login=oidc&code=…&app=<id>`), nebo `null`.
 *
 * @param {string} search
 * @returns {string|null}
 */
export function miniAppIdFromReturn(search) {
  const value = new URLSearchParams(search ?? '').get('app');
  return isMiniAppId(value) ? value : null;
}

/**
 * Parametr `return_to` přihlášení přes poskytovatele z miniaplikace —
 * server ho vrátí v adrese návratu. Bez miniaplikace `null`.
 *
 * @param {string|null} miniAppId
 * @returns {string|null}
 */
export function miniAppReturnTo(miniAppId) {
  return isMiniAppId(miniAppId) ? `?app=${miniAppId}` : null;
}

/** Adresa hlavní aplikace (`dsPrefix` = `/<ID zdroje dat>` nebo prázdný text). */
export function appPath(dsPrefix) {
  return `${dsPrefix ?? ''}/app/`;
}

/** Adresa miniaplikace. */
export function miniAppPath(dsPrefix, miniAppId) {
  return `${appPath(dsPrefix)}${miniAppId}/`;
}

/**
 * Kam po přihlášení v nativní aplikaci (#177 U83): tam, kam by se
 * v prohlížeči vrátil poskytovatel. Rozjednaná transakce OP hostingu jde na
 * hlavní aplikaci s `?op_auth=…` (start ji přečte jako příchod od OP),
 * miniaplikace rovnou na svou adresu, jinak hlavní aplikace.
 *
 * @param {string} dsPrefix
 * @param {{opAuthTxn?: string|null, miniAppId?: string|null}} [target]  z `parseSignInReturn()`
 */
export function signInReturnPath(dsPrefix, { opAuthTxn = null, miniAppId = null } = {}) {
  if (opAuthTxn) {
    return `${appPath(dsPrefix)}?op_auth=${encodeURIComponent(opAuthTxn)}`;
  }
  return isMiniAppId(miniAppId) ? miniAppPath(dsPrefix, miniAppId) : appPath(dsPrefix);
}

/**
 * Odkazy dokumentu, které `index.html` nese relativně k `/app/` (#184 U8):
 * dokument žije i hlouběji, proto se při startu přepisují na absolutní.
 * Manifest hlavní aplikace miniaplikace nemá (`null` = odkaz odebrat) —
 * „Nainstalovat“ by z ní nainstalovalo hlavní aplikaci.
 *
 * @param {{dsPrefix: string, miniAppId: string|null}} params
 * @returns {{appleTouchIcon: string, manifest: string|null}}
 */
export function documentLinks({ dsPrefix, miniAppId }) {
  return {
    appleTouchIcon: `${appPath(dsPrefix)}icons/apple-touch-icon.png`,
    manifest: miniAppId ? null : `${dsPrefix ?? ''}/api/v1/_app/manifest`,
  };
}
