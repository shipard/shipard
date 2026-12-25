// Co se stane samo po zaplacení (#222 U40, U41, U47, U48): tisk účtenky
// u kasy s tiskem Vždy a otevření pokladní zásuvky po hotovosti.
//
// **Cesta tisku** (U47, `receiptPrintPath()`): zařízení, které smí tisknout
// na účtenkovou tiskárnu, tiskne tiskovou úlohou přes most nativní aplikace;
// obyčejný prohlížeč dialogem systému; nativní aplikace bez účtenkové
// tiskárny netiskne — systémový dialog v ní nefunguje. Zásuvka jde jen
// tiskovou úlohou (U51).
//
// **Jednou za prodej.** Automatika patří oknu, které platilo: značku
// „tenhle prodej platím“ zapíše do paměti prohlížeče **před** odesláním
// úhrady a před prvním pokusem o tisk ji promění na „vyřízeno“. Obnovená
// stránka po ztracené odpovědi tak účtenku vytiskne (jednou), obnovená
// stránka po zaplacení už ne, a okno, které se o zaplacení jen dozvědělo,
// netiskne vůbec. Bez paměti prohlížeče platí totéž jen pro otevřené okno.

/** Tisk účtenky prodejky (docs/prints.md § 13). */
export const RECEIPT_PRINT_ID = 'docs.cashRegister.receiptPos';
export const RECEIPT_PRINT_ALWAYS = 'always';
/** Klíč paměti prohlížeče (s příponou zdroje dat — `posStorageKey()`). */
export const AFTER_PAY_KEY = 'shpd_pos_afterpay';
/** Kolik posledních prodejů si značky pamatují. */
export const AFTER_PAY_KEEP = 10;

const STARTED = 'started';
const CLAIMED = 'claimed';
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** Cesty tisku účtenky (U47). */
export const PRINT_PATH_JOB = 'job';
export const PRINT_PATH_BROWSER = 'browser';
export const PRINT_PATH_NONE = 'none';

/**
 * Kudy tahle stránka tiskne účtenku.
 *
 * @param {object} input
 * @param {boolean} input.bridge    je na stránce most nativní aplikace (i simulace)?
 * @param {boolean} input.posPrint  smí stránka tisknout na účtenkovou tiskárnu (`canPrintPos()`)
 * @returns {'job'|'browser'|'none'}
 */
export function receiptPrintPath({ bridge, posPrint }) {
  if (posPrint) return PRINT_PATH_JOB;
  return bridge ? PRINT_PATH_NONE : PRINT_PATH_BROWSER;
}

/**
 * Co po zaplacení spustit: `print` je cesta tisku, kterou účtenka vyjde
 * sama (`null` = nevyjde), `drawer` zásuvka.
 *
 * @param {object} input
 * @param {{receiptPrint?: string, openDrawer?: boolean}|null} input.register  kasa z `open`
 * @param {{docId?: number|null, method?: string}|null} input.result           výsledek úhrady
 * @param {'job'|'browser'|'none'} input.printPath  cesta tisku stránky (`receiptPrintPath()`)
 * @returns {{print: 'job'|'browser'|null, drawer: boolean}}
 */
export function afterPayPlan({ register, result, printPath }) {
  const printable = printPath === PRINT_PATH_JOB || printPath === PRINT_PATH_BROWSER;
  if (!printable || register == null || result == null || !(result.docId > 0)) return { print: null, drawer: false };
  return {
    print: register.receiptPrint === RECEIPT_PRINT_ALWAYS ? printPath : null,
    // Zásuvku otevírá tiskárna — přes dialog systému to nejde (U51).
    drawer: printPath === PRINT_PATH_JOB && register.openDrawer === true && result.method === 'cash',
  };
}

/** Tisková úloha účtenky prodejky. */
export function receiptPrintRequest(docId) {
  return { kind: 'print', printId: RECEIPT_PRINT_ID, recordId: docId, role: 'receipt' };
}

/** Tisková úloha, která otevře zásuvku. */
export function drawerRequest() {
  return { kind: 'drawer', role: 'receipt' };
}

/** Značky z uloženého textu; cokoli jiného než očekávaný tvar = žádné. */
export function parseMarks(text) {
  if (typeof text !== 'string' || text === '') return [];
  try {
    const marks = JSON.parse(text);
    if (!Array.isArray(marks)) return [];
    return marks
      .filter((mark) => typeof mark?.uuid === 'string' && UUID_PATTERN.test(mark.uuid) && (mark.state === STARTED || mark.state === CLAIMED))
      .map((mark) => ({ uuid: mark.uuid, state: mark.state }))
      .slice(-AFTER_PAY_KEEP);
  } catch {
    return [];
  }
}

function withMark(marks, uuid, state) {
  return [...marks.filter((mark) => mark.uuid !== uuid), { uuid, state }].slice(-AFTER_PAY_KEEP);
}

/**
 * Okno začíná platit prodej. Vyřízený prodej značku nemění — opakovaná
 * úhrada téhož prodeje vrací tutéž prodejku a tisknout se znovu nemá.
 *
 * @param {object[]} marks
 * @param {string} uuid
 * @returns {object[]}
 */
export function markStarted(marks, uuid) {
  if (!UUID_PATTERN.test(String(uuid))) return marks;
  return marks.some((mark) => mark.uuid === uuid && mark.state === CLAIMED) ? marks : withMark(marks, uuid, STARTED);
}

/**
 * Smí okno po zaplacení spustit automatiku? Jen jednou a jen okno, které
 * prodej platilo — podle značky, nebo protože úhradu právě samo dokončilo
 * (`own`, pro prohlížeč bez paměti).
 *
 * @param {object[]} marks
 * @param {string} uuid
 * @param {{own?: boolean}} [options]
 * @returns {{claimed: boolean, marks: object[]}}
 */
export function claim(marks, uuid, { own = false } = {}) {
  const mark = marks.find((entry) => entry.uuid === uuid) ?? null;
  if (mark?.state === CLAIMED) return { claimed: false, marks };
  if (mark === null && !own) return { claimed: false, marks };
  return { claimed: true, marks: withMark(marks, uuid, CLAIMED) };
}

/**
 * Značky nad úložištěm prohlížeče. Úložiště, které nejde číst nebo psát,
 * automatiku nezastaví — jen ji omezí na otevřené okno.
 *
 * @param {{getItem: Function, setItem: Function}|null} storage
 * @param {string} key
 */
export function createAfterPayMarks(storage, key) {
  // Záloha pro prohlížeč bez paměti: co okno vyřídilo, podruhé nespustí.
  let fallback = [];

  function read() {
    try {
      const stored = parseMarks(storage?.getItem(key) ?? '');
      return stored.length > 0 ? stored : fallback;
    } catch {
      return fallback;
    }
  }

  function write(marks) {
    fallback = marks;
    try {
      storage?.setItem(key, JSON.stringify(marks));
    } catch {
      // noop — platí záloha v okně
    }
  }

  return {
    /** Před odesláním úhrady. */
    started(uuid) {
      write(markStarted(read(), uuid));
    },
    /** Před prvním pokusem o tisk nebo zásuvku; `true` = spustit. */
    claim(uuid, options) {
      const result = claim(read(), uuid, options);
      if (result.claimed) write(result.marks);
      return result.claimed;
    },
  };
}
