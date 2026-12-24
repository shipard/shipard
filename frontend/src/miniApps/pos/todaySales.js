// Dnešní prodeje kasy (#222 U42) — čtení odpovědi operace `sales` a co
// s prodejem jde udělat. Bez DOM a bez sítě.
import { toMinor } from './money.js';

/** Viewer prodejek v hlavní aplikaci — tam se prodejka otevírá a stornuje. */
export const RECEIPTS_VIEWER = 'docs.cashRegister.heads';

export const RECEIPT_OK = 'ok';
const RECEIPT_STATES = ['ok', 'cancelled', 'deleted', 'edited', 'missing'];
/** Stav prodejky → styl štítku (`Badge`); V pořádku štítek nemá. */
const RECEIPT_BADGES = { cancelled: 'cancelled', deleted: 'trash', edited: 'edit', missing: 'warning' };

/**
 * Odpověď operace `sales` → stav dialogu.
 *
 * @param {object|null} envelope
 * @returns {{status: 'ready'|'failed'|'expired', sales: object[], more: boolean}}
 */
export function salesFromResponse(envelope) {
  if (envelope === null) return { status: 'expired', sales: [], more: false };
  if (envelope?.success !== true || !Array.isArray(envelope.data?.sales)) return { status: 'failed', sales: [], more: false };
  return {
    status: 'ready',
    sales: envelope.data.sales.filter((sale) => typeof sale?.uuid === 'string').map(saleFromServer),
    more: envelope.data.more === true,
  };
}

function saleFromServer(sale) {
  const docId = Number.isInteger(sale.docId) && sale.docId > 0 ? sale.docId : null;
  return {
    uuid: sale.uuid,
    time: saleTime(sale.completedAt),
    docId,
    docNumber: typeof sale.docNumber === 'string' && sale.docNumber !== '' ? sale.docNumber : null,
    amountMinor: toMinor(sale.amount ?? 0),
    method: sale.method === 'card' ? 'card' : 'cash',
    // Stav, kterému okno nerozumí, není V pořádku — tisknout se nenabízí.
    receipt: RECEIPT_STATES.includes(sale.receipt) ? sale.receipt : 'edited',
  };
}

/** Čas prodeje `HH:mm` z místního času zdroje dat (`Y-m-d H:i:s`). */
export function saleTime(completedAt) {
  const match = /^\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2})/.exec(String(completedAt ?? ''));
  return match === null ? '' : match[1];
}

/** Styl štítku stavu prodejky, `null` = bez štítku (V pořádku). */
export function receiptBadge(sale) {
  return RECEIPT_BADGES[sale?.receipt] ?? null;
}

/** Účtenku jde vytisknout jen z prodejky V pořádku — tisk jiný stav odmítne. */
export function canPrintSale(sale) {
  return sale?.docId != null && sale.receipt === RECEIPT_OK;
}

/** V Shipardu jde otevřít každá prodejka, která existuje — i stornovaná a v koši. */
export function canOpenSale(sale) {
  return sale?.docId != null;
}
