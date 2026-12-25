// Ukládání rozpracovaného prodeje (#222 D6, D7, U14, U15, U17) — stav prodeje
// na obrazovce a jeho přechody jako čisté funkce, plus tenká smyčka, která
// je pouští proti serveru. Žádný DOM; síť a časovače dostává smyčka zvenku.
//
// Pravidla:
//  - ukládá se vždy celý prodej s revizí, ze které okno vychází;
//  - běží nejvýš jedno uložení, co se mezitím změní, jde dalším;
//  - výpadek prodej nezastaví: stav je „neuloženo“, smyčka to zkouší znovu
//    a obsluha pokračuje;
//  - novější revizi na serveru okno nepřepíše — převezme stav ze serveru
//    a řekne to (`notice`);
//  - řádky, které server odmítl, zůstávají na obrazovce a čekají na opravu;
//    opakovaně se neposílají;
//  - zdroj dat jen ke čtení se neukládá opakovaně;
//  - dokončený (zaplacený) prodej se neukládá a nemění — obrazovka ukáže
//    výsledek úhrady a další řádek začne nový prodej (U34, U39).
//
// Stav prodeje:
//   uuid, register  — prodej a kasa, které patří
//   revision        — poslední revize potvrzená serverem; 0 = server ho nezná
//   rows            — řádky na obrazovce (saleRows.js)
//   savedRows       — řádky, jak je naposledy potvrdil server
//   sending         — řádky právě odesílané, jinak `null`
//   failures        — počet neúspěšných pokusů v řadě
//   problem         — `null` | 'offline' | 'readOnly' | 'rejected'
//   details         — chyby polí od serveru u `rejected`
//   notice          — `null` | 'conflict' | 'missing' | 'done' | 'payConflict': co říct obsluze
//   payables        — částky k úhradě potvrzeného stavu ze serveru (U30), jinak `null`;
//                     platí jen pro `savedRows` — rozepsaný prodej je nemá
//   done            — `null` = rozpracovaný; `{result}` = dokončený, `result` je
//                     výsledek úhrady, nebo `null`, dokud ho obrazovka nenačte z `open`
import { fromServerRows, reconcileRows, sameRows, toSaveRows } from './saleRows.js';

export const PROBLEM_OFFLINE = 'offline';
export const PROBLEM_READ_ONLY = 'readOnly';
export const PROBLEM_REJECTED = 'rejected';

export const NOTICE_CONFLICT = 'conflict';
export const NOTICE_MISSING = 'missing';
export const NOTICE_DONE = 'done';
/** Úhrada neprošla: prodej se změnil, nebo server počítá jinou částku (U35). */
export const NOTICE_PAY_CONFLICT = 'payConflict';

/** Prodleva před dalším pokusem po výpadku, podle počtu neúspěchů v řadě. */
export const RETRY_DELAYS_MS = [2000, 5000, 10000, 30000];

/** Nový prázdný prodej — na serveru vznikne až prvním uložením (U13). */
export function newSale(uuid, register) {
  return {
    uuid,
    register,
    revision: 0,
    rows: [],
    savedRows: [],
    sending: null,
    failures: 0,
    problem: null,
    details: [],
    notice: null,
    payables: null,
    done: null,
  };
}

/** Prodej ve stavu, jak ho potvrdil server. */
function confirmedSale(state, sale, notice = null) {
  const rows = fromServerRows(sale.rows);
  return {
    ...newSale(state.uuid, state.register),
    revision: Number(sale.revision),
    rows,
    savedRows: rows,
    notice,
    payables: sale.payables ?? null,
  };
}

/**
 * Výsledek úhrady ze serveru (`sale.paid`) → tvar pro obrazovku, částka
 * v haléřích. `receivedMinor` zná jen okno, které platilo (přijatá hotovost
 * se neukládá — D10).
 *
 * @param {{docId: number, docNumber: ?string, method: string, amount: number, completedAt: ?string}} paid
 * @param {number|null} [receivedMinor]
 */
export function paidResult(paid, receivedMinor = null) {
  return {
    docId: Number(paid.docId),
    docNumber: paid.docNumber ?? null,
    method: String(paid.method),
    amountMinor: Math.round(Number(paid.amount) * 100),
    completedAt: paid.completedAt ?? null,
    receivedMinor,
  };
}

/**
 * Dokončený prodej: řádky už nejsou, obrazovka ukazuje výsledek. Bez
 * výsledku (`paid` chybí) ho obrazovka načte operací `open`.
 *
 * @param {object} state
 * @param {object|null} [paid]           `sale.paid` ze serveru
 * @param {number|null} [receivedMinor]  přijatá hotovost, zná-li ji okno
 */
export function doneSale(state, paid = null, receivedMinor = null) {
  return {
    ...newSale(state.uuid, state.register),
    revision: state.revision,
    done: { result: paid === null ? null : paidResult(paid, receivedMinor) },
  };
}

/** Úhrada skončila konfliktem: platí stav ze serveru a obsluha to ví (U35). */
export function adoptPayConflict(state, sale) {
  return confirmedSale(state, sale ?? { rows: [], revision: state.revision }, NOTICE_PAY_CONFLICT);
}

/** Je prodej dokončený (zaplacený)? */
export function isDone(state) {
  return state.done !== null;
}

/** Nese odpověď serveru o dokončeném prodeji i jeho prodejku? */
function hasReceipt(sale) {
  return sale?.paid !== null && sale?.paid !== undefined && sale.paid.docId !== null && sale.paid.docId !== undefined;
}

function samePayables(a, b) {
  return JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
}

/** Obsluha změnila řádky. Odmítnuté řádky tím dostávají novou šanci. */
export function withRows(state, rows) {
  if (rows === state.rows) return state;
  const rejected = state.problem === PROBLEM_REJECTED;
  return { ...state, rows, problem: rejected ? null : state.problem, details: rejected ? [] : state.details };
}

/** Obsluha vzala hlášku na vědomí. */
export function dismissNotice(state) {
  return state.notice === null ? state : { ...state, notice: null };
}

/** Obsluha chce uložení zkusit znovu, i když zdroj dat byl jen ke čtení. */
export function retrySave(state) {
  return state.problem === PROBLEM_READ_ONLY ? { ...state, problem: null } : state;
}

/**
 * Indexy řádků, které server při posledním uložení odmítl — z cest chyb
 * `rows.<index>.<pole>`. Platí, dokud obsluha řádky nezmění (`withRows`
 * odmítnutí ruší), takže indexy sedí na řádky na obrazovce.
 *
 * @returns {Set<number>}
 */
export function rejectedRowIndexes(state) {
  const indexes = new Set();
  if (state.problem !== PROBLEM_REJECTED) return indexes;
  for (const detail of state.details) {
    const match = /^rows\.(\d+)(\.|$)/.exec(String(detail?.field ?? ''));
    if (match) indexes.add(Number(match[1]));
  }
  return indexes;
}

/** Liší se obrazovka od toho, co potvrdil server? */
export function isDirty(state) {
  return !sameRows(state.rows, state.savedRows);
}

/** Je teď co odeslat? */
export function shouldSave(state) {
  if (state.done !== null || state.sending !== null || !isDirty(state)) return false;
  return state.problem !== PROBLEM_REJECTED && state.problem !== PROBLEM_READ_ONLY;
}

/**
 * Stav ukládání pro obrazovku:
 * `saved` | `saving` | `unsaved` (výpadek, zkouší se znovu) | `readOnly` | `rejected`.
 */
export function saveStatus(state) {
  if (state.problem === PROBLEM_READ_ONLY) return 'readOnly';
  if (state.problem === PROBLEM_REJECTED) return 'rejected';
  if (state.problem === PROBLEM_OFFLINE) return 'unsaved';
  return state.sending !== null || isDirty(state) ? 'saving' : 'saved';
}

/** Kdy zkusit uložit znovu. */
export function retryDelay(failures) {
  const index = Math.min(Math.max(failures, 1), RETRY_DELAYS_MS.length) - 1;
  return RETRY_DELAYS_MS[index];
}

/**
 * Začátek uložení: zapamatuje si odesílané řádky a vrátí tělo operace `save`.
 *
 * @returns {{state: object, request: {sale: string, register: number, revision: number, rows: Array<object>}}}
 */
export function beginSave(state) {
  return {
    state: { ...state, sending: state.rows },
    request: { sale: state.uuid, register: state.register, revision: state.revision, rows: toSaveRows(state.rows) },
  };
}

/**
 * Proč uložení neprošlo: zdroj dat jen ke čtení, odmítnutý vstup, nebo
 * výpadek (síť, chyba serveru, vypršelé přihlášení — `null` z klienta).
 *
 * @param {{success: boolean, error?: {code?: string}}|null} envelope
 */
export function failureKind(envelope) {
  const code = envelope?.error?.code ?? '';
  if (code === 'DS_READ_ONLY') return PROBLEM_READ_ONLY;
  if (code === 'MINI_APP_INVALID') return PROBLEM_REJECTED;
  return PROBLEM_OFFLINE;
}

/**
 * Konec uložení: odpověď operace `save` → nový stav.
 *
 * @param {object} state      stav v okamžiku odpovědi (řádky se mezitím mohly změnit)
 * @param {{success: boolean, data?: object, error?: object}|null} envelope
 * @param {() => string} newUuid  UUID pro nový prodej, když tenhle na serveru skončil
 */
export function finishSave(state, envelope, newUuid) {
  const sent = state.sending ?? state.rows;
  const idle = { ...state, sending: null };

  if (!envelope || envelope.success !== true) {
    const problem = failureKind(envelope);
    return {
      ...idle,
      problem,
      failures: problem === PROBLEM_OFFLINE ? state.failures + 1 : 0,
      details: problem === PROBLEM_REJECTED ? (envelope?.error?.details ?? []) : [],
    };
  }

  const data = envelope.data ?? {};
  switch (data.status) {
    case 'saved': {
      const server = fromServerRows(data.sale?.rows);
      return {
        ...idle,
        revision: Number(data.sale?.revision ?? state.revision),
        rows: reconcileRows(state.rows, sent, server),
        savedRows: server,
        failures: 0,
        problem: null,
        details: [],
        payables: data.sale?.payables ?? null,
      };
    }
    case 'conflict':
      // Prodej změnilo jiné okno: jeho stav platí, místní změny ne (U15).
      return confirmedSale(state, data.sale ?? { rows: [], revision: state.revision }, NOTICE_CONFLICT);
    case 'missing':
      return { ...newSale(newUuid(), state.register), notice: NOTICE_MISSING };
    case 'done':
      // Prodej je zaplacený (jiné okno, nebo úhrada, o které tohle okno
      // neví): obrazovka načte výsledek, řádky už neplatí.
      return doneSale(state);
    default:
      // Odpověď, které okno nerozumí, není potvrzení — zkusí to znovu.
      return { ...idle, problem: PROBLEM_OFFLINE, failures: state.failures + 1 };
  }
}

/**
 * Prodej z operace `open` — při otevření kasy i při pravidelné obnově.
 * Rozepsané změny a běžící uložení mají přednost: ty srovná `save`.
 *
 * @param {object} state
 * @param {{uuid: string, state: string, revision?: number, rows?: Array<object>}|null} sale
 * @param {() => string} newUuid
 */
export function adoptOpened(state, sale, newUuid) {
  if (state.sending !== null || isDirty(state)) return state;
  if (state.done !== null && state.done.result !== null) return state;
  if (sale === null || sale === undefined) {
    // Server prodej nezná: buď ještě nevznikl, nebo ho zrušilo jiné okno či úklid.
    return state.revision === 0 ? state : { ...newSale(newUuid(), state.register), notice: NOTICE_MISSING };
  }
  if (sale.state !== 'open') {
    // Dokončený prodej se otevře s výsledkem, ne jako prázdný (U34) — i po
    // obnovení stránky. Bez prodejky (nemělo by nastat) začíná nový.
    if (hasReceipt(sale)) return doneSale(state, sale.paid);
    return { ...newSale(newUuid(), state.register), notice: state.revision === 0 ? null : NOTICE_DONE };
  }
  if (state.done !== null) {
    // Okno čekalo na výsledek, ale prodej je rozpracovaný: platí server.
    return confirmedSale(state, sale);
  }
  if (Number(sale.revision) === state.revision) {
    // Částky k úhradě se mění i bez změny řádků (terminál pokladny, kasa).
    return samePayables(state.payables, sale.payables) ? state : { ...state, payables: sale.payables ?? null };
  }
  // První otevření (obnovená stránka) hlášku nechce, změna za běhu ano.
  return confirmedSale(state, sale, state.revision === 0 ? null : NOTICE_CONFLICT);
}

/**
 * Obnova zjistila, že kasa přestala být k prodeji (`open` odmítlo vstup):
 * má obrazovka odejít na výběr kasy? Jen s prázdným prodejem. Řádky na
 * obrazovce zůstávají a důvod řekne uložení (D7); výsledek zaplaceného
 * prodeje zůstává, dokud obsluha nezačne nový — částku k vrácení nesmí
 * vzít archivace kasy (U44).
 *
 * @param {object} state
 * @param {{success?: boolean, error?: {code?: string}}|null|undefined} envelope  odpověď `open`
 */
export function leavesRegister(state, envelope) {
  if (envelope?.success !== false || envelope.error?.code !== 'MINI_APP_INVALID') return false;
  return state.done === null && state.rows.length === 0 && !isDirty(state);
}

/** Je na serveru co rušit? Prodej, který server nezná, stačí zahodit v okně. */
export function needsServerCancel(state) {
  return state.done === null && state.revision > 0;
}

/**
 * Smyčka ukládání: drží nejvýš jedno uložení, po výpadku to zkouší znovu.
 *
 * @param {object} options
 * @param {(operation: string, body: object) => Promise<object|null>} options.write  `api.write` miniaplikace
 * @param {() => object} options.getState
 * @param {(state: object) => void} options.setState
 * @param {() => string} options.newUuid
 * @param {(fn: () => void, ms: number) => unknown} [options.setTimer]
 * @param {(handle: unknown) => void} [options.clearTimer]
 */
export function createSaveLoop({ write, getState, setState, newUuid, setTimer = setTimeout, clearTimer = clearTimeout }) {
  let running = null;
  let timer = null;
  let stopped = false;

  function clear() {
    if (timer !== null) {
      clearTimer(timer);
      timer = null;
    }
  }

  /** Uloží, je-li co a nic neběží. Volá se po každé změně řádků. */
  function poke() {
    if (stopped || running !== null) return;
    clear();
    const state = getState();
    if (!shouldSave(state)) return;

    const { state: saving, request } = beginSave(state);
    setState(saving);
    // Odeslání odchází hned — obrazovka nesmí mezi změnou a uložením zavřít okno bez pokusu.
    let sent;
    try {
      sent = Promise.resolve(write('save', request));
    } catch (error) {
      sent = Promise.reject(error);
    }
    running = sent
      .catch(() => ({ success: false, error: { code: 'NETWORK_ERROR' } }))
      .then((envelope) => {
        running = null;
        if (stopped) return;
        const current = getState();
        // Prodej mezitím nahradil jiný (zrušení, přepnutí kasy): odpověď už nikomu nepatří.
        if (current.uuid !== request.sale || current.sending === null) return;
        const next = finishSave(current, envelope, newUuid);
        setState(next);
        if (next.problem === PROBLEM_OFFLINE) {
          timer = setTimer(() => {
            timer = null;
            poke();
          }, retryDelay(next.failures));
        } else {
          poke();
        }
      });
  }

  return {
    poke,
    /** Čeká na běžící uložení (před zrušením prodeje a přepnutím kasy). */
    settled: () => running ?? Promise.resolve(),
    /** Čeká se na další pokus po výpadku? */
    waiting: () => timer !== null,
    stop() {
      stopped = true;
      clear();
    },
  };
}
