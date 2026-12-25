// Účtenka v prohlížeči (#222 U45, U49, U51): struktura ze serveru
// (`GET /_prints/…?format=receipt`, docs/prints.md § 13.9) → řádky, které
// kreslí `components/receipt/ReceiptView.svelte`. Bez DOM a bez sítě.
//
// Účtenka je táž jako na tiskárně — stejné prvky ve stejném pořadí. Liší se
// jen tím, co prohlížeč neumí nebo nepotřebuje: ořez a zásuvka se
// vynechají, posun papíru na konci taky (U51), QR kód se vypíše jako text.
// Písmo je proporcionální, takže šířku řádku neurčuje počet znaků, ale
// zalamování v CSS; odsazení mezerami na začátku řádku se proto převádí na
// odsazení bloku.

/** Šířka papíru v mm → okraj, se kterým se obsah vejde do tiskové plochy. */
const PAPERS = {
  80: { width: 80, margin: 4, large: 1.4, huge: 1.8 },
  58: { width: 58, margin: 5, large: 1.2, huge: 1.6 },
};
export const RECEIPT_WIDTH_DEFAULT = 80;

/** Chyby endpointu tisku, které opakování nespraví (docs/rest-api.md). */
const GONE_CODES = ['RECORD_NOT_FOUND', 'PRINT_NOT_AVAILABLE', 'PRINT_DATA_MISSING', 'PRINT_NOT_FOUND', 'PRINT_FORMAT_UNSUPPORTED'];

/** Řádků posunu papíru nejvýš — víc je chyba šablony, ne prázdná obrazovka. */
const MAX_FEED = 10;

/**
 * Rozměry účtenky pro šířku papíru z nastavení kasy.
 *
 * Tisková plocha účtenkové tiskárny je užší než papír (u 80 mm asi 72 mm,
 * u 58 mm asi 48 mm), proto má účtenka okraj `margin` z obou stran.
 * `large` a `huge` jsou násobky písma pro dvojitou šířku nebo výšku a pro
 * obojí: na úzkém papíře menší, aby se řádek Celkem vešel i s částkou
 * v desítkách tisíc.
 *
 * @param {number|string|null|undefined} width  šířka papíru v mm; neznámá = 80
 * @returns {{width: number, margin: number, printable: number, large: number, huge: number}}
 */
export function receiptPaper(width) {
  const paper = PAPERS[Number(width)] ?? PAPERS[RECEIPT_WIDTH_DEFAULT];
  return { ...paper, printable: paper.width - 2 * paper.margin };
}

/**
 * Hodnota vpravo, která se nesmí zlomit: částka, číslo, datum, procento —
 * číslice s oddělovači, případně se znaménkem a značkou měny. Všechno
 * ostatní (jméno, IBAN, číslo dokladu s písmeny) se na úzkém papíře smí
 * zalomit, jinak by vyjelo z účtenky.
 */
export function isAmountLike(text) {
  const value = String(text ?? '').trim();
  return /\d/.test(value) && /^[+\-−]?[\d\s.,:/%]+(\s?(\p{L}{1,3}\.?|[€$£]))?$/u.test(value);
}

function sizeOf(element) {
  const wide = Number(element.size?.w) >= 2;
  const tall = Number(element.size?.h) >= 2;
  if (wide && tall) return 'huge';
  return wide || tall ? 'large' : 'normal';
}

function styleOf(element) {
  return { bold: element.bold === true, size: sizeOf(element), small: element.font === 'small' };
}

/** Text bez mezer na začátku a jejich počet — odsazení kreslí CSS. */
function indented(text) {
  const value = String(text ?? '');
  const trimmed = value.replace(/^ +/, '');
  return { text: trimmed, indent: value.length - trimmed.length };
}

function rowOf(element) {
  switch (element?.type) {
    case 'text': {
      const align = ['center', 'right'].includes(element.align) ? element.align : 'left';
      const { text, indent } = indented(element.text);
      return { kind: 'text', text, align, indent: align === 'left' ? indent : 0, ...styleOf(element) };
    }
    case 'row': {
      const { text, indent } = indented(element.left);
      const right = element.right == null || String(element.right) === '' ? null : String(element.right);
      return { kind: 'row', left: text, right, indent, rightWraps: right !== null && !isAmountLike(right), ...styleOf(element) };
    }
    case 'line': {
      const style = element.char === '=' ? 'double' : element.char === '-' || element.char == null ? 'dashed' : 'solid';
      return { kind: 'line', style };
    }
    case 'feed': {
      const lines = Math.trunc(Number(element.lines));
      return { kind: 'feed', lines: Math.min(MAX_FEED, Math.max(1, Number.isFinite(lines) ? lines : 1)) };
    }
    case 'qr':
      // Žádná účtenka dnes QR nenese; data se vypíšou jako u tiskárny bez téhle funkce (U51).
      return { kind: 'text', text: String(element.data ?? ''), align: 'center', indent: 0, bold: false, size: 'normal', small: false };
    case 'cut':
    case 'drawer':
      return null;
    default:
      return undefined;
  }
}

/**
 * Prvky struktury účtenky → řádky pro vykreslení.
 *
 * Neznámý prvek se přeskočí a jeho typ se vrátí v `unknown` — volající ho
 * zapíše do konzole (novější server, starší stránka). Posun papíru na konci
 * účtenky se zahodí: patří ořezu, ne obsahu.
 *
 * @param {unknown} elements  `elements` ze struktury účtenky
 * @returns {{rows: object[], unknown: string[]}}
 */
export function receiptRows(elements) {
  const rows = [];
  const unknown = [];
  for (const element of Array.isArray(elements) ? elements : []) {
    const row = rowOf(element);
    if (row === undefined) {
      unknown.push(typeof element?.type === 'string' ? element.type : '?');
    } else if (row !== null) {
      rows.push(row);
    }
  }
  while (rows.length > 0 && rows[rows.length - 1].kind === 'feed') rows.pop();
  return { rows, unknown };
}

/**
 * Odpověď `fetchReceipt()` → stav náhledu účtenky.
 *
 * `unavailable` = účtenka téhle prodejky není (koš, V opravě, zmizela) —
 * opakování nepomůže; `failed` = nepovedlo se ji načíst, zkusit znovu jde.
 *
 * @param {object|null} envelope
 * @returns {{status: 'ready'|'unavailable'|'failed'|'expired', receipt: object|null}}
 */
export function receiptFromResponse(envelope) {
  if (envelope === null) return { status: 'expired', receipt: null };
  if (envelope?.success === true && Array.isArray(envelope.data?.elements)) return { status: 'ready', receipt: envelope.data };
  return { status: GONE_CODES.includes(envelope?.error?.code) ? 'unavailable' : 'failed', receipt: null };
}
