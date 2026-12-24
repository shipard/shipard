// Adresa miniaplikace v tomto dokumentu (#184 U2) — tenká obálka čistých
// funkcí `utils/miniAppRoute.js` nad adresou stránky a prefixem zdroje dat.
// Patří do hlavního chunku: čte ji start aplikace, přihlášení i navigace.
import { DS_PREFIX } from '../api/config.js';
import { appPath, documentLinks, miniAppIdFromPath, miniAppPath, signInReturnPath } from '../utils/miniAppRoute.js';
import { recordPath } from '../utils/recordLink.js';

/**
 * Id miniaplikace, na jejíž adrese dokument právě je, nebo `null` = hlavní
 * aplikace. Čte adresu při každém volání — start ji po návratu z přihlášení
 * přepisuje (`main.js`).
 */
export function currentMiniAppId() {
  return miniAppIdFromPath(window.location.pathname);
}

/** Adresa miniaplikace v tomto zdroji dat. */
export function miniAppUrl(miniAppId) {
  return miniAppPath(DS_PREFIX, miniAppId);
}

/** Adresa hlavní aplikace v tomto zdroji dat. */
export function mainAppUrl() {
  return appPath(DS_PREFIX);
}

/** Kam po přihlášení v nativní aplikaci — viz `signInReturnPath()`. */
export function signInReturnUrl(target) {
  return signInReturnPath(DS_PREFIX, target);
}

/**
 * Otevře miniaplikaci v novém okně (položka navigace `miniApp`, U5). Je to
 * adresa aplikace, ne API — hlavičku s přihlášením nepotřebuje, relaci
 * sdílí přes úložiště prohlížeče.
 */
export function openMiniApp(miniAppId) {
  window.open(miniAppUrl(miniAppId), '_blank', 'noopener');
}

/** Adresa záznamu v hlavní aplikaci (`utils/recordLink.js`), nebo `null`. */
export function recordUrl(viewerId, recordId) {
  return recordPath(DS_PREFIX, viewerId, recordId);
}

/**
 * Otevře záznam v hlavní aplikaci v novém okně (#222 U42). Adresa aplikace,
 * ne API — relaci si okno vezme z `localStorage`.
 *
 * @returns {boolean} `false` = neplatný viewer nebo záznam, nic se neotevřelo
 */
export function openRecord(viewerId, recordId) {
  const url = recordUrl(viewerId, recordId);
  if (url === null) return false;
  window.open(url, '_blank', 'noopener');
  return true;
}

/** Otevře hlavní aplikaci v novém okně (odkaz z miniaplikace, U6). */
export function openMainApp() {
  window.open(mainAppUrl(), '_blank', 'noopener');
}

/**
 * Přepíše relativní odkazy dokumentu na absolutní (U8); v miniaplikaci
 * odkaz na manifest hlavní aplikace odebere.
 */
export function syncDocumentLinks(doc = document) {
  const links = documentLinks({ dsPrefix: DS_PREFIX, miniAppId: currentMiniAppId() });

  const icon = doc.querySelector('link[rel="apple-touch-icon"]');
  if (icon) icon.setAttribute('href', links.appleTouchIcon);

  const manifest = doc.querySelector('link[rel="manifest"]');
  if (manifest) {
    if (links.manifest === null) {
      manifest.remove();
    } else {
      manifest.setAttribute('href', links.manifest);
    }
  }
}
