// Úhrada prodeje (#222 U29–U35) — stav obrazovky úhrady a jeho přechody jako
// čisté funkce, plus tenký běh, který je pouští proti serveru. Žádný DOM;
// síť a časovače dostává běh zvenku.
//
// Pravidla:
//  - částku k úhradě dává server pro každý způsob zvlášť (`payables` prodeje);
//    obrazovka zaokrouhlení nepočítá a platí jen uložený prodej;
//  - Přijato je nepovinné: prázdné = přesná částka, menší než částka nejde;
//  - úhrada nese revizi a částku, kterou obsluha viděla — tělo volání se
//    složí jednou a **opakuje se beze změny**;
//  - dokud obrazovka neví, jak úhrada dopadla, je zamčená (U34): prodej
//    nejde změnit, zrušit ani opustit. Bez odpovědi (výpadek, `busy`) se
//    posílá totéž volání znovu — server dokončenému prodeji vrátí tutéž
//    prodejku; když server odpověděl chybou, zeptá se obrazovka na prodej
//    operací `open` (transakce úhrady je buď celá, nebo nic).
//
// Stav úhrady:
//   method    — 'cash' | 'card'
//   received  — rozepsané Přijato (text číselné klávesnice), jen u hotovosti
//   phase     — 'choosing' | 'sending' | 'verifying' | 'failed'
//   failures  — počet pokusů bez výsledku v řadě
//   request   — tělo operace `pay`, od prvního odeslání neměnné
//   problem   — u `failed`: 'server' | 'readOnly'
import { fromMinor, parseScaled, toMinor } from './money.js';
import { RETRY_DELAYS_MS, isDirty } from './saleSync.js';

export const METHOD_CASH = 'cash';
export const METHOD_CARD = 'card';

export const PAY_CHOOSING = 'choosing';
export const PAY_SENDING = 'sending';
export const PAY_VERIFYING = 'verifying';
export const PAY_FAILED = 'failed';

/** Nejvíc rychlých bankovek na obrazovce. */
export const MAX_QUICK_NOTES = 4;

/** Největší Přijato v haléřích (číselná klávesnice: 7 číslic před čárkou). */
const MAX_RECEIVED_MINOR = 999_999_999;

/**
 * Způsoby úhrady kasy pro obrazovku — v pořadí hotově, kartou. Kartu, kterou
 * kasa přijímá, ale platit jí nejde, nese s důvodem (U32).
 *
 * @param {{payCash: boolean, payCard: boolean, cardRefusal: ?string}} register  kasa z operace `open`
 * @param {object|null} payables  částky k úhradě prodeje ze serveru, nebo `null` (prodej se ukládá)
 * @returns {Array<{method: string, enabled: boolean, minor: number|null, reason: string|null}>}
 */
export function paymentMethods(register, payables) {
  const methods = [];
  if (register?.payCash) {
    const cash = payables?.cash ?? null;
    methods.push({ method: METHOD_CASH, enabled: cash === null ? true : cash.enabled === true, minor: toMinor(cash?.amount), reason: null });
  }
  if (register?.payCard) {
    const card = payables?.card ?? null;
    const reason = card === null ? (register.cardRefusal ?? null) : (card.reason ?? null);
    methods.push({
      method: METHOD_CARD,
      enabled: card === null ? reason === null : card.enabled === true,
      minor: toMinor(card?.amount),
      reason,
    });
  }
  return methods;
}

/** Způsob, kterým úhrada začne, když ho obsluha nevybrala: první, který jde použít. */
export function defaultMethod(methods) {
  return (methods.find((entry) => entry.enabled) ?? methods[0])?.method ?? null;
}

/** Nová úhrada — obsluha vybírá způsob a případně zadává Přijato. */
export function openPayment(method) {
  return { method, received: '', phase: PAY_CHOOSING, failures: 0, request: null, problem: null };
}

/** Je úhrada zamčená — odesláno a výsledek není znám (U34)? */
export function isLocked(pay) {
  return pay !== null && (pay.phase === PAY_SENDING || pay.phase === PAY_VERIFYING);
}

/** Obsluha přepnula způsob úhrady; Přijato patří jen hotovosti. */
export function withMethod(pay, method) {
  if (isLocked(pay) || method === pay.method) return pay;
  return { ...pay, method, received: '', phase: PAY_CHOOSING, problem: null };
}

/** Obsluha píše Přijato. */
export function withReceived(pay, text) {
  if (isLocked(pay) || text === pay.received) return pay;
  return { ...pay, received: text };
}

/**
 * Přijato v haléřích: `null` = nezadáno (přesná částka), `NaN` = nejde přečíst.
 *
 * @returns {number|null}
 */
export function receivedMinor(pay) {
  if (pay.method !== METHOD_CASH || pay.received === '') return null;
  const minor = parseScaled(pay.received, 2);
  return minor === null || minor > MAX_RECEIVED_MINOR ? NaN : minor;
}

/**
 * Kolik vrátit: `null`, dokud Přijato není zadané nebo nestačí.
 *
 * @param {object} pay
 * @param {number|null} payableMinor  částka k úhradě v haléřích
 * @returns {number|null}
 */
export function changeDue(pay, payableMinor) {
  const received = receivedMinor(pay);
  if (received === null || Number.isNaN(received) || payableMinor === null || received < payableMinor) return null;
  return received - payableMinor;
}

/** Je Přijato zadané a nestačí (nebo nejde přečíst)? */
export function receivedTooLow(pay, payableMinor) {
  const received = receivedMinor(pay);
  if (received === null) return false;
  return Number.isNaN(received) || payableMinor === null || received < payableMinor;
}

/**
 * Rychlé bankovky: jen ty, které na částku stačí (U31), od nejmenší.
 *
 * @param {Array<number>} notes       bankovky měny kasy v celých jednotkách
 * @param {number|null} payableMinor  částka k úhradě v haléřích
 * @returns {Array<number>} hodnoty v haléřích
 */
export function quickNotes(notes, payableMinor) {
  if (payableMinor === null || !Array.isArray(notes)) return [];
  return notes
    .map((note) => toMinor(note))
    .filter((minor) => minor !== null && minor >= payableMinor)
    .sort((a, b) => a - b)
    .slice(0, MAX_QUICK_NOTES);
}

/**
 * Je prodej v okně přesně to, co potvrdil server — a dá se tedy platit (U30)?
 * Rozepsaný, právě ukládaný, odmítnutý nebo dokončený prodej platit nejde.
 */
export function isPayable(sale) {
  return (
    sale !== null &&
    sale.done === null &&
    sale.revision > 0 &&
    sale.sending === null &&
    sale.problem === null &&
    sale.rows.length > 0 &&
    !isDirty(sale) &&
    sale.payables !== null
  );
}

/** Způsob úhrady z nabídky, kterým se teď platí. */
export function chosen(pay, methods) {
  return methods.find((entry) => entry.method === pay.method) ?? null;
}

/**
 * Jde stisknout Zaplaceno? Prodej je uložený, způsob jde použít, server
 * řekl částku a Přijato je prázdné nebo stačí.
 */
export function canConfirm(pay, sale, methods) {
  if (pay === null || isLocked(pay) || !isPayable(sale)) return false;
  const method = chosen(pay, methods);
  if (method === null || !method.enabled || method.minor === null) return false;
  return !receivedTooLow(pay, method.minor);
}

/**
 * Odeslání úhrady: zamkne obrazovku a složí tělo operace `pay` — revizi
 * a částku, kterou obsluha viděla. Tělo se už nemění; opakování posílá totéž.
 *
 * @param {object} pay
 * @param {object} sale       stav prodeje (saleSync.js), `isPayable`
 * @param {number} payableMinor
 * @returns {{pay: object, request: {sale: string, register: number, revision: number, method: string, amount: number}}}
 */
export function beginPay(pay, sale, payableMinor) {
  const request = {
    sale: sale.uuid,
    register: sale.register,
    revision: sale.revision,
    method: pay.method,
    amount: fromMinor(payableMinor),
  };
  return { pay: { ...pay, phase: PAY_SENDING, failures: 0, request, problem: null }, request };
}

/**
 * Odpověď operace `pay` → co dál. Výsledek:
 *
 *  - `paid`     zaplaceno; `paid` je výsledek ze serveru
 *  - `conflict` nic nevzniklo, `sale` je stav ze serveru (U35)
 *  - `missing`  prodej server nezná
 *  - `refused`  prodejku nejde vystavit nebo vstup neprošel; `details` s důvody
 *  - `retry`    výsledek není znám — poslat totéž znovu (výpadek, `busy`)
 *  - `check`    server odpověděl chybou — zeptat se na prodej operací `open`
 *  - `failed`   server zápis odmítl a nic nevzniklo (zdroj dat jen ke čtení)
 *  - `expired`  přihlášení vypršelo (`null` z klienta)
 *
 * U `retry` a `check` zůstává úhrada zamčená ve fázi `verifying`.
 *
 * @param {object} pay
 * @param {{success: boolean, data?: object, error?: object}|null} envelope
 * @returns {{kind: string, pay: object|null, paid?: object, sale?: object, details?: Array<object>}}
 */
export function finishPay(pay, envelope) {
  const verifying = { ...pay, phase: PAY_VERIFYING, failures: pay.failures + 1 };

  if (envelope === null) return { kind: 'expired', pay: verifying };
  if (!envelope || envelope.success !== true) {
    const code = envelope?.error?.code ?? '';
    if (code === 'MINI_APP_INVALID') return { kind: 'refused', pay: null, details: envelope.error.details ?? [] };
    if (code === 'DS_READ_ONLY') return { kind: 'failed', pay: { ...pay, phase: PAY_FAILED, problem: 'readOnly' } };
    // Bez odpovědi volání mohlo proběhnout i neproběhnout: totéž znovu.
    if (code === '' || code === 'NETWORK_ERROR') return { kind: 'retry', pay: verifying };
    return { kind: 'check', pay: verifying };
  }

  const data = envelope.data ?? {};
  switch (data.status) {
    case 'paid':
      return data.sale?.paid ? { kind: 'paid', pay: null, paid: data.sale.paid } : { kind: 'check', pay: verifying };
    case 'conflict':
      return { kind: 'conflict', pay: null, sale: data.sale ?? null };
    case 'missing':
      return { kind: 'missing', pay: null };
    case 'refused':
      return { kind: 'refused', pay: null, details: data.details ?? [] };
    default:
      // `busy` (tentýž prodej právě platí jiné volání) i odpověď, které okno nerozumí.
      return { kind: 'retry', pay: verifying };
  }
}

/**
 * Prodej z operace `open`, na který se obrazovka zeptala po chybě serveru:
 * transakce úhrady je buď celá, nebo nic, takže stav prodeje říká, jak dopadla.
 *
 * @param {object} pay
 * @param {{success: boolean, data?: {sale: object|null}}|null} envelope  odpověď `open`
 * @returns {{kind: string, pay: object|null, paid?: object, sale?: object}}
 */
export function resolveCheck(pay, envelope) {
  const verifying = { ...pay, phase: PAY_VERIFYING, failures: pay.failures + 1 };
  if (envelope === null) return { kind: 'expired', pay: verifying };
  if (!envelope || envelope.success !== true) return { kind: 'retry', pay: verifying };

  const sale = envelope.data?.sale ?? null;
  if (sale === null) return { kind: 'missing', pay: null };
  if (sale.state !== 'open') {
    return sale.paid?.docId ? { kind: 'paid', pay: null, paid: sale.paid } : { kind: 'retry', pay: verifying };
  }
  if (Number(sale.revision) !== pay.request?.revision) return { kind: 'conflict', pay: null, sale };
  // Prodej je rozpracovaný v revizi, kterou obsluha platila: prodejka nevznikla.
  return { kind: 'failed', pay: { ...pay, phase: PAY_FAILED, problem: 'server' } };
}

/** Kdy poslat úhradu znovu. */
export function payRetryDelay(failures) {
  const index = Math.min(Math.max(failures, 1), RETRY_DELAYS_MS.length) - 1;
  return RETRY_DELAYS_MS[index];
}

/**
 * Indexy řádků prodeje, u kterých úhrada řekla důvod (`rows.<n>`).
 *
 * @param {Array<{field?: string}>} details
 * @returns {Set<number>}
 */
export function refusedRowIndexes(details) {
  const indexes = new Set();
  for (const detail of details ?? []) {
    const match = /^rows\.(\d+)(\.|$)/.exec(String(detail?.field ?? ''));
    if (match) indexes.add(Number(match[1]));
  }
  return indexes;
}

/**
 * Běh úhrady: pošle `pay`, bez výsledku ho opakuje a po chybě serveru se
 * zeptá na prodej. Běží nejvýš jeden; výsledek dostane obrazovka jednou.
 *
 * @param {object} options
 * @param {(body: object) => Promise<object|null>} options.send    operace `pay`
 * @param {() => Promise<object|null>} options.check               operace `open` pro tentýž prodej
 * @param {() => object|null} options.getPay
 * @param {(pay: object|null) => void} options.setPay
 * @param {(outcome: object) => void} options.onOutcome  `paid` | `conflict` | `missing` | `refused` | `failed` | `expired`
 * @param {(fn: () => void, ms: number) => unknown} [options.setTimer]
 * @param {(handle: unknown) => void} [options.clearTimer]
 */
export function createPayRun({ send, check, getPay, setPay, onOutcome, setTimer = setTimeout, clearTimer = clearTimeout }) {
  let timer = null;
  let running = false;
  let stopped = false;

  const guarded = (call) => {
    let result;
    try {
      result = Promise.resolve(call());
    } catch (error) {
      result = Promise.reject(error);
    }
    return result.catch(() => ({ success: false, error: { code: 'NETWORK_ERROR' } }));
  };

  function settle(outcome) {
    running = false;
    if (stopped) return;
    setPay(outcome.pay);
    if (outcome.kind === 'retry') {
      timer = setTimer(() => {
        timer = null;
        attempt();
      }, payRetryDelay(outcome.pay.failures));
    } else if (outcome.kind === 'check') {
      running = true;
      guarded(check).then((envelope) => settle(resolveCheck(getPay(), envelope)));
    } else {
      onOutcome(outcome);
    }
  }

  function attempt() {
    if (stopped || running) return;
    const pay = getPay();
    if (pay === null || pay.request === null) return;
    running = true;
    guarded(() => send(pay.request)).then((envelope) => settle(finishPay(getPay(), envelope)));
  }

  return {
    /** Pošle úhradu, kterou připravil `beginPay`. */
    start: attempt,
    /** Spojení je zpět: nečekat na další pokus. */
    poke() {
      if (timer === null) return;
      clearTimer(timer);
      timer = null;
      attempt();
    },
    /** Čeká se na další pokus? */
    waiting: () => timer !== null,
    stop() {
      stopped = true;
      if (timer !== null) clearTimer(timer);
      timer = null;
    },
  };
}
