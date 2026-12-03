/**
 * Stránka modulu (#194 U4) — čisté funkce nad odpovědí `GET /_ui/pages/{id}`:
 * co je tělo karty, která karta jde rozbalit a je rozbalená, která líná
 * těla načíst a kdy stránku obnovit. Kreslí `ContentPage.svelte`.
 *
 * Rozbalení drží komponenta jako `{<id karty>: true|false}` — jen karty,
 * které uživatel sám rozbalil nebo sbalil; ostatní se řídí `open` ze
 * serveru. Po novém načtení stránky (akce, obnova) tak zůstává, co uživatel
 * nastavil, a nová karta se otevře podle serveru.
 */

/** Tóny karty stránky → tón sdílené `Card` (`neutral` a neznámý = výchozí). */
const CARD_TONES = { info: 'info', success: 'success', warning: 'warning', danger: 'danger' };

/** Nese karta tělo přímo v odpovědi stránky? Líná karta klíče těla nemá. */
export function hasInlineBody(card) {
  return card != null && (Object.hasOwn(card, 'items') || Object.hasOwn(card, 'content'));
}

/** Karta, jejíž tělo dává zvláštní volání (D3). */
export function isLazy(card) {
  return card?.lazy === true && !hasInlineBody(card);
}

/** Tělo bez položek a bez obsahu. */
export function isEmptyBody(body) {
  return !(Array.isArray(body?.items) && body.items.length > 0) && body?.content == null;
}

/** Jde kartu rozbalit? Líná vždy (tělo ještě neznáme), jinak jen s tělem. */
export function isExpandable(card) {
  return isLazy(card) || (hasInlineBody(card) && !isEmptyBody(card));
}

/**
 * Je karta rozbalená: volba uživatele, jinak `open` ze serveru. Karta bez
 * těla rozbalená není nikdy.
 *
 * @param {object} card
 * @param {Record<string, boolean>} userOpen
 */
export function isOpen(card, userOpen) {
  if (!isExpandable(card)) return false;
  const chosen = userOpen?.[card.id];
  return typeof chosen === 'boolean' ? chosen : card.open === true;
}

/** Stav rozbalení po kliknutí na kartu — zapíše opak toho, co je vidět. */
export function toggleOpen(userOpen, card) {
  if (!isExpandable(card)) return userOpen;
  return { ...userOpen, [card.id]: !isOpen(card, userOpen) };
}

/**
 * Stav rozbalení po novém načtení stránky: volby u karet, které stránka
 * dál má; volba ke kartě, která zmizela, se zahodí (karta se stejným id,
 * která se později vrátí, začne podle serveru).
 *
 * @param {Record<string, boolean>} userOpen
 * @param {Array<{id: string}>} cards
 */
export function mergeOpenState(userOpen, cards) {
  const ids = new Set((cards ?? []).map((card) => card.id));
  const merged = {};
  for (const [id, open] of Object.entries(userOpen ?? {})) {
    if (ids.has(id) && typeof open === 'boolean') merged[id] = open;
  }
  return merged;
}

/** Id líných karet, které jsou rozbalené — jejich těla se mají načíst. */
export function cardsToLoad(cards, userOpen) {
  return (cards ?? []).filter((card) => isLazy(card) && isOpen(card, userOpen)).map((card) => card.id);
}

/**
 * Akce stránky nebo menu: první je hlavní (tlačítko), ostatní jdou do menu.
 * @param {Array|null|undefined} actions
 * @returns {{main: object|null, menu: object[]}}
 */
export function splitActions(actions) {
  const list = Array.isArray(actions) ? actions.filter((action) => action != null) : [];
  return { main: list[0] ?? null, menu: list.slice(1) };
}

/** Tón sdílené `Card` pro tón karty stránky. */
export function cardTone(tone) {
  return CARD_TONES[tone] ?? 'default';
}

/**
 * Za jak dlouho stránku načíst znovu (`refreshSeconds`), v milisekundách;
 * `null` = stránka obnovu nechce. Nejméně sekunda — ať chyba v čísle
 * nezahltí server.
 */
export function refreshDelayMs(refreshSeconds) {
  if (typeof refreshSeconds !== 'number' || !Number.isFinite(refreshSeconds) || refreshSeconds <= 0) return null;
  return Math.max(1, refreshSeconds) * 1000;
}
