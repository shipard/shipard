// Položky stavového řádku (#128 D5, D7, D9) — čisté funkce nad seznamem
// položek ze serveru (`GET /_ui/status-items`) a z klienta (připojení, most).
// Store (`stores/statusItems.svelte.js`), řádek (`layout/StatusBar.svelte`)
// i indikátor na telefonu z nich jen skládají; samy nic neřadí ani
// nepočítají. Bez run a bez DOM — testy v tests/Unit/statusItems.test.mjs.

/** Skupiny v pořadí, v jakém stojí v řádku zleva doprava. */
export const GROUPS = ['environment', 'dataSource', 'module', 'jobs', 'device'];

/** Tóny od nejhoršího. */
export const TONES = ['danger', 'warning', 'info'];

export const ORDER_DEFAULT = 1000;

const ZONE_OF_GROUP = {
  environment: 'left',
  dataSource: 'left',
  module: 'left',
  jobs: 'center',
  device: 'right',
};

function toneRank(tone) {
  const rank = TONES.indexOf(tone);
  return rank === -1 ? TONES.length : rank;
}

/**
 * Položka ve tvaru, se kterým počítá zbytek frontendu, nebo `null`, když
 * ji nejde ukázat (chybí id nebo štítek, neznámá skupina). Neznámý tón
 * je `info` — klidný stav nevyčnívá (D5).
 *
 * @param {unknown} raw
 * @param {string} [fallbackGroup] skupina položky bez skupiny (klient: `device`)
 */
export function normalizeItem(raw, fallbackGroup = undefined) {
  if (!raw || typeof raw !== 'object') return null;
  const id = typeof raw.id === 'string' ? raw.id : '';
  const label = typeof raw.label === 'string' ? raw.label.trim() : '';
  const group = raw.group ?? fallbackGroup;
  if (id === '' || label === '' || !GROUPS.includes(group)) return null;

  const progress = raw.progress
    && Number.isFinite(raw.progress.done) && Number.isFinite(raw.progress.total)
    ? { done: raw.progress.done, total: raw.progress.total }
    : null;

  return {
    id,
    group,
    tone: TONES.includes(raw.tone) ? raw.tone : 'info',
    icon: typeof raw.icon === 'string' ? raw.icon : '',
    label,
    text: typeof raw.text === 'string' ? raw.text : '',
    order: Number.isInteger(raw.order) ? raw.order : ORDER_DEFAULT,
    actions: Array.isArray(raw.actions) ? raw.actions.filter((a) => a && typeof a === 'object') : [],
    progress,
  };
}

/**
 * Sloučí položky serveru a klienta do jednoho seřazeného seznamu. Skupina
 * `device` patří klientovi — ze serveru se nebere; položka klienta bez
 * skupiny je `device`. Při shodě id vyhrává první (server před klientem).
 *
 * @param {unknown[]} serverItems
 * @param {unknown[]} clientItems
 */
export function mergeItems(serverItems, clientItems) {
  const byId = new Map();
  for (const raw of serverItems ?? []) {
    const item = normalizeItem(raw);
    if (item && item.group !== 'device' && !byId.has(item.id)) byId.set(item.id, item);
  }
  for (const raw of clientItems ?? []) {
    const item = normalizeItem(raw, 'device');
    if (item && !byId.has(item.id)) byId.set(item.id, item);
  }
  return sortItems([...byId.values()]);
}

/**
 * Pořadí v řádku (D5): skupina, ve skupině tón od nejhoršího, pak `order`,
 * pak `id`. Vrací nové pole.
 */
export function sortItems(items) {
  return [...items].sort((a, b) =>
    GROUPS.indexOf(a.group) - GROUPS.indexOf(b.group)
    || toneRank(a.tone) - toneRank(b.tone)
    || a.order - b.order
    || (a.id < b.id ? -1 : a.id > b.id ? 1 : 0));
}

/** Zóna řádku: `left` (prostředí, zdroj dat, moduly), `center` (úlohy), `right` (zařízení). */
export function zoneOf(item) {
  return ZONE_OF_GROUP[item.group] ?? 'left';
}

/** Nejhorší tón seznamu, `null` pro prázdný seznam. */
export function worstTone(items) {
  let worst = null;
  for (const item of items ?? []) {
    if (worst === null || toneRank(item.tone) < toneRank(worst)) worst = item.tone;
  }
  return worst;
}

/**
 * Co se má ohlásit (D9): položky, které přibyly, a položky, jejichž tón se
 * zhoršil. Zlepšení, zmizení ani změna textu se neohlašují.
 */
export function diffItems(previous, next) {
  const before = new Map((previous ?? []).map((item) => [item.id, item]));
  return (next ?? []).filter((item) => {
    const old = before.get(item.id);
    return !old || toneRank(item.tone) < toneRank(old.tone);
  });
}

/**
 * Rozložení řádku podle šířky (D5): plné štítky → jen ikony → ikony a „+N“.
 * Vstupem jsou změřené šířky v px; nezměřitelná šířka řádku = plné štítky
 * (první vykreslení před měřením).
 *
 * @param {object} input
 * @param {number} input.available   šířka řádku pro štítky
 * @param {number[]} input.fullWidths šířky plných štítků
 * @param {number} input.iconWidth   šířka štítku v režimu jen ikona
 * @param {number} input.moreWidth   šířka štítku „+N“
 * @param {number} input.gap         mezera mezi štítky
 * @returns {{mode: 'full'|'icons'|'more', visible: number}}
 */
export function pickLayout({ available, fullWidths, iconWidth, moreWidth, gap }) {
  const count = fullWidths.length;
  if (count === 0 || !Number.isFinite(available)) {
    return { mode: 'full', visible: count };
  }
  const gaps = (n) => Math.max(0, n - 1) * gap;

  const full = fullWidths.reduce((sum, width) => sum + width, 0) + gaps(count);
  if (full <= available) return { mode: 'full', visible: count };

  if (count * iconWidth + gaps(count) <= available) return { mode: 'icons', visible: count };

  // „+N“ zabírá místo jednoho štítku; vejde se k ikon, když k·ikona
  // + mezery + „+N“ nepřeteče. Nejmíň nula — samotné „+N“ zůstává vždy.
  let visible = count - 1;
  while (visible > 0 && visible * iconWidth + gaps(visible + 1) + moreWidth > available) {
    visible -= 1;
  }
  return { mode: 'more', visible };
}

/**
 * Rozdělí seřazený seznam na viditelné položky a zbytek pod „+N“. Do „+N“
 * mizí nejdřív klidné stavy: zůstává `visible` položek s nejhorším tónem
 * (při shodě ty víc vlevo); obě části drží pořadí řádku.
 *
 * @param {object[]} items seřazené `sortItems`
 * @param {number} visible kolik položek zůstane vidět
 */
export function splitOverflow(items, visible) {
  if (visible >= items.length) return { shown: [...items], hidden: [] };
  const keep = new Set(
    items
      .map((item, index) => ({ item, index }))
      .sort((a, b) => toneRank(a.item.tone) - toneRank(b.item.tone) || a.index - b.index)
      .slice(0, Math.max(0, visible))
      .map(({ item }) => item.id),
  );
  return {
    shown: items.filter((item) => keep.has(item.id)),
    hidden: items.filter((item) => !keep.has(item.id)),
  };
}

/** Text průběhu „3/7“, prázdný řetězec bez průběhu. */
export function progressText(item) {
  return item?.progress ? `${item.progress.done}/${item.progress.total}` : '';
}
