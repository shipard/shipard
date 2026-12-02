// Náhrada balíku `entities` v sestavení aplikace (alias ve `vite.config.js`,
// #192): prohlížeč umí entity dekódovat sám — ušetří ~75 kB mapy entit.
// Z balíku bere jen `markdown-it`, a to právě tyto dva exporty; nová
// závislost, která by chtěla jiné, sestavení shodí — pak alias zúžit.
const ta = typeof document !== 'undefined' ? document.createElement('textarea') : null;

export function decodeHTML(s) {
  if (!ta || s.indexOf('&') < 0) return s;
  ta.innerHTML = s;
  return ta.value;
}

export const decodeHTMLStrict = decodeHTML;
