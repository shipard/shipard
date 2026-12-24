/**
 * Tiskové úlohy pro účtenkové tiskárny (#177 task 4b, docs/prints.md kap. 14).
 *
 * Backend endpointy (`src/Api/Controller/PrintJobsController.php`):
 *   POST /_print-jobs                 {kind?, printId?, recordId?, deviceId, role?}
 *                                     → 201 {jobId, peripheralId, format, data, warnings}
 *   GET  /_print-jobs/{jobId}         → {jobId, kind, state, peripheralId, format, data, attempts, warnings}
 *   POST /_print-jobs/{jobId}/result  {status, errorCode?} → {state, attempts}
 *
 * Volání se neposílají jednotlivě — celý postup (úloha → most → výsledek)
 * drží `native/printJobs.js`; tady je jen jeho vazba na klienta API a most.
 */

import { get, post } from './client.js';
import { API_BASE_URL } from './config.js';
import { nativeCall, nativeInfo } from '../native/bridge.js';
import { canPrintPos, createPrintJobs } from '../native/printJobs.js';

const printJobs = createPrintJobs({ get, post, nativeCall, nativeInfo });

/** Založí úlohu, předá ji mostu a zapíše výsledek. */
export const submitPrintJob = printJobs.submitPrintJob;
/** Tatáž úloha znovu (`reprint`). */
export const retryPrintJob = printJobs.retryPrintJob;
/** Zkusit znovu po neúspěchu — podle toho, jestli úloha vznikla. */
export const retryFailedPrintJob = printJobs.retryFailedPrintJob;

/**
 * Smí tahle stránka tisknout na účtenkovou tiskárnu? `canPrintPos()`
 * s adresou API stránky — volající mimo `api/` základ adresy nedrží.
 *
 * @param {{available: boolean, info: object|null}} bridge  stav mostu (`nativeStore`)
 * @returns {boolean}
 */
export function pageCanPrintPos({ available, info }) {
  return canPrintPos({ available, info, apiBase: window.location.origin + API_BASE_URL });
}
