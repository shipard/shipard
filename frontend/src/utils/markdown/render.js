// Markdown → DOM pro zobrazení jen ke čtení (#192 D9). Jde přes stejné
// schéma a parser jako editor, takže text vypadá v detailu stejně jako
// v poli — a nic mimo schéma (HTML, obrázek, skript) se do stránky nedostane.
// Výsledek je DOM, ne řetězec HTML: `{@html}` se nepoužije.
import { DOMSerializer } from 'prosemirror-model';
import { schema } from './schema.js';
import { parseMarkdown, TWIG_TAG } from './convert.js';

const SAFE_HREF = /^(https?:|mailto:)/i;

// Značky Twig v šabloně dostanou stejné zvýraznění jako v editoru.
function highlightTags(root) {
  const doc = root.ownerDocument;
  const walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  const texts = [];
  while (walker.nextNode()) texts.push(walker.currentNode);
  for (const node of texts) {
    const text = node.nodeValue;
    const parts = [];
    let last = 0;
    for (const mt of text.matchAll(TWIG_TAG)) {
      if (mt.index > last) parts.push(doc.createTextNode(text.slice(last, mt.index)));
      const tag = doc.createElement('span');
      tag.className = 'shpd-markdown__var';
      tag.textContent = mt[0];
      parts.push(tag);
      last = mt.index + mt[0].length;
    }
    if (parts.length === 0) continue;
    if (last < text.length) parts.push(doc.createTextNode(text.slice(last)));
    node.replaceWith(...parts);
  }
}

/**
 * @param {string|null|undefined} text
 * @param {{template?: boolean}} [options] `template` = text je šablona Twig (D16)
 * @returns {DocumentFragment}
 */
export function renderMarkdown(text, { template = false } = {}) {
  const doc = parseMarkdown(text, { template });
  const fragment = DOMSerializer.fromSchema(schema).serializeFragment(doc.content);

  // Odkaz do nové záložky; adresa, kterou editor nepovolí (i značka Twig
  // místo adresy v šabloně), zůstane jen textem.
  for (const link of fragment.querySelectorAll('a')) {
    if (SAFE_HREF.test(link.getAttribute('href') || '')) {
      link.setAttribute('target', '_blank');
      link.setAttribute('rel', 'noopener noreferrer');
    } else {
      link.removeAttribute('href');
    }
  }
  if (template) highlightTags(fragment);
  return fragment;
}
