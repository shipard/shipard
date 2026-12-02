// Editor Markdownu nad ProseMirrorem (#192 D1b, D2): píše se jako ve Wordu,
// ukládá se Markdown. Tenhle modul a vše, co importuje, se načítá líně —
// `ui/MarkdownEditor.svelte` ho bere dynamickým importem.
import { Slice } from 'prosemirror-model';
import { EditorState, TextSelection } from 'prosemirror-state';
import { EditorView } from 'prosemirror-view';
import { keymap } from 'prosemirror-keymap';
import { history, undo, redo } from 'prosemirror-history';
import { baseKeymap, toggleMark, setBlockType, chainCommands, exitCode } from 'prosemirror-commands';
import { splitListItem, liftListItem, sinkListItem } from 'prosemirror-schema-list';
import { undoInputRule } from 'prosemirror-inputrules';
import { tableEditing } from 'prosemirror-tables';
import { schema } from './schema.js';
import { parseMarkdown, toMarkdown } from './convert.js';
import { commands } from './commands.js';
import {
  markdownInputRules, tableKeys, normalizePlugin, twigHighlightPlugin, placeholderPlugin, flattenPastedCells,
} from './plugins.js';

export { schema } from './schema.js';
export { normalizeMarkdown, resolveHref } from './convert.js';
export {
  commands, markActive, blockActive, listActive, inBlockquote, columnAlign, isInTable, linkTarget,
} from './commands.js';

const n = schema.nodes;
const m = schema.marks;

/**
 * @param {HTMLElement} mount prvek, do kterého ProseMirror vloží svůj DOM
 * @param {object} options
 * @param {string}  [options.markdown]    výchozí text
 * @param {boolean} [options.template]    text je šablona Twig (D16)
 * @param {string}  [options.placeholder] zástupný text prázdného pole
 * @param {string|null} [options.labelledBy] id popisku pole
 * @param {string|null} [options.lang]    jazyk pro kontrolu pravopisu
 * @param {boolean} [options.editable]
 * @param {boolean} [options.required]
 * @param {(markdown: string) => void} [options.onChange] dokument se změnil
 *        úpravou — ne při `load()` a ne při vytvoření
 * @param {() => void} [options.onState] stav se změnil (výběr, dokument) —
 *        lišta si přepočítá stisknutá tlačítka
 * @param {() => void} [options.onLinkRequest] Ctrl+K
 */
export function createEditor(mount, {
  markdown = '',
  template = false,
  placeholder = '',
  labelledBy = null,
  lang = null,
  editable = true,
  required = false,
  onChange,
  onState,
  onLinkRequest,
} = {}) {
  const options = { template };

  // Shift+Enter = nový řádek v odstavci. Kde zalomení být nesmí (nadpis),
  // se chová jako Enter.
  const hardBreak = chainCommands(exitCode, (state, dispatch, view) => {
    const { $from } = state.selection;
    if (!$from.parent.canReplaceWith($from.index(), $from.index(), n.hard_break)) {
      return baseKeymap.Enter(state, dispatch, view);
    }
    if (dispatch) dispatch(state.tr.replaceSelectionWith(n.hard_break.create()).scrollIntoView());
    return true;
  });

  const keys = keymap({
    'Mod-z': undo,
    'Shift-Mod-z': redo,
    'Mod-y': redo,
    Backspace: undoInputRule,
    'Mod-b': toggleMark(m.strong),
    'Mod-i': toggleMark(m.em),
    'Mod-Shift-x': toggleMark(m.strike),
    'Shift-Enter': hardBreak,
    Enter: splitListItem(n.list_item),
    // Tab mimo seznam a tabulku zůstává prohlížeči — fokus jde dál.
    Tab: sinkListItem(n.list_item),
    'Shift-Tab': liftListItem(n.list_item),
    'Mod-Alt-2': commands.heading(2),
    'Mod-Alt-3': commands.heading(3),
    'Mod-Alt-0': setBlockType(n.paragraph),
    'Mod-k': () => { onLinkRequest?.(); return true; },
  });

  const plugins = [
    markdownInputRules, tableKeys, keys, keymap(baseKeymap), tableEditing(), history(), normalizePlugin,
    ...(template ? [twigHighlightPlugin] : []),
    placeholderPlugin(placeholder),
  ];
  const makeState = (doc) => EditorState.create({ doc, plugins });

  let isEditable = editable;
  const attributes = () => {
    const attrs = {
      class: 'shpd-markdown shpd-markdown--editor',
      role: 'textbox',
      'aria-multiline': 'true',
      spellcheck: 'true',
    };
    if (labelledBy) attrs['aria-labelledby'] = labelledBy;
    if (lang) attrs.lang = lang;
    if (required) attrs['aria-required'] = 'true';
    if (!isEditable) attrs['aria-readonly'] = 'true';
    return attrs;
  };

  const view = new EditorView(mount, {
    state: makeState(parseMarkdown(markdown, options)),
    attributes,
    editable: () => isEditable,
    transformPastedHTML: flattenPastedCells,
    // Vložený prostý text (odpověď z chatu, text z poznámek) se čte jako Markdown.
    clipboardTextParser(text) {
      const doc = parseMarkdown(text, options);
      // Jeden odstavec se vloží do řádku, víc bloků (nadpis, seznam) jako bloky.
      if (doc.childCount === 1 && doc.firstChild.type === n.paragraph) return Slice.maxOpen(doc.content);
      return new Slice(doc.content, 0, 0);
    },
    dispatchTransaction(tr) {
      const before = view.state.doc;
      view.updateState(view.state.apply(tr));
      if (view.state.doc !== before) onChange?.(toMarkdown(view.state.doc, options));
      onState?.();
    },
  });

  return {
    view,
    getMarkdown: () => toMarkdown(view.state.doc, options),
    // Nový obsah se zachovanou historií — návrat ze zdroje jde vrátit Ctrl+Z.
    replaceMarkdown(text) {
      const doc = parseMarkdown(text, options);
      const tr = view.state.tr.replaceWith(0, view.state.doc.content.size, doc.content);
      tr.setSelection(TextSelection.atStart(tr.doc));
      view.dispatch(tr);
    },
    // Úplně nový dokument bez historie (načtení jiného záznamu); `onChange` nevolá.
    load(text) {
      view.updateState(makeState(parseMarkdown(text, options)));
      onState?.();
    },
    run(command) {
      const done = command(view.state, view.dispatch, view);
      view.focus();
      return done;
    },
    can: (command) => command(view.state),
    focus: () => view.focus(),
    setEditable(value) {
      isEditable = value;
      view.setProps({ editable: () => isEditable, attributes });
    },
    destroy: () => view.destroy(),
  };
}
