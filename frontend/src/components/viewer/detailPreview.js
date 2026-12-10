// Široký detail s náhledem přílohy vedle údajů (#202 D162–D164, D170) —
// čisté funkce nad detailem záznamu: odkud se náhled bere, co do něj patří
// a v jakém pořadí. Bez Svelte a bez storů; práh šířky je
// v utils/viewerSplit.js (`isWideDetail`). Pravidla: docs/design-system.md
// §12 → Široký detail s náhledem přílohy.

import { contentHasAttachments } from './detailContent.js';

/**
 * Jde příloha zobrazit přímo na stránce? PDF a obrázky (D164); ostatní
 * soubory (ISDOC, eml, …) jdou pod náhled jako dlaždice.
 */
export function isPreviewable(mime) {
  return mime === 'application/pdf' || (typeof mime === 'string' && mime.startsWith('image/'));
}

/** Bloky `attachment-grid` obsahu v pořadí výskytu, i vnořené v `composite`. */
function attachmentGridBlocks(content) {
  if (!content) return [];
  if (content.type === 'attachment-grid') return [content];
  if (content.type === 'composite') return (content.blocks ?? []).flatMap(attachmentGridBlocks);
  return [];
}

/**
 * Skupiny příloh, ze kterých se skládá náhled (U2):
 *  - viewer s vlastním tabem Přílohy (obsah typu `attachments`) → nic,
 *    takový detail se nerozděluje (D168);
 *  - přílohy v Přehledu → `detail.attachments.groups`;
 *  - přílohy v obsahu (Došlá a Odeslaná pošta) → bloky `attachment-grid`
 *    prvního tabu, každý jako skupina `record`.
 */
export function previewGroups(detail) {
  const tabs = detail?.tabs ?? [];
  if (tabs.some((tab) => contentHasAttachments(tab.content))) return [];

  const groups = (detail?.attachments?.groups ?? []).filter((group) => group);
  if (groups.length > 0) return groups;

  return attachmentGridBlocks(tabs[0]?.content)
    .map((block) => ({ kind: 'record', attachments: block.attachments ?? [] }));
}

/**
 * Co jde do sloupce náhledu: `items` = přílohy, které jdou zobrazit, každá
 * s odkazem na svou skupinu (`group` — nadpis sloupce); `others` = ostatní
 * soubory. Pořadí D170: skupiny `mail` (přílohy zdrojové zprávy došlé
 * pošty) před ostatními, uvnitř skupiny pořadí ze serveru. Příloha se
 * stejným `id` se bere jen jednou.
 */
export function previewModel(groups) {
  const all = (groups ?? []).filter((group) => group);
  const ordered = [
    ...all.filter((group) => group.kind === 'mail'),
    ...all.filter((group) => group.kind !== 'mail'),
  ];

  const items = [];
  const others = [];
  const seen = new Set();
  for (const group of ordered) {
    for (const attachment of group.attachments ?? []) {
      if (!attachment || seen.has(attachment.id)) continue;
      seen.add(attachment.id);
      if (isPreviewable(attachment.mime_type)) {
        items.push({ ...attachment, group });
      } else {
        others.push(attachment);
      }
    }
  }
  return { items, others };
}

/** Má detail přílohu, kterou jde ukázat vedle údajů? */
export function canSplit(detail) {
  return previewModel(previewGroups(detail)).items.length > 0;
}

/**
 * Obsah tabu bez bloků `attachment-grid` (i vnořených) — v rozděleném
 * detailu jsou přílohy ve sloupci náhledu a mřížka v obsahu by byla jejich
 * druhá kopie. Blok se z `composite` vyjímá celý (i s nadpisem v `title`),
 * aby po něm nezůstal prázdný obal s mezerou. Obsah beze změny se vrací
 * tentýž; obsah, ze kterého nic nezbylo, je `null`.
 */
export function withoutAttachmentGrids(content) {
  if (!content) return content;
  if (content.type === 'attachment-grid') return null;
  if (content.type !== 'composite') return content;

  const blocks = content.blocks ?? [];
  const kept = blocks.map(withoutAttachmentGrids);
  if (kept.every((block, i) => block === blocks[i])) return content;

  const remaining = kept.filter((block) => block !== null);
  return remaining.length > 0 ? { ...content, blocks: remaining } : null;
}
