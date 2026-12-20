/**
 * Seznam zdrojů dat z hostingu pro nativní aplikaci (docs/native-bridge.md
 * §3.10, #177 D53, U59–U61). Seznam přihlášeného uživatele zná jen hosting;
 * když portál běží v aplikaci, předá jí ho mostem metodou
 * `hosting.dataSources`. Odhlášení pošle prázdný seznam.
 *
 * Seznam je doplněk aplikace: bez mostu a bez capability `hosting` se nic
 * nevolá a chyby mostu se polykají — portál i odhlášení fungují dál.
 * Stejné seznamy po sobě se neodfiltrovávají, to dělá aplikace.
 *
 * Čisté JS bez `t()` a bez `api/client.js` — používá ho i `api/auth.js`.
 */
import { hasCapability, isNativeAvailable, nativeCall, nativeInfo } from './bridge.js';
import { isHttpsUrl } from './contract.js';

/** Jak dlouho odhlášení nejvýš čeká na odpověď mostu (#177 U61). */
export const HOSTING_CLEAR_TIMEOUT_MS = 1000;

/**
 * Položky `GET /_hosting/portal/my-datasources` → položky mostu (U60).
 * Do seznamu patří jen zdroj dat, který jde otevřít: ve stavu `active`,
 * který se neodpojuje a má adresu `https`. Rozpracované požadavky
 * (`creating`, `failed`) a odpojované zdroje dat ne. Položka bez adresy
 * `https` (vývojový hosting na `http`) se vyřadí sama — jinak by aplikace
 * odmítla celý seznam.
 *
 * @param {unknown} items
 * @returns {{dsId: string, name: string, url: string, role: string, stats: object|null}[]}
 */
export function toBridgeItems(items) {
  if (!Array.isArray(items)) return [];
  const result = [];
  for (const ds of items) {
    if (ds === null || typeof ds !== 'object') continue;
    if (ds.state !== 'active' || ds.leaving === true) continue;
    if (!isHttpsUrl(ds.url_app)) continue;
    result.push({
      dsId: ds.ds_id,
      name: ds.name,
      url: ds.url_app,
      role: ds.role,
      // Beze změny, včetně `collected_at` — stáří snímku posuzuje aplikace.
      stats: ds.stats ?? null,
    });
  }
  return result;
}

/** Je na stránce most, který metodu nabízí? `info` má paměť — ptá se jednou. */
async function offersHosting() {
  if (!isNativeAvailable()) return false;
  await nativeInfo();
  return hasCapability('hosting');
}

/** @returns {Promise<boolean>} přijal most seznam? Nikdy nezamítne. */
async function send(items) {
  try {
    if (!(await offersHosting())) return false;
    await nativeCall('hosting.dataSources', { items });
    return true;
  } catch {
    // Starší aplikace, stránka mimo přidaný hosting, tvar — portál funguje dál.
    return false;
  }
}

/**
 * Předá aplikaci seznam zdrojů dat — volá portál po každém úspěšném
 * načtení `my-datasources`, i při pollingu.
 *
 * @param {unknown} items  položky z `my-datasources`
 * @returns {Promise<boolean>} přijal most seznam?
 */
export function publishHostingList(items) {
  return send(toBridgeItems(items));
}

/**
 * Pošle prázdný seznam — volá odhlášení, z každého zdroje dat (aplikace
 * volání odjinud než z hostingu odmítne). Na most nečeká déle než
 * `timeoutMs`: odhlášení na něm nestojí.
 *
 * @param {{timeoutMs?: number}} [options]
 * @returns {Promise<boolean>} přijal most seznam včas?
 */
export function clearHostingList({ timeoutMs = HOSTING_CLEAR_TIMEOUT_MS } = {}) {
  let timer = null;
  const timeout = new Promise((resolve) => {
    timer = setTimeout(() => resolve(false), timeoutMs);
  });
  return Promise.race([send([]), timeout]).finally(() => clearTimeout(timer));
}
