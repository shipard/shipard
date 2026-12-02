// Příkazy lišty editoru Markdownu a dotazy na stav výběru (#192 D3, D8).
import { TextSelection } from 'prosemirror-state';
import { toggleMark, setBlockType, wrapIn, lift } from 'prosemirror-commands';
import { wrapInList, liftListItem } from 'prosemirror-schema-list';
import { undo, redo } from 'prosemirror-history';
import {
  isInTable, selectedRect,
  addRowAfter, addRowBefore, addColumnBefore, addColumnAfter, deleteRow, deleteColumn, deleteTable,
} from 'prosemirror-tables';
import { schema } from './schema.js';

const n = schema.nodes;
const m = schema.marks;

export function markActive(state, type) {
  const { from, $from, to, empty } = state.selection;
  if (empty) return !!type.isInSet(state.storedMarks || $from.marks());
  return state.doc.rangeHasMark(from, to, type);
}

export function blockActive(state, type, attrs = {}) {
  const { $from, to } = state.selection;
  const parent = $from.parent;
  if (parent.type !== type || to > $from.end()) return false;
  return Object.keys(attrs).every((k) => parent.attrs[k] === attrs[k]);
}

function findAncestor(state, pred) {
  const { $from } = state.selection;
  for (let d = $from.depth; d > 0; d--) {
    const node = $from.node(d);
    if (pred(node)) return { node, depth: d, pos: $from.before(d) };
  }
  return null;
}

const isList = (node) => node.type === n.bullet_list || node.type === n.ordered_list;

export function listActive(state, type) {
  const found = findAncestor(state, isList);
  return !!found && found.node.type === type;
}

export function inBlockquote(state) {
  return !!findAncestor(state, (node) => node.type === n.blockquote);
}

/** Zarovnání sloupce pod kurzorem (`left` | `center` | `right` | null). */
export function columnAlign(state) {
  if (!isInTable(state)) return null;
  const rect = selectedRect(state);
  return state.doc.nodeAt(rect.tableStart + rect.map.map[rect.left]).attrs.align;
}

// Souvislý úsek textu s týmž odkazem kolem pozice.
function linkAround($pos) {
  const mark = m.link.isInSet($pos.nodeAfter?.marks ?? []) || m.link.isInSet($pos.nodeBefore?.marks ?? []);
  if (!mark) return null;
  const parent = $pos.parent;
  let pos = $pos.start();
  let from = null;
  let to = null;
  for (let i = 0; i < parent.childCount; i++) {
    const child = parent.child(i);
    const end = pos + child.nodeSize;
    if (mark.isInSet(child.marks)) {
      if (from === null) from = pos;
      to = end;
    } else {
      if (from !== null && from <= $pos.pos && $pos.pos <= to) break;
      from = null;
      to = null;
    }
    pos = end;
  }
  return from !== null && from <= $pos.pos && $pos.pos <= to ? { from, to, href: mark.attrs.href } : null;
}

/**
 * Na co se použije odkaz: úsek textu a adresa, kterou už nese.
 *
 * Kurzor v odkazu → celý odkaz. Kurzor mimo odkaz → prázdný úsek (odkaz se
 * vloží i s textem). Výběr → výběr a adresa prvního odkazu v něm.
 *
 * @returns {{from: number, to: number, href: string|null}}
 */
export function linkTarget(state) {
  const { from, to, empty, $from } = state.selection;
  if (empty) return linkAround($from) ?? { from, to, href: null };
  let href = null;
  state.doc.nodesBetween(from, to, (node) => {
    if (href !== null) return false;
    const mark = node.isText ? m.link.isInSet(node.marks) : null;
    if (mark) href = mark.attrs.href;
    return true;
  });
  return { from, to, href };
}

function canLink(state) {
  const { $from, $to } = state.selection;
  return $from.parent.inlineContent && $from.sameParent($to) && $from.parent.type.allowsMarkType(m.link);
}

export const commands = {
  heading: (level) => (state, dispatch) => (blockActive(state, n.heading, { level })
    ? setBlockType(n.paragraph)(state, dispatch)
    : setBlockType(n.heading, { level })(state, dispatch)),
  strong: toggleMark(m.strong),
  em: toggleMark(m.em),
  strike: toggleMark(m.strike),
  list: (type) => (state, dispatch) => {
    const found = findAncestor(state, isList);
    if (found && found.node.type === type) return liftListItem(n.list_item)(state, dispatch);
    if (found) {
      if (dispatch) {
        const attrs = type === n.ordered_list ? { order: 1, tight: true } : { tight: true };
        dispatch(state.tr.setNodeMarkup(found.pos, type, attrs));
      }
      return true;
    }
    return wrapInList(type)(state, dispatch);
  },
  bulletList: (state, dispatch) => commands.list(n.bullet_list)(state, dispatch),
  orderedList: (state, dispatch) => commands.list(n.ordered_list)(state, dispatch),
  quote: (state, dispatch) => (inBlockquote(state) ? lift(state, dispatch) : wrapIn(n.blockquote)(state, dispatch)),
  undo,
  redo,

  /** Dá úseku z `linkTarget()` odkaz; bez textu vloží adresu jako text. */
  setLink: (href) => (state, dispatch) => {
    if (!canLink(state)) return false;
    if (dispatch) {
      const { from, to } = linkTarget(state);
      const mark = m.link.create({ href });
      const tr = state.tr;
      if (from === to) {
        const text = href.replace(/^mailto:/i, '');
        tr.insertText(text, from);
        tr.addMark(from, from + text.length, mark);
        tr.setSelection(TextSelection.create(tr.doc, from + text.length));
      } else {
        tr.removeMark(from, to, m.link);
        tr.addMark(from, to, mark);
      }
      dispatch(tr.scrollIntoView());
    }
    return true;
  },
  removeLink: (state, dispatch) => {
    const { from, to, href } = linkTarget(state);
    if (href === null) return false;
    if (dispatch) dispatch(state.tr.removeMark(from, to, m.link));
    return true;
  },

  /** Vloží text na místo výběru (proměnná šablony, D12). */
  insertText: (text) => (state, dispatch) => {
    if (dispatch) dispatch(state.tr.insertText(text).scrollIntoView());
    return true;
  },

  // Tabulka 3 × 3 se záhlavím; kurzor do první buňky.
  insertTable: (state, dispatch) => {
    if (isInTable(state)) return false;
    const { $from } = state.selection;
    if (!$from.parent.isTextblock) return false;
    if (dispatch) {
      const row = (type) => n.table_row.create(null, [type.createAndFill(), type.createAndFill(), type.createAndFill()]);
      const table = n.table.create(null, [row(n.table_header), row(n.table_cell), row(n.table_cell)]);
      const tr = state.tr;
      const start = $from.depth >= 1 ? $from.before(1) : 0;
      if ($from.parent.content.size === 0 && $from.depth === 1) tr.replaceWith($from.before(), $from.after(), table);
      else tr.replaceSelectionWith(table);
      let target = null;
      tr.doc.nodesBetween(start, tr.doc.content.size, (node, pos) => {
        if (target !== null) return false;
        if (node.type === n.table_header) { target = pos + 1; return false; }
        return true;
      });
      if (target !== null) tr.setSelection(TextSelection.create(tr.doc, target));
      dispatch(tr.scrollIntoView());
    }
    return true;
  },
  addRowBefore,
  addRowAfter,
  addColumnBefore,
  addColumnAfter,
  deleteRow,
  deleteColumn,
  deleteTable,
  // Zarovnání platí pro celý sloupec (GFM); stejné zarovnání podruhé ho zruší.
  align: (dir) => (state, dispatch) => {
    if (!isInTable(state)) return false;
    const rect = selectedRect(state);
    const value = columnAlign(state) === dir ? null : dir;
    if (dispatch) {
      const tr = state.tr;
      for (let col = rect.left; col < rect.right; col++) {
        for (let row = 0; row < rect.map.height; row++) {
          const cellPos = rect.tableStart + rect.map.map[row * rect.map.width + col];
          const cell = tr.doc.nodeAt(cellPos);
          tr.setNodeMarkup(cellPos, null, { ...cell.attrs, align: value });
        }
      }
      dispatch(tr);
    }
    return true;
  },
};

export { isInTable };
