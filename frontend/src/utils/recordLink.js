// Adresa záznamu v hlavní aplikaci (#222 U42): `/app/?viewer=<id vieweru>&record=<id>`
// otevře viewer s vybraným záznamem. Vznikla pro miniaplikace, které na
// záznam odkazují do nového okna (kasa → prodejka), ale žádnou nezná.
//
// Čisté funkce — adresu čte `main.js` při startu (a hned ji čistí: výběr
// v seznamu se pak mění a adresa by lhala), otevírá ji
// `navigationStore.activateRecordLink()` po načtení navigace.
import { appPath } from './miniAppRoute.js';

/** Id vieweru: tečková notace modulu a vieweru (`docs.cashRegister.heads`). */
const VIEWER_ID = /^[a-z][a-zA-Z0-9]*(\.[a-zA-Z][a-zA-Z0-9]*){1,5}$/;
const RECORD_ID = /^[1-9][0-9]{0,9}$/;

export function isViewerId(value) {
  return typeof value === 'string' && VIEWER_ID.test(value);
}

/**
 * Adresa záznamu, nebo `null` pro neplatné id vieweru nebo záznamu.
 *
 * @param {string} dsPrefix   `/<ID zdroje dat>` nebo prázdný text
 * @param {string} viewerId
 * @param {number|string} recordId
 * @returns {string|null}
 */
export function recordPath(dsPrefix, viewerId, recordId) {
  if (!isViewerId(viewerId) || !RECORD_ID.test(String(recordId))) return null;
  return `${appPath(dsPrefix)}?viewer=${encodeURIComponent(viewerId)}&record=${recordId}`;
}

/**
 * Odkaz na záznam z query stringu, nebo `null`. Oba parametry musí být
 * přítomné a platné — půlka odkazu se neotevírá.
 *
 * @param {string} search  `window.location.search`
 * @returns {{viewerId: string, recordId: number}|null}
 */
export function parseRecordLink(search) {
  const params = new URLSearchParams(search ?? '');
  const viewerId = params.get('viewer');
  const record = params.get('record');
  if (!isViewerId(viewerId) || record === null || !RECORD_ID.test(record)) return null;
  return { viewerId, recordId: Number(record) };
}
