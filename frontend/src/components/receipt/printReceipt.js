// Tisk účtenky přes dialog prohlížeče (#222 U47–U50): tatáž `ReceiptView`
// a tentýž `receipt.css` jako na obrazovce, jen ve vlastním dokumentu
// skrytého rámu (`utils/browserPrint.js`). List má šířku papíru a výšku
// účtenky.

import { flushSync, mount, unmount } from 'svelte';
import ReceiptView from './ReceiptView.svelte';
import receiptCss from './receipt.css?inline';
import { printInFrame } from '../../utils/browserPrint.js';
import { receiptPaper } from '../../utils/receiptRows.js';

/**
 * @param {object} input
 * @param {object} input.receipt   účtenka jako struktura (`fetchReceipt()`)
 * @param {number} input.width     šířka papíru v mm (80 / 58)
 * @param {string|null} [input.title]  název dokumentu — číslo prodejky (U50)
 * @returns {Promise<{ok: boolean}>}  `ok` = dialog tisku se otevřel
 */
export function printReceiptInBrowser({ receipt, width, title = null }) {
  const paper = receiptPaper(width);
  let view = null;
  return printInFrame({
    title: String(title || receipt?.title || ''),
    lang: String(receipt?.language ?? ''),
    css: receiptCss,
    widthMm: paper.width,
    render(body) {
      view = mount(ReceiptView, { target: body, props: { receipt, width: paper.width } });
      flushSync();
      return body.querySelector('.shpd-receipt');
    },
    destroy() {
      if (view !== null) unmount(view);
    },
  });
}
