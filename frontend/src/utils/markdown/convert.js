// Markdown ↔ dokument editoru (#192 D1b, D4, D8, D16). Bez DOM — běží
// i v testech pod Node.
import { Fragment } from 'prosemirror-model';
import { MarkdownParser, MarkdownSerializer, defaultMarkdownSerializer } from 'prosemirror-markdown';
import MarkdownIt from 'markdown-it';
import { schema, safeHref, clampLevel } from './schema.js';

// Značky Twig (`{{ … }}`, `{% … %}`, `{# … #}`) jsou v šabloně atomy: Markdown
// do nich nesmí sáhnout při čtení (`|` filtru by v tabulce rozdělil buňku)
// ani při zápisu (`*` násobení by dostala `\`). Platí jen v režimu šablony
// (sloupec `format: markdownTemplate`); jinde jsou složené závorky obyčejný
// text. Stejný výraz má `MarkdownEscaper` na serveru.
export const TWIG_TAG = /\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\}/g;

// Zástupné znaky ze soukromé oblasti Unicode: značka se před parsováním
// vymění za `<n>` a po něm vrátí.
const PH_OPEN = '\uE000';
const PH_CLOSE = '\uE001';
const PH = /\uE000(\d+)\uE001/g;
const PH_START = /^\uE000\d+\uE001/;
const PH_ANY = /\uE000\d+\uE001/;
const TWIG_START = /^(?:\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\})/;

// Jeden konec řádku = nový řádek (D4): markdown-it `breaks`, softbreak → hard_break.
const md = MarkdownIt('commonmark', { html: false, breaks: true })
  .enable(['strikethrough', 'table'])
  .disable(['code', 'fence', 'image', 'hr', 'html_block', 'html_inline', 'backticks']);

function listIsTight(tokens, i) {
  while (++i < tokens.length) if (tokens[i].type !== 'list_item_open') return tokens[i].hidden;
  return false;
}

function cellAlign(tok) {
  const mt = /text-align:\s*(left|center|right)/.exec(tok.attrGet('style') || '');
  return { align: mt ? mt[1] : null };
}

// Adresa se zástupným znakem značky Twig projde beze změny — markdown-it by
// ji jinak zakódoval do `%EE%80%80…` a značka by se už nevrátila.
const normalizeLink = md.normalizeLink;
md.normalizeLink = (url) => (PH_ANY.test(url) ? url : normalizeLink(url));

// Adresa, která začíná značkou Twig (`[web]({{ data.url }})`), zůstává, jak
// je — `safeHref` by před ni dopsal `https://`.
function linkHref(raw) {
  if (PH_START.test(raw || '')) return raw;
  return safeHref(raw) || '#';
}

/**
 * Adresa odkazu zadaná uživatelem → adresa k uložení, nebo `null`, když ji
 * editor nepovolí. V šabloně smí adresa začínat značkou Twig.
 *
 * @param {string|null|undefined} raw
 * @param {{template?: boolean}} [options]
 */
export function resolveHref(raw, { template = false } = {}) {
  const value = (raw || '').trim();
  if (template && TWIG_START.test(value)) return value;
  return safeHref(value);
}

const parser = new MarkdownParser(schema, md, {
  blockquote: { block: 'blockquote' },
  paragraph: { block: 'paragraph' },
  list_item: { block: 'list_item' },
  bullet_list: { block: 'bullet_list', getAttrs: (_t, tokens, i) => ({ tight: listIsTight(tokens, i) }) },
  ordered_list: {
    block: 'ordered_list',
    getAttrs: (tok, tokens, i) => ({ order: +tok.attrGet('start') || 1, tight: listIsTight(tokens, i) }),
  },
  heading: { block: 'heading', getAttrs: (tok) => ({ level: clampLevel(+tok.tag.slice(1)) }) },
  table: { block: 'table' },
  thead: { ignore: true },
  tbody: { ignore: true },
  tr: { block: 'table_row' },
  th: { block: 'table_header', getAttrs: cellAlign },
  td: { block: 'table_cell', getAttrs: cellAlign },
  hardbreak: { node: 'hard_break' },
  softbreak: { node: 'hard_break' },
  em: { mark: 'em' },
  strong: { mark: 'strong' },
  s: { mark: 'strike' },
  link: {
    mark: 'link',
    getAttrs: (tok) => ({ href: linkHref(tok.attrGet('href')), title: tok.attrGet('title') || null }),
  },
});

const base = defaultMarkdownSerializer;

// Svislá čára v buňce se escapuje; uvnitř značky Twig je to filtr a zůstává.
function escapePipes(text, template) {
  if (!template) return text.replace(/\|/g, '\\|');
  let res = '';
  let last = 0;
  for (const mt of text.matchAll(TWIG_TAG)) {
    res += text.slice(last, mt.index).replace(/\|/g, '\\|') + mt[0];
    last = mt.index + mt[0].length;
  }
  return res + text.slice(last).replace(/\|/g, '\\|');
}

// Odkaz v šabloně, jehož adresa nese značku Twig: závorky a uvozovky uvnitř
// značky (`{{ url("x") }}`) se neescapují a nikdy se nepíše jako `<adresa>` —
// v automatickém odkazu neplatí zpětná lomítka, kterými Twig escapuje hodnotu.
const escapeHref = (text) => text.replace(/[()"]/g, '\\$&');
const templateLink = {
  ...base.marks.link,
  open(state, mark, parent, index) {
    if (!mark.attrs.href.includes('{')) return base.marks.link.open(state, mark, parent, index);
    state.inAutolink = false;
    return '[';
  },
  close(state, mark, parent, index) {
    const href = mark.attrs.href;
    if (!href.includes('{')) return base.marks.link.close(state, mark, parent, index);
    state.inAutolink = undefined;
    let out = '';
    let last = 0;
    for (const mt of href.matchAll(TWIG_TAG)) {
      out += escapeHref(href.slice(last, mt.index)) + mt[0];
      last = mt.index + mt[0].length;
    }
    out += escapeHref(href.slice(last));
    const title = mark.attrs.title ? ` "${mark.attrs.title.replace(/"/g, '\\"')}"` : '';
    return '](' + out + title + ')';
  },
};

// Začátek řádku, který by Markdown četl jako začátek bloku a serializér
// knihovny ho sám neošetří: „1)“ a osamocené „1.“ (číslovaný seznam) a za
// zalomením řádku podtržení nadpisu „===“ a oddělovací řádek tabulky.
// Vrací [hotový začátek, počet spotřebovaných znaků], nebo null.
function lineStartPrefix(text, afterBreak) {
  let m = /^(\s*\d{1,9})([.)])(?=\s|$)/.exec(text);
  if (m) return [m[1] + '\\' + m[2], m[0].length];
  if (!afterBreak) return null;
  m = /^(\s*)=+\s*$/.exec(text) ?? /^(\s*)[|:][\s|:-]*$/.exec(text);
  return m ? [m[1] + '\\' + text[m[1].length], m[1].length + 1] : null;
}

function writeText(state, text, lineStart, afterBreak) {
  if (state.inAutolink) { state.text(text, false); return; }
  if (lineStart) {
    // Pravidla knihovny pro začátek bloku („- “, „# “, „> “) platí i za zalomením.
    state.atBlockStart = true;
    const prefix = lineStartPrefix(text, afterBreak);
    if (prefix) {
      state.text(prefix[0], false);
      state.atBlockStart = false;
      text = text.slice(prefix[1]);
      if (text === '') return;
    }
  }
  state.text(text, true);
}

function makeSerializer(template) {
  const cellMarkdown = (cell) => {
    const doc = schema.node('doc', null, [schema.node('paragraph', null, cell.content)]);
    return escapePipes(serializer.serialize(doc, { shpdCell: true }).trim().replace(/\n+/g, ' '), template);
  };

  // Tabulka GFM se zarovnanými sloupci — uložený Markdown jde číst i bez editoru.
  const serializeTable = (state, node) => {
    const rows = [];
    node.forEach((row) => { const cells = []; row.forEach((c) => cells.push(cellMarkdown(c))); rows.push(cells); });
    const cols = Math.max(...rows.map((r) => r.length));
    const head = node.firstChild;
    const aligns = Array.from({ length: cols }, (_, i) => (i < head.childCount ? head.child(i).attrs.align : null));
    const len = (t) => [...t].length;
    const widths = Array.from({ length: cols }, (_, i) => Math.max(3, ...rows.map((r) => len(r[i] || ''))));
    const pad = (t, i) => {
      const d = widths[i] - len(t);
      if (aligns[i] === 'right') return ' '.repeat(d) + t;
      if (aligns[i] === 'center') { const l = Math.floor(d / 2); return ' '.repeat(l) + t + ' '.repeat(d - l); }
      return t + ' '.repeat(d);
    };
    const line = (cells) => '| ' + widths.map((_, i) => pad(cells[i] || '', i)).join(' | ') + ' |';
    const delim = '| ' + widths.map((w, i) => {
      const a = aligns[i];
      if (a === 'center') return ':' + '-'.repeat(w - 2) + ':';
      if (a === 'right') return '-'.repeat(w - 1) + ':';
      if (a === 'left') return ':' + '-'.repeat(w - 1);
      return '-'.repeat(w);
    }).join(' | ') + ' |';
    const lines = [line(rows[0]), delim, ...rows.slice(1).map(line)];
    lines.forEach((l, i) => { state.write(l); if (i < lines.length - 1) state.ensureNewLine(); });
    state.closeBlock(node);
  };

  const serializer = new MarkdownSerializer({
    blockquote: base.nodes.blockquote,
    heading: base.nodes.heading,
    paragraph: base.nodes.paragraph,
    bullet_list(state, node) { state.renderList(node, '  ', () => '- '); },
    ordered_list: base.nodes.ordered_list,
    list_item: base.nodes.list_item,
    text(state, node) {
      // Začátek řádku: začátek bloku, nebo text hned za zalomením řádku —
      // zalomení se ukládá jako prostý konec řádku (D4), takže i tam by
      // Markdown četl „1. “ nebo „- “ jako začátek seznamu.
      const afterBreak = state.shpdAfterBreak === true;
      const lineStart = !state.options.shpdCell && (state.atBlockStart || afterBreak);
      state.shpdAfterBreak = false;
      if (!template) { writeText(state, node.text, lineStart, afterBreak); return; }
      // Značka Twig jde do výstupu znak po znaku, okolní text se escapuje.
      let last = 0;
      for (const mt of node.text.matchAll(TWIG_TAG)) {
        if (mt.index > last) writeText(state, node.text.slice(last, mt.index), lineStart && last === 0, afterBreak);
        state.text(mt[0], false);
        state.atBlockStart = false;
        last = mt.index + mt[0].length;
      }
      if (last < node.text.length) writeText(state, node.text.slice(last), lineStart && last === 0, afterBreak);
    },
    table: serializeTable,
    // Zalomení řádku = prostý konec řádku (D4), ne CommonMark `\`.
    hard_break(state, node, parent, index) {
      for (let i = index + 1; i < parent.childCount; i++) {
        if (parent.child(i).type !== node.type) { state.write('\n'); state.shpdAfterBreak = true; return; }
      }
    },
  }, {
    em: base.marks.em,
    strong: base.marks.strong,
    link: template ? templateLink : base.marks.link,
    strike: { open: '~~', close: '~~', mixable: true, expelEnclosingWhitespace: true },
  });

  return serializer;
}

const serializers = { plain: makeSerializer(false), template: makeSerializer(true) };

function restoreTags(doc, tags) {
  const fix = (s) => s.replace(PH, (_, i) => tags[+i] ?? '');
  const walk = (node) => {
    if (node.isText) {
      const text = fix(node.text);
      const marks = node.marks.map((mark) => (
        mark.type === schema.marks.link && PH_ANY.test(mark.attrs.href)
          ? mark.type.create({ ...mark.attrs, href: fix(mark.attrs.href) })
          : mark
      ));
      return schema.text(text, marks);
    }
    const kids = [];
    node.forEach((c) => kids.push(walk(c)));
    return node.copy(Fragment.from(kids));
  };
  return walk(doc);
}

/**
 * Markdown → dokument editoru.
 *
 * @param {string|null|undefined} text
 * @param {{template?: boolean}} [options] `template` = text je šablona Twig (D16)
 */
export function parseMarkdown(text, { template = false } = {}) {
  if (!template) return parser.parse(text || '');
  const tags = [];
  const masked = (text || '').replace(TWIG_TAG, (t) => PH_OPEN + (tags.push(t) - 1) + PH_CLOSE);
  return restoreTags(parser.parse(masked), tags);
}

/**
 * Dokument editoru → Markdown. Prázdný dokument dá prázdný řetězec, jinak
 * text bez prázdných řádků na začátku a na konci (prázdný odstavec Markdown
 * zapsat neumí).
 *
 * @param {import('prosemirror-model').Node} doc
 * @param {{template?: boolean}} [options]
 */
export function toMarkdown(doc, { template = false } = {}) {
  const serializer = template ? serializers.template : serializers.plain;
  return serializer.serialize(doc, { tightLists: true }).replace(/^\n+/, '').replace(/\s+$/, '');
}

/** Markdown v podobě, v jaké ho uloží editor — pro porovnání „upraveno“. */
export function normalizeMarkdown(text, options = {}) {
  return toMarkdown(parseMarkdown(text, options), options);
}
