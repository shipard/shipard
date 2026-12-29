/**
 * Čisté funkce výběru v buňce (#225 D9, `ChoiceCell.svelte`) — buňka
 * gridu vieweru nebo sloupce bloku `table`, která nese výběr záznamu:
 *
 *   {choice: {action: {id, target: {table, recordId}}, field,
 *             lookup: {table, filter?, prefer?}, value, resolved, placeholder}}
 *
 * Výběr nic nezapisuje sám — zavolá akci záznamu `action` s hodnotou
 * `{[field]: id}`. Tady je jen tvar požadavku, stav buňky a pořadí fokusu.
 */

/** Nese hodnota buňky výběr? */
export function isChoiceCell(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    && value.choice !== null && typeof value.choice === 'object';
}

/**
 * Lookup pro hledání: `filter` platí vždy, `prefer` jen pro prázdné
 * hledání — po otevření nabídka zúžená na pravděpodobné záznamy, psaním se
 * hledá ve všech.
 * @param {{lookup: {table: string, filter?: object, prefer?: object}}} choice
 * @param {string} term
 */
export function choiceLookup(choice, term) {
  const lookup = choice?.lookup ?? {};
  const empty = typeof term !== 'string' || term.trim() === '';
  return {
    table: lookup.table,
    filter: { ...(lookup.filter ?? {}), ...(empty ? (lookup.prefer ?? {}) : {}) },
  };
}

/** Tělo volání akce záznamu pro vybrané id. */
export function choiceBody(choice, id) {
  return { values: { [choice.field]: id } };
}

/** Buňka v klidu — ukazuje, co poslal server. */
export function idlePhase() {
  return { status: 'idle', picked: null, error: null };
}

/** Běžící výběr: buňka ukazuje vybranou položku a je zakázaná. */
export function runningPhase(item) {
  return { status: 'running', picked: pickedOf(item), error: null };
}

/** Úspěch: vybraná položka zůstává, dokud server nepošle novou buňku. */
export function donePhase(phase) {
  return { status: 'idle', picked: phase?.picked ?? null, error: null };
}

/** Chyba: buňka se vrací na hodnotu serveru a ukazuje text chyby. */
export function failedPhase(text) {
  return { status: 'error', picked: null, error: text };
}

function pickedOf(item) {
  return {
    value: item.id,
    resolved: { primary: item.primary ?? String(item.id), secondary: item.secondary ?? null },
  };
}

/**
 * Co buňka právě ukazuje: `{value, resolved}` — vybranou položku, dokud
 * běží nebo doběhl výběr, jinak hodnotu serveru.
 */
export function shownChoice(choice, phase) {
  if (phase?.picked) return phase.picked;
  const value = choice?.value ?? null;
  return { value, resolved: value !== null ? (choice?.resolved ?? null) : null };
}

/** Čeká buňka na výběr (nemá hodnotu)? */
export function isPending(choice, phase) {
  return shownChoice(choice, phase).value === null;
}

/**
 * Text chyby odmítnutého výběru: zpráva pole nebo formuláře z 422, jinak
 * zpráva chyby; `fallback`, když server žádnou nedal.
 * @param {object|null|undefined} result odpověď akce se `success: false`
 * @param {string} fallback
 */
export function choiceErrorText(result, fallback) {
  const details = Array.isArray(result?.error?.details) ? result.error.details : [];
  for (const detail of details) {
    if (typeof detail?.message === 'string' && detail.message !== '') return detail.message;
  }
  const message = result?.error?.message;
  return typeof message === 'string' && message !== '' ? message : fallback;
}

/**
 * Další nevyřízený výběr za právě vyřízeným — v pořadí, v jakém jsou na
 * obrazovce, a dokola od začátku. `-1`, když už žádný nečeká.
 * @param {Array<boolean>} pending pro každý výběr: čeká na hodnotu?
 * @param {number} current index právě vyřízeného
 */
export function nextPendingIndex(pending, current) {
  const count = pending.length;
  for (let step = 1; step < count; step += 1) {
    const index = (current + step) % count;
    if (pending[index]) return index;
  }
  return -1;
}

/** Klávesa na buňce otevře nabídku bez textu. */
export const CELL_KEY_OPEN = 'open';
/** Klávesa na buňce začíná psaní — nabídka se otevře a znak dopadne do hledání. */
export const CELL_KEY_TYPE = 'type';

/**
 * Co znamená klávesa stisknutá na buňce s fokusem (zavřená nabídka):
 *
 *  - `CELL_KEY_OPEN` — šipka dolů otevře nabídku bez textu. Enter a mezerník
 *    tu nejsou: tlačítko je otevírá samo svým kliknutím.
 *  - `CELL_KEY_TYPE` — znak, mrtvá klávesa (háček, čárka) nebo vstup přes
 *    IME: buňka otevře nabídku a **fokus dá do hledání ještě během stisku**.
 *    Znak nezapisuje komponenta — vloží ho prohlížeč do pole, které má
 *    fokus, takže se nemůže zdvojit a skládaný znak se složí až v poli.
 *  - `null` — klávesa buňce nepatří (zkratka s Ctrl, Alt nebo Cmd, Tab,
 *    Esc, funkční klávesy, už zpracovaná událost).
 *
 * AltGr se počítá jako psaní: Windows ho hlásí jako Ctrl + Alt, znak
 * (`@`, `\`) ale píše.
 *
 * @param {{key?: string, ctrlKey?: boolean, altKey?: boolean, metaKey?: boolean, isComposing?: boolean,
 *          defaultPrevented?: boolean, keyCode?: number, getModifierState?: (name: string) => boolean}} event
 * @returns {'open'|'type'|null}
 */
export function cellKeyIntent(event) {
  if (!event || event.defaultPrevented === true) return null;
  const key = typeof event.key === 'string' ? event.key : '';
  if (event.metaKey === true) return null;
  if (key === 'ArrowDown') return event.ctrlKey === true ? null : CELL_KEY_OPEN;

  const altGraph = typeof event.getModifierState === 'function' && event.getModifierState('AltGraph') === true;
  if ((event.ctrlKey === true || event.altKey === true) && !altGraph) return null;

  // Mrtvá klávesa a IME: znak ještě není, vznikne skládáním.
  if (key === 'Dead' || key === 'Process' || event.isComposing === true || event.keyCode === 229) return CELL_KEY_TYPE;
  // Mezerník a Enter otevírají tlačítko samy; pojmenované klávesy (`Tab`,
  // `Home`, `F2`) mají víc znaků, znak je právě jeden.
  if (key === ' ' || [...key].length !== 1) return null;
  return CELL_KEY_TYPE;
}

/** Popisek výběru pro čtečky: název sloupce a řádku. */
export function choiceAriaLabel(columnLabel, rowLabel) {
  return [columnLabel, rowLabel].filter((part) => typeof part === 'string' && part.trim() !== '').join(' — ');
}

/**
 * Název řádku pro popisek: text první buňky, která není výběr (řetězec,
 * span `{text}` nebo první span pole).
 * @param {Record<string, any>} cells buňky řádku podle id sloupce
 * @param {Array<{id: string}>} columns
 */
export function rowLabelOf(cells, columns) {
  for (const column of columns ?? []) {
    const value = cells?.[column.id];
    if (value === null || value === undefined || isChoiceCell(value)) continue;
    const first = Array.isArray(value) ? value[0] : value;
    const text = typeof first === 'object' && first !== null ? first.text : first;
    if ((typeof text === 'string' || typeof text === 'number') && String(text).trim() !== '') return String(text);
  }
  return '';
}

/** Řádky gridu s jedním řádkem nahrazeným novou podobou (podle `id`). */
export function replaceRowById(rows, row) {
  return (rows ?? []).map((existing) => (existing?.id === row?.id ? row : existing));
}

/**
 * Buňka bloku `table` po výběru: `overrides` je
 * `{"<index řádku>:<id sloupce>": <nový choice>}`.
 */
export function cellWithOverride(row, rowIndex, columnId, overrides) {
  const replaced = overrides?.[`${rowIndex}:${columnId}`];
  return replaced ? { choice: replaced } : row?.[columnId];
}
