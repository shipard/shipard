// Schéma dokumentu editoru Markdownu (#192 D1b, D3, D8): jen to, co umí
// uložený formát — CommonMark v rozsahu lišty, přeškrtnutí a tabulky GFM.
// Co schéma nezná (obrázek, kód, barva, velikost písma), se při vložení
// z Wordu nebo webu zahodí.
import { Schema } from 'prosemirror-model';
import { tableNodes } from 'prosemirror-tables';

// Editor píše jen H2 a H3 (D3); jiná úroveň se přiřadí k nejbližší.
export const clampLevel = (n) => (n <= 2 ? 2 : 3);

const ALIGNS = ['left', 'center', 'right'];

// Tabulky v rozsahu GFM (D8): v buňce jen řádkový text, bez slučování a šířek,
// zarovnání per sloupec. První řádek je vždy záhlaví (hlídá normalizePlugin).
const tNodes = tableNodes({
  tableGroup: 'block',
  cellContent: 'text*',
  cellAttributes: {
    align: {
      default: null,
      getFromDOM: (dom) => {
        const v = (dom.style.textAlign || dom.getAttribute('align') || '').toLowerCase();
        return ALIGNS.includes(v) ? v : null;
      },
      setDOMAttr: (v, attrs) => { if (v) attrs.style = `text-align:${v}`; },
    },
  },
});
// Sloučené buňky GFM neumí: colspan/rowspan se při čtení zahodí, chybějící
// buňky doplní fixTables z prosemirror-tables (rozklad s obsahem ve svých
// sloupcích dělá už vložení — `flattenPastedCells`).
for (const k of ['table_cell', 'table_header']) {
  const pd = tNodes[k].parseDOM[0];
  const orig = pd.getAttrs;
  tNodes[k].parseDOM = [{ ...pd, getAttrs: (dom) => ({ ...orig(dom), colspan: 1, rowspan: 1, colwidth: null }) }];
}
// Obal s vodorovným posuvem — široká tabulka roluje sama, ne celé pole.
tNodes.table.toDOM = () => ['div', { class: 'shpd-markdown__table' }, ['table', ['tbody', 0]]];

// Odkaz jen http(s) a mailto (D3); holý e-mail → mailto:, bez schématu → https://.
export function safeHref(raw) {
  const v = (raw || '').trim();
  if (v === '') return null;
  if (/^(https?:|mailto:)/i.test(v)) return v;
  if (/^[a-z][a-z0-9+.-]*:/i.test(v)) return null; // javascript:, data: …
  if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) return 'mailto:' + v;
  return 'https://' + v;
}

export const schema = new Schema({
  nodes: {
    doc: { content: 'block+' },
    paragraph: {
      content: 'inline*', group: 'block',
      parseDOM: [{ tag: 'p' }], toDOM: () => ['p', 0],
    },
    heading: {
      attrs: { level: { default: 2 } },
      content: 'text*', group: 'block', defining: true,
      parseDOM: [1, 2, 3, 4, 5, 6].map((l) => ({ tag: 'h' + l, attrs: { level: clampLevel(l) } })),
      toDOM: (n) => ['h' + n.attrs.level, 0],
    },
    blockquote: {
      content: 'block+', group: 'block', defining: true,
      parseDOM: [{ tag: 'blockquote' }], toDOM: () => ['blockquote', 0],
    },
    ordered_list: {
      content: 'list_item+', group: 'block',
      attrs: { order: { default: 1 }, tight: { default: true } },
      parseDOM: [{ tag: 'ol', getAttrs: (d) => ({ order: d.hasAttribute('start') ? +d.getAttribute('start') : 1 }) }],
      toDOM: (n) => ['ol', n.attrs.order === 1 ? {} : { start: n.attrs.order }, 0],
    },
    bullet_list: {
      content: 'list_item+', group: 'block',
      attrs: { tight: { default: true } },
      parseDOM: [{ tag: 'ul' }], toDOM: () => ['ul', 0],
    },
    list_item: {
      content: 'paragraph block*', defining: true,
      parseDOM: [{ tag: 'li' }], toDOM: () => ['li', 0],
    },
    ...tNodes,
    text: { group: 'inline' },
    hard_break: {
      inline: true, group: 'inline', selectable: false,
      parseDOM: [{ tag: 'br' }], toDOM: () => ['br'],
    },
  },
  marks: {
    strong: {
      parseDOM: [
        { tag: 'strong' },
        { tag: 'b', getAttrs: (n) => n.style.fontWeight !== 'normal' && null },
        { style: 'font-weight', getAttrs: (v) => /^(bold(er)?|[6-9]\d{2,})$/.test(v) && null },
      ],
      toDOM: () => ['strong', 0],
    },
    em: {
      parseDOM: [{ tag: 'i' }, { tag: 'em' }, { style: 'font-style=italic' }],
      toDOM: () => ['em', 0],
    },
    strike: {
      parseDOM: [{ tag: 's' }, { tag: 'del' }, { tag: 'strike' },
        { style: 'text-decoration', getAttrs: (v) => v.includes('line-through') && null }],
      toDOM: () => ['s', 0],
    },
    link: {
      attrs: { href: {}, title: { default: null } },
      inclusive: false,
      parseDOM: [{
        tag: 'a[href]',
        getAttrs: (d) => {
          const href = safeHref(d.getAttribute('href'));
          return href ? { href, title: d.getAttribute('title') } : false;
        },
      }],
      toDOM: (m) => ['a', { href: m.attrs.href, title: m.attrs.title, rel: 'noopener noreferrer' }, 0],
    },
  },
});
