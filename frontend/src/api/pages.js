import { get } from './client.js';

/**
 * Stránky modulů skládané serverem (#194 D1–D3) — bod rozšíření `pages`.
 *
 * Backend (`src/Api/Controller/PagesController.php`):
 *   GET /_ui/pages/{globalId}                  → stránka
 *   GET /_ui/pages/{globalId}/cards/{cardId}   → líné tělo karty
 *
 * Stránka: `{title, subtitle, badges: [{label, style}], actions: [akce],
 * notices: [{type: "notice", tone, text}], cards: [karta], refreshSeconds}`.
 * Karta: `{id, title, subtitle, badges, tone, muted, open, action, actions,
 * lazy}` a tělo `{items: [položka], content}` — líná karta (`lazy: true`)
 * klíče těla nenese a tělo dává druhý endpoint. Položka: `{id, title,
 * link, meta, badges, action, actions, content}`. `content` je blok
 * sdílených typů obsahu (`ContentBlock`), akce provádí sdílený spouštěč
 * (`components/actions/ActionHost.svelte`).
 *
 * Chybové kódy: PAGE_NOT_FOUND (404 — i vypnutý modul), FORBIDDEN (403 —
 * stránka jen pro správce), PAGE_CARD_NOT_FOUND (404). Výjimka třídy
 * stránky chybou není: server vrátí 200 s hláškou místo obsahu (D5).
 *
 * Obě funkce vracejí celou obálku `{success, data|error}`.
 */

/** @param {string} pageId globální id stránky `<id modulu>.<id>` */
export function fetchPage(pageId) {
  return get(`/_ui/pages/${encodeURIComponent(pageId)}`);
}

/**
 * @param {string} pageId globální id stránky
 * @param {string} cardId id karty z odpovědi stránky
 */
export function fetchPageCard(pageId, cardId) {
  return get(`/_ui/pages/${encodeURIComponent(pageId)}/cards/${encodeURIComponent(cardId)}`);
}
