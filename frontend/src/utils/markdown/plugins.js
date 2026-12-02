// Pluginy editoru Markdownu (#192 D2, D8, D16): zkratky při psaní, klávesy
// v tabulce, pravidla tvaru tabulky, zvýraznění značek Twig, zástupný text
// a úprava vloženého HTML.
import { Plugin, TextSelection } from 'prosemirror-state';
import { Decoration, DecorationSet } from 'prosemirror-view';
import { keymap } from 'prosemirror-keymap';
import {
  inputRules, wrappingInputRule, textblockTypeInputRule, InputRule, ellipsis,
} from 'prosemirror-inputrules';
import { goToNextCell, isInTable, selectedRect, addRowAfter, deleteRow } from 'prosemirror-tables';
import { schema, clampLevel } from './schema.js';
import { TWIG_TAG } from './convert.js';
import { expandSpanGrid } from './spanGrid.js';

const n = schema.nodes;
const m = schema.marks;

// ---------- Zkratky Markdownu při psaní ----------

function markRule(re, markType, delimLen) {
  return new InputRule(re, (state, match, start, end) => {
    const inner = match[2];
    const textStart = start + match[1].length;
    const tr = state.tr;
    tr.delete(textStart + delimLen + inner.length, end);
    tr.delete(textStart, textStart + delimLen);
    tr.addMark(textStart, textStart + inner.length, markType.create());
    tr.removeStoredMark(markType);
    return tr;
  });
}

export const markdownInputRules = inputRules({
  rules: [
    ellipsis,
    textblockTypeInputRule(/^(#{1,3})\s$/, n.heading, (mt) => ({ level: clampLevel(mt[1].length) })),
    wrappingInputRule(/^\s*([-+*])\s$/, n.bullet_list),
    wrappingInputRule(/^(\d+)\.\s$/, n.ordered_list, (mt) => ({ order: +mt[1] }),
      (mt, node) => node.childCount + node.attrs.order === +mt[1]),
    wrappingInputRule(/^\s*>\s$/, n.blockquote),
    markRule(/(^|[^*])\*\*([^*\s](?:[^*]*[^*\s])?)\*\*$/, m.strong, 2),
    markRule(/(^|[^*\w])\*([^*\s](?:[^*]*[^*\s])?)\*$/, m.em, 1),
    markRule(/(^|[^_\w])_([^_\s](?:[^_]*[^_\s])?)_$/, m.em, 1),
    markRule(/(^|[^~])~~([^~\s](?:[^~]*[^~\s])?)~~$/, m.strike, 2),
  ],
});

// ---------- Klávesy v tabulce ----------

// Enter v buňce = buňka pod; v posledním řádku přidá řádek, prázdný poslední
// řádek smaže a kurzor dá za tabulku.
function cellDown(state, dispatch, view) {
  if (!isInTable(state)) return false;
  const rect = selectedRect(state);
  if (!dispatch) return true;
  if (rect.bottom >= rect.map.height) {
    const tablePos = rect.tableStart - 1;
    let rowEmpty = true;
    rect.table.lastChild.forEach((cell) => { if (cell.content.size > 0) rowEmpty = false; });
    if (rowEmpty && rect.map.height > 2) {
      deleteRow(state, dispatch);
      const st = view.state;
      const after = tablePos + st.doc.nodeAt(tablePos).nodeSize;
      const target = st.doc.resolve(Math.min(after + 1, st.doc.content.size));
      view.dispatch(st.tr.setSelection(TextSelection.near(target)).scrollIntoView());
      return true;
    }
    addRowAfter(state, dispatch);
    return cellDown(view.state, view.dispatch, view);
  }
  const cellPos = rect.tableStart + rect.map.map[rect.bottom * rect.map.width + rect.left];
  const cell = state.doc.nodeAt(cellPos);
  dispatch(state.tr.setSelection(TextSelection.create(state.doc, cellPos + 1 + cell.content.size)).scrollIntoView());
  return true;
}

// Tab = další buňka; z poslední buňky přidá řádek.
function cellTab(state, dispatch, view) {
  if (!isInTable(state)) return false;
  if (goToNextCell(1)(state, dispatch)) return true;
  if (!dispatch) return true;
  addRowAfter(state, dispatch);
  goToNextCell(1)(view.state, view.dispatch);
  return true;
}

export const tableKeys = keymap({
  Tab: cellTab,
  'Shift-Tab': (state, dispatch) => (isInTable(state) ? (goToNextCell(-1)(state, dispatch), true) : false),
  Enter: cellDown,
  // Buňka GFM je jeden řádek — zalomení v ní není.
  'Shift-Enter': (state) => isInTable(state),
});

// ---------- Tvar tabulky ----------

// První řádek tabulky = záhlaví, ostatní = buňky; za tabulkou na konci
// dokumentu vždy odstavec, aby se z ní dalo odejít.
export const normalizePlugin = new Plugin({
  appendTransaction(trs, _old, state) {
    if (!trs.some((t) => t.docChanged)) return null;
    let tr = null;
    state.doc.descendants((node, pos) => {
      if (node.type !== n.table) return !node.isTextblock;
      let rowPos = pos + 1;
      node.forEach((row, _offset, rowIndex) => {
        let cellPos = rowPos + 1;
        row.forEach((cell) => {
          const want = rowIndex === 0 ? n.table_header : n.table_cell;
          if (cell.type !== want) { tr = tr || state.tr; tr.setNodeMarkup(cellPos, want, cell.attrs); }
          cellPos += cell.nodeSize;
        });
        rowPos += row.nodeSize;
      });
      return false;
    });
    const doc = tr ? tr.doc : state.doc;
    if (doc.lastChild && doc.lastChild.type === n.table) {
      tr = tr || state.tr;
      tr.insert(doc.content.size, n.paragraph.create());
    }
    return tr;
  },
});

// ---------- Značky Twig — jen zvýraznění (D16) ----------

// Zapojuje se jen v režimu šablony: jinde jsou složené závorky obyčejný text.
export const twigHighlightPlugin = new Plugin({
  props: {
    decorations(state) {
      const decorations = [];
      state.doc.descendants((node, pos) => {
        if (!node.isText) return;
        for (const mt of node.text.matchAll(TWIG_TAG)) {
          decorations.push(Decoration.inline(pos + mt.index, pos + mt.index + mt[0].length, { class: 'shpd-markdown__var' }));
        }
      });
      return DecorationSet.create(state.doc, decorations);
    },
  },
});

// ---------- Zástupný text prázdného pole ----------

export const placeholderPlugin = (text) => new Plugin({
  props: {
    decorations(state) {
      const doc = state.doc;
      if (text && doc.childCount === 1 && doc.firstChild.isTextblock && doc.firstChild.content.size === 0) {
        return DecorationSet.create(doc, [
          Decoration.node(0, doc.firstChild.nodeSize, { class: 'shpd-markdown__empty', 'data-placeholder': text }),
        ]);
      }
      return null;
    },
  },
});

// ---------- Vložené HTML ----------

// Sloučené buňky rozloží na mřížku (výpočet v `expandSpanGrid`); prázdné
// pozice dostanou novou buňku. Záhlaví a buňky srovná `normalizePlugin`.
export function expandSpans(table) {
  const doc = table.ownerDocument;
  const rows = [...table.querySelectorAll('tr')].filter((tr) => tr.closest('table') === table);
  const cells = rows.map((tr) => [...tr.children].filter((cell) => /^T[DH]$/.test(cell.tagName)));
  const grid = expandSpanGrid(cells.map((row) => row.map((cell) => ({
    colspan: cell.getAttribute('colspan'),
    rowspan: cell.getAttribute('rowspan'),
  }))));
  rows.forEach((tr, rowIndex) => {
    for (const cell of cells[rowIndex]) {
      cell.removeAttribute('colspan');
      cell.removeAttribute('rowspan');
    }
    tr.replaceChildren(...grid[rowIndex].map((index) => (index === null ? doc.createElement('td') : cells[rowIndex][index])));
  });
}

// Buňky z Wordu a Excelu nesou odstavce a zalomení — buňka GFM je jeden řádek.
export function flattenPastedCells(html) {
  if (!/<t[dh][\s>]/i.test(html)) return html;
  const template = document.createElement('template');
  template.innerHTML = html;
  template.content.querySelectorAll('table').forEach(expandSpans);
  template.content.querySelectorAll('td, th').forEach((cell) => {
    cell.querySelectorAll('br').forEach((br) => br.replaceWith(' '));
    cell.querySelectorAll('p, div, li, ul, ol, h1, h2, h3, h4, h5, h6, blockquote').forEach((el) => {
      el.after(' ');
      el.replaceWith(...el.childNodes);
    });
  });
  return template.innerHTML;
}
